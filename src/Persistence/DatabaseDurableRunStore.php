<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Persistence;

use BuiltByBerry\LaravelSwarm\Contracts\AcceptsDurableSignals;
use BuiltByBerry\LaravelSwarm\Contracts\ChecksCitationStorage;
use BuiltByBerry\LaravelSwarm\Contracts\ChecksNativeStepResultStorage;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\ReleasesWaitingRunForFailure;
use BuiltByBerry\LaravelSwarm\Contracts\StoresDurableCitationEvidence;
use BuiltByBerry\LaravelSwarm\Contracts\StoresDurableNativeStepResults;
use BuiltByBerry\LaravelSwarm\Enums\CoordinationProfile;
use BuiltByBerry\LaravelSwarm\Exceptions\DurableWaitSetChangedException;
use BuiltByBerry\LaravelSwarm\Exceptions\LostDurableLeaseException;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Persistence\Concerns\ConfirmsHeldLease;
use BuiltByBerry\LaravelSwarm\Persistence\Concerns\InteractsWithJsonColumns;
use BuiltByBerry\LaravelSwarm\Persistence\Concerns\WritesContextIfMetadataUnchanged;
use BuiltByBerry\LaravelSwarm\Responses\CitationEvidence;
use BuiltByBerry\LaravelSwarm\Responses\CitationEvidenceLimits;
use BuiltByBerry\LaravelSwarm\Responses\NativeStepResult;
use BuiltByBerry\LaravelSwarm\Support\BranchWaitPayload;
use BuiltByBerry\LaravelSwarm\Support\DatabaseTtl;
use BuiltByBerry\LaravelSwarm\Support\DurableChildRecoveryInput;
use BuiltByBerry\LaravelSwarm\Support\DurableCloserOutcomes;
use BuiltByBerry\LaravelSwarm\Support\DurableContextWrite;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Support\SwarmCapture;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use PDOException;

/**
 * @internal
 */
class DatabaseDurableRunStore implements AcceptsDurableSignals, ChecksCitationStorage, ChecksNativeStepResultStorage, DurableRunStore, ReleasesWaitingRunForFailure, StoresDurableCitationEvidence, StoresDurableNativeStepResults
{
    use ConfirmsHeldLease;
    use InteractsWithJsonColumns;
    use WritesContextIfMetadataUnchanged;

    /**
     * Values of swarm_durable_child_runs.recovery_input. NULL means the intent was written
     * by an earlier version, or the child has finished.
     *
     * @internal
     */
    public const CHILD_INPUT_WITHHELD = 'v1:withheld';

    /** @internal */
    public const CHILD_INPUT_UNAVAILABLE = 'v1:unavailable';

    private const CHILD_INPUT_RETAINED = 'v1:retained:';

    /** What a child's wait reads once that child failed or was cancelled. */
    private const CHILD_ENDED_BADLY = ['child_failed', 'child_cancelled'];

    /**
     * The key in a child wait's metadata that marks the child as required.
     *
     * @internal
     */
    public const CHILD_REQUIRED = 'child_required';

    private const CHILD_LINEAGE_COLUMNS = [
        'parent_run_id', 'child_run_id', 'child_swarm_class', 'wait_name', 'status', 'failure',
        'dispatched_at', 'terminal_event_dispatched_at', 'created_at', 'updated_at',
    ];

    protected CitationEvidenceCodec $citations;

    protected bool $durableTableExists = false;

    protected NativeStepResultCodec $nativeResults;

    public function __construct(
        protected Connection $connection,
        protected ConfigRepository $config,
        protected SwarmPersistenceCipher $cipher,
        ?CitationEvidenceCodec $citations = null,
        ?NativeStepResultCodec $nativeResults = null,
    ) {
        $this->citations = $citations ?? new CitationEvidenceCodec($cipher, new CitationEvidenceLimits($config));
        $this->nativeResults = $nativeResults ?? new NativeStepResultCodec($cipher, $config);
    }

    public function assertNativeStepResultStorageReady(): void
    {
        $schema = $this->connection->getSchemaBuilder();
        foreach (['durable_branches' => 'swarm_durable_branches', 'durable_node_outputs' => 'swarm_durable_node_outputs'] as $key => $default) {
            $table = (string) $this->config->get('swarm.tables.'.$key, $default);
            if ($schema->hasTable($table) && ! $schema->hasColumns($table, ['native_result_status', 'native_result'])) {
                throw new SwarmException("Native step result storage requires [{$table}.native_result_status] and [{$table}.native_result]. Run migrations and restart workers before invoking agents.");
            }
        }
    }

    public function assertCitationStorageReady(): void
    {
        $schema = $this->connection->getSchemaBuilder();
        foreach (['durable_branches' => 'swarm_durable_branches', 'durable_node_outputs' => 'swarm_durable_node_outputs'] as $key => $default) {
            $table = (string) $this->config->get('swarm.tables.'.$key, $default);
            if (! $schema->hasColumn($table, 'citation_evidence')) {
                throw new SwarmException("Citation storage requires [{$table}.citation_evidence]. Run migrations and restart workers before invoking agents.");
            }
        }
    }

    public function hierarchicalNodeCitations(string $runId, string $nodeId): CitationEvidence
    {
        $record = $this->nodeOutputTable()->where('run_id', $runId)->where('node_id', $nodeId)->first();

        return $this->citations->decode($record->citation_evidence ?? null);
    }

    public function create(array $payload): void
    {
        $timestamp = Carbon::now('UTC');
        $runId = (string) $payload['run_id'];

        $routePlan = $payload['route_plan'] ?? null;
        $nodeStates = $payload['node_states'] ?? null;
        $failure = $payload['failure'] ?? null;
        $retryPolicy = $payload['retry_policy'] ?? null;

        unset($payload['route_plan'], $payload['node_states'], $payload['failure'], $payload['retry_policy'], $payload['wait_generation'], $payload['open_wait_count']);

        $this->table()->insert(array_merge($payload, [
            // A new run has no waits: every wait the store creates or closes from here on
            // keeps this count (see syncRunWaitSummary()).
            'open_wait_count' => 0,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]));

        if ($routePlan !== null || $failure !== null || $retryPolicy !== null) {
            $this->upsertRunState($runId, [
                'route_plan' => is_string($routePlan) ? json_decode($routePlan, true) : $routePlan,
                'failure' => is_string($failure) ? json_decode($failure, true) : $failure,
                'retry_policy' => is_string($retryPolicy) ? json_decode($retryPolicy, true) : $retryPolicy,
                'route_plan_projected' => false,
            ]);
        }

        if (is_array($nodeStates)) {
            foreach ($nodeStates as $nid => $state) {
                if (is_string($nid) && is_array($state)) {
                    $this->persistMergedNodeState($runId, $nid, $state);
                }
            }
        }
    }

    /**
     * Whether a step-durable run owns this run ID.
     *
     * A multi-worker queued hierarchical run keeps its own row under its own run ID
     * (coordination_profile queue_hierarchical_parallel); that row belongs to an
     * ordinary queued run, so it is not counted. A missing table owns nothing.
     * Reads the write connection, so a run created earlier in this request is seen.
     */
    public function isDurableRun(string $runId): bool
    {
        if (! $this->durableTableExists()) {
            return false;
        }

        return $this->table()
            ->useWritePdo()
            ->where('run_id', $runId)
            ->where(function (Builder $query): void {
                $query->whereNull('coordination_profile')
                    ->orWhere('coordination_profile', '!=', CoordinationProfile::QueueHierarchicalParallel->value);
            })
            ->exists();
    }

    /**
     * Only a table that exists is remembered: a worker that started before the
     * durable migration ran sees the table once it is created.
     */
    protected function durableTableExists(): bool
    {
        if ($this->durableTableExists) {
            return true;
        }

        $table = (string) $this->config->get('swarm.tables.durable', 'swarm_durable_runs');

        // PostgreSQL's hasTable() looks only in current_schema(), but an unqualified
        // query resolves the table through the whole search_path. Ask the same way
        // the queries resolve it, so a table found later in the path is not missed.
        if ($this->connection->getDriverName() === 'pgsql') {
            return $this->durableTableExists = (bool) $this->connection->scalar(
                'select to_regclass(?) is not null',
                [$this->connection->getQueryGrammar()->wrapTable($table)],
                false,
            );
        }

        return $this->durableTableExists = $this->connection->getSchemaBuilder()->hasTable($table);
    }

    public function find(string $runId): ?array
    {
        /** @var object|null $record */
        $record = $this->table()->where('run_id', $runId)->first();

        if ($record === null) {
            return null;
        }

        $runState = $this->runStateRow($runId);
        $nodeStates = $this->loadNodeStatesMap($runId);

        return $this->hydrateRunRecord($record, $runState, $nodeStates);
    }

    /**
     * Assemble the public hydrated-run array from a main run row plus its two
     * side-table inputs. Single source of truth for the run shape: find() and the
     * recovery sweeps (recoverable/dueRetries/recoverableWaitingJoins) call this
     * with identical inputs — find() loaded per-run, the sweeps batch-loaded — so
     * the byte-for-byte shape can never drift between the two paths.
     *
     * The side-table columns (route_plan/failure/retry_policy/node_states) are JSON,
     * not ciphertext: this path uses decodeJson only and performs no decryption.
     *
     * @param  object|null  $runState  The swarm_durable_run_state row, or null when absent.
     * @param  array<string, array<string, mixed>>  $nodeStatesMap  node_id => state, ordered by id (last write wins).
     * @return array<string, mixed>
     */
    protected function hydrateRunRecord(object $record, ?object $runState, array $nodeStatesMap): array
    {
        return [
            'run_id' => $record->run_id,
            'swarm_class' => $record->swarm_class,
            'topology' => $record->topology,
            'execution_mode' => $record->execution_mode ?? 'durable',
            // Pinned per-swarm durable-streaming opt-in (#310). NULL/missing coerces
            // to false so a pre-migration or unpinned row never streams (fail-safe off).
            'durable_streaming' => (bool) ($record->durable_streaming ?? false),
            'coordination_profile' => $record->coordination_profile ?? CoordinationProfile::StepDurable->value,
            'status' => $record->status,
            'next_step_index' => (int) $record->next_step_index,
            'current_step_index' => $record->current_step_index !== null ? (int) $record->current_step_index : null,
            'total_steps' => (int) $record->total_steps,
            'route_plan' => $runState !== null ? $this->decodeJson($runState->route_plan ?? null, null) : null,
            'route_cursor' => $this->decodeJson($record->route_cursor, null),
            'route_start_node_id' => $record->route_start_node_id ?? null,
            'current_node_id' => $record->current_node_id ?? null,
            'completed_node_ids' => $this->decodeJson($record->completed_node_ids ?? null, []),
            'node_states' => $nodeStatesMap,
            'failure' => $runState !== null ? $this->decodeJson($runState->failure ?? null, null) : null,
            'timeout_at' => $record->timeout_at,
            'step_timeout_seconds' => (int) $record->step_timeout_seconds,
            'attempts' => (int) ($record->attempts ?? 0),
            'lease_acquired_at' => $record->lease_acquired_at ?? null,
            'execution_token' => $record->execution_token,
            'leased_until' => $record->leased_until,
            'recovery_count' => (int) ($record->recovery_count ?? 0),
            'last_recovered_at' => $record->last_recovered_at ?? null,
            'pause_requested_at' => $record->pause_requested_at,
            'paused_at' => $record->paused_at ?? null,
            'resumed_at' => $record->resumed_at ?? null,
            'cancel_requested_at' => $record->cancel_requested_at,
            'cancelled_at' => $record->cancelled_at ?? null,
            'timed_out_at' => $record->timed_out_at ?? null,
            'wait_reason' => $record->wait_reason ?? null,
            'waiting_since' => $record->waiting_since ?? null,
            'wait_timeout_at' => $record->wait_timeout_at ?? null,
            'last_progress_at' => $record->last_progress_at ?? null,
            'retry_policy' => $runState !== null ? $this->decodeJson($runState->retry_policy ?? null, null) : null,
            'retry_attempt' => (int) ($record->retry_attempt ?? 0),
            'next_retry_at' => $record->next_retry_at ?? null,
            'parent_run_id' => $record->parent_run_id ?? null,
            'queue_connection' => $record->queue_connection,
            'queue_name' => $record->queue_name,
            'finished_at' => $record->finished_at,
            'created_at' => $record->created_at,
            'updated_at' => $record->updated_at,
        ];
    }

    public function assertReady(): void
    {
        $table = (string) $this->config->get('swarm.tables.durable', 'swarm_durable_runs');
        $schema = $this->connection->getSchemaBuilder();

        if (! $schema->hasTable($table)) {
            throw new SwarmException("Database-backed durable swarms require the [{$table}] table.");
        }

        $requiredColumns = [
            'run_id',
            'swarm_class',
            'topology',
            'execution_mode',
            'durable_streaming',
            'coordination_profile',
            'status',
            'next_step_index',
            'current_step_index',
            'total_steps',
            'route_cursor',
            'route_start_node_id',
            'current_node_id',
            'completed_node_ids',
            'timeout_at',
            'step_timeout_seconds',
            'attempts',
            'lease_acquired_at',
            'execution_token',
            'leased_until',
            'recovery_count',
            'last_recovered_at',
            'pause_requested_at',
            'paused_at',
            'resumed_at',
            'cancel_requested_at',
            'cancelled_at',
            'timed_out_at',
            'wait_reason',
            'waiting_since',
            'wait_timeout_at',
            'wait_generation',
            'open_wait_count',
            'last_progress_at',
            'retry_attempt',
            'next_retry_at',
            'parent_run_id',
            'queue_connection',
            'queue_name',
            'finished_at',
            'created_at',
            'updated_at',
        ];

        if (! $schema->hasColumns($table, $requiredColumns)) {
            throw new SwarmException("Database-backed durable swarms require runtime columns on [{$table}] for lease ownership and recovery. Run php artisan migrate before starting workers.");
        }

        $nodeStatesTable = (string) $this->config->get('swarm.tables.durable_node_states', 'swarm_durable_node_states');
        $runStateTable = (string) $this->config->get('swarm.tables.durable_run_state', 'swarm_durable_run_state');

        if (! $schema->hasTable($nodeStatesTable)) {
            throw new SwarmException("Database-backed durable swarms require the [{$nodeStatesTable}] table.");
        }

        if (! $schema->hasColumns($nodeStatesTable, ['run_id', 'node_id', 'state', 'created_at', 'updated_at'])) {
            throw new SwarmException("Database-backed durable swarms require runtime columns on [{$nodeStatesTable}] for per-node durable state.");
        }

        if (! $schema->hasTable($runStateTable)) {
            throw new SwarmException("Database-backed durable swarms require the [{$runStateTable}] table.");
        }

        if (! $schema->hasColumns($runStateTable, ['run_id', 'route_plan', 'route_plan_projected', 'failure', 'retry_policy', 'created_at', 'updated_at'])) {
            throw new SwarmException("Database-backed durable swarms require runtime columns on [{$runStateTable}] for durable route and failure state.");
        }

        $nodeOutputTable = (string) $this->config->get('swarm.tables.durable_node_outputs', 'swarm_durable_node_outputs');

        if (! $schema->hasTable($nodeOutputTable)) {
            throw new SwarmException("Database-backed durable swarms require the [{$nodeOutputTable}] table.");
        }

        if (! $schema->hasColumns($nodeOutputTable, ['run_id', 'node_id', 'output', 'created_at', 'updated_at', 'expires_at'])) {
            throw new SwarmException("Database-backed durable swarms require runtime columns on [{$nodeOutputTable}] for hierarchical node outputs.");
        }

        $branchTable = (string) $this->config->get('swarm.tables.durable_branches', 'swarm_durable_branches');

        if (! $schema->hasTable($branchTable)) {
            throw new SwarmException("Database-backed durable swarms require the [{$branchTable}] table.");
        }

        if (! $schema->hasColumns($branchTable, [
            'run_id',
            'branch_id',
            'step_index',
            'node_id',
            'agent_class',
            'parent_node_id',
            'status',
            'input',
            'output',
            'usage',
            'metadata',
            'failure',
            'duration_ms',
            'execution_token',
            'lease_acquired_at',
            'leased_until',
            'attempts',
            'queue_connection',
            'queue_name',
            'started_at',
            'finished_at',
            'last_progress_at',
            'retry_policy',
            'retry_attempt',
            'next_retry_at',
            'expires_at',
            'created_at',
            'updated_at',
        ])) {
            throw new SwarmException("Database-backed durable swarms require runtime columns on [{$branchTable}] for durable branch execution.");
        }

        foreach ([
            'durable_signals' => ['run_id', 'name', 'status', 'payload', 'idempotency_key', 'created_at', 'updated_at'],
            'durable_waits' => ['run_id', 'name', 'status', 'reason', 'timeout_at', 'signal_id', 'outcome', 'metadata', 'creation_generation', 'created_at', 'updated_at'],
            'durable_labels' => ['run_id', 'key', 'value_type', 'created_at', 'updated_at'],
            'durable_details' => ['run_id', 'details', 'created_at', 'updated_at'],
            'durable_progress' => ['run_id', 'branch_id', 'progress', 'last_progress_at', 'created_at', 'updated_at'],
            'durable_child_runs' => ['parent_run_id', 'child_run_id', 'child_swarm_class', 'wait_name', 'context_payload', 'recovery_input', 'status', 'output', 'failure', 'dispatched_at', 'terminal_event_dispatched_at', 'created_at', 'updated_at'],
            'durable_webhook_idempotency' => ['scope', 'idempotency_key', 'request_hash', 'status', 'run_id', 'response_payload', 'completed_at', 'created_at', 'updated_at'],
        ] as $role => $columns) {
            $runtimeTable = (string) $this->config->get("swarm.tables.{$role}");

            if (! $schema->hasTable($runtimeTable) || ! $schema->hasColumns($runtimeTable, $columns)) {
                throw new SwarmException("Database-backed durable swarms require the [{$runtimeTable}] table for durable run inspection.");
            }
        }
    }

    public function acquireLease(string $runId, int $expectedStepIndex, int $stepTimeoutSeconds): ?string
    {
        return $this->acquireLeaseFrom(['pending', 'running'], $runId, $expectedStepIndex, $stepTimeoutSeconds);
    }

    /**
     * The lease a step job takes to fail a run whose required child failed while the run is
     * still waiting on something else. `pending` is accepted too: the run's last open wait
     * can close between acquireLease() refusing the waiting run and this update. No wait row
     * is locked once the run row is: a wait closer holds its wait while it waits for the run.
     *
     * @internal
     */
    public function acquireLeaseForFailedRequiredChild(string $runId, int $expectedStepIndex, int $stepTimeoutSeconds): ?string
    {
        return $this->failedRequiredChild($runId) !== null
            ? $this->acquireLeaseFrom(['waiting', 'pending'], $runId, $expectedStepIndex, $stepTimeoutSeconds)
            : null;
    }

    /**
     * @param  array<int, string>  $statuses
     */
    private function acquireLeaseFrom(array $statuses, string $runId, int $expectedStepIndex, int $stepTimeoutSeconds): ?string
    {
        $token = RunContext::newRunId();
        $now = Carbon::now('UTC');

        $acquired = $this->table()
            ->where('run_id', $runId)
            ->where('next_step_index', $expectedStepIndex)
            ->where(function ($query) use ($now): void {
                $query->whereNull('leased_until')
                    ->orWhere('leased_until', '<', $now);
            })
            ->where(function ($query) use ($now): void {
                $query->whereNull('next_retry_at')
                    ->orWhere('next_retry_at', '<=', $now);
            })
            ->whereIn('status', $statuses)
            ->update([
                'leased_until' => $now->copy()->addSeconds($stepTimeoutSeconds),
                'lease_acquired_at' => $now,
                'execution_token' => $token,
                'attempts' => $this->connection->raw('attempts + 1'),
                'updated_at' => $now,
            ]);

        if ($acquired !== 1) {
            return null;
        }

        $this->recordNodeState($runId, $token, $expectedStepIndex, [
            'status' => 'leased',
            'attempts' => $this->find($runId)['attempts'] ?? 1,
            'lease_acquired_at' => $now->toJSON(),
            'leased_until' => $now->copy()->addSeconds($stepTimeoutSeconds)->toJSON(),
        ]);

        return $token;
    }

    public function assertOwned(string $runId, string $executionToken): void
    {
        $now = Carbon::now('UTC');

        $owned = $this->table()
            ->where('run_id', $runId)
            ->where('execution_token', $executionToken)
            ->whereNotNull('leased_until')
            ->where('leased_until', '>=', $now)
            ->exists();

        if (! $owned) {
            throw new LostDurableLeaseException("Durable swarm run [{$runId}] no longer owns the execution lease.");
        }
    }

    /**
     * Write the run row under the step's lease, changing only its updated_at, and so
     * hold it for the caller's transaction: a lost lease throws
     * LostDurableLeaseException. Call it inside a transaction that then reads and writes
     * the run's context, so the run row is held before the context row (the wait
     * closers' order) and, on SQLite, the transaction holds the write lock before it
     * reads (#652).
     */
    public function lockOwnedRun(string $runId, string $executionToken): void
    {
        $this->guardedUpdate($runId, $executionToken, []);
    }

    public function markRunning(string $runId, string $executionToken, int $currentStepIndex): void
    {
        $now = Carbon::now('UTC');
        $nodeId = $this->currentNodeIdFor($runId, $currentStepIndex);

        $this->connection->transaction(function () use ($runId, $executionToken, $currentStepIndex, $nodeId, $now): void {
            $this->guardedUpdate($runId, $executionToken, [
                'status' => 'running',
                'current_step_index' => $currentStepIndex,
                'current_node_id' => $nodeId,
            ]);
            $merged = $this->mergeNodeState($runId, $nodeId, [
                'status' => 'running',
                'step_index' => $currentStepIndex,
                'started_at' => $now->toJSON(),
            ], null);
            $this->persistMergedNodeState($runId, $nodeId, $merged);
        });
    }

    public function releaseForNextStep(string $runId, string $executionToken, int $nextStepIndex): void
    {
        $run = $this->find($runId);
        $nodeId = $run !== null ? $this->nodeIdForRun($run, (int) ($run['current_step_index'] ?? max($nextStepIndex - 1, 0))) : 'step:'.max($nextStepIndex - 1, 0);
        $completedNodeIds = $this->completedNodeIdsWith($run, $nodeId);

        $this->connection->transaction(function () use ($runId, $executionToken, $nextStepIndex, $completedNodeIds, $nodeId, $run): void {
            $this->guardedUpdate($runId, $executionToken, [
                'status' => 'pending',
                'next_step_index' => $nextStepIndex,
                'completed_node_ids' => $this->encodeJson($completedNodeIds),
                'execution_token' => null,
                'leased_until' => null,
            ]);
            $merged = $this->mergeNodeState($runId, $nodeId, [
                'status' => 'completed',
                'finished_at' => Carbon::now('UTC')->toJSON(),
            ], $run);
            $this->persistMergedNodeState($runId, $nodeId, $merged);
        });
    }

    /**
     * Leave the run waiting, with the cursor its checkpoint just wrote, when one of its
     * waits is still open (#658). Returns whether it did. The caller holds the run row
     * (lockOwnedRun()) and then dispatches nothing: the close of the last open wait
     * releases the run and dispatches its next step. Not called once a required child has
     * failed (#638).
     *
     * The count is read from the locked row, where createWait() and every closer move it.
     * It is trusted only as far as the wait rows confirm it, as in scheduleRetry(): a
     * count drifted high would leave the run waiting with nothing to close. A run whose
     * waits are not counted (NULL) is not held.
     *
     * A held run has no current node. It is between steps, not at a branch join, and the
     * last close must not take it for one (lockedRunIsAtBranchBoundary()): a close in an
     * application transaction on MySQL can still see branch rows that a loop's back-edge
     * has since cleared. The next lease writes the node again, from the route cursor.
     *
     * @internal
     */
    public function holdNextStepForOpenWait(string $runId): bool
    {
        $run = $this->lockRunRow($runId);

        if ($run === null
            || $run->status !== 'pending'
            || (int) ($run->open_wait_count ?? 0) < 1
            || $this->latestOpenWait($runId) === null) {
            return false;
        }

        return $this->holdPendingRun($runId);
    }

    /**
     * Whether the run is waiting and does not count its waits (#638). The caller holds the
     * run row.
     *
     * @internal
     */
    public function waitsUncounted(string $runId): bool
    {
        return $this->table()
            ->useWritePdo()
            ->where('run_id', $runId)
            ->where('status', 'waiting')
            ->whereNull('open_wait_count')
            ->exists();
    }

    /**
     * holdNextStepForOpenWait() for a run that does not count its waits (#638). Decided by
     * the wait rows alone, as the close that releases it is.
     *
     * @internal
     */
    public function holdUncountedRun(string $runId): bool
    {
        $run = $this->lockRunRow($runId);

        return $run !== null
            && $run->status === 'pending'
            && $this->latestOpenWait($runId) !== null
            && $this->holdPendingRun($runId);
    }

    /**
     * holdNextStepForOpenWait() for a run whose last step is saved and that still waits for
     * a required child (#638). Decided by the wait rows alone, as awaitsRequiredChild() is:
     * completion is refused on that answer, so a run it did not hold would be dispatched
     * again at once, for as long as the child runs.
     *
     * @internal
     */
    public function holdForRequiredChild(string $runId): bool
    {
        $run = $this->lockRunRow($runId);

        return $run !== null
            && $run->status === 'pending'
            && $this->awaitsRequiredChild($runId)
            && $this->holdPendingRun($runId);
    }

    private function holdPendingRun(string $runId): bool
    {
        return $this->table()
            ->where('run_id', $runId)
            ->where('status', 'pending')
            ->update(['status' => 'waiting', 'current_node_id' => null]) === 1;
    }

    /**
     * Also merges what wait closers committed into `$payload->context` before writing it,
     * and callers read the merged keys back from it (#652): see
     * DurableRunStore::waitForBranches(). An override must keep that merge, or call this.
     */
    public function waitForBranches(string $runId, BranchWaitPayload $payload): void
    {
        $this->connection->transaction(function () use ($runId, $payload): void {
            // The run row first, before the context, branch and run-state rows: the order a
            // wait closer takes (wait row, run row, then the context and history it
            // publishes). Taking the context first here and the run row last deadlocked
            // with a closer arriving mid-fan-out. The caller must not write the context or
            // history row before calling this in the same transaction.
            //
            // The run row this leaves (no step index, the parent node, a next index past
            // zero) is read as "fanned out" by createWait() and lockedRunRowIsAtFanOut().
            $this->lockRunRow($runId);

            $executionToken = $payload->executionToken;
            $nextStepIndex = $payload->nextStepIndex;
            $parentNodeId = $payload->parentNodeId;
            $routeCursor = $payload->routeCursor;
            $routePlan = $payload->routePlan;
            $totalSteps = $payload->totalSteps;
            $branches = $payload->branches;
            $ttlSeconds = $payload->ttlSeconds;
            $timestamp = Carbon::now('UTC');
            $expiresAt = DatabaseTtl::expiresAt($ttlSeconds);

            // The step's context was loaded before it ran: a signal, wait timeout or
            // child outcome committed since is merged into the payload's context from a
            // locking read of the row, under the run row locked above, so the fan-out
            // does not write the older context over it (#652). The caller reads the
            // merged closer keys back from $payload->context. The write lands only while
            // the row's metadata is still what that read returned, so a close nested in
            // this transaction since is merged in as well (#733).
            $current = $this->lockedContextMetadata($runId);
            if ($current !== null) {
                DurableCloserOutcomes::mergeInto($payload->context, $current['metadata']);
            }

            $this->writeStepContext($runId, $payload->context, $current['metadata_text'] ?? null, $timestamp, $expiresAt);

            $run = $this->find($runId);
            $values = [
                'status' => 'waiting',
                'next_step_index' => $nextStepIndex,
                'current_step_index' => null,
                'current_node_id' => $parentNodeId,
                'execution_token' => null,
                'leased_until' => null,
            ];

            if ($routeCursor !== []) {
                $values['route_cursor'] = $this->encodeJson($routeCursor);
                $values['route_start_node_id'] = $routeCursor['route_plan_start'] ?? null;
                $values['completed_node_ids'] = $this->encodeJson($routeCursor['completed_node_ids'] ?? []);
            }

            if ($totalSteps !== null) {
                $values['total_steps'] = $totalSteps;
            }

            if ($branches !== []) {
                $this->insertBranchRows($runId, $branches, $timestamp, $expiresAt);
            }

            if ($routePlan !== null) {
                $this->upsertRunState($runId, [
                    'route_plan' => $routePlan,
                    'route_plan_projected' => false,
                ]);
            }

            $this->guardedUpdate($runId, $executionToken, $values);

            $merged = $this->mergeNodeState($runId, $parentNodeId, [
                'status' => 'waiting',
                'step_index' => $nextStepIndex,
                'started_at' => $timestamp->toJSON(),
            ], $run);
            $this->persistMergedNodeState($runId, $parentNodeId, $merged);
        });
    }

    public function releaseWaitingRunForJoin(string $runId, int $nextStepIndex): bool
    {
        return $this->connection->transaction(function () use ($runId, $nextStepIndex): bool {
            $observedGeneration = $this->observeWaitGeneration($runId);

            // An open wait (a signal wait, or a child swarm's child:<id> wait) holds the run
            // at its join: releasing it would run the join past an unsignalled wait. The wait
            // rows are read before the run row is written — the order every wait release
            // takes (wait UPDATE, then the run row: accountClosedWaits(), or acceptSignal()'s
            // own run lock, then syncRunWaitSummary()) and the order resume()
            // takes — with a shared lock, so a release of the same wait in flight is waited
            // for and then read as closed. Every open row is read and locked, not just the
            // first.
            $openWaitIds = $this->waitTable()
                ->where('run_id', $runId)
                ->where('status', 'waiting')
                ->orderBy('id')
                ->sharedLock()
                ->pluck('id')
                ->all();

            if ($openWaitIds !== []) {
                return false;
            }

            // A creator takes the run before incrementing and inserting. A changed
            // epoch means the scan may have missed its uncommitted wait. Refuse
            // without taking another wait lock: a closer may hold that wait and
            // already be waiting for this run. A fresh attempt can release after
            // waits close even when a legacy wait summary is stale.
            $run = $this->lockRunRow($runId);
            if ($run === null || (string) $run->wait_generation !== $observedGeneration) {
                return false;
            }

            return $this->releaseWaitingRun($runId, $nextStepIndex);
        });
    }

    /**
     * Move a run waiting at its branch boundary to `pending` so its failure can be
     * recorded under a fresh lease, whatever waits are still open: a `fail_run` branch
     * failure fails the parent at once. The open-wait check of
     * {@see releaseWaitingRunForJoin()} guards the successful join, not this.
     */
    public function releaseWaitingRunForFailure(string $runId, int $nextStepIndex): bool
    {
        return $this->releaseWaitingRun($runId, $nextStepIndex);
    }

    private function releaseWaitingRun(string $runId, int $nextStepIndex): bool
    {
        $timestamp = Carbon::now('UTC');

        return $this->table()
            ->where('run_id', $runId)
            ->where('status', 'waiting')
            ->where('next_step_index', $nextStepIndex)
            ->whereNull('finished_at')
            ->update([
                'status' => 'pending',
                'updated_at' => $timestamp,
            ]) === 1;
    }

    public function hierarchicalNodeOutputsFor(string $runId, array $nodeIds): array
    {
        $nodeIds = collect($nodeIds)
            ->filter(static fn (string $nodeId): bool => $nodeId !== '')
            ->unique()
            ->values()
            ->all();

        if ($nodeIds === []) {
            return [];
        }

        return $this->nodeOutputTable()
            ->where('run_id', $runId)
            ->whereIn('node_id', $nodeIds)
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (object $record): array => [
                (string) $record->node_id => $this->openStrictOrFail(
                    (string) $record->output,
                    'node output',
                    $runId,
                    "node [{$record->node_id}]",
                ),
            ])
            ->all();
    }

    /**
     * Evidence/display hierarchical node-output read (concrete-only, used by
     * DurableRunInspector): returns EVERY node output persisted for a run,
     * per-row display-decrypted. Where the operational {@see hierarchicalNodeOutputsFor()}
     * decrypts strictly (throws on a rotated key, because a resume folds the
     * output into a downstream prompt) and takes an explicit node-id list, this
     * degrades an undecryptable output to null + `output_available=false` and
     * lists the whole run, so a display surface never 500s. Intentionally NOT on
     * the DurableRunStore contract — reached through {@see InspectsDurableRuns}.
     *
     * @return array<int, array<string, mixed>>
     */
    public function hierarchicalNodeOutputsForInspection(string $runId): array
    {
        return $this->nodeOutputTable()
            ->where('run_id', $runId)
            ->orderBy('id')
            ->get()
            ->map(function (object $record): array {
                [$output, $available] = $this->cipher->openForDisplay($record->output === null ? null : (string) $record->output);
                $native = $this->nativeResults->decode(
                    $record->native_result ?? null,
                    is_string($record->native_result_status ?? null) ? $record->native_result_status : null,
                );

                return [
                    'run_id' => $record->run_id,
                    'node_id' => $record->node_id,
                    'output' => $output,
                    'output_available' => $available,
                    'native_result_status' => $native->status,
                    'native_result' => $native->toArray(),
                    'expires_at' => $record->expires_at ?? null,
                    'created_at' => $record->created_at ?? null,
                    'updated_at' => $record->updated_at ?? null,
                ];
            })
            ->all();
    }

    public function storeHierarchicalNodeOutput(string $runId, string $nodeId, string $output, int $ttlSeconds): void
    {
        $this->storeHierarchicalNodeOutputWithCitations($runId, $nodeId, $output, $ttlSeconds, new CitationEvidence);
    }

    public function storeHierarchicalNodeOutputWithCitations(string $runId, string $nodeId, string $output, int $ttlSeconds, CitationEvidence $evidence): void
    {
        $timestamp = Carbon::now('UTC');

        $this->nodeOutputTable()->upsert([
            [
                'run_id' => $runId,
                'node_id' => $nodeId,
                'output' => $this->cipher->seal($output),
                'citation_evidence' => $this->citations->encode($evidence),
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
                'expires_at' => DatabaseTtl::expiresAt($ttlSeconds),
            ],
        ], ['run_id', 'node_id'], ['output', 'citation_evidence', 'updated_at', 'expires_at']);
    }

    public function storeHierarchicalNodeOutputWithNativeResult(string $runId, string $nodeId, string $output, int $ttlSeconds, CitationEvidence $evidence, NativeStepResult $nativeResult): void
    {
        $timestamp = Carbon::now('UTC');

        $this->nodeOutputTable()->upsert([[
            'run_id' => $runId,
            'node_id' => $nodeId,
            'output' => $this->cipher->seal($output),
            'citation_evidence' => $this->citations->encode($evidence),
            'native_result_status' => $nativeResult->status,
            'native_result' => $this->nativeResults->encode($nativeResult),
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
            'expires_at' => DatabaseTtl::expiresAt($ttlSeconds),
        ]], ['run_id', 'node_id'], ['output', 'citation_evidence', 'native_result_status', 'native_result', 'updated_at', 'expires_at']);
    }

    public function checkpointHierarchicalStepWithNativeResult(
        string $runId,
        string $executionToken,
        int $nextStepIndex,
        RunContext $context,
        int $ttlSeconds,
        array $routeCursor,
        ?array $routePlan = null,
        ?array $nodeOutput = null,
        ?int $totalSteps = null,
        array $clearBranchParentNodeIds = [],
    ): void {
        $this->checkpointHierarchicalStep($runId, $executionToken, $nextStepIndex, $context, $ttlSeconds,
            $routeCursor, $routePlan, $nodeOutput, $totalSteps, $clearBranchParentNodeIds);
    }

    public function checkpointHierarchicalStep(
        string $runId,
        string $executionToken,
        int $nextStepIndex,
        RunContext $context,
        int $ttlSeconds,
        array $routeCursor,
        ?array $routePlan = null,
        ?array $nodeOutput = null,
        ?int $totalSteps = null,
        array $clearBranchParentNodeIds = [],
    ): void {
        $this->connection->transaction(function () use ($runId, $executionToken, $nextStepIndex, $context, $ttlSeconds, $routeCursor, $routePlan, $nodeOutput, $totalSteps, $clearBranchParentNodeIds): void {
            $timestamp = Carbon::now('UTC');
            $expiresAt = DatabaseTtl::expiresAt($ttlSeconds);

            // Loop back-edge: drop the prior pass's branch rows for every parallel
            // fan-out inside the loop body, atomically with the cursor rewind below.
            // branchesFor() then returns [] next pass and the fan-out re-dispatches.
            foreach ($clearBranchParentNodeIds as $parentNodeId) {
                $this->branchTable()
                    ->where('run_id', $runId)
                    ->where('parent_node_id', $parentNodeId)
                    ->delete();
            }

            if ($nodeOutput !== null) {
                $this->nodeOutputTable()->upsert([
                    [
                        'run_id' => $runId,
                        'node_id' => $nodeOutput['node_id'],
                        'output' => $this->cipher->seal((string) $nodeOutput['output']),
                        'citation_evidence' => $this->citations->encode(CitationEvidence::fromArray($nodeOutput['citation_evidence'] ?? [])),
                        'native_result_status' => is_string($nodeOutput['native_result_status'] ?? null) ? $nodeOutput['native_result_status'] : null,
                        'native_result' => is_array($nodeOutput['native_result'] ?? null)
                            ? $this->nativeResults->encode(NativeStepResult::fromArray($nodeOutput['native_result']))
                            : null,
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                        'expires_at' => $expiresAt,
                    ],
                ], ['run_id', 'node_id'], ['output', 'citation_evidence', 'native_result_status', 'native_result', 'updated_at', 'expires_at']);
            }

            // What wait closers wrote to the row is merged into $context, as waitForBranches()
            // merges it, and the write lands only while the row's metadata is still what that
            // read returned: a close nested in this transaction is kept, and $context carries
            // it back to the caller (#733).
            $current = $this->lockedContextMetadata($runId);
            if ($current !== null) {
                DurableCloserOutcomes::mergeInto($context, $current['metadata']);
            }

            $this->writeStepContext($runId, $context, $current['metadata_text'] ?? null, $timestamp, $expiresAt);

            $values = [
                'status' => 'pending',
                'next_step_index' => $nextStepIndex,
                'route_cursor' => $this->encodeJson($routeCursor),
                'route_start_node_id' => $routeCursor['route_plan_start'] ?? null,
                'current_node_id' => $routeCursor['current_node_id'] ?? null,
                'completed_node_ids' => $this->encodeJson($routeCursor['completed_node_ids'] ?? []),
                'execution_token' => null,
                'leased_until' => null,
            ];

            $run = $this->find($runId);
            $completedNodeId = $nodeOutput['node_id'] ?? ($nextStepIndex === 1 ? 'coordinator' : null);

            if ($routePlan !== null) {
                $this->upsertRunState($runId, [
                    'route_plan' => $routePlan,
                    'route_plan_projected' => false,
                ]);
            }

            if ($totalSteps !== null) {
                $values['total_steps'] = $totalSteps;
            }

            $this->guardedUpdate($runId, $executionToken, $values);

            if (is_string($completedNodeId)) {
                $merged = $this->mergeNodeState($runId, $completedNodeId, [
                    'status' => 'completed',
                    'finished_at' => $timestamp->toJSON(),
                ], $run);
                $this->persistMergedNodeState($runId, $completedNodeId, $merged);
            }
        });
    }

    public function createBranches(string $runId, array $branches, int $ttlSeconds): void
    {
        if ($branches === []) {
            return;
        }

        $timestamp = Carbon::now('UTC');
        $expiresAt = DatabaseTtl::expiresAt($ttlSeconds);
        $this->insertBranchRows($runId, $branches, $timestamp, $expiresAt);
    }

    public function findBranch(string $runId, string $branchId): ?array
    {
        /** @var object|null $record */
        $record = $this->branchTable()
            ->where('run_id', $runId)
            ->where('branch_id', $branchId)
            ->first();

        return $record !== null ? $this->mapBranch($record) : null;
    }

    public function branchesFor(string $runId, ?string $parentNodeId = null): array
    {
        return $this->branchRowsFor($runId, $parentNodeId)
            ->map(fn (object $record): array => $this->mapBranch($record))
            ->all();
    }

    /**
     * Evidence/display branch read (concrete-only, used by DurableRunInspector): the
     * per-row-degrading display twin of the now-strict operational branchesFor().
     * Each branch's input/output decrypt via {@see SwarmPersistenceCipher::openForDisplay()} and carry an
     * `*_available` flag, so an undecryptable row degrades to null rather than
     * throwing or leaking ciphertext (record 632). Intentionally not on the
     * DurableRunStore contract — reached through {@see InspectsDurableRuns}.
     *
     * @return array<int, array<string, mixed>>
     */
    public function branchesForInspection(string $runId, ?string $parentNodeId = null): array
    {
        return $this->branchRowsFor($runId, $parentNodeId)
            ->map(fn (object $record): array => $this->mapBranchForDisplay($record))
            ->all();
    }

    /**
     * @return Collection<int, \stdClass>
     */
    private function branchRowsFor(string $runId, ?string $parentNodeId): Collection
    {
        $query = $this->branchTable()
            ->where('run_id', $runId)
            ->orderBy('step_index')
            ->orderBy('id');

        if ($parentNodeId !== null) {
            $query->where('parent_node_id', $parentNodeId);
        }

        return $query->get();
    }

    public function acquireBranchLease(string $runId, string $branchId, int $stepTimeoutSeconds): ?string
    {
        $token = RunContext::newRunId();
        $now = Carbon::now('UTC');

        $acquired = $this->branchTable()
            ->where('run_id', $runId)
            ->where('branch_id', $branchId)
            ->where(function ($query) use ($now): void {
                $query->whereNull('leased_until')
                    ->orWhere('leased_until', '<', $now);
            })
            ->where(function ($query) use ($now): void {
                $query->whereNull('next_retry_at')
                    ->orWhere('next_retry_at', '<=', $now);
            })
            ->whereIn('status', ['pending', 'running'])
            ->update([
                'leased_until' => $now->copy()->addSeconds($stepTimeoutSeconds),
                'lease_acquired_at' => $now,
                'execution_token' => $token,
                'attempts' => $this->connection->raw('attempts + 1'),
                'updated_at' => $now,
            ]);

        return $acquired === 1 ? $token : null;
    }

    public function assertBranchOwned(string $runId, string $branchId, string $executionToken): void
    {
        $now = Carbon::now('UTC');

        $owned = $this->branchTable()
            ->where('run_id', $runId)
            ->where('branch_id', $branchId)
            ->where('execution_token', $executionToken)
            ->whereNotNull('leased_until')
            ->where('leased_until', '>=', $now)
            ->exists();

        if (! $owned) {
            throw new LostDurableLeaseException("Durable branch [{$branchId}] for run [{$runId}] no longer owns the execution lease.");
        }
    }

    public function markBranchRunning(string $runId, string $branchId, string $executionToken): void
    {
        $this->guardedBranchUpdate($runId, $branchId, $executionToken, [
            'status' => 'running',
            'started_at' => Carbon::now('UTC'),
        ]);
    }

    public function markBranchCompleted(string $runId, string $branchId, string $executionToken, string $output, array $usage, int $durationMs): void
    {
        $this->markBranchCompletedWithCitations($runId, $branchId, $executionToken, $output, $usage, $durationMs, new CitationEvidence);
    }

    public function markBranchCompletedWithCitations(string $runId, string $branchId, string $executionToken, string $output, array $usage, int $durationMs, CitationEvidence $evidence): void
    {
        $this->guardedBranchUpdate($runId, $branchId, $executionToken, [
            'status' => 'completed',
            'output' => $this->cipher->seal($output),
            'citation_evidence' => $this->citations->encode($evidence),
            'usage' => $this->encodeJson($usage),
            'duration_ms' => $durationMs,
            'failure' => null,
            'finished_at' => Carbon::now('UTC'),
            'execution_token' => null,
            'leased_until' => null,
        ]);
    }

    public function markBranchCompletedWithNativeResult(string $runId, string $branchId, string $executionToken, string $output, array $usage, int $durationMs, CitationEvidence $evidence, NativeStepResult $nativeResult): void
    {
        $this->guardedBranchUpdate($runId, $branchId, $executionToken, [
            'status' => 'completed',
            'output' => $this->cipher->seal($output),
            'citation_evidence' => $this->citations->encode($evidence),
            'native_result_status' => $nativeResult->status,
            'native_result' => $this->nativeResults->encode($nativeResult),
            'usage' => $this->encodeJson($usage),
            'duration_ms' => $durationMs,
            'failure' => null,
            'finished_at' => Carbon::now('UTC'),
            'execution_token' => null,
            'leased_until' => null,
        ]);
    }

    public function markBranchFailed(string $runId, string $branchId, string $executionToken, array $failure): void
    {
        $this->guardedBranchUpdate($runId, $branchId, $executionToken, [
            'status' => 'failed',
            'failure' => $this->encodeJson($failure),
            'finished_at' => Carbon::now('UTC'),
            'execution_token' => null,
            'leased_until' => null,
        ]);
    }

    public function scheduleBranchRetry(string $runId, string $branchId, string $executionToken, array $policy, int $attempt, ?DateTimeInterface $nextRetryAt): void
    {
        $this->guardedBranchUpdate($runId, $branchId, $executionToken, [
            'status' => 'pending',
            'retry_policy' => $this->encodeJson($policy),
            'retry_attempt' => $attempt,
            'next_retry_at' => $nextRetryAt,
            'failure' => null,
            'execution_token' => null,
            'leased_until' => null,
        ]);
    }

    public function cancelBranches(string $runId, ?string $parentNodeId = null): void
    {
        $query = $this->branchTable()
            ->where('run_id', $runId)
            ->whereNotIn('status', ['completed', 'failed', 'cancelled']);

        if ($parentNodeId !== null) {
            $query->where('parent_node_id', $parentNodeId);
        }

        $query->update([
            'status' => 'cancelled',
            'finished_at' => Carbon::now('UTC'),
            'execution_token' => null,
            'leased_until' => null,
            'updated_at' => Carbon::now('UTC'),
        ]);
    }

    public function recoverableBranches(?string $runId = null, ?string $swarmClass = null, int $limit = 50, int $graceSeconds = 300): array
    {
        $query = $this->recoverableBranchesQuery($runId, $swarmClass, $graceSeconds)
            ->orderBy('branches.updated_at')
            ->limit($limit);

        // Cross-run recovery sweep: the coordinator re-dispatches by id and reads
        // only status/queue fields, never the branch payload. Decrypt non-strictly
        // so one undecryptable row (a single run's key mismatch) cannot abort the
        // whole sweep and starve every healthy run in the batch. The branch input is
        // re-read strictly per-row in findBranch when the redispatched job resumes.
        return $query->get()
            ->map(fn (object $record): array => $this->mapBranch($record, strict: false))
            ->all();
    }

    /**
     * recoverableBranches() for runs that may hold branches back under the fan-out
     * cap: a held branch is pending and unleased, so it would otherwise look
     * recoverable. Held branches are excluded BEFORE the limit is applied, paging
     * by (updated_at, id), so a backlog of held rows can never fill the batch and
     * hide a crashed admitted branch or another run behind it.
     *
     * @param  callable(list<string>): array<string, list<string>>  $heldFor  run ids => that run's held branch ids
     * @return array<int, array<string, mixed>>
     */
    public function recoverableBranchesExcluding(callable $heldFor, ?string $runId = null, ?string $swarmClass = null, int $limit = 50, int $graceSeconds = 300): array
    {
        if ($limit < 1) {
            return [];
        }

        $eligible = [];
        $after = null;
        /** @var array<string, list<string>> $held run id => held branch ids, read once per run */
        $held = [];

        while (count($eligible) < $limit) {
            $query = $this->recoverableBranchesQuery($runId, $swarmClass, $graceSeconds)
                ->orderBy('branches.updated_at')
                ->orderBy('branches.id')
                ->limit($limit);

            if ($after !== null) {
                [$afterUpdatedAt, $afterId] = $after;
                $query->where(function (Builder $query) use ($afterUpdatedAt, $afterId): void {
                    $query->where('branches.updated_at', '>', $afterUpdatedAt)
                        ->orWhere(function (Builder $query) use ($afterUpdatedAt, $afterId): void {
                            $query->where('branches.updated_at', $afterUpdatedAt)
                                ->where('branches.id', '>', $afterId);
                        });
                });
            }

            $page = $query->get();

            if ($page->isEmpty()) {
                break;
            }

            $unseen = array_values(array_diff(
                array_unique($page->pluck('run_id')->map(static fn (mixed $id): string => (string) $id)->all()),
                array_keys($held),
            ));

            if ($unseen !== []) {
                $held += array_fill_keys($unseen, []);
                $held = array_replace($held, $heldFor($unseen));
            }

            foreach ($page as $record) {
                if (in_array((string) $record->branch_id, $held[(string) $record->run_id] ?? [], true)) {
                    continue;
                }

                $eligible[] = $this->mapBranch($record, strict: false);

                if (count($eligible) >= $limit) {
                    break;
                }
            }

            $last = $page->last();
            $after = [$last->updated_at, $last->id];

            if ($page->count() < $limit) {
                break;
            }
        }

        return $eligible;
    }

    protected function recoverableBranchesQuery(?string $runId, ?string $swarmClass, int $graceSeconds): Builder
    {
        $now = Carbon::now('UTC');
        $threshold = $now->copy()->subSeconds($graceSeconds);
        $branchTable = (string) $this->config->get('swarm.tables.durable_branches', 'swarm_durable_branches');
        $durableTable = (string) $this->config->get('swarm.tables.durable', 'swarm_durable_runs');

        $query = $this->connection->table($branchTable.' as branches')
            ->join($durableTable.' as runs', 'branches.run_id', '=', 'runs.run_id')
            ->whereIn('branches.status', ['pending', 'running'])
            ->where('branches.updated_at', '<=', $threshold)
            ->where(function ($query) use ($now): void {
                $query->whereNull('branches.leased_until')
                    ->orWhere('branches.leased_until', '<', $now);
            })
            ->whereNull('runs.finished_at')
            ->select('branches.*');

        $this->whereNoRetryPendingOrStranded($query, $now, 'branches.');

        if ($runId !== null) {
            $query->where('branches.run_id', $runId);
        }

        if ($swarmClass !== null) {
            $query->where('runs.swarm_class', $swarmClass);
        }

        return $query;
    }

    /**
     * Lock the run row for the fan-out cap's admission reconcile and return the
     * fields it decides on, or null when the run is gone. Call as the FIRST
     * statement of a top-level transaction: the lock serializes reconcilers of one
     * run, and every later read in that transaction sees state committed before it.
     *
     * @return array{status: string, current_node_id: ?string}|null
     */
    public function lockRunForAdmission(string $runId): ?array
    {
        $query = $this->table()->where('run_id', $runId);

        if ($this->connection->getDriverName() !== 'sqlite') {
            $query->lockForUpdate();
        }

        $row = $query->first(['status', 'current_node_id']);

        if ($row === null) {
            return null;
        }

        return [
            'status' => (string) $row->status,
            'current_node_id' => is_string($row->current_node_id) ? $row->current_node_id : null,
        ];
    }

    /**
     * Branch id => status for one fan-out, without hydrating or decrypting payloads.
     *
     * @return array<string, string>
     */
    public function branchStatusesFor(string $runId, string $parentNodeId): array
    {
        return $this->branchTable()
            ->where('run_id', $runId)
            ->where('parent_node_id', $parentNodeId)
            ->pluck('status', 'branch_id')
            ->map(static fn (mixed $status): string => (string) $status)
            ->all();
    }

    /**
     * Restart the recovery grace period of branches the fan-out cap just released,
     * so swarm:recover does not mistake them for crashed work before they are leased.
     *
     * @param  list<string>  $branchIds
     */
    public function touchBranches(string $runId, array $branchIds): void
    {
        if ($branchIds === []) {
            return;
        }

        $this->branchTable()
            ->where('run_id', $runId)
            ->whereIn('branch_id', $branchIds)
            ->update(['updated_at' => Carbon::now('UTC')]);
    }

    /**
     * Whether this store writes through the given connection instance.
     */
    public function usesConnection(Connection $connection): bool
    {
        return $this->connection === $connection;
    }

    public function dueRetryBranches(?string $runId = null, ?string $swarmClass = null, int $limit = 50): array
    {
        $now = Carbon::now('UTC');
        $branchTable = (string) $this->config->get('swarm.tables.durable_branches', 'swarm_durable_branches');
        $durableTable = (string) $this->config->get('swarm.tables.durable', 'swarm_durable_runs');

        $query = $this->connection->table($branchTable.' as branches')
            ->join($durableTable.' as runs', 'branches.run_id', '=', 'runs.run_id')
            ->where('branches.status', 'pending')
            ->whereNotNull('branches.next_retry_at')
            ->where('branches.next_retry_at', '<=', $now)
            ->whereNull('branches.leased_until')
            ->whereNull('runs.finished_at')
            ->orderBy('branches.next_retry_at')
            ->limit($limit)
            ->select('branches.*');

        if ($runId !== null) {
            $query->where('branches.run_id', $runId);
        }

        if ($swarmClass !== null) {
            $query->where('runs.swarm_class', $swarmClass);
        }

        // Non-strict for the same reason as recoverableBranches(): a cross-run
        // recovery sweep must tolerate one run's key mismatch; the per-row strict
        // read happens later in findBranch when the redispatched branch resumes.
        return $query->get()
            ->map(fn (object $record): array => $this->mapBranch($record, strict: false))
            ->all();
    }

    public function markCompleted(string $runId, string $executionToken): void
    {
        $this->markTerminal($runId, $executionToken, 'completed');
    }

    public function markFailed(string $runId, string $executionToken, ?array $failure = null): void
    {
        $this->markTerminal($runId, $executionToken, 'failed', $failure);
    }

    public function scheduleRetry(string $runId, string $executionToken, array $policy, int $attempt, ?DateTimeInterface $nextRetryAt): void
    {
        $this->connection->transaction(function () use ($runId, $executionToken, $policy, $attempt, $nextRetryAt): void {
            // A step that opened a wait and then failed is not retried while that wait is
            // open (#653): the retry is recorded and the lease released, but the run stays
            // waiting until its last wait closes (releaseAfterLastWaitClosed()). The guarded
            // write decides from the row it locks, so no earlier read can see an older wait
            // set: createWait() and every closer in this file move open_wait_count under
            // the same row lock. A run whose waits are not counted (NULL) holds while it is
            // still waiting.
            $this->guardedUpdate($runId, $executionToken, [
                'status' => $this->connection->raw("CASE WHEN open_wait_count > 0 OR (open_wait_count IS NULL AND status = 'waiting') THEN 'waiting' ELSE 'pending' END"),
                'retry_attempt' => $attempt,
                'next_retry_at' => $nextRetryAt,
                'execution_token' => null,
                'leased_until' => null,
            ]);

            // A hold needs an open wait to end it. The count is trusted only as far as the
            // wait rows confirm it: one drifted high (a wait closed by a process older than
            // the counter) would otherwise leave the run waiting with nothing to close. This
            // transaction holds the run row and has made no read before it, so the scan is
            // current; a closer of that wait commits only after this, under the row lock.
            if ($this->statusOf($runId) === 'waiting' && $this->latestOpenWait($runId) === null) {
                $this->table()
                    ->where('run_id', $runId)
                    ->where('status', 'waiting')
                    ->update(['status' => 'pending']);
            }

            $this->upsertRunState($runId, [
                'retry_policy' => $policy,
                'failure' => null,
            ]);
        });
    }

    /**
     * The run row's retry-gate columns, read on the write connection (#677). A refused
     * lease UPDATE changes no row, so it does not make a sticky read/write connection
     * read its own writes; an ordinary read just after a retry commits could see a
     * replica that has not caught up. Used only to decide whether a refused eager job
     * is pushed again.
     *
     * @internal
     *
     * @return array<string, mixed>|null
     */
    public function retryGateRow(string $runId): ?array
    {
        $record = $this->table()
            ->useWritePdo()
            ->where('run_id', $runId)
            ->first(['run_id', 'status', 'next_step_index', 'leased_until', 'next_retry_at', 'queue_connection', 'queue_name']);

        return $record !== null ? (array) $record : null;
    }

    /**
     * The branch counterpart of retryGateRow().
     *
     * @internal
     *
     * @return array<string, mixed>|null
     */
    public function branchRetryGateRow(string $runId, string $branchId): ?array
    {
        $record = $this->branchTable()
            ->useWritePdo()
            ->where('run_id', $runId)
            ->where('branch_id', $branchId)
            ->first(['run_id', 'branch_id', 'status', 'leased_until', 'next_retry_at', 'queue_connection', 'queue_name']);

        return $record !== null ? (array) $record : null;
    }

    /**
     * The run's status alone, by an ordinary read: a status check that needs none of
     * find()'s run state or node states.
     */
    public function statusOf(string $runId): ?string
    {
        $status = $this->table()->where('run_id', $runId)->value('status');

        return is_string($status) ? $status : null;
    }

    public function markPaused(string $runId, string $executionToken): void
    {
        $run = $this->find($runId);
        $nodeId = $run !== null ? $this->nodeIdForRun($run, (int) ($run['current_step_index'] ?? $run['next_step_index'] ?? 0)) : null;
        $now = Carbon::now('UTC');

        $this->connection->transaction(function () use ($runId, $executionToken, $nodeId, $run, $now): void {
            $this->guardedUpdate($runId, $executionToken, [
                'status' => 'paused',
                'paused_at' => $now,
                'execution_token' => null,
                'leased_until' => null,
            ]);
            if ($nodeId !== null) {
                $merged = $this->mergeNodeState($runId, $nodeId, [
                    'status' => 'paused',
                    'finished_at' => $now->toJSON(),
                ], $run);
                $this->persistMergedNodeState($runId, $nodeId, $merged);
            }
        });
    }

    public function markCancelled(string $runId, string $executionToken): void
    {
        $this->markTerminal($runId, $executionToken, 'cancelled');
    }

    public function pause(string $runId): bool
    {
        $now = Carbon::now('UTC');

        $updated = $this->table()
            ->where('run_id', $runId)
            ->where('status', 'pending')
            ->whereNull('leased_until')
            ->update([
                'status' => 'paused',
                'pause_requested_at' => $now,
                'paused_at' => $now,
                'updated_at' => $now,
            ]);

        if ($updated === 1) {
            return true;
        }

        $run = $this->find($runId);
        $nodeId = is_string($run['current_node_id'] ?? null) ? $run['current_node_id'] : null;
        $mergeNodeId = $nodeId ?? 'waiting';

        $updated = $this->table()
            ->where('run_id', $runId)
            ->where('status', 'waiting')
            ->whereNull('finished_at')
            ->update([
                'status' => 'paused',
                'pause_requested_at' => $now,
                'paused_at' => $now,
                'execution_token' => null,
                'leased_until' => null,
                'updated_at' => $now,
            ]);

        if ($updated === 1) {
            $merged = $this->mergeNodeState($runId, $mergeNodeId, [
                'status' => 'paused',
                'finished_at' => $now->toJSON(),
            ], $run);
            $this->persistMergedNodeState($runId, $mergeNodeId, $merged);

            return true;
        }

        return $this->table()
            ->where('run_id', $runId)
            ->where('status', 'running')
            ->update([
                'pause_requested_at' => $now,
                'updated_at' => $now,
            ]) === 1;
    }

    public function resume(string $runId): bool
    {
        return $this->connection->transaction(function () use ($runId): bool {
            $observedGeneration = $this->observeWaitGeneration($runId);

            // Keep wait S -> run X: this current scan waits for closers even in an
            // older MySQL RR snapshot. Never take another wait lock under the run
            // lock, since a closer can hold that wait while waiting for the run.
            // A creator arriving after this resume holds the run waits for it and
            // then sets the run waiting itself. MySQL RR
            // gap-lock cycles with creators are retried, not removed by this fence.
            $openWaitIds = $this->waitTable()
                ->where('run_id', $runId)
                ->where('status', 'waiting')
                ->orderBy('id')
                ->sharedLock()
                ->pluck('id')
                ->all();
            $this->afterResumeWaitScan($runId);

            $run = $this->lockRunRow($runId);
            if ($run === null || $run->status !== 'paused') {
                return false;
            }

            if ($openWaitIds !== []) {
                $status = 'waiting';
            } else {
                if ((string) $run->wait_generation !== $observedGeneration) {
                    throw new DurableWaitSetChangedException;
                }

                $hasBranchBoundary = $this->lockedRunIsAtBranchBoundary($runId, $run);
                $status = $hasBranchBoundary ? 'waiting' : 'pending';
            }

            return $this->table()
                ->where('run_id', $runId)
                ->where('status', 'paused')
                ->update([
                    'status' => $status,
                    'pause_requested_at' => null,
                    'resumed_at' => Carbon::now('UTC'),
                    'updated_at' => Carbon::now('UTC'),
                ]) === 1;
        });
    }

    /**
     * @internal Test synchronization seam after the shared wait scan (wait S locks
     * held), before the run lock. No-op in production; not an extension point.
     */
    protected function afterResumeWaitScan(string $runId): void {}

    public function cancel(string $runId): bool
    {
        $now = Carbon::now('UTC');

        $updated = $this->connection->transaction(function () use ($runId, $now): int {
            $routePlanProjection = $this->terminalRoutePlanProjection($this->find($runId));

            $updated = $this->table()
                ->where('run_id', $runId)
                ->whereIn('status', ['pending', 'paused', 'waiting'])
                ->update([
                    'status' => 'cancelled',
                    'cancel_requested_at' => $now,
                    'cancelled_at' => $now,
                    'finished_at' => $now,
                    'execution_token' => null,
                    'leased_until' => null,
                    'updated_at' => $now,
                ]);

            if ($updated === 1) {
                $this->upsertRunState($runId, [
                    'route_plan' => $routePlanProjection,
                    'route_plan_projected' => $routePlanProjection !== null,
                ]);
                $this->cancelBranches($runId);
                $this->nodeOutputTable()->where('run_id', $runId)->delete();
            }

            return $updated;
        });

        if ($updated === 1) {
            return true;
        }

        return $this->table()
            ->where('run_id', $runId)
            ->where('status', 'running')
            ->update([
                'cancel_requested_at' => $now,
                'updated_at' => $now,
            ]) === 1;
    }

    public function recoverable(?string $runId = null, ?string $swarmClass = null, int $limit = 50, int $graceSeconds = 300): array
    {
        $now = Carbon::now('UTC');
        $threshold = $now->copy()->subSeconds($graceSeconds);

        $query = $this->table()
            ->whereIn('status', ['pending', 'running'])
            ->whereNull('finished_at')
            ->where('coordination_profile', '!=', CoordinationProfile::QueueHierarchicalParallel->value)
            ->where('updated_at', '<=', $threshold)
            ->where(function ($query) use ($now): void {
                $query->whereNull('leased_until')
                    ->orWhere('leased_until', '<', $now);
            })
            ->orderBy('updated_at')
            ->limit($limit);

        $this->whereNoRetryPendingOrStranded($query, $now);

        if ($runId !== null) {
            $query->where('run_id', $runId);
        }

        if ($swarmClass !== null) {
            $query->where('swarm_class', $swarmClass);
        }

        return $this->hydrateSweepRecords($query->get());
    }

    // A due retry with an expired lease means the worker died after taking its lease (#657).
    // An unleased due retry belongs to the due-retry sweep.
    private function whereNoRetryPendingOrStranded(Builder $query, DateTimeInterface $now, string $prefix = ''): void
    {
        $query->where(function (Builder $query) use ($now, $prefix): void {
            $query->whereNull($prefix.'next_retry_at')
                ->orWhere(function (Builder $query) use ($now, $prefix): void {
                    $query->where($prefix.'next_retry_at', '<=', $now)
                        ->where($prefix.'leased_until', '<', $now);
                });
        });
    }

    public function dueRetries(?string $runId = null, ?string $swarmClass = null, int $limit = 50): array
    {
        $now = Carbon::now('UTC');

        $query = $this->table()
            ->where('status', 'pending')
            ->whereNull('finished_at')
            ->whereNotNull('next_retry_at')
            ->where('next_retry_at', '<=', $now)
            ->whereNull('leased_until')
            ->orderBy('next_retry_at')
            ->limit($limit);

        if ($runId !== null) {
            $query->where('run_id', $runId);
        }

        if ($swarmClass !== null) {
            $query->where('swarm_class', $swarmClass);
        }

        return $this->hydrateSweepRecords($query->get());
    }

    public function recoverableWaitingJoins(?string $runId = null, ?string $swarmClass = null, int $limit = 50, int $graceSeconds = 300): array
    {
        $threshold = Carbon::now('UTC')->subSeconds($graceSeconds);
        $durableTable = (string) $this->config->get('swarm.tables.durable', 'swarm_durable_runs');
        $waitTable = (string) $this->config->get('swarm.tables.durable_waits', 'swarm_durable_waits');

        $query = $this->table()
            ->where('status', 'waiting')
            ->whereNull('finished_at')
            ->whereNotNull('current_node_id')
            ->where('updated_at', '<=', $threshold)
            // A run with an open wait is held at its join until the wait closes, so it is
            // not a candidate — excluded here, before the limit, so blocked runs neither
            // get reselected every sweep nor crowd eligible runs out of it.
            ->whereNotExists(fn (Builder $waits) => $waits
                ->select($this->connection->raw('1'))
                ->from($waitTable)
                ->whereColumn($waitTable.'.run_id', $durableTable.'.run_id')
                ->where($waitTable.'.status', 'waiting'))
            ->orderBy('updated_at')
            ->limit($limit);

        if ($runId !== null) {
            $query->where('run_id', $runId);
        }

        if ($swarmClass !== null) {
            $query->where('swarm_class', $swarmClass);
        }

        $records = $query->get();

        if ($records->isEmpty()) {
            return [];
        }

        $ids = $records->pluck('run_id')->all();

        [$runStates, $nodeStates] = $this->loadSweepSideTables($ids);

        // Branch terminal-status filtering reads only run_id/parent_node_id/status,
        // so load just those columns (no input/output → no decryption) and group by
        // run_id. The terminal check below filters each run's preloaded branches by
        // parent_node_id, exactly as branchesFor() does, so semantics are preserved.
        $branchesByRun = $this->branchTable()
            ->whereIn('run_id', $ids)
            ->orderBy('step_index')
            ->orderBy('id')
            ->get(['run_id', 'parent_node_id', 'status'])
            ->groupBy('run_id');

        return $records
            ->map(fn (object $record): array => $this->hydrateRunRecord(
                $record,
                $runStates->get($record->run_id),
                $this->nodeStatesMapFor($nodeStates->get($record->run_id)),
            ))
            ->filter(fn (array $run): bool => $this->branchesAreTerminalFromPreloaded(
                $run,
                $branchesByRun->get($run['run_id'], collect()),
            ))
            ->values()
            ->all();
    }

    public function recoverableQueuedResumes(?string $runId = null, ?string $swarmClass = null, int $limit = 50, int $graceSeconds = 300): array
    {
        $now = Carbon::now('UTC');
        $threshold = $now->copy()->subSeconds($graceSeconds);
        $durableTable = (string) $this->config->get('swarm.tables.durable', 'swarm_durable_runs');
        $historyTable = (string) $this->config->get('swarm.tables.history', 'swarm_run_histories');

        // The queued-hierarchical continuation lease lives on the HISTORY row, not the
        // durable row: acquireQueuedRunContinuationLease flips the history status
        // waiting->running and stamps history.leased_until, while the durable run stays
        // 'pending'. A worker that dies after acquiring that lease therefore strands the
        // *history* row in 'running' with an expired lease. Detect that by joining the
        // queued-hierarchical durable run (the coordination_profile + routing source of
        // truth) to its stranded history row. Scoped to QueueHierarchicalParallel so no
        // other profile — all of which resume through the durable lease path — is touched.
        $query = $this->connection->table($durableTable.' as runs')
            ->join($historyTable.' as histories', 'runs.run_id', '=', 'histories.run_id')
            ->where('runs.coordination_profile', CoordinationProfile::QueueHierarchicalParallel->value)
            ->whereNull('runs.finished_at')
            // Only a run still released to its join, or at index 0 (below): the
            // continuation lease is taken only
            // while the durable row is 'pending', so redispatching any other run would be a
            // resume that is refused, sweep after sweep. A run whose durable row moved on
            // (a wait opened, paused) is continued by its own release or resume().
            ->where('runs.status', 'pending')
            ->where('histories.status', 'running')
            ->whereNotNull('histories.leased_until')
            ->where('histories.leased_until', '<', $threshold)
            // At index 0 the first fan-out was never saved (#756), and its worker may still
            // hold the durable lease it took to save it: step_timeout can outlast the queue
            // lease. The continuation is refused until that lease is past.
            ->where(function ($query) use ($now): void {
                $query->where('runs.next_step_index', '>', 0)
                    ->orWhereNull('runs.leased_until')
                    ->orWhere('runs.leased_until', '<', $now);
            })
            ->orderBy('histories.leased_until')
            ->limit($limit)
            ->select([
                'runs.run_id',
                'runs.swarm_class',
                'runs.topology',
                'runs.execution_mode',
                'runs.coordination_profile',
                'runs.next_step_index',
                'runs.queue_connection',
                'runs.queue_name',
            ]);

        if ($runId !== null) {
            $query->where('runs.run_id', $runId);
        }

        if ($swarmClass !== null) {
            $query->where('runs.swarm_class', $swarmClass);
        }

        // Batched, O(1): a single join carries every field the recovery coordinator needs
        // (it re-dispatches by run_id and reads only routing). No per-candidate find() and
        // no side-table hydration — the redispatched resume re-reads run state strictly
        // when it runs. The query naturally returns [] for an empty candidate set.
        return $query->get()
            ->map(fn (object $record): array => [
                'run_id' => $record->run_id,
                'swarm_class' => $record->swarm_class,
                'topology' => $record->topology,
                'execution_mode' => $record->execution_mode ?? 'durable',
                'coordination_profile' => $record->coordination_profile ?? CoordinationProfile::StepDurable->value,
                'next_step_index' => (int) $record->next_step_index,
                'queue_connection' => $record->queue_connection,
                'queue_name' => $record->queue_name,
            ])
            ->all();
    }

    /**
     * Queued-hierarchical runs stranded at their parallel boundary by a pre-upgrade
     * wait closer (#615). Before the open-wait join rule (#600), closing a run's last
     * wait moved it to durable `pending` even at a branch boundary, wrote history
     * `pending`, and pushed an ordinary advance job. Nothing current selects that shape:
     * {@see recoverable()} skips this profile, {@see recoverableWaitingJoins()} needs
     * durable `waiting`, {@see recoverableQueuedResumes()} needs history `running`, and
     * the continuation lease needs history `waiting`.
     *
     * The shape: queued-hierarchical, durable `pending` and unfinished, no retry due, no
     * live lease, quiet past the grace period, a current node with branch rows under it
     * and no open wait, and history `pending`. Every condition is in SQL, so the limit
     * counts only candidates. Concrete-only: not on the {@see DurableRunStore} contract.
     *
     * @return array<int, array{run_id: string, swarm_class: string, current_node_id: string}>
     */
    public function strandedQueuedHierarchicalJoins(?string $runId = null, ?string $swarmClass = null, int $limit = 50, int $graceSeconds = 300): array
    {
        $now = Carbon::now('UTC');
        $durableTable = (string) $this->config->get('swarm.tables.durable', 'swarm_durable_runs');
        $historyTable = (string) $this->config->get('swarm.tables.history', 'swarm_run_histories');

        $query = $this->strandedQueuedHierarchicalJoinShape(
            $this->connection->table($durableTable.' as runs')
                ->join($historyTable.' as histories', 'runs.run_id', '=', 'histories.run_id')
                ->where('histories.status', 'pending'),
            'runs',
            $now,
            $now->copy()->subSeconds($graceSeconds),
        )
            ->orderBy('runs.updated_at')
            ->limit($limit)
            ->select(['runs.run_id', 'runs.swarm_class', 'runs.current_node_id']);

        if ($runId !== null) {
            $query->where('runs.run_id', $runId);
        }

        if ($swarmClass !== null) {
            $query->where('runs.swarm_class', $swarmClass);
        }

        return $query->get()
            ->map(fn (object $record): array => [
                'run_id' => (string) $record->run_id,
                'swarm_class' => (string) $record->swarm_class,
                'current_node_id' => (string) $record->current_node_id,
            ])
            ->all();
    }

    /**
     * Put a run {@see strandedQueuedHierarchicalJoins()} selected back at its parallel
     * boundary: durable `waiting`, the row a fan-out leaves — no lease, no current step,
     * no wait columns — keeping its route, branches, attempts and next step index. Its
     * join is then released by the ordinary rules (the last branch, or swarm:recover).
     *
     * One transaction, locked in the order every writer of both rows takes: the durable
     * row first, re-checked under the lock (a stray step that holds or took the run is
     * rejected here, before the history row is touched), then $restoreHistory, which
     * locks and restores the history row and returns whether it did. The durable row is
     * written only if it did. The branch and wait checks after the lock are plain reads:
     * a wait closer takes the wait row before the run row, and a branch worker can hold
     * its branch row while it reaches the run, so locking either here could deadlock.
     *
     * @param  callable(): bool  $restoreHistory
     */
    public function restoreStrandedQueuedHierarchicalJoin(string $runId, int $graceSeconds, callable $restoreHistory): bool
    {
        return $this->connection->transaction(function () use ($runId, $graceSeconds, $restoreHistory): bool {
            $now = Carbon::now('UTC');
            $durableTable = (string) $this->config->get('swarm.tables.durable', 'swarm_durable_runs');

            $locked = $this->connection->table($durableTable)
                ->where('run_id', $runId)
                ->lockForUpdate()
                ->first(['run_id']);

            if ($locked === null) {
                return false;
            }

            $stillStranded = $this->strandedQueuedHierarchicalJoinShape(
                $this->connection->table($durableTable)->where($durableTable.'.run_id', $runId),
                $durableTable,
                $now,
                $now->copy()->subSeconds($graceSeconds),
            )->exists();

            if (! $stillStranded || ! $restoreHistory()) {
                return false;
            }

            $updated = $this->table()
                ->where('run_id', $runId)
                ->where('status', 'pending')
                ->update([
                    'status' => 'waiting',
                    'current_step_index' => null,
                    'execution_token' => null,
                    'leased_until' => null,
                    'wait_reason' => null,
                    'waiting_since' => null,
                    'wait_timeout_at' => null,
                    'updated_at' => $now,
                ]);

            if ($updated !== 1) {
                // Unreachable while the row is locked and re-checked; never leave the
                // history row restored without its durable row.
                throw new SwarmException("Durable run [{$runId}] could not be put back at its parallel boundary.");
            }

            return true;
        });
    }

    /**
     * The durable half of the stranded shape, on a query over the durable table aliased
     * (or named) $runs.
     */
    private function strandedQueuedHierarchicalJoinShape(Builder $query, string $runs, Carbon $now, Carbon $threshold): Builder
    {
        $branchTable = (string) $this->config->get('swarm.tables.durable_branches', 'swarm_durable_branches');
        $waitTable = (string) $this->config->get('swarm.tables.durable_waits', 'swarm_durable_waits');

        return $query
            ->where($runs.'.coordination_profile', CoordinationProfile::QueueHierarchicalParallel->value)
            ->where($runs.'.status', 'pending')
            ->whereNull($runs.'.finished_at')
            ->whereNull($runs.'.next_retry_at')
            ->whereNotNull($runs.'.current_node_id')
            ->where($runs.'.updated_at', '<=', $threshold)
            ->where(function (Builder $lease) use ($runs, $now): void {
                $lease->whereNull($runs.'.leased_until')
                    ->orWhere($runs.'.leased_until', '<', $now);
            })
            ->whereExists(fn (Builder $branches) => $branches
                ->select($this->connection->raw('1'))
                ->from($branchTable)
                ->whereColumn($branchTable.'.run_id', $runs.'.run_id')
                ->whereColumn($branchTable.'.parent_node_id', $runs.'.current_node_id'))
            ->whereNotExists(fn (Builder $waits) => $waits
                ->select($this->connection->raw('1'))
                ->from($waitTable)
                ->whereColumn($waitTable.'.run_id', $runs.'.run_id')
                ->where($waitTable.'.status', 'waiting'));
    }

    /**
     * Hydrate a recovery-sweep candidate collection in O(1) side-table queries.
     *
     * Returns early with no side-table round-trip when there are no candidates,
     * then batch-loads run_state and node_states for all candidate run_ids in one
     * pass each and maps the records — in their original sweep order — through the
     * same {@see hydrateRunRecord()} assembler that find() uses, so the output is
     * byte-for-byte identical to a find()-per-record sweep.
     *
     * @param  Collection<int, \stdClass>  $records
     * @return array<int, array<string, mixed>>
     */
    protected function hydrateSweepRecords(Collection $records): array
    {
        if ($records->isEmpty()) {
            return [];
        }

        $ids = $records->pluck('run_id')->all();

        [$runStates, $nodeStates] = $this->loadSweepSideTables($ids);

        return $records
            ->map(fn (object $record): array => $this->hydrateRunRecord(
                $record,
                $runStates->get($record->run_id),
                $this->nodeStatesMapFor($nodeStates->get($record->run_id)),
            ))
            ->values()
            ->all();
    }

    /**
     * Batch-load the run_state and node_states side tables for a set of candidate
     * run_ids. A run missing its run_state row is simply absent from the keyed
     * collection (→ get() returns null → assembler applies find()'s null handling).
     * node_states are ordered by id and grouped so each group preserves the same
     * last-write-wins ordering loadNodeStatesMap() relies on.
     *
     * @param  array<int, string>  $ids
     * @return array{0: Collection<array-key, \stdClass>, 1: Collection<array-key, Collection<int, \stdClass>>}
     */
    protected function loadSweepSideTables(array $ids): array
    {
        $runStates = $this->runStateTable()
            ->whereIn('run_id', $ids)
            ->get()
            ->keyBy('run_id');

        $nodeStates = $this->nodeStateTable()
            ->whereIn('run_id', $ids)
            ->orderBy('id')
            ->get()
            ->groupBy('run_id');

        return [$runStates, $nodeStates];
    }

    /**
     * Reduce a run's preloaded node_state rows to the node_id => state map exactly as
     * loadNodeStatesMap() does: rows arrive ordered by id and mapWithKeys keeps the
     * last write for a duplicated node_id (highest id wins).
     *
     * @param  Collection<int, \stdClass>|null  $rows
     * @return array<string, array<string, mixed>>
     */
    protected function nodeStatesMapFor(?Collection $rows): array
    {
        if ($rows === null) {
            return [];
        }

        return $rows->mapWithKeys(function (object $row): array {
            $decoded = $this->decodeJson($row->state ?? null, []);

            return [(string) $row->node_id => is_array($decoded) ? $decoded : []];
        })->all();
    }

    /**
     * Preloaded-branch twin of branchesAreTerminalForWaitingRun(): reproduces its
     * branchesFor() semantics from an already-loaded per-run branch collection.
     * branchesFor() filters by BOTH run_id and parent_node_id, so this filters the
     * preloaded rows by the run's current_node_id (the parent node) before applying
     * the terminal-status rule. Empty-after-filter → false. Branches under other
     * parent nodes are never collapsed in.
     *
     * The filter uses strict identity (===) to match the exact-string SQL semantics of
     * branchesFor(): loosely-equal but distinct ids (e.g. "0" vs "0.0") must never
     * collapse a sibling parent's branches into this run's terminal check.
     *
     * @param  array<string, mixed>  $run
     * @param  Collection<int, \stdClass>  $branchesForRun
     */
    protected function branchesAreTerminalFromPreloaded(array $run, Collection $branchesForRun): bool
    {
        $parentNodeId = $run['current_node_id'] ?? null;

        if (! is_string($parentNodeId)) {
            return false;
        }

        $branches = $branchesForRun->filter(fn (object $b): bool => ($b->parent_node_id ?? null) === $parentNodeId);

        if ($branches->isEmpty()) {
            return false;
        }

        foreach ($branches as $branch) {
            if (! in_array($branch->status ?? null, ['completed', 'failed', 'cancelled'], true)) {
                return false;
            }
        }

        return true;
    }

    public function markRecoveryDispatched(string $runId): void
    {
        $timestamp = Carbon::now('UTC');

        $this->table()
            ->where('run_id', $runId)
            ->whereIn('status', ['pending', 'running'])
            ->whereNull('finished_at')
            ->update([
                'recovery_count' => $this->connection->raw('recovery_count + 1'),
                'last_recovered_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
    }

    public function markRetryRecoveryDispatched(string $runId): void
    {
        $timestamp = Carbon::now('UTC');

        $this->table()
            ->where('run_id', $runId)
            ->where('status', 'pending')
            ->whereNull('finished_at')
            ->whereNull('leased_until')
            ->update([
                'next_retry_at' => null,
                'recovery_count' => $this->connection->raw('recovery_count + 1'),
                'last_recovered_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
    }

    public function markBranchRecoveryDispatched(string $runId, string $branchId): void
    {
        $timestamp = Carbon::now('UTC');

        $query = $this->branchTable()
            ->where('run_id', $runId)
            ->where('branch_id', $branchId)
            ->whereIn('status', ['pending', 'running']);

        $this->whereNoRetryPendingOrStranded($query, $timestamp);
        $query->update(['updated_at' => $timestamp]);
    }

    public function markBranchRetryRecoveryDispatched(string $runId, string $branchId): void
    {
        $timestamp = Carbon::now('UTC');

        $this->branchTable()
            ->where('run_id', $runId)
            ->where('branch_id', $branchId)
            ->where('status', 'pending')
            ->whereNull('leased_until')
            ->update([
                'next_retry_at' => null,
                'updated_at' => $timestamp,
            ]);
    }

    public function updateQueueRouting(string $runId, ?string $connection, ?string $queue): void
    {
        $this->table()->where('run_id', $runId)->update([
            'queue_connection' => $connection,
            'queue_name' => $queue,
            'updated_at' => Carbon::now('UTC'),
        ]);
    }

    public function updateLabels(string $runId, array $labels): void
    {
        $timestamp = Carbon::now('UTC');
        $rows = [];

        foreach ($this->normalizeLabels($labels) as $key => $value) {
            $rows[] = array_merge([
                'run_id' => $runId,
                'key' => $key,
                'value_type' => $value === null ? 'null' : get_debug_type($value),
                'value_string' => is_string($value) ? $value : null,
                'value_integer' => is_int($value) ? $value : null,
                'value_float' => is_float($value) ? $value : null,
                'value_boolean' => is_bool($value) ? $value : null,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
        }

        if ($rows !== []) {
            $this->labelTable()->upsert(
                $rows,
                ['run_id', 'key'],
                ['value_type', 'value_string', 'value_integer', 'value_float', 'value_boolean', 'updated_at'],
            );
        }
    }

    public function labels(string $runId): array
    {
        return $this->labelTable()
            ->where('run_id', $runId)
            ->orderBy('key')
            ->get()
            ->mapWithKeys(function (object $record): array {
                $value = match ($record->value_type) {
                    'bool' => (bool) $record->value_boolean,
                    'int' => $record->value_integer !== null ? (int) $record->value_integer : null,
                    'float' => $record->value_float !== null ? (float) $record->value_float : null,
                    'string' => $record->value_string,
                    default => null,
                };

                return [(string) $record->key => $value];
            })
            ->all();
    }

    public function runIdsForLabels(array $labels, int $limit = 50): array
    {
        $normalized = $this->normalizeLabels($labels);

        if ($normalized === []) {
            return [];
        }

        $matches = null;

        foreach ($normalized as $key => $value) {
            $query = $this->labelTable()->where('key', $key);

            match (true) {
                is_string($value) => $query->where('value_string', $value),
                is_int($value) => $query->where('value_integer', $value),
                is_float($value) => $query->where('value_float', $value),
                is_bool($value) => $query->where('value_boolean', $value),
                default => $query->where('value_type', 'null'),
            };

            $runIds = $query->pluck('run_id')->map(static fn (mixed $runId): string => (string) $runId)->all();
            $matches = $matches === null ? $runIds : array_values(array_intersect($matches, $runIds));

            if ($matches === []) {
                return [];
            }
        }

        return array_slice($matches ?? [], 0, $limit);
    }

    public function updateDetails(string $runId, array $details): void
    {
        $timestamp = Carbon::now('UTC');
        $existing = $this->details($runId);

        $this->detailTable()->upsert([
            [
                'run_id' => $runId,
                'details' => $this->encodeJson(array_merge($existing, $details)),
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
        ], ['run_id'], ['details', 'updated_at']);
    }

    public function details(string $runId): array
    {
        /** @var object|null $record */
        $record = $this->detailTable()->where('run_id', $runId)->first();

        return $record !== null ? $this->decodeJson($record->details, []) : [];
    }

    public function recordSignal(string $runId, string $name, mixed $payload = null, ?string $idempotencyKey = null): array
    {
        if ($idempotencyKey !== null) {
            /** @var object|null $existing */
            $existing = $this->signalTable()
                ->where('run_id', $runId)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null) {
                return array_merge($this->mapSignal($existing), ['duplicate' => true]);
            }
        }

        $timestamp = Carbon::now('UTC');

        $row = [
            'run_id' => $runId,
            'name' => $name,
            'status' => 'recorded',
            'payload' => $this->encodeJson($payload),
            'idempotency_key' => $idempotencyKey,
            'consumed_step_index' => null,
            'consumed_at' => null,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ];

        if ($idempotencyKey !== null) {
            $inserted = $this->signalTable()->insertOrIgnore($row);

            /** @var object|null $record */
            $record = $this->signalTable()
                ->where('run_id', $runId)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($record === null) {
                throw new SwarmException("Unable to record durable signal [{$name}] for run [{$runId}].");
            }

            return array_merge($this->mapSignal($record), ['duplicate' => $inserted === 0]);
        }

        $id = $this->signalTable()->insertGetId($row);

        /** @var object $record */
        $record = $this->signalTable()->where('id', $id)->first();

        return array_merge($this->mapSignal($record), ['duplicate' => false]);
    }

    /**
     * Records the signal inside the acceptance transaction (see AcceptsDurableSignals). It
     * closes the wait itself, with the same writes releaseWaitWithSignal() makes, and does
     * not call that method: a subclass that overrides releaseWaitWithSignal() must also
     * override this to keep its behaviour when a signal is accepted. It does call
     * recordSignal() and syncRunWaitSummary().
     *
     * It closes an open wait whatever the run's status. A paused run stays paused:
     * syncRunWaitSummary() never moves one. Which runs it is called for is the caller's
     * decision.
     */
    public function acceptSignal(string $runId, string $name, mixed $payload, ?string $idempotencyKey): ?array
    {
        try {
            // A savepoint of its own (this runs inside the acceptance transaction), so a
            // duplicate key or a missing wait undoes the closure below and writes nothing.
            return $this->connection->transaction(function () use ($runId, $name, $payload, $idempotencyKey): array {
                $timestamp = Carbon::now('UTC');

                // The wait is closed by the UPDATE that takes its lock, as in
                // releaseWaitWithSignal(). Locking it first and moving it out of `waiting`
                // later deadlocks on MySQL with a closer of another wait of the run: that
                // closer's lock request waits in the index gap this move must insert into.
                if ($this->closeWaitAsSignalled($runId, $name, null, $timestamp) !== 1) {
                    throw new DurableSignalNotAccepted(null);
                }

                // The run row before the signal: recordSignal()'s idempotency read is then
                // the first ordinary read, after the run lock (MySQL's REPEATABLE READ
                // snapshot is taken there), and its insert's foreign-key check against the
                // run is free. Inserted before the run lock, that check's shared lock on the
                // run row lets two acceptances on one run deadlock asking for its write lock.
                $this->lockRunRow($runId);
                // The wait closed above leaves the run's open-wait count, under the lock just
                // taken; the savepoint undoes both if the signal is not accepted.
                $this->decrementOpenWaitCount($runId, 1);

                $signal = $this->recordSignal($runId, $name, $payload, $idempotencyKey);

                if (($signal['duplicate'] ?? false) === true) {
                    throw new DurableSignalNotAccepted($signal);
                }

                $this->consumeSignal((int) $signal['id'], $timestamp);
                // The wait closed above is the run's only signalled wait of this name with
                // no signal: every other path closes a wait as signalled with its signal_id
                // already set (releaseWaitWithSignal()), and this transaction holds its row.
                $this->waitTable()
                    ->where('run_id', $runId)
                    ->where('name', $name)
                    ->where('status', 'signalled')
                    ->whereNull('signal_id')
                    ->update(['signal_id' => $signal['id']]);

                $this->syncRunWaitSummary($runId, $timestamp);

                return array_merge($signal, ['id' => (int) $signal['id'], 'duplicate' => false, 'released' => true]);
            });
        } catch (DurableSignalNotAccepted $notAccepted) {
            return $notAccepted->signal === null
                ? null
                : array_merge($notAccepted->signal, ['id' => (int) $notAccepted->signal['id'], 'duplicate' => true, 'released' => false]);
        }
    }

    public function signalForIdempotencyKey(string $runId, string $idempotencyKey): ?array
    {
        /** @var object|null $record */
        $record = $this->signalTable()
            ->where('run_id', $runId)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        return $record !== null ? $this->mapSignal($record) : null;
    }

    public function signals(string $runId): array
    {
        return $this->signalTable()
            ->where('run_id', $runId)
            ->orderBy('id')
            ->get()
            ->map(fn (object $record): array => $this->mapSignal($record))
            ->all();
    }

    public function createWait(string $runId, string $name, ?string $reason = null, ?int $timeoutSeconds = null, array $metadata = []): void
    {
        $timestamp = Carbon::now('UTC');
        $timeoutAt = $timeoutSeconds !== null ? $timestamp->copy()->addSeconds($timeoutSeconds) : null;

        $this->connection->transaction(function () use ($runId, $name, $reason, $timeoutAt, $metadata, $timestamp): void {
            $run = $this->lockRunRow($runId);

            // A queued-hierarchical run whose first fan-out has not been saved has no
            // boundary a wait can hold it at: the wait would strand it, or be lost with
            // the fan-out (#740). waitForBranches() moves the next index past zero.
            if ($run !== null
                && $run->coordination_profile === CoordinationProfile::QueueHierarchicalParallel->value
                && (int) $run->next_step_index === 0) {
                throw new SwarmException("Cannot create wait [{$name}] for durable run [{$runId}]: its first parallel group has not been saved yet, so nothing was written. Open the wait once the run is waiting on its branches.");
            }

            // waitForBranches clears the step index and pins its parent node. A
            // release leaves those fields in place until markRunning starts the
            // next durable step. Decide from the locked row, never a branch read
            // that could come from an application transaction's older snapshot.
            // A newly leased initial step also has a node and no current step;
            // its next index is still zero, before any branch join can release.
            if (($run->status ?? null) === 'pending'
                && $run->current_step_index === null
                && (int) $run->next_step_index > 0
                && $run->current_node_id !== null) {
                throw new SwarmException("Cannot create wait [{$name}] for durable run [{$runId}]: its branch join has already been released.");
            }

            // Advance in SQL, under the run lock, before inserting. Rollback also
            // rolls back the epoch. Bound it to signed BIGINT on every engine so
            // SQLite cannot silently promote an overflowing integer to a float.
            if ($this->table()->where('run_id', $runId)
                ->where('wait_generation', '<', '9223372036854775807')
                // The open-wait count moves with it, in the same statement (NULL stays NULL).
                ->increment('wait_generation', 1, ['open_wait_count' => $this->connection->raw('open_wait_count + 1')]) !== 1) {
                throw new SwarmException("Cannot create wait [{$name}] for durable run [{$runId}]: its wait creation generation could not advance.");
            }

            // The wait carries the generation it created, read back from this
            // transaction's own write: syncRunWaitSummary() counts these stamps.
            $creationGeneration = $this->table()->where('run_id', $runId)->value('wait_generation');

            $this->waitTable()->insert([
                'run_id' => $runId,
                'name' => $name,
                'status' => 'waiting',
                'reason' => $reason,
                'timeout_at' => $timeoutAt,
                'signal_id' => null,
                'outcome' => null,
                'metadata' => $this->encodeJson($metadata),
                'creation_generation' => $creationGeneration,
                'finished_at' => null,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);

            $this->syncRunWaitSummary($runId, $timestamp);
        }, 3);
    }

    public function releaseWaitWithSignal(string $runId, string $name, int $signalId): bool
    {
        $timestamp = Carbon::now('UTC');

        return $this->connection->transaction(function () use ($runId, $name, $signalId, $timestamp): bool {
            $closed = $this->closeWaitAsSignalled($runId, $name, $signalId, $timestamp);

            if ($closed === 0) {
                return false;
            }

            // Every open wait of this name closes with the signal, linked to it (#664): when
            // several were open, the run is decided and reported exactly as for one.
            $this->consumeSignal($signalId, $timestamp);
            $this->accountClosedWaits($runId, $closed);
            $this->syncRunWaitSummary($runId, $timestamp);

            return true;
        });
    }

    /**
     * Close the run's open wait of this name as signalled, linked to $signalId (or, before
     * the signal is recorded, to none yet) — the UPDATE that takes the wait row's lock.
     * Returns the number of waits closed.
     */
    protected function closeWaitAsSignalled(string $runId, string $name, ?int $signalId, Carbon $timestamp): int
    {
        return $this->waitTable()
            ->where('run_id', $runId)
            ->where('name', $name)
            ->where('status', 'waiting')
            ->update([
                'status' => 'signalled',
                'signal_id' => $signalId,
                'outcome' => $this->encodeJson(['status' => 'signalled', 'timed_out' => false]),
                'finished_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
    }

    protected function consumeSignal(int $signalId, Carbon $timestamp): void
    {
        $this->signalTable()->where('id', $signalId)->update([
            'status' => 'consumed',
            'consumed_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
    }

    public function waits(string $runId): array
    {
        return $this->waitTable()
            ->where('run_id', $runId)
            ->orderBy('id')
            ->get()
            ->map(fn (object $record): array => $this->mapWait($record))
            ->all();
    }

    public function releaseWaitWithOutcome(string $runId, string $name, string $status, array $outcome): bool
    {
        $timestamp = Carbon::now('UTC');

        return $this->connection->transaction(function () use ($runId, $name, $status, $outcome, $timestamp): bool {
            $updated = $this->waitTable()
                ->where('run_id', $runId)
                ->where('name', $name)
                ->where('status', 'waiting')
                ->update([
                    'status' => $status,
                    'outcome' => $this->encodeJson($outcome),
                    'finished_at' => $timestamp,
                    'updated_at' => $timestamp,
                ]);

            if ($updated === 0) {
                return false;
            }

            // A child's outcome (`child_<status>`, the package's own caller) always moves
            // the wait out of `waiting`: no value starting `child_` compares equal to
            // `waiting`, even truncated. Any other status may leave the wait open, so the
            // run's count can no longer be trusted and that run returns to deciding from
            // its wait rows alone.
            $this->accountClosedWaits($runId, $updated, str_starts_with($status, 'child_'));

            // Several open waits of this name take the outcome together, and the run is
            // decided and reported exactly as for one (#664).
            $this->syncRunWaitSummary($runId, $timestamp);

            return true;
        });
    }

    /**
     * The first required child of this run that failed or was cancelled, or null: its wait is
     * closed with that outcome and still carries the mark it was opened with. Nothing is
     * written for it when the wait closes, because moving a closed wait to another status
     * deadlocks on MySQL with a closer of another wait of the run (see acceptSignal()). Read
     * from the writer: a replica that lags would let the run take another step.
     *
     * @return array{child_run_id: string, child_swarm_class: string, status: 'failed'|'cancelled'}|null
     *
     * @internal
     */
    public function failedRequiredChild(string $runId, ?string $waitName = null): ?array
    {
        $wait = $this->waitTable()
            ->useWritePdo()
            ->where('run_id', $runId)
            ->whereIn('status', self::CHILD_ENDED_BADLY)
            ->when($waitName !== null, fn (Builder $query) => $query->where('name', $waitName))
            ->orderBy('id')
            ->get(['status', 'outcome', 'metadata'])
            ->first(fn (object $wait): bool => $this->waitRequiresChild($wait));

        if ($wait === null) {
            return null;
        }

        $childRunId = (string) ($this->decodeJson($wait->outcome ?? null, [])['child_run_id'] ?? '');

        return [
            'child_run_id' => $childRunId,
            'child_swarm_class' => (string) $this->childRunTable()->useWritePdo()->where('child_run_id', $childRunId)->value('child_swarm_class'),
            'status' => $wait->status === 'child_cancelled' ? 'cancelled' : 'failed',
        ];
    }

    /**
     * Whether a required child of this run has not ended yet.
     *
     * @internal
     */
    public function awaitsRequiredChild(string $runId): bool
    {
        return $this->waitTable()
            ->useWritePdo()
            ->where('run_id', $runId)
            ->where('status', 'waiting')
            ->where('name', 'like', 'child:%')
            ->get(['metadata'])
            ->contains(fn (object $wait): bool => $this->waitRequiresChild($wait));
    }

    /** The mark is read here rather than in SQL: no JSON-path filters on durable tables. */
    private function waitRequiresChild(object $wait): bool
    {
        return ($this->decodeJson($wait->metadata ?? null, [])[self::CHILD_REQUIRED] ?? null) === true;
    }

    /**
     * Runs still waiting on something else after a required child failed, that no step job
     * has failed: the job was lost, or its worker died. Counted from when the child's wait
     * closed, since other waits keep changing the run's own timestamp. A run that is not
     * waiting any more is found by recoverable() or dueRetries(). Waits of children that
     * were not required do not use up the limit: the read pages past them.
     *
     * @return array<int, array<string, mixed>>
     *
     * @internal
     */
    public function waitingOnFailedRequiredChild(?string $runId = null, ?string $swarmClass = null, int $limit = 50, int $graceSeconds = 300): array
    {
        $now = Carbon::now('UTC');
        $threshold = $now->copy()->subSeconds($graceSeconds);
        $runTable = (string) $this->config->get('swarm.tables.durable', 'swarm_durable_runs');
        $waitTable = (string) $this->config->get('swarm.tables.durable_waits', 'swarm_durable_waits');

        $runIds = [];
        $afterId = 0;

        do {
            $waits = $this->connection->table($waitTable.' as waits')
                ->join($runTable.' as runs', 'runs.run_id', '=', 'waits.run_id')
                ->where('waits.id', '>', $afterId)
                ->whereIn('waits.status', self::CHILD_ENDED_BADLY)
                ->where('waits.finished_at', '<=', $threshold)
                ->where('runs.status', 'waiting')
                ->whereNull('runs.finished_at')
                ->where(fn (Builder $query) => $query->whereNull('runs.leased_until')->orWhere('runs.leased_until', '<', $now))
                ->where(fn (Builder $query) => $query->whereNull('runs.next_retry_at')->orWhere('runs.next_retry_at', '<=', $now))
                ->where(fn (Builder $query) => $query->whereNull('runs.last_recovered_at')->orWhere('runs.last_recovered_at', '<=', $threshold))
                ->when($runId !== null, fn (Builder $query) => $query->where('runs.run_id', $runId))
                ->when($swarmClass !== null, fn (Builder $query) => $query->where('runs.swarm_class', $swarmClass))
                ->orderBy('waits.id')
                ->limit($limit)
                ->get(['waits.id', 'waits.run_id', 'waits.metadata']);

            foreach ($waits as $wait) {
                $afterId = (int) $wait->id;

                if (count($runIds) < $limit && $this->waitRequiresChild($wait)) {
                    $runIds[(string) $wait->run_id] = true;
                }
            }
        } while ($waits->count() === $limit && count($runIds) < $limit);

        return $runIds === []
            ? []
            : $this->hydrateSweepRecords($this->table()->whereIn('run_id', array_map(strval(...), array_keys($runIds)))->get());
    }

    /**
     * markRecoveryDispatched() for a run that is still waiting: a sweep within the grace
     * period does not queue its step again.
     *
     * @internal
     */
    public function markWaitingRecoveryDispatched(string $runId): void
    {
        $this->table()->where('run_id', $runId)->where('status', 'waiting')->update([
            'recovery_count' => $this->connection->raw('recovery_count + 1'),
            'last_recovered_at' => Carbon::now('UTC'),
        ]);
    }

    public function recoverableWaitTimeouts(?string $runId = null, ?string $swarmClass = null, int $limit = 50): array
    {
        $query = $this->table()
            ->where('status', 'waiting')
            ->whereNull('finished_at')
            ->whereNotNull('wait_timeout_at')
            ->where('wait_timeout_at', '<=', Carbon::now('UTC'))
            ->orderBy('wait_timeout_at')
            ->limit($limit);

        if ($runId !== null) {
            $query->where('run_id', $runId);
        }

        if ($swarmClass !== null) {
            $query->where('swarm_class', $swarmClass);
        }

        return $this->hydrateSweepRecords($query->get());
    }

    public function recoverableTimedOutWaits(?string $runId = null, ?string $swarmClass = null, int $limit = 50): array
    {
        $now = Carbon::now('UTC');
        $waitTable = (string) $this->config->get('swarm.tables.durable_waits', 'swarm_durable_waits');
        $durableTable = (string) $this->config->get('swarm.tables.durable', 'swarm_durable_runs');

        $query = $this->connection->table($waitTable.' as waits')
            ->join($durableTable.' as runs', 'waits.run_id', '=', 'runs.run_id')
            ->where('waits.status', 'waiting')
            ->whereNotNull('waits.timeout_at')
            ->where('waits.timeout_at', '<=', $now)
            ->where('runs.status', 'waiting')
            ->whereNull('runs.finished_at')
            ->orderBy('waits.timeout_at')
            ->limit($limit)
            ->select([
                'waits.run_id',
                'waits.name as wait_name',
                'waits.timeout_at',
                'runs.swarm_class',
                'runs.topology',
                'runs.execution_mode',
                'runs.coordination_profile',
                'runs.next_step_index',
                'runs.queue_connection',
                'runs.queue_name',
            ]);

        if ($runId !== null) {
            $query->where('waits.run_id', $runId);
        }

        if ($swarmClass !== null) {
            $query->where('runs.swarm_class', $swarmClass);
        }

        return $query->get()
            ->map(fn (object $record): array => [
                'run_id' => $record->run_id,
                'wait_name' => $record->wait_name,
                'timeout_at' => $record->timeout_at,
                'swarm_class' => $record->swarm_class,
                'topology' => $record->topology,
                'execution_mode' => $record->execution_mode ?? 'durable',
                'coordination_profile' => $record->coordination_profile ?? CoordinationProfile::StepDurable->value,
                'next_step_index' => (int) $record->next_step_index,
                'queue_connection' => $record->queue_connection,
                'queue_name' => $record->queue_name,
            ])
            ->all();
    }

    public function releaseTimedOutWait(string $runId, string $name): bool
    {
        $timestamp = Carbon::now('UTC');

        return $this->connection->transaction(function () use ($runId, $name, $timestamp): bool {
            $updated = $this->waitTable()
                ->where('run_id', $runId)
                ->where('name', $name)
                ->where('status', 'waiting')
                ->where('timeout_at', '<=', $timestamp)
                ->update([
                    'status' => 'timed_out',
                    'outcome' => $this->encodeJson(['status' => 'timed_out', 'timed_out' => true]),
                    'finished_at' => $timestamp,
                    'updated_at' => $timestamp,
                ]);

            if ($updated === 0) {
                return false;
            }

            // Every expired open wait of this name closes; the run is decided and reported
            // exactly as for one (#664). A wait of the name still within its deadline stays open.
            $this->accountClosedWaits($runId, $updated);
            $this->syncRunWaitSummary($runId, $timestamp);

            return true;
        });
    }

    public function recordProgress(string $runId, ?string $branchId, array $progress): void
    {
        $timestamp = Carbon::now('UTC');
        $branch = $branchId !== null ? $this->findBranch($runId, $branchId) : null;
        $run = $this->find($runId);
        $storedBranchId = $branchId ?? '';

        $this->progressTable()->upsert([
            [
                'run_id' => $runId,
                'branch_id' => $storedBranchId,
                'step_index' => $branch['step_index'] ?? $run['current_step_index'] ?? null,
                'agent_class' => $branch['agent_class'] ?? null,
                'progress' => $this->encodeJson($progress),
                'last_progress_at' => $timestamp,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
        ], ['run_id', 'branch_id'], ['step_index', 'agent_class', 'progress', 'last_progress_at', 'updated_at']);

        if ($branchId !== null) {
            $this->branchTable()->where('run_id', $runId)->where('branch_id', $branchId)->update([
                'last_progress_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);

            return;
        }

        $this->table()->where('run_id', $runId)->update([
            'last_progress_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
    }

    public function progress(string $runId): array
    {
        return $this->progressTable()
            ->where('run_id', $runId)
            ->orderBy('branch_id')
            ->get()
            ->map(fn (object $record): array => $this->mapProgress($record))
            ->all();
    }

    public function createChildRun(string $parentRunId, string $childRunId, string $childSwarmClass, string $waitName, array $contextPayload): void
    {
        $timestamp = Carbon::now('UTC');
        $intent = [
            'child_swarm_class' => $childSwarmClass,
            'wait_name' => $waitName,
            'context_payload' => $this->encodeJson($this->cipher->sealContextTopLevelInput($contextPayload)),
            // Reset with every (re)written intent, so a copy kept for an earlier one
            // under the same run id is never used for this one.
            'recovery_input' => null,
            'status' => 'pending',
            'updated_at' => $timestamp,
        ];

        // Looked up first: the error for a duplicate insert carries the child's input, and
        // Laravel reads an input that mentions a locked database as a deadlock. The catch is
        // for a row this transaction's snapshot could not show.
        if ($this->childRunTable()->where('child_run_id', $childRunId)->doesntExist()) {
            try {
                // In its own transaction, so a duplicate undoes only this insert.
                $this->connection->transaction(fn (): bool => $this->childRunTable()->insert([
                    ...$intent,
                    'parent_run_id' => $parentRunId,
                    'child_run_id' => $childRunId,
                    'output' => null,
                    'failure' => null,
                    'dispatched_at' => null,
                    'terminal_event_dispatched_at' => null,
                    'created_at' => $timestamp,
                ]));

                return;
            } catch (UniqueConstraintViolationException) {
                // Replaced below, if it may be.
            }
        }

        $this->replaceableChildIntent($childRunId)->update($intent);
    }

    /**
     * The child's row, while a repeated dispatch under its run id may still replace it. A
     * claimed child belongs to the worker starting it, or is already running, and a
     * completed one has an outcome to deliver: rewriting either leaves a pending child
     * that nothing starts and a parent that waits forever. A child that failed without a
     * claim never started, so it can be dispatched again.
     */
    private function replaceableChildIntent(string $childRunId): Builder
    {
        return $this->childRunTable()
            ->where('child_run_id', $childRunId)
            ->whereNull('dispatched_at')
            ->where('status', '!=', 'completed');
    }

    /**
     * The stored form of a child's operational context, sealed like every other
     * operational value ({@see SwarmPersistenceCipher::seal()}).
     *
     * @internal
     */
    public function sealChildRecoveryInput(string $contextJson): string
    {
        return self::CHILD_INPUT_RETAINED.$this->cipher->seal($contextJson);
    }

    /**
     * Record what recovery may start this child with: {@see sealChildRecoveryInput()}'s
     * value or one of the CHILD_INPUT_* markers. Call it in the transaction that created
     * the child. A child createChildRun() left alone keeps what it had.
     *
     * @internal
     */
    public function storeChildRecoveryInput(string $childRunId, string $value): void
    {
        try {
            $this->replaceableChildIntent($childRunId)->update(['recovery_input' => $value]);
        } catch (QueryException $exception) {
            // A query exception prints its bindings. This one can be the child's plain
            // input, which must not reach a log or the failed_jobs table. The driver's own
            // exception is kept, so a deadlock is still recognised and retried.
            throw new QueryException(
                $exception->getConnectionName(),
                $exception->getSql(),
                [],
                $exception->getPrevious() ?? new PDOException('The query failed.'),
                $exception->getConnectionDetails(),
                $exception->readWriteType,
            );
        }
    }

    /**
     * Lock one child that is still waiting to be started and return its lineage, without
     * opening any payload. Null when it is terminal or claimed. Call it in a transaction.
     *
     * @return array<string, mixed>|null
     *
     * @internal
     */
    public function lockUndispatchedChildRun(string $childRunId): ?array
    {
        $record = $this->childRunTable()
            ->where('child_run_id', $childRunId)
            ->whereIn('status', ['pending', 'running'])
            ->whereNull('dispatched_at')
            ->lockForUpdate()
            ->first(self::CHILD_LINEAGE_COLUMNS);

        return $record !== null ? $this->mapChildRunBaseFields($record) : null;
    }

    /**
     * What recovery may start this child with. An intent that records its own decision is
     * answered from that record alone; only one written before the record existed (NULL)
     * falls back to the evidence view, and only when capture did not redact it. Call it
     * holding the child's lock.
     *
     * @throws SwarmException when the value exists but cannot be decrypted
     *
     * @internal
     */
    public function childRecoveryInput(string $childRunId): DurableChildRecoveryInput
    {
        $record = $this->childRunTable()
            ->where('child_run_id', $childRunId)
            ->lockForUpdate()
            ->first(['recovery_input', 'context_payload']);

        if ($record === null) {
            return DurableChildRecoveryInput::unusable('its record no longer exists');
        }

        if ($record->recovery_input === null) {
            return $this->childEvidenceAsRecoveryInput($record->context_payload, $childRunId);
        }

        $stored = (string) $record->recovery_input;

        if ($stored === self::CHILD_INPUT_WITHHELD) {
            return DurableChildRecoveryInput::unusable('keeping its input was turned off when it was dispatched (swarm.durable.child_swarms.retain_input or swarm.capture.active_context)');
        }

        if ($stored === self::CHILD_INPUT_UNAVAILABLE) {
            return DurableChildRecoveryInput::unusable('its input could not be kept when it was dispatched');
        }

        if (! str_starts_with($stored, self::CHILD_INPUT_RETAINED)) {
            return DurableChildRecoveryInput::unusable('its kept input is in a format this version does not read');
        }

        $json = $this->openStrictOrFail(substr($stored, strlen(self::CHILD_INPUT_RETAINED)), 'child recovery input', $childRunId, 'kept for recovery');
        $context = json_decode((string) $json, true);

        try {
            if (is_array($context) && RunContext::fromPayload($context)->runId === $childRunId) {
                return DurableChildRecoveryInput::usable($context);
            }
        } catch (SwarmException) {
            // Not a context: reported below, without its content.
        }

        return DurableChildRecoveryInput::unusable('its kept input is damaged');
    }

    private function childEvidenceAsRecoveryInput(mixed $contextPayload, string $childRunId): DurableChildRecoveryInput
    {
        $payload = json_decode((string) $contextPayload, true);

        if (! is_array($payload)) {
            return DurableChildRecoveryInput::unusable('its recorded context is damaged');
        }

        $context = $this->openChildContextOrFail($payload, true, $childRunId);
        $data = is_array($context['data'] ?? null) ? $context['data'] : [];
        $captured = [
            $context['input'] ?? null,
            $data['input'] ?? '',
            $data['last_output'] ?? '',
            $data['hierarchical_node_outputs'] ?? '',
            $data['durable_hierarchical_cursor'] ?? '',
        ];

        if (! is_string($captured[0]) || in_array(SwarmCapture::REDACTED, $captured, true)) {
            return DurableChildRecoveryInput::unusable('it was recorded by an earlier version, which kept only a redacted input');
        }

        return DurableChildRecoveryInput::usable($context);
    }

    public function childRunForChild(string $childRunId): ?array
    {
        /** @var object|null $record */
        $record = $this->childRunTable()->where('child_run_id', $childRunId)->first();

        return $record !== null ? $this->mapChildRun($record) : null;
    }

    public function markChildRunDispatched(string $childRunId, ?DateTimeInterface $dispatchedAt = null): bool
    {
        $timestamp = $dispatchedAt !== null ? Carbon::instance($dispatchedAt)->utc() : Carbon::now('UTC');

        // One conditional UPDATE against a single row: concurrent workers race it and
        // exactly one wins, which is what makes a duplicate dispatch unreachable. The
        // status predicate stops a child that has already reached a terminal state
        // being claimed and dispatched by a worker holding a stale in-memory selection.
        $claimed = $this->childRunTable()
            ->where('child_run_id', $childRunId)
            ->whereIn('status', ['pending', 'running'])
            ->whereNull('dispatched_at')
            ->update([
                'dispatched_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);

        return $claimed === 1;
    }

    /**
     * Children claimed for longer than the grace period that have no run: their worker died
     * between the claim and the run's commit.
     *
     * @return array<int, array{child_run_id: string, parent_run_id: string}>
     *
     * @internal
     */
    public function strandedChildRunCandidates(int $graceSeconds, ?string $runId = null, ?string $swarmClass = null, int $limit = 50): array
    {
        $childTable = (string) $this->config->get('swarm.tables.durable_child_runs', 'swarm_durable_child_runs');
        $durableTable = (string) $this->config->get('swarm.tables.durable', 'swarm_durable_runs');

        return $this->connection->table($childTable.' as children')
            ->join($durableTable.' as parents', 'children.parent_run_id', '=', 'parents.run_id')
            ->whereIn('children.status', ['pending', 'running'])
            ->where('children.dispatched_at', '<=', Carbon::now('UTC')->subSeconds($graceSeconds))
            ->whereNull('parents.finished_at')
            ->whereNotExists(fn (Builder $runs) => $runs
                ->select($this->connection->raw('1'))
                ->from($durableTable.' as child_runs')
                ->whereColumn('child_runs.run_id', 'children.child_run_id'))
            ->when($runId !== null, fn (Builder $query) => $query->where('children.parent_run_id', $runId))
            ->when($swarmClass !== null, fn (Builder $query) => $query->where('parents.swarm_class', $swarmClass))
            ->orderBy('children.dispatched_at')
            ->limit($limit)
            ->get(['children.child_run_id', 'children.parent_run_id'])
            ->map(static fn (object $record): array => [
                'child_run_id' => (string) $record->child_run_id,
                'parent_run_id' => (string) $record->parent_run_id,
            ])
            ->all();
    }

    /**
     * Lock one child whose claim is still past the grace period and return its lineage, or
     * null. The caller checks that it has no run. Call it in a transaction.
     *
     * @return array<string, mixed>|null
     *
     * @internal
     */
    public function lockStrandedChildRun(string $childRunId, int $graceSeconds): ?array
    {
        $record = $this->childRunTable()
            ->where('child_run_id', $childRunId)
            ->whereIn('status', ['pending', 'running'])
            ->where('dispatched_at', '<=', Carbon::now('UTC')->subSeconds($graceSeconds))
            ->lockForUpdate()
            ->first(self::CHILD_LINEAGE_COLUMNS);

        return $record !== null ? $this->mapChildRunBaseFields($record) : null;
    }

    /**
     * Whether a child may start, decided in the transaction that creates its run: false
     * once it has finished, as when recovery failed it. The row is written, not only
     * locked: a sweep waiting for it on PostgreSQL at REPEATABLE READ must fail and start
     * over, rather than go on with a snapshot that does not show the run.
     *
     * @internal
     */
    public function admitChildRunStart(string $childRunId): bool
    {
        $child = $this->childRunTable()->where('child_run_id', $childRunId)->lockForUpdate()->first(['status']);

        if ($child === null) {
            return true;
        }

        if (! in_array($child->status, ['pending', 'running'], true)) {
            return false;
        }

        $this->childRunTable()->where('child_run_id', $childRunId)->update(['updated_at' => Carbon::now('UTC')]);

        return true;
    }

    /**
     * Lock a child and return its status, never from a read replica: a lagging one would
     * still show a child recovery has failed as pending. Call it in a transaction.
     *
     * @internal
     */
    public function lockChildRunStatus(string $childRunId): ?string
    {
        $status = $this->childRunTable()->where('child_run_id', $childRunId)->lockForUpdate()->value('status');

        return $status !== null ? (string) $status : null;
    }

    public function releaseChildRunDispatch(string $childRunId, DateTimeInterface $dispatchedAt): bool
    {
        $released = $this->childRunTable()
            ->where('child_run_id', $childRunId)
            ->where('dispatched_at', Carbon::instance($dispatchedAt)->utc())
            ->update([
                'dispatched_at' => null,
                'updated_at' => Carbon::now('UTC'),
            ]);

        return $released === 1;
    }

    public function updateChildRun(string $childRunId, string $status, ?string $output = null, ?array $failure = null, array $fromStatuses = []): bool
    {
        $query = $this->childRunTable()->where('child_run_id', $childRunId);

        if ($fromStatuses !== []) {
            $query->whereIn('status', $fromStatuses);
        }

        $values = [
            'status' => $status,
            'output' => $output !== null ? $this->cipher->seal($output) : null,
            'failure' => $failure !== null ? $this->encodeJson($failure) : null,
            'updated_at' => Carbon::now('UTC'),
        ];

        // A finished child is never started again: nothing needs its input any more.
        if (in_array($status, ['completed', 'failed', 'cancelled'], true)) {
            $values['recovery_input'] = null;
        }

        return $query->update($values) === 1;
    }

    /**
     * Children whose own run has ended while their record still shows them unfinished and
     * their parent has not ended: nothing has told the parent. Counted from when the run
     * ended, so a worker about to tell the parent itself is left to do so. Pass the last
     * id returned to continue past rows already handled.
     *
     * @return array<int, array{id: int, child_run_id: string, parent_run_id: string}>
     *
     * @internal
     */
    public function endedChildRunCandidates(int $graceSeconds, ?string $runId = null, ?string $swarmClass = null, int $limit = 50, int $afterId = 0): array
    {
        return $this->endedChildRunsOfUnfinishedParents()
            ->whereIn('children.status', ['pending', 'running'])
            ->where('children.id', '>', $afterId)
            ->where('child_runs.finished_at', '<=', Carbon::now('UTC')->subSeconds($graceSeconds))
            ->when($runId !== null, fn (Builder $query) => $query->where('children.parent_run_id', $runId))
            ->when($swarmClass !== null, fn (Builder $query) => $query->where('parents.swarm_class', $swarmClass))
            ->orderBy('children.id')
            ->limit($limit)
            ->get(['children.id', 'children.child_run_id', 'children.parent_run_id'])
            ->map(static fn (object $record): array => [
                'id' => (int) $record->id,
                'child_run_id' => (string) $record->child_run_id,
                'parent_run_id' => (string) $record->parent_run_id,
            ])
            ->all();
    }

    /**
     * The ended runs of children whose parent has not been told, whatever their age: nothing
     * recorded the outcome on the child, or the parent's wait for it is still open.
     *
     * @return array<int, string>
     *
     * @internal
     */
    public function untoldEndedChildRunIds(): array
    {
        $waitTable = (string) $this->config->get('swarm.tables.durable_waits', 'swarm_durable_waits');

        return $this->endedChildRunsOfUnfinishedParents()
            ->where(fn (Builder $query) => $query
                ->whereIn('children.status', ['pending', 'running'])
                ->orWhereExists(fn (Builder $waits) => $waits
                    ->select($this->connection->raw('1'))
                    ->from($waitTable)
                    ->whereColumn($waitTable.'.run_id', 'children.parent_run_id')
                    ->whereColumn($waitTable.'.name', 'children.wait_name')
                    ->where($waitTable.'.status', 'waiting')))
            ->pluck('children.child_run_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();
    }

    /**
     * The completed parents of children recovery has still to start or fail: their rows hold
     * the only copy of the child's input. A child claimed within the grace period counts: its
     * own run, which refers to the parent, may not exist yet.
     *
     * @return array<int, string>
     *
     * @internal
     */
    public function completedParentsOfUnstartedChildRunIds(int $graceSeconds): array
    {
        $childTable = (string) $this->config->get('swarm.tables.durable_child_runs', 'swarm_durable_child_runs');
        $durableTable = (string) $this->config->get('swarm.tables.durable', 'swarm_durable_runs');

        return $this->connection->table($childTable.' as children')
            ->useWritePdo()
            ->join($durableTable.' as parents', 'parents.run_id', '=', 'children.parent_run_id')
            ->where('parents.status', 'completed')
            ->whereIn('children.status', ['pending', 'running'])
            ->where(static fn (Builder $query) => $query
                ->whereNull('children.dispatched_at')
                ->orWhere('children.dispatched_at', '>', Carbon::now('UTC')->subSeconds($graceSeconds)))
            ->whereNotNull('children.recovery_input')
            ->distinct()
            ->pluck('children.parent_run_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();
    }

    private function endedChildRunsOfUnfinishedParents(): Builder
    {
        $childTable = (string) $this->config->get('swarm.tables.durable_child_runs', 'swarm_durable_child_runs');
        $durableTable = (string) $this->config->get('swarm.tables.durable', 'swarm_durable_runs');

        // Never from a read replica: prune would miss a child it does not show as ended yet.
        return $this->connection->table($childTable.' as children')
            ->useWritePdo()
            ->join($durableTable.' as child_runs', 'child_runs.run_id', '=', 'children.child_run_id')
            ->join($durableTable.' as parents', 'parents.run_id', '=', 'children.parent_run_id')
            ->whereIn('child_runs.status', ['completed', 'failed', 'cancelled'])
            ->whereNull('parents.finished_at');
    }

    /**
     * How a child's own run ended, or null while it has not (or has no run). Reads nothing
     * sealed.
     *
     * `timed_out` is kept only for a run Swarm itself ended past its deadline. The run is
     * marked by the wording of its error, which an ordinary failure can share.
     *
     * Never from a read replica, which could pair the status with a failure not there yet.
     *
     * @param  bool  $latest  Read the latest committed rows, which locks them: an older MySQL
     *                        snapshot shows a finished run as running.
     * @return array{status: string, failure: array<string, mixed>|null}|null
     *
     * @internal
     */
    public function endedRunOutcome(string $runId, bool $latest = false): ?array
    {
        $run = $this->table()
            ->where('run_id', $runId)
            ->whereIn('status', ['completed', 'failed', 'cancelled'])
            ->useWritePdo()
            ->when($latest, fn (Builder $query) => $query->lockForUpdate())
            ->first(['status', 'finished_at', 'timeout_at']);

        if ($run === null) {
            return null;
        }

        $failure = $this->decodeJson($this->runStateTable()
            ->where('run_id', $runId)
            ->useWritePdo()
            ->when($latest, fn (Builder $query) => $query->lockForUpdate())
            ->value('failure'), null);
        $failure = is_array($failure) ? $failure : null;

        if (($failure['timed_out'] ?? false) !== true
            || ($failure['class'] ?? null) !== SwarmException::class
            || Carbon::parse($run->finished_at, 'UTC')->lessThan(Carbon::parse($run->timeout_at, 'UTC'))) {
            unset($failure['timed_out']);
        }

        return ['status' => (string) $run->status, 'failure' => $failure];
    }

    public function markChildTerminalEventDispatched(string $childRunId): bool
    {
        $timestamp = Carbon::now('UTC');
        $updated = $this->childRunTable()
            ->where('child_run_id', $childRunId)
            ->whereNull('terminal_event_dispatched_at')
            ->update([
                'terminal_event_dispatched_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);

        return $updated === 1;
    }

    public function undispatchedChildRuns(?string $runId = null, ?string $swarmClass = null, int $limit = 50): array
    {
        // Cross-run read: non-strict so one child's key mismatch cannot abort the whole
        // batch. Recovery does not start children from this view; see
        // undispatchedChildRunCandidates() and childRecoveryInput().
        return $this->undispatchedChildRunQuery($runId, $swarmClass, $limit)
            ->select('children.*')
            ->get()
            ->map(fn (object $record): array => $this->mapChildRun($record, strict: false))
            ->all();
    }

    /**
     * The children undispatchedChildRuns() selects, as ids only: the recovery sweep opens
     * each child's payload on its own, so none can abort the batch whatever the
     * decrypt-failure policy. A child recorded without its input is left out until it has
     * been idle for the grace period: the sweep could only skip it, and it would take the
     * place of one that can be started.
     *
     * @return array<int, array{child_run_id: string, parent_run_id: string}>
     *
     * @internal
     */
    public function undispatchedChildRunCandidates(int $graceSeconds, ?string $runId = null, ?string $swarmClass = null, int $limit = 50): array
    {
        return $this->undispatchedChildRunQuery($runId, $swarmClass, $limit)
            ->where(static function (Builder $query) use ($graceSeconds): void {
                $query->whereNull('children.recovery_input')
                    ->orWhereNotIn('children.recovery_input', [self::CHILD_INPUT_WITHHELD, self::CHILD_INPUT_UNAVAILABLE])
                    ->orWhere('children.updated_at', '<=', Carbon::now('UTC')->subSeconds($graceSeconds));
            })
            ->select(['children.child_run_id', 'children.parent_run_id'])
            ->get()
            ->map(static fn (object $record): array => [
                'child_run_id' => (string) $record->child_run_id,
                'parent_run_id' => (string) $record->parent_run_id,
            ])
            ->all();
    }

    private function undispatchedChildRunQuery(?string $runId, ?string $swarmClass, int $limit): Builder
    {
        $childTable = (string) $this->config->get('swarm.tables.durable_child_runs', 'swarm_durable_child_runs');
        $durableTable = (string) $this->config->get('swarm.tables.durable', 'swarm_durable_runs');

        // In practice this is `status = 'pending'`: nothing writes 'running' to a child row
        // (createChildRun stamps 'pending'; updateChildRun only ever moves a child to a
        // terminal status). The value is kept so an out-of-tree store implementing a
        // running state is not silently skipped, not because this codebase produces one.
        //
        // `dispatched_at IS NULL` is the other half of the dispatch claim: a child whose
        // claim is held is not selectable, and a claim handed back by a failed dispatch
        // becomes selectable again. A claim is never reclaimed on age — see
        // markChildRunDispatched() for why a stranded claim is a documented limitation
        // rather than something this sweep may take over.
        $query = $this->connection->table($childTable.' as children')
            ->join($durableTable.' as parents', 'children.parent_run_id', '=', 'parents.run_id')
            ->whereIn('children.status', ['pending', 'running'])
            ->whereNull('children.dispatched_at')
            // A parent can complete with an ordinary child still to be started (#638). A row
            // without recovery_input predates v0.30.0 and stays as that version left it.
            ->where(static fn (Builder $query) => $query
                ->whereNull('parents.finished_at')
                ->orWhere(static fn (Builder $query) => $query
                    ->where('parents.status', 'completed')
                    ->whereNotNull('children.recovery_input')))
            ->orderBy('children.created_at')
            ->limit($limit);

        if ($runId !== null) {
            $query->where('children.parent_run_id', $runId);
        }

        if ($swarmClass !== null) {
            $query->where('parents.swarm_class', $swarmClass);
        }

        return $query;
    }

    public function parentsWaitingOnTerminalChildren(?string $runId = null, ?string $swarmClass = null, int $limit = 50): array
    {
        return $this->parentsWaitingOnTerminalChildrenExcept([], $runId, $swarmClass, $limit);
    }

    /**
     * The parents parentsWaitingOnTerminalChildren() selects, without the named ones, so a
     * sweep can go past a parent it could not tell.
     *
     * @param  array<int, string>  $exceptRunIds
     * @return array<int, array<string, mixed>>
     *
     * @internal
     */
    public function parentsWaitingOnTerminalChildrenExcept(array $exceptRunIds, ?string $runId = null, ?string $swarmClass = null, int $limit = 50): array
    {
        $childTable = (string) $this->config->get('swarm.tables.durable_child_runs', 'swarm_durable_child_runs');
        $durableTable = (string) $this->config->get('swarm.tables.durable', 'swarm_durable_runs');
        $waitTable = (string) $this->config->get('swarm.tables.durable_waits', 'swarm_durable_waits');

        $query = $this->connection->table($childTable.' as children')
            ->join($durableTable.' as parents', 'children.parent_run_id', '=', 'parents.run_id')
            ->where('parents.status', 'waiting')
            ->whereIn('children.status', ['completed', 'failed', 'cancelled'])
            ->whereNull('parents.finished_at')
            // Only a child whose wait is still open: reconciling releases that wait (and a
            // timeout may have closed it first), after which there is nothing left to
            // deliver. A parent still at its branch boundary stays waiting once its child
            // outcome is in, so without this it would be selected — and skipped — every
            // sweep, taking a place under the limit from a parent that needs its outcome.
            ->whereExists(fn (Builder $waits) => $waits
                ->select($this->connection->raw('1'))
                ->from($waitTable)
                ->whereColumn($waitTable.'.run_id', 'children.parent_run_id')
                ->whereColumn($waitTable.'.name', 'children.wait_name')
                ->where($waitTable.'.status', 'waiting'))
            ->when($exceptRunIds !== [], fn (Builder $query) => $query->whereNotIn('parents.run_id', $exceptRunIds))
            ->orderBy('children.updated_at')
            ->limit($limit)
            ->select('parents.*');

        if ($runId !== null) {
            $query->where('parents.run_id', $runId);
        }

        if ($swarmClass !== null) {
            $query->where('parents.swarm_class', $swarmClass);
        }

        return $this->hydrateSweepRecords($query->get());
    }

    public function childRuns(string $runId): array
    {
        // Non-strict: no consumer of childRuns() starts a child from it. Recovery reads the
        // operational input per row, strictly, via childRecoveryInput(), so a wrong-key child
        // need not throw here.
        return $this->childRunRowsFor($runId)
            ->map(fn (object $record): array => $this->mapChildRun($record, strict: false))
            ->all();
    }

    /**
     * A parent's children without their payloads: what delivering their outcomes needs,
     * readable whatever happened to the encryption key.
     *
     * @return array<int, array<string, mixed>>
     *
     * @internal
     */
    public function childRunLineage(string $runId): array
    {
        return $this->childRunTable()
            ->where('parent_run_id', $runId)
            ->orderBy('id')
            ->get(self::CHILD_LINEAGE_COLUMNS)
            ->map(fn (object $record): array => $this->mapChildRunBaseFields($record))
            ->all();
    }

    /**
     * One child as childRunLineage() returns it.
     *
     * @return array<string, mixed>|null
     *
     * @internal
     */
    public function childRunLineageForChild(string $childRunId): ?array
    {
        $record = $this->childRunTable()->where('child_run_id', $childRunId)->first(self::CHILD_LINEAGE_COLUMNS);

        return $record !== null ? $this->mapChildRunBaseFields($record) : null;
    }

    /**
     * Evidence/display child-run read (concrete-only, used by DurableRunInspector): the
     * per-row-degrading display twin of the operational childRuns(). Each child's
     * context input/output decrypt via the display helpers and carry an `*_available`
     * flag, so an undecryptable child degrades to null rather than throwing or leaking
     * ciphertext (record 632). Intentionally not on the DurableRunStore contract —
     * reached through {@see InspectsDurableRuns}.
     *
     * @return array<int, array<string, mixed>>
     */
    public function childRunsForInspection(string $runId): array
    {
        return $this->childRunRowsFor($runId)
            ->map(fn (object $record): array => $this->mapChildRunForDisplay($record))
            ->all();
    }

    /**
     * @return Collection<int, \stdClass>
     */
    private function childRunRowsFor(string $runId): Collection
    {
        return $this->childRunTable()
            ->where('parent_run_id', $runId)
            ->orderBy('id')
            ->get();
    }

    public function reserveWebhookIdempotency(string $scope, string $idempotencyKey, string $requestHash): array
    {
        $timestamp = Carbon::now('UTC');

        try {
            $this->webhookIdempotencyTable()->insert([
                'scope' => $scope,
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $requestHash,
                'status' => 'reserved',
                'run_id' => null,
                'response_payload' => null,
                'completed_at' => null,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);

            return [
                'reserved' => true,
                'duplicate' => false,
                'conflict' => false,
                'in_flight' => false,
                'record' => null,
            ];
        } catch (\Throwable) {
            /** @var object|null $record */
            $record = $this->webhookIdempotencyTable()
                ->where('scope', $scope)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($record === null) {
                throw new SwarmException('Unable to reserve swarm webhook idempotency key.');
            }

            $mapped = $this->mapWebhookIdempotency($record);
            $conflict = $mapped['request_hash'] !== $requestHash;
            $duplicate = ! $conflict && $mapped['status'] === 'completed';

            if ($conflict) {
                return [
                    'reserved' => false,
                    'duplicate' => false,
                    'conflict' => true,
                    'in_flight' => false,
                    'record' => $mapped,
                ];
            }

            if ($duplicate) {
                return [
                    'reserved' => false,
                    'duplicate' => true,
                    'conflict' => false,
                    'in_flight' => false,
                    'record' => $mapped,
                ];
            }

            if ($mapped['status'] === 'failed') {
                $updated = $this->webhookIdempotencyTable()
                    ->where('scope', $scope)
                    ->where('idempotency_key', $idempotencyKey)
                    ->where('request_hash', $requestHash)
                    ->where('status', 'failed')
                    ->update([
                        'status' => 'reserved',
                        'run_id' => null,
                        'response_payload' => null,
                        'completed_at' => null,
                        'updated_at' => $timestamp,
                    ]);

                if ($updated === 1) {
                    return [
                        'reserved' => true,
                        'duplicate' => false,
                        'conflict' => false,
                        'in_flight' => false,
                        'record' => null,
                    ];
                }

                /** @var object|null $record */
                $record = $this->webhookIdempotencyTable()
                    ->where('scope', $scope)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($record === null) {
                    throw new SwarmException('Unable to reserve swarm webhook idempotency key.');
                }

                $mapped = $this->mapWebhookIdempotency($record);
            }

            return [
                'reserved' => false,
                'duplicate' => false,
                'conflict' => false,
                'in_flight' => true,
                'record' => $mapped,
            ];
        }
    }

    public function completeWebhookIdempotency(string $scope, string $idempotencyKey, string $runId, array $responsePayload): void
    {
        $timestamp = Carbon::now('UTC');

        $this->webhookIdempotencyTable()
            ->where('scope', $scope)
            ->where('idempotency_key', $idempotencyKey)
            ->update([
                'status' => 'completed',
                'run_id' => $runId,
                'response_payload' => $this->encodeJson($responsePayload),
                'completed_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
    }

    public function failWebhookIdempotency(string $scope, string $idempotencyKey): void
    {
        $this->webhookIdempotencyTable()
            ->where('scope', $scope)
            ->where('idempotency_key', $idempotencyKey)
            ->where('status', 'reserved')
            ->whereNull('run_id')
            ->update([
                'status' => 'failed',
                'updated_at' => Carbon::now('UTC'),
            ]);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    protected function guardedUpdate(string $runId, string $executionToken, array $values): void
    {
        $now = Carbon::now('UTC');
        $values['updated_at'] = $now;

        $guarded = $this->table()
            ->where('run_id', $runId)
            ->where('execution_token', $executionToken)
            ->whereNotNull('leased_until')
            ->where('leased_until', '>=', $now);

        if ((clone $guarded)->update($values) === 0 && ! $this->stillHoldsLease($guarded)) {
            throw new LostDurableLeaseException("Durable swarm run [{$runId}] no longer owns the execution lease.");
        }
    }

    /**
     * Unlike guardedUpdate(), a 0 here is always read as a lost lease, with no
     * stillHoldsLease() re-check. Every branch write in this file except
     * markBranchRunning() clears execution_token, so it always changes the row.
     * markBranchRunning() changes the row only when status or started_at differs
     * from what is stored; a second call on the same lease within the same second
     * would change nothing and be refused here on MySQL. Its once-per-lease use is
     * the caller's: see DurableBranchAdvancer
     * (src/Runners/Durable/DurableBranchAdvancer.php). A branch write that can be a
     * no-op needs the stillHoldsLease() re-check.
     *
     * @param  array<string, mixed>  $values
     */
    protected function guardedBranchUpdate(string $runId, string $branchId, string $executionToken, array $values): void
    {
        $now = Carbon::now('UTC');
        $values['updated_at'] = $now;

        $updated = $this->branchTable()
            ->where('run_id', $runId)
            ->where('branch_id', $branchId)
            ->where('execution_token', $executionToken)
            ->whereNotNull('leased_until')
            ->where('leased_until', '>=', $now)
            ->update($values);

        if ($updated === 0) {
            throw new LostDurableLeaseException("Durable branch [{$branchId}] for run [{$runId}] no longer owns the execution lease.");
        }
    }

    /**
     * Lock the run row and return its status, cursor and wait generation, or null when gone.
     * On Postgres the lock is FOR NO KEY UPDATE, the lock an UPDATE of the row takes
     * anyway, so other transactions' foreign-key checks against the run (a retry's outbox
     * insert, a signal row, a new wait) are not blocked by it; FOR UPDATE elsewhere. No
     * branch row is locked with it: a branch worker can hold one while it waits on this
     * run row.
     *
     * On MySQL, FOR UPDATE does block those foreign-key checks, and waitForBranches() takes
     * it as its first statement, so for the length of one fan-out an insert that refers to
     * that run waits. It is one run's rows for one short transaction, and it is what keeps
     * the fan-out and the wait closers in one lock order.
     */
    protected function lockRunRow(string $runId): ?object
    {
        $runQuery = $this->table()->where('run_id', $runId);

        /** @var object|null $run */
        $run = ($this->connection->getDriverName() === 'pgsql'
            ? $runQuery->lock('for no key update')
            : $runQuery->lockForUpdate())->first(['status', 'current_node_id', 'current_step_index', 'next_step_index', 'route_cursor', 'wait_generation', 'open_wait_count', 'next_retry_at', 'coordination_profile']);

        return $run;
    }

    /**
     * Take the run row, then remove the waits this transaction just closed from the run's
     * open-wait count. Called after the closer's own wait UPDATE (wait row, then run row:
     * the lock order every closer keeps) and before syncRunWaitSummary(), which reads the
     * count from the locked row. $moved is false when the close may have left its waits
     * open: the run's count is then set to NULL and the run is decided from its wait rows,
     * as before the count existed.
     */
    protected function accountClosedWaits(string $runId, int $closed, bool $moved = true): void
    {
        $this->lockRunRow($runId);

        if ($moved) {
            $this->decrementOpenWaitCount($runId, $closed);

            return;
        }

        $this->table()->where('run_id', $runId)->update(['open_wait_count' => null]);
    }

    /**
     * Subtract $closed from the run's open-wait count. The caller holds the run row. A
     * count that would go below zero is not trusted any more and becomes NULL.
     */
    protected function decrementOpenWaitCount(string $runId, int $closed): void
    {
        $counted = $this->table()->where('run_id', $runId)->whereNotNull('open_wait_count');

        if ((clone $counted)->where('open_wait_count', '>=', $closed)->decrement('open_wait_count', $closed) === 0) {
            $counted->update(['open_wait_count' => null]);
        }
    }

    protected function syncRunWaitSummary(string $runId, Carbon $timestamp): void
    {
        // Closers have written their wait row before locking the run, and have already
        // taken the run row once to account for it (accountClosedWaits(), or acceptSignal()'s
        // own lock): the lock here is taken again on a row the closer holds. createWait
        // already holds the run before inserting. A fan-out (waitForBranches) takes the run row as its
        // first statement and holds it until it commits, so this waits for one in flight,
        // and the locked row read here is current on every engine.
        // No closer the package runs makes an ordinary read in its transaction before it
        // holds the run row: the timeout and child closers reach this point first, and a
        // signal's acceptance (acceptSignal) has already locked the run row before it
        // reads its idempotency key. So in those the branch read below sees such a
        // fan-out committed — under Postgres each statement takes a fresh snapshot, under
        // MySQL's REPEATABLE READ the snapshot is taken at the first ordinary read, after
        // the lock. An application transaction that read before it closed the wait keeps
        // its older MySQL snapshot, and the branch read can then miss a fan-out that
        // committed since: lockedRunRowIsAtFanOut() decides from the locked row for it.
        $run = $this->lockRunRow($runId);

        $latestOpenWait = $this->latestOpenWait($runId);

        if ($latestOpenWait === null) {
            // The scan found no open wait, but it reads this transaction's snapshot: an
            // application transaction that read before it closed the wait keeps its
            // older MySQL snapshot, and a wait created and committed since is not in it.
            // createWait() advances wait_generation and stamps the new wait with it, in
            // one transaction under the run lock, so the run has exactly
            // wait_generation stamped waits. Fewer of them visible here means one is
            // hidden, perhaps still open: refuse, writing nothing, so the caller retries
            // from a fresh transaction. The count reads the wait rows, not the run row,
            // which this transaction may already have written and then sees current.
            // Postgres reads each statement fresh and SQLite's writers serialize, so
            // there every stamped wait is visible.
            if (in_array($run->status ?? null, ['paused', 'waiting'], true)
                && ($visible = $this->visibleCreatedWaitCount($runId)) < (int) $run->wait_generation) {
                throw new DurableWaitSetChangedException("Durable run [{$runId}] was not moved: this transaction sees {$visible} of the {$run->wait_generation} waits created on it, so a wait created since it first read may still be open. Retry from a fresh transaction.");
            }

            $this->releaseAfterLastWaitClosed($runId, $run, $timestamp);

            return;
        }

        // The scan reads this transaction's snapshot, so it can still show a wait that a
        // transaction committed since has closed: under MySQL's REPEATABLE READ an
        // application transaction that read before it closed its own wait keeps that older
        // view (#656). The run's open-wait count is read from the locked run row, which is
        // current: createWait() adds to it and every closer subtracts what it closed, each
        // under this lock. A count of zero means every wait the scan shows open is a stale
        // view of a closed one, so the run moves on exactly as when the scan is empty. A
        // NULL count (not counted) leaves the decision to the scan.
        if (($run->open_wait_count ?? null) !== null && (int) $run->open_wait_count === 0) {
            $this->releaseAfterLastWaitClosed($runId, $run, $timestamp);

            return;
        }

        /** @var object|null $nextTimedWait */
        $nextTimedWait = $this->waitTable()
            ->where('run_id', $runId)
            ->where('status', 'waiting')
            ->whereNotNull('timeout_at')
            ->orderBy('timeout_at')
            ->first();

        // A paused run stays paused while its waits change (a child finishing releases one of
        // several waits): resume() is what returns it to waiting.
        $runQuery = $this->table()
            ->where('run_id', $runId)
            ->whereNull('finished_at');

        // The reads above are not the last word: code in this same transaction (a query
        // listener on one of them, say) can close another wait of the run before this write,
        // and that close's own syncRunWaitSummary() has then decided the run, perhaps
        // releasing it past its last wait (#729). The write checks the run row as it is now,
        // which no other transaction can change while this one holds it: a counted run must
        // still count an open wait, an uncounted one must still have the status it was
        // locked with. When it does not, the nested close's decision stands and nothing is
        // written. Without such a close the row is as locked, and the write is as before.
        // An uncounted run whose status the nested close left as it was (paused, or waiting
        // at a branch boundary) is written as before: its status is unchanged, and only its
        // summary columns may describe a wait that has just closed.
        if ($run !== null && ($run->open_wait_count ?? null) !== null) {
            $runQuery->where('open_wait_count', '>', 0);
        } elseif ($run !== null) {
            $runQuery->where('status', $run->status);
        }

        $runQuery->update([
            'status' => $this->connection->raw("CASE WHEN status = 'paused' THEN status ELSE 'waiting' END"),
            'wait_reason' => $latestOpenWait->reason ?? null,
            'waiting_since' => $latestOpenWait->created_at,
            'wait_timeout_at' => $nextTimedWait->timeout_at ?? null,
            'updated_at' => $timestamp,
        ]);
    }

    /**
     * The run's most recent open wait, by an ordinary read in the caller's transaction:
     * the scan syncRunWaitSummary() decides from and describes the run with.
     */
    protected function latestOpenWait(string $runId): ?object
    {
        /** @var object|null $wait */
        $wait = $this->waitTable()
            ->where('run_id', $runId)
            ->where('status', 'waiting')
            ->orderByDesc('id')
            ->first();

        return $wait;
    }

    /**
     * The run's last open wait has closed (its fence, where it applies, already passed):
     * a paused run keeps its pause with the wait summary cleared, a run at a branch
     * boundary stays waiting for its join, and a waiting run goes pending. A retry the
     * wait held (#653) that is due goes pending with its next_retry_at cleared; one not
     * yet due keeps next_retry_at. The caller holds the run row.
     */
    private function releaseAfterLastWaitClosed(string $runId, ?object $run, Carbon $timestamp): void
    {
        if (($run->status ?? null) === 'paused') {
            // A paused run stays paused when its last wait closes (a signal accepted
            // or a child finished during the pause): resume() moves it. The summary of
            // the closed wait is cleared so the run no longer describes it.
            $this->table()
                ->where('run_id', $runId)
                ->where('status', 'paused')
                ->whereNull('finished_at')
                ->update([
                    'wait_reason' => null,
                    'waiting_since' => null,
                    'wait_timeout_at' => null,
                    'updated_at' => $timestamp,
                ]);

            return;
        }

        // A run at a branch boundary stays waiting when its last wait closes: it is
        // still waiting on its branches, and its join is released through
        // releaseWaitingRunForJoin() — by the last branch to finish, or by the closer
        // once it has committed — never by the wait closing on its own. This is the
        // row shape waitForBranches() leaves: it never writes the wait columns. A
        // fan-out not yet committed is not seen here; the run goes pending and the
        // fan-out's own commit sets it back to waiting at its new node.
        if (($run->status ?? null) !== 'waiting') {
            return;
        }

        $atBranchBoundary = $this->lockedRunIsAtBranchBoundary($runId, $run);

        $released = $this->table()
            ->where('run_id', $runId)
            ->where('status', 'waiting')
            ->whereNull('finished_at')
            ->update([
                'status' => $atBranchBoundary ? 'waiting' : 'pending',
                'wait_reason' => null,
                'waiting_since' => null,
                'wait_timeout_at' => null,
                'updated_at' => $timestamp,
            ]);

        if ($released === 1 && ! $atBranchBoundary && ($run->next_retry_at ?? null) !== null) {
            // A retry held by this wait (#653, scheduleRetry()) that is due by now is
            // released with its deadline marker cleared; one still ahead keeps it, for
            // dueRetries(). The time is read here, under the run lock, so a retry committed
            // while this close waited for the lock is judged at the moment it is released.
            // A caller tells the two apart from the released row's next_retry_at alone. The
            // release is stamped with that same time: recovery's stale-run selector reads
            // updated_at, and the closer's earlier timestamp would make a run it is about to
            // dispatch look stale already (a run that keeps its deadline is not selected
            // there).
            $now = Carbon::now('UTC');
            $this->table()
                ->where('run_id', $runId)
                ->where('status', 'pending')
                ->where('next_retry_at', '<=', $now)
                ->update(['next_retry_at' => null, 'updated_at' => $now]);
        }
    }

    /**
     * The run's waits stamped with the generation that created them, by an ordinary
     * read in the caller's transaction (see syncRunWaitSummary()). Waits created before
     * the stamp existed are NULL and not counted.
     */
    protected function visibleCreatedWaitCount(string $runId): int
    {
        return $this->waitTable()
            ->where('run_id', $runId)
            ->whereNotNull('creation_generation')
            ->count();
    }

    /**
     * Observe before the wait scan without retaining a shared run lock. A creator
     * holds the run lock through its insert, so a missed creation is committed
     * when our locked run read returns. An older application snapshot can only
     * make the generation fence conservative.
     */
    protected function observeWaitGeneration(string $runId): string
    {
        $query = $this->table()->where('run_id', $runId);
        if ($this->connection->getDriverName() === 'sqlsrv') {
            // Avoid retaining a shared run lock before taking the wait locks.
            $query->lock('with (readcommitted)');
        }

        return (string) $query->value('wait_generation');
    }

    private function lockedRunIsAtBranchBoundary(string $runId, object $run): bool
    {
        $nodeId = is_string($run->current_node_id ?? null) ? $run->current_node_id : null;

        return $nodeId !== null && ($this->branchTable()
            ->where('run_id', $runId)
            ->where('parent_node_id', $nodeId)
            ->exists() || $this->lockedRunRowIsAtFanOut($run));
    }

    /**
     * Whether the locked run row is the row a fan-out wrote, with no step run and no
     * lease node written over it since — so the run is at a branch boundary even when
     * this transaction's snapshot is too old to see the branch rows (#617).
     *
     * waitForBranches() clears the step index and pins its parent node, with a next
     * index past zero; markRunning() sets the step index again when the next step
     * starts. In between, a lease taken without markRunning() rewrites the node
     * (acquireLease() records the node of the next step, from nodeIdForRun()). Those
     * are the lease a `fail_run` failure takes to fail the parent, and the
     * queued-hierarchical coordination leases. On a run with a route cursor that node
     * is the cursor's, which is still the boundary's own (the cursor moves only in a
     * step markRunning() started, or in the next fan-out), so nothing changes. On a
     * run without one it is nodeIdForRun()'s `step:<next>`, where no branch rows are:
     * that row is not a fan-out's, and such a run goes on to `pending` as it always
     * has. A wrong yes here would leave a run waiting with nothing to release it, so
     * a change to what those writers leave on the row must be made here too.
     *
     * createWait() reads the same columns for a different question (has the join been
     * released) and is deliberately not shared with this.
     * restoreStrandedQueuedHierarchicalJoin() also writes this row shape, for a run
     * whose branch rows at its node it has just checked.
     */
    private function lockedRunRowIsAtFanOut(object $run): bool
    {
        if ($run->current_step_index !== null
            || ! is_string($run->current_node_id ?? null)
            || (int) $run->next_step_index <= 0) {
            return false;
        }

        $cursor = $this->decodeJson(is_string($run->route_cursor ?? null) ? $run->route_cursor : null, null);

        if (is_array($cursor) && is_string($cursor['current_node_id'] ?? null)) {
            return true;
        }

        // nodeIdForRun()'s node for a step of a run with no route cursor.
        return $run->current_node_id !== 'step:'.(int) $run->next_step_index;
    }

    /**
     * @param  array<int, array<string, mixed>>  $branches
     */
    protected function insertBranchRows(string $runId, array $branches, Carbon $timestamp, ?Carbon $expiresAt): void
    {
        $rows = [];

        foreach ($branches as $branch) {
            $rows[] = [
                'run_id' => $runId,
                'branch_id' => $branch['branch_id'],
                'step_index' => $branch['step_index'],
                'node_id' => $branch['node_id'] ?? null,
                'agent_class' => $branch['agent_class'],
                'parent_node_id' => $branch['parent_node_id'] ?? null,
                'status' => 'pending',
                'input' => $this->cipher->seal((string) $branch['input']),
                'output' => null,
                'usage' => null,
                'metadata' => $this->encodeJson($branch['metadata'] ?? []),
                'failure' => null,
                'duration_ms' => null,
                'execution_token' => null,
                'lease_acquired_at' => null,
                'leased_until' => null,
                'attempts' => 0,
                'queue_connection' => $branch['queue_connection'] ?? null,
                'queue_name' => $branch['queue_name'] ?? null,
                'started_at' => null,
                'finished_at' => null,
                'expires_at' => $expiresAt,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ];
        }

        $this->branchTable()->upsert(
            $rows,
            ['run_id', 'branch_id'],
            ['status', 'input', 'metadata', 'queue_connection', 'queue_name', 'expires_at', 'updated_at'],
        );
    }

    /**
     * @param  array{message?: string, class: class-string<\Throwable>, timed_out?: bool, child_run_id?: string, child_swarm_class?: string}|null  $failure  `message` is omitted when the capture policy Skips failures.
     */
    protected function markTerminal(string $runId, string $executionToken, string $status, ?array $failure = null): void
    {
        $this->connection->transaction(function () use ($runId, $executionToken, $status, $failure): void {
            $run = $this->find($runId);
            $now = Carbon::now('UTC');
            $nodeId = $run !== null ? $this->nodeIdForRun($run, (int) ($run['current_step_index'] ?? $run['next_step_index'] ?? 0)) : null;
            $routePlanProjection = $this->terminalRoutePlanProjection($run);

            $values = [
                'status' => $status,
                'execution_token' => null,
                'leased_until' => null,
                'finished_at' => $now,
            ];

            if ($status === 'cancelled') {
                $values['cancelled_at'] = $now;
            }

            if ($status === 'failed' && ($failure['timed_out'] ?? false) === true) {
                $values['timed_out_at'] = $now;
            }

            if ($nodeId !== null) {
                if ($status === 'completed') {
                    $values['completed_node_ids'] = $this->encodeJson($this->completedNodeIdsWith($run, $nodeId));
                }
            }

            $this->guardedUpdate($runId, $executionToken, $values);

            $this->upsertRunState($runId, [
                'route_plan' => $routePlanProjection,
                'route_plan_projected' => $routePlanProjection !== null,
                'failure' => $failure,
            ]);

            if ($nodeId !== null) {
                $merged = $this->mergeNodeState($runId, $nodeId, [
                    'status' => $status,
                    'finished_at' => $now->toJSON(),
                    'failure' => $failure,
                ], $run);
                $this->persistMergedNodeState($runId, $nodeId, $merged);
            }

            if (in_array($status, ['failed', 'cancelled'], true)) {
                $this->cancelBranches($runId);
            }

            $this->nodeOutputTable()->where('run_id', $runId)->delete();
        });
    }

    /**
     * @param  array<string, mixed>|null  $run
     * @return array<string, mixed>|null
     */
    protected function terminalRoutePlanProjection(?array $run): ?array
    {
        $plan = $run['route_plan'] ?? null;

        if (! is_array($plan)) {
            return null;
        }

        $nodes = $plan['nodes'] ?? null;

        if (! is_array($nodes)) {
            return [
                'start_at' => $plan['start_at'] ?? null,
                'nodes' => [],
            ];
        }

        $projectedNodes = [];

        foreach ($nodes as $nodeId => $node) {
            if (! is_string($nodeId) || ! is_array($node)) {
                continue;
            }

            $type = $node['type'] ?? null;

            if (! is_string($type)) {
                continue;
            }

            $payload = ['type' => $type];

            if ($type === 'worker') {
                $payload = array_merge($payload, array_filter([
                    'agent' => $node['agent'] ?? null,
                    'with_outputs' => $node['with_outputs'] ?? null,
                    'next' => $node['next'] ?? null,
                ], static fn (mixed $value): bool => $value !== null && $value !== []));
            } elseif ($type === 'parallel') {
                $payload = array_merge($payload, array_filter([
                    'branches' => $node['branches'] ?? null,
                    'next' => $node['next'] ?? null,
                ], static fn (mixed $value): bool => $value !== null && $value !== []));
            } elseif ($type === 'finish') {
                $payload = array_merge($payload, array_filter([
                    'output_from' => $node['output_from'] ?? null,
                ], static fn (mixed $value): bool => $value !== null && $value !== []));
            }

            $projectedNodes[$nodeId] = $payload;
        }

        return [
            'start_at' => $plan['start_at'] ?? null,
            'nodes' => $projectedNodes,
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    protected function recordNodeState(string $runId, string $executionToken, int $stepIndex, array $state): void
    {
        $run = $this->find($runId);

        if ($run === null) {
            return;
        }

        $nodeId = $this->nodeIdForRun($run, $stepIndex);
        $this->connection->transaction(function () use ($runId, $executionToken, $nodeId, $stepIndex, $state, $run): void {
            $this->guardedUpdate($runId, $executionToken, [
                'current_node_id' => $nodeId,
            ]);
            $merged = $this->mergeNodeState($runId, $nodeId, array_merge([
                'step_index' => $stepIndex,
            ], $state), $run);
            $this->persistMergedNodeState($runId, $nodeId, $merged);
        });
    }

    protected function currentNodeIdFor(string $runId, int $stepIndex): string
    {
        return $this->nodeIdForRun($this->find($runId), $stepIndex);
    }

    /**
     * The node a step runs at, and so the node a lease records on the run row.
     * lockedRunRowIsAtFanOut() tells a lease's node from a fan-out's by this rule.
     *
     * @param  array<string, mixed>|null  $run
     */
    protected function nodeIdForRun(?array $run, int $stepIndex): string
    {
        if ($stepIndex === 0 && ($run['topology'] ?? null) === 'hierarchical') {
            return 'coordinator';
        }

        $cursor = $run['route_cursor'] ?? null;

        if (is_array($cursor) && is_string($cursor['current_node_id'] ?? null)) {
            return $cursor['current_node_id'];
        }

        return 'step:'.$stepIndex;
    }

    /**
     * @param  array<string, mixed>|null  $run
     * @return array<int, string>
     */
    protected function completedNodeIdsWith(?array $run, string $nodeId): array
    {
        $completed = is_array($run['completed_node_ids'] ?? null) ? $run['completed_node_ids'] : [];
        $completed[] = $nodeId;

        return collect($completed)
            ->filter(static fn (mixed $value): bool => is_string($value))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>|null  $run
     * @return array<string, mixed>
     */
    protected function mergeNodeState(string $runId, string $nodeId, array $state, ?array $run = null): array
    {
        if ($run !== null) {
            $states = is_array($run['node_states'] ?? null) ? $run['node_states'] : [];
            $existing = is_array($states[$nodeId] ?? null) ? $states[$nodeId] : [];
        } else {
            $existing = $this->nodeStateFor($runId, $nodeId);
        }

        return array_filter(array_merge($existing, ['node_id' => $nodeId], $state), static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    protected function nodeStateFor(string $runId, string $nodeId): array
    {
        /** @var object|null $row */
        $row = $this->nodeStateTable()->where('run_id', $runId)->where('node_id', $nodeId)->first();

        if ($row === null) {
            return [];
        }

        return $this->decodeJson($row->state ?? null, []);
    }

    /**
     * @param  array<string, mixed>  $mergedState
     */
    protected function persistMergedNodeState(string $runId, string $nodeId, array $mergedState): void
    {
        $timestamp = Carbon::now('UTC');
        $this->nodeStateTable()->upsert(
            [
                [
                    'run_id' => $runId,
                    'node_id' => $nodeId,
                    'state' => $this->encodeJson($mergedState),
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ],
            ],
            ['run_id', 'node_id'],
            ['state', 'updated_at'],
        );
    }

    protected function runStateRow(string $runId): ?object
    {
        /** @var object|null $row */
        $row = $this->runStateTable()->where('run_id', $runId)->first();

        return $row;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    protected function loadNodeStatesMap(string $runId): array
    {
        return $this->nodeStateTable()
            ->where('run_id', $runId)
            ->orderBy('id')
            ->get()
            ->mapWithKeys(function (object $row): array {
                $decoded = $this->decodeJson($row->state ?? null, []);

                return [(string) $row->node_id => is_array($decoded) ? $decoded : []];
            })
            ->all();
    }

    /**
     * Read-modify-write the run_state side-table row: read the current row,
     * overlay the patched fields in PHP, write the whole row back.
     *
     * This is a deliberately *unguarded* read-merge-write — no lockForUpdate()
     * and no surrounding transaction here — and that is safe because every
     * caller is already serialized on the *main* swarm_durable_runs row before
     * it reaches this method, so two writers can never both have an in-flight
     * read-merge-write against the same run_state row:
     *
     *   - The advance callers (waitForBranches(), checkpointHierarchicalStep(),
     *     scheduleRetry(), and the markTerminal() family — markFailed() /
     *     markCompleted() / markCancelled()) each run inside a
     *     connection->transaction() paired with guardedUpdate(), which requires
     *     the live execution lease. acquireLease() is an atomic conditional
     *     UPDATE, so only one execution_token is ever valid for a run at a time
     *     — two advancers are mutually excluded on the main row and so on
     *     run_state too.
     *   - cancel() is the only caller NOT gated by the execution_token. But it
     *     flips status pending|paused|waiting -> cancelled and nulls the lease
     *     under the main-row write lock: a racing advancer's guardedUpdate then
     *     matches 0 rows -> LostDurableLeaseException -> its transaction (and its
     *     run_state upsert) rolls back; and an advancer that already reached a
     *     terminal status makes cancel()'s whereIn[pending,paused,waiting] guard
     *     a no-op that never reaches this method. Either way the two never both
     *     commit.
     *   - create() runs exactly once at run creation; the unique run_id insert
     *     means there is no prior run_state row to lose.
     *
     * The READ COMMITTED lost-update window between the first() read and the
     * updateOrInsert() write is therefore never *opened*: the two callers can
     * never both pass their main-row guard concurrently. This was investigated,
     * not assumed — tests/ProcessConcurrency/DurableRunStateConcurrencyTest.php
     * (#273) drove 360 cancel-vs-advance and 360 lease-expiry races against real
     * MySQL 8 and PostgreSQL 17 and observed zero torn run_state rows.
     *
     * INVARIANT FOR FUTURE CHANGES: if you add a caller that writes run_state
     * WITHOUT first taking the main-row lease/status guard, this serialization
     * no longer holds — wrap this read-merge-write in connection->transaction()
     * + lockForUpdate() on the run_state row before doing so.
     *
     * @param  array{
     *     route_plan?: mixed,
     *     failure?: mixed,
     *     retry_policy?: mixed,
     *     route_plan_projected?: bool
     * }  $patch
     */
    protected function upsertRunState(string $runId, array $patch): void
    {
        $timestamp = Carbon::now('UTC');
        /** @var object|null $existing */
        $existing = $this->runStateTable()->where('run_id', $runId)->first();

        $routePlan = $existing !== null ? $this->decodeJson($existing->route_plan ?? null, null) : null;
        $failure = $existing !== null ? $this->decodeJson($existing->failure ?? null, null) : null;
        $retryPolicy = $existing !== null ? $this->decodeJson($existing->retry_policy ?? null, null) : null;
        $projected = $existing !== null && (bool) ($existing->route_plan_projected ?? false);

        if (array_key_exists('route_plan', $patch)) {
            $routePlan = $patch['route_plan'];
        }
        if (array_key_exists('failure', $patch)) {
            $failure = $patch['failure'];
        }
        if (array_key_exists('retry_policy', $patch)) {
            $retryPolicy = $patch['retry_policy'];
        }
        if (array_key_exists('route_plan_projected', $patch)) {
            $projected = (bool) $patch['route_plan_projected'];
        }

        $this->runStateTable()->updateOrInsert(
            ['run_id' => $runId],
            [
                'route_plan' => $routePlan === null ? null : $this->encodeJson($routePlan),
                'failure' => $failure === null ? null : $this->encodeJson($failure),
                'retry_policy' => $retryPolicy === null ? null : $this->encodeJson($retryPolicy),
                'route_plan_projected' => $projected,
                'created_at' => $existing !== null ? $existing->created_at : $timestamp,
                'updated_at' => $timestamp,
            ],
        );
    }

    protected function nodeStateTable(): Builder
    {
        return $this->connection->table((string) $this->config->get('swarm.tables.durable_node_states', 'swarm_durable_node_states'));
    }

    protected function runStateTable(): Builder
    {
        return $this->connection->table((string) $this->config->get('swarm.tables.durable_run_state', 'swarm_durable_run_state'));
    }

    protected function table(): Builder
    {
        return $this->connection->table((string) $this->config->get('swarm.tables.durable', 'swarm_durable_runs'));
    }

    protected function contextTable(): Builder
    {
        return $this->connection->table((string) $this->config->get('swarm.tables.contexts', 'swarm_contexts'));
    }

    /**
     * The run's context metadata, with a locking read, and the text the database returned,
     * which writeStepContext() lands under. Read through the bound context store's
     * findMetadataForWrite() when it is a DatabaseContextStore on this connection, so a
     * subclass's findMetadataForUpdate() applies here as it does to the other durable
     * writers (#733); otherwise decoded as DatabaseContextStore::findMetadataForUpdate()
     * decodes it (plain JSON).
     *
     * @return array{metadata: array<string, mixed>, metadata_text: string}|null null when the run has no context row
     */
    protected function lockedContextMetadata(string $runId): ?array
    {
        $store = $this->boundDatabaseContextStore();

        if ($store !== null) {
            return $store->findMetadataForWrite($runId);
        }

        $current = $this->contextTable()->where('run_id', $runId)->lockForUpdate()->first(['metadata']);

        if ($current === null) {
            return null;
        }

        $metadata = $this->decodeJson($current->metadata, []);

        return ['metadata' => is_array($metadata) ? $metadata : [], 'metadata_text' => (string) $current->metadata];
    }

    /**
     * The bound context store, when it is a DatabaseContextStore writing through this
     * store's connection; resolved on each call, as the binding may change after this
     * store was built.
     */
    private function boundDatabaseContextStore(): ?DatabaseContextStore
    {
        $container = Container::getInstance();

        return $container->bound(ContextStore::class) ? $this->databaseContextStoreOnThisConnection($container->make(ContextStore::class)) : null;
    }

    private function databaseContextStoreOnThisConnection(ContextStore $store): ?DatabaseContextStore
    {
        return $store instanceof DatabaseContextStore && $store->connection() === $this->connection ? $store : null;
    }

    /**
     * Write a step's context row (#733). With $metadataText, the text a locking read of the
     * row returned, the row is updated only while its metadata is still that text; if another
     * write of the run ran inside this transaction since (a query listener or a hook that
     * closed a wait), the row is read again, its closer keys are merged into $context, and
     * $context is written over it (Support\DurableContextWrite). With no row read, the row is
     * inserted, as before.
     */
    protected function writeStepContext(string $runId, RunContext $context, ?string $metadataText, DateTimeInterface $timestamp, DateTimeInterface $expiresAt): void
    {
        $row = function () use ($context, $timestamp, $expiresAt): array {
            $contextPayload = $context->toArray();

            return $this->contextRowWithNativeInputReference([
                'run_id' => $contextPayload['run_id'],
                'input' => $this->cipher->seal($contextPayload['input']),
                'data' => $this->encodeJson($contextPayload['data']),
                'metadata' => $this->encodeJson($contextPayload['metadata']),
                'artifacts' => $this->encodeJson($contextPayload['artifacts']),
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
                'expires_at' => $expiresAt,
            ], $contextPayload);
        };

        if ($metadataText === null) {
            $contextRow = $row();
            $this->contextTable()->upsert(
                [$contextRow],
                ['run_id'],
                $this->contextUpdateColumns(array_key_exists('native_input_ref', $contextRow)),
            );

            return;
        }

        DurableContextWrite::write(
            $this->connection,
            $runId,
            $metadataText,
            $context->metadata,
            function (string $expected) use ($runId, $row): int {
                $contextRow = $row();
                $values = array_intersect_key($contextRow, array_flip($this->contextUpdateColumns(array_key_exists('native_input_ref', $contextRow))));

                return $this->whereContextMetadataIs($this->contextTable()->where('run_id', $runId), $expected)->update($values);
            },
            fn (): ?array => $this->lockedContextMetadata($runId),
            static function (array $current) use ($context): array {
                DurableCloserOutcomes::mergeInto($context, $current['metadata']);

                return $context->metadata;
            },
        );
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $contextPayload
     * @return array<string, mixed>
     */
    protected function contextRowWithNativeInputReference(array $row, array $contextPayload): array
    {
        if (isset($contextPayload['native_input_ref'])) {
            if (! $this->contextHasNativeInputReferenceColumn()) {
                throw new SwarmException('Native input persistence requires the [native_input_ref] context column. Run migrations before enabling native inputs.');
            }

            $row['native_input_ref'] = $contextPayload['native_input_ref'];
        }

        return $row;
    }

    /** @return list<string> */
    protected function contextUpdateColumns(bool $withNativeInputReference): array
    {
        $columns = ['input', 'data', 'metadata', 'artifacts', 'updated_at', 'expires_at'];

        if ($withNativeInputReference) {
            $columns[] = 'native_input_ref';
        }

        return $columns;
    }

    protected function contextHasNativeInputReferenceColumn(): bool
    {
        return $this->connection->getSchemaBuilder()->hasColumn(
            (string) $this->config->get('swarm.tables.contexts', 'swarm_contexts'),
            'native_input_ref',
        );
    }

    protected function nodeOutputTable(): Builder
    {
        return $this->connection->table((string) $this->config->get('swarm.tables.durable_node_outputs', 'swarm_durable_node_outputs'));
    }

    protected function branchTable(): Builder
    {
        return $this->connection->table((string) $this->config->get('swarm.tables.durable_branches', 'swarm_durable_branches'));
    }

    /**
     * @param  array<string, mixed>  $run
     */
    protected function branchesAreTerminalForWaitingRun(array $run): bool
    {
        $parentNodeId = $run['current_node_id'] ?? null;

        if (! is_string($parentNodeId)) {
            return false;
        }

        $branches = $this->branchesFor((string) $run['run_id'], $parentNodeId);

        if ($branches === []) {
            return false;
        }

        foreach ($branches as $branch) {
            if (! in_array($branch['status'] ?? null, ['completed', 'failed', 'cancelled'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Decrypt an operational durable-resume value strictly, failing loud on a
     * wrong/rotated APP_KEY. Unlike the streaming twin (#202), the durable runtime
     * cannot cheaply re-execute a completed node mid-resume, so an undecryptable
     * operational read throws a clear {@see SwarmException} — the durable job fails
     * visibly and is re-dispatchable by the operator — instead of silently feeding
     * null/ciphertext into the resume.
     */
    private function openStrictOrFail(?string $value, string $field, string $runId, string $ref): ?string
    {
        try {
            return $this->cipher->openStrict($value);
        } catch (DecryptException $e) {
            throw new SwarmException(
                "Cannot decrypt durable {$field} for run [{$runId}] {$ref}; verify APP_KEY matches the key used to encrypt stored rows.",
                previous: $e,
            );
        }
    }

    /**
     * Decrypt a child run's context payload. On the operational ($strict) path the
     * top-level resume input decrypts-or-throws (wrapped as {@see SwarmException});
     * the inspection path keeps the policy-aware read.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function openChildContextOrFail(array $payload, bool $strict, string $childRunId): array
    {
        if (! $strict) {
            return $this->cipher->openContextTopLevelInput($payload);
        }

        try {
            return $this->cipher->openContextTopLevelInputStrict($payload);
        } catch (DecryptException $e) {
            throw new SwarmException(
                "Cannot decrypt durable child context input for run [{$childRunId}]; verify APP_KEY matches the key used to encrypt stored rows.",
                previous: $e,
            );
        }
    }

    /**
     * Policy-aware, per-row-degrading display twin of {@see mapBranch()}. Carries
     * the same non-sealed fields, but `input`/`output` decrypt via
     * {@see SwarmPersistenceCipher::openForDisplay()} and each gains an
     * `*_available` flag so a consumer can render "unavailable" for a row that
     * failed to decrypt without losing the rest of the batch.
     *
     * @return array<string, mixed>
     */
    protected function mapBranchForDisplay(object $record): array
    {
        $branch = $this->mapBranchBaseFields($record);

        [$input, $inputAvailable] = $this->cipher->openForDisplay($record->input === null ? null : (string) $record->input);
        [$output, $outputAvailable] = $this->cipher->openForDisplay($record->output === null ? null : (string) $record->output);

        $branch['input'] = $input;
        $branch['input_available'] = $inputAvailable;
        $branch['output'] = $output;
        $branch['output_available'] = $outputAvailable;

        return $branch;
    }

    /**
     * The non-sealed branch fields shared by {@see mapBranch()} and
     * {@see mapBranchForDisplay()} — everything except `input`/`output`.
     *
     * @return array<string, mixed>
     */
    private function mapBranchBaseFields(object $record): array
    {
        $native = $this->nativeResults->decode(
            $record->native_result ?? null,
            is_string($record->native_result_status ?? null) ? $record->native_result_status : null,
        );

        return [
            'citation_evidence' => $this->citations->decode($record->citation_evidence ?? null)->toArray(),
            'native_result_status' => $native->status,
            'native_result' => $native->toArray(),
            'run_id' => $record->run_id,
            'branch_id' => $record->branch_id,
            'step_index' => (int) $record->step_index,
            'node_id' => $record->node_id,
            'agent_class' => $record->agent_class,
            'parent_node_id' => $record->parent_node_id,
            'status' => $record->status,
            'usage' => $this->decodeJson($record->usage ?? null, []),
            'metadata' => $this->decodeJson($record->metadata ?? null, []),
            'failure' => $this->decodeJson($record->failure ?? null, null),
            'duration_ms' => $record->duration_ms !== null ? (int) $record->duration_ms : null,
            'execution_token' => $record->execution_token,
            'lease_acquired_at' => $record->lease_acquired_at ?? null,
            'leased_until' => $record->leased_until ?? null,
            'attempts' => (int) ($record->attempts ?? 0),
            'queue_connection' => $record->queue_connection,
            'queue_name' => $record->queue_name,
            'started_at' => $record->started_at ?? null,
            'finished_at' => $record->finished_at ?? null,
            'last_progress_at' => $record->last_progress_at ?? null,
            'retry_policy' => $this->decodeJson($record->retry_policy ?? null, null),
            'retry_attempt' => (int) ($record->retry_attempt ?? 0),
            'next_retry_at' => $record->next_retry_at ?? null,
            'expires_at' => $record->expires_at ?? null,
            'created_at' => $record->created_at,
            'updated_at' => $record->updated_at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function mapBranch(object $record, bool $strict = true): array
    {
        $branch = $this->mapBranchBaseFields($record);

        // Branch input + output are operational resume state: the input is the
        // re-dispatch prompt and the output is folded into the parallel-join
        // prompt. On the operational ($strict) path they must decrypt-or-throw
        // so a wrong/rotated APP_KEY fails the resume loudly (#212) rather than
        // feeding null/ciphertext downstream; the inspection path keeps open().
        $branch['input'] = $strict
            ? $this->openStrictOrFail((string) $record->input, 'branch input', (string) $record->run_id, "branch [{$record->branch_id}]")
            : $this->cipher->open((string) $record->input);
        $branch['output'] = $record->output === null
            ? null
            : ($strict
                ? $this->openStrictOrFail((string) $record->output, 'branch output', (string) $record->run_id, "branch [{$record->branch_id}]")
                : $this->cipher->open((string) $record->output));

        return $branch;
    }

    /**
     * @param  array<string, mixed>  $labels
     * @return array<string, bool|int|float|string|null>
     */
    protected function normalizeLabels(array $labels): array
    {
        $normalized = [];

        foreach ($labels as $key => $value) {
            if (! is_string($key) || $key === '') {
                throw new SwarmException('Durable run labels must use non-empty string keys.');
            }

            if (! is_bool($value) && ! is_int($value) && ! is_float($value) && ! is_string($value) && $value !== null) {
                throw new SwarmException("Durable run label [{$key}] must be a scalar or null.");
            }

            $normalized[$key] = $value;
        }

        return $normalized;
    }

    /**
     * @return array<string, mixed>
     */
    protected function mapSignal(object $record): array
    {
        return [
            'id' => (int) $record->id,
            'run_id' => $record->run_id,
            'name' => $record->name,
            'status' => $record->status,
            'payload' => $this->decodeJson($record->payload ?? null, null),
            'idempotency_key' => $record->idempotency_key,
            'consumed_step_index' => $record->consumed_step_index !== null ? (int) $record->consumed_step_index : null,
            'consumed_at' => $record->consumed_at ?? null,
            'created_at' => $record->created_at,
            'updated_at' => $record->updated_at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function mapWait(object $record): array
    {
        return [
            'id' => (int) $record->id,
            'run_id' => $record->run_id,
            'name' => $record->name,
            'status' => $record->status,
            'reason' => $record->reason,
            'timeout_at' => $record->timeout_at ?? null,
            'signal_id' => $record->signal_id !== null ? (int) $record->signal_id : null,
            'outcome' => $this->decodeJson($record->outcome ?? null, null),
            'metadata' => $this->decodeJson($record->metadata ?? null, []),
            'finished_at' => $record->finished_at ?? null,
            'created_at' => $record->created_at,
            'updated_at' => $record->updated_at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function mapProgress(object $record): array
    {
        return [
            'run_id' => $record->run_id,
            'branch_id' => $record->branch_id !== '' ? $record->branch_id : null,
            'step_index' => $record->step_index !== null ? (int) $record->step_index : null,
            'agent_class' => $record->agent_class,
            'progress' => $this->decodeJson($record->progress ?? null, []),
            'last_progress_at' => $record->last_progress_at,
            'created_at' => $record->created_at,
            'updated_at' => $record->updated_at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function mapChildRun(object $record, bool $strict = true): array
    {
        $child = $this->mapChildRunBaseFields($record);

        // context_payload is operational child-resume input (RunContext::fromPayload
        // on re-dispatch), so the operational ($strict) path decrypts-or-throws (#212).
        $child['context_payload'] = $this->openChildContextOrFail(
            $this->decodeJson($record->context_payload ?? null, []),
            $strict,
            (string) $record->child_run_id,
        );
        // Child output is read ONLY by the inspector (evidence) — no operational
        // caller consumes it (the terminal output reaches the parent via the
        // in-flight event argument, not this DB read). So it stays policy-aware on
        // every path; making it strict would add a failure mode with no benefit.
        // This asymmetry with branch output is deliberate — do not "fix" it.
        $child['output'] = $record->output !== null ? $this->cipher->open((string) $record->output) : null;

        return $child;
    }

    /**
     * Policy-aware, per-row-degrading display twin of {@see mapChildRun()}: the
     * nested context input and the child output decrypt via the display helpers
     * ({@see SwarmPersistenceCipher::openContextTopLevelInputForDisplay()} /
     * {@see SwarmPersistenceCipher::openForDisplay()}) and each
     * gains an `*_available` flag, so one undecryptable child never aborts the
     * batch or 500s a display surface (record 632).
     *
     * @return array<string, mixed>
     */
    protected function mapChildRunForDisplay(object $record): array
    {
        $child = $this->mapChildRunBaseFields($record);

        [$context, $contextAvailable] = $this->cipher->openContextTopLevelInputForDisplay(
            $this->decodeJson($record->context_payload ?? null, []),
        );
        [$output, $outputAvailable] = $this->cipher->openForDisplay($record->output === null ? null : (string) $record->output);

        $child['context_payload'] = $context;
        $child['context_available'] = $contextAvailable;
        $child['output'] = $output;
        $child['output_available'] = $outputAvailable;

        return $child;
    }

    /**
     * The non-sealed child-run fields shared by {@see mapChildRun()} and
     * {@see mapChildRunForDisplay()} — everything except `context_payload`/`output`.
     *
     * @return array<string, mixed>
     */
    private function mapChildRunBaseFields(object $record): array
    {
        return [
            'parent_run_id' => $record->parent_run_id,
            'child_run_id' => $record->child_run_id,
            'child_swarm_class' => $record->child_swarm_class,
            'wait_name' => $record->wait_name,
            'status' => $record->status,
            'failure' => $this->decodeJson($record->failure ?? null, null),
            'dispatched_at' => $record->dispatched_at ?? null,
            'terminal_event_dispatched_at' => $record->terminal_event_dispatched_at ?? null,
            'created_at' => $record->created_at,
            'updated_at' => $record->updated_at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function mapWebhookIdempotency(object $record): array
    {
        return [
            'scope' => $record->scope,
            'idempotency_key' => $record->idempotency_key,
            'request_hash' => $record->request_hash,
            'status' => $record->status,
            'run_id' => $record->run_id ?? null,
            'response_payload' => $this->decodeJson($record->response_payload ?? null, null),
            'completed_at' => $record->completed_at ?? null,
            'created_at' => $record->created_at,
            'updated_at' => $record->updated_at,
        ];
    }

    protected function signalTable(): Builder
    {
        return $this->connection->table((string) $this->config->get('swarm.tables.durable_signals', 'swarm_durable_signals'));
    }

    protected function waitTable(): Builder
    {
        return $this->connection->table((string) $this->config->get('swarm.tables.durable_waits', 'swarm_durable_waits'));
    }

    protected function labelTable(): Builder
    {
        return $this->connection->table((string) $this->config->get('swarm.tables.durable_labels', 'swarm_durable_labels'));
    }

    protected function detailTable(): Builder
    {
        return $this->connection->table((string) $this->config->get('swarm.tables.durable_details', 'swarm_durable_details'));
    }

    protected function progressTable(): Builder
    {
        return $this->connection->table((string) $this->config->get('swarm.tables.durable_progress', 'swarm_durable_progress'));
    }

    protected function childRunTable(): Builder
    {
        return $this->connection->table((string) $this->config->get('swarm.tables.durable_child_runs', 'swarm_durable_child_runs'));
    }

    protected function webhookIdempotencyTable(): Builder
    {
        return $this->connection->table((string) $this->config->get('swarm.tables.durable_webhook_idempotency', 'swarm_durable_webhook_idempotency'));
    }
}
