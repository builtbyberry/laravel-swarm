<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Persistence;

use BuiltByBerry\LaravelSwarm\Audit\CaptureDecision;
use BuiltByBerry\LaravelSwarm\Contracts\CallbackDeliveryOutbox;
use BuiltByBerry\LaravelSwarm\Contracts\ChecksCitationStorage;
use BuiltByBerry\LaravelSwarm\Contracts\ChecksNativeStepResultStorage;
use BuiltByBerry\LaravelSwarm\Contracts\ClaimsQueuedRunExecution;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\ReadableRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Contracts\RecordsCitationSteps;
use BuiltByBerry\LaravelSwarm\Contracts\RecordsContextualRunFailure;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Enums\CallbackSlot;
use BuiltByBerry\LaravelSwarm\Enums\CoordinationProfile;
use BuiltByBerry\LaravelSwarm\Exceptions\LostSwarmLeaseException;
use BuiltByBerry\LaravelSwarm\Exceptions\MissingQueueLeaseSchemaException;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Persistence\Concerns\ConfirmsHeldLease;
use BuiltByBerry\LaravelSwarm\Persistence\Concerns\InteractsWithJsonColumns;
use BuiltByBerry\LaravelSwarm\Persistence\Concerns\WritesContextIfMetadataUnchanged;
use BuiltByBerry\LaravelSwarm\Responses\CitationEvidence;
use BuiltByBerry\LaravelSwarm\Responses\CitationEvidenceLimits;
use BuiltByBerry\LaravelSwarm\Responses\NativeStepResult;
use BuiltByBerry\LaravelSwarm\Responses\SwarmResponse;
use BuiltByBerry\LaravelSwarm\Responses\SwarmStep;
use BuiltByBerry\LaravelSwarm\Responses\SwarmTerminalContext;
use BuiltByBerry\LaravelSwarm\Support\DatabaseTtl;
use BuiltByBerry\LaravelSwarm\Support\DurableCloserOutcomes;
use BuiltByBerry\LaravelSwarm\Support\PersistedRunContextMatcher;
use BuiltByBerry\LaravelSwarm\Support\QueuedRunAcquisition;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Support\SwarmCapture;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * @internal
 */
class DatabaseRunHistoryStore implements ChecksCitationStorage, ChecksNativeStepResultStorage, ClaimsQueuedRunExecution, ReadableRunHistoryStore, RecordsCitationSteps, RecordsContextualRunFailure, RunHistoryStore
{
    use ConfirmsHeldLease;
    use InteractsWithJsonColumns;
    use WritesContextIfMetadataUnchanged;

    /**
     * The $leaseSeconds of a syncDurableState() write that leaves the step's lease alone.
     *
     * @internal
     */
    public const KEEP_STEP_LEASE = -1;

    private const NESTED_CLOSE_ROUNDS = 10;

    /** Deeper than anything json_encode() stores at its default depth. */
    private const STORED_JSON_DEPTH = 1024;

    protected CitationEvidenceCodec $citations;

    protected NativeStepResultCodec $nativeResults;

    protected ?CallbackDeliveryOutbox $callbacks;

    public function __construct(
        protected Connection $connection,
        protected ConfigRepository $config,
        protected SwarmCapture $capture,
        protected SwarmPersistenceCipher $cipher,
        ?CitationEvidenceCodec $citations = null,
        ?NativeStepResultCodec $nativeResults = null,
        // Auto-wired by the container; nullable so the store can still be constructed
        // by hand (e.g. in a focused unit test) without the callback feature.
        ?CallbackDeliveryOutbox $callbacks = null,
    ) {
        $this->callbacks = $callbacks;
        $this->citations = $citations ?? new CitationEvidenceCodec($cipher, new CitationEvidenceLimits($config));
        $this->nativeResults = $nativeResults ?? new NativeStepResultCodec($cipher, $config);
    }

    public function start(string $runId, string $swarmClass, string $topology, RunContext $context, array $metadata, int $ttlSeconds): void
    {
        $timestamp = Carbon::now('UTC');

        $this->table()->updateOrInsert(['run_id' => $runId], $this->startPayload(
            swarmClass: $swarmClass,
            topology: $topology,
            context: $context,
            metadata: $metadata,
            timestamp: $timestamp,
            ttlSeconds: $ttlSeconds,
        ));
    }

    public function acquireQueuedRun(string $runId, string $swarmClass, string $topology, RunContext $context, array $metadata, int $ttlSeconds, int $leaseSeconds): QueuedRunAcquisition
    {
        $timestamp = Carbon::now('UTC');
        $executionToken = RunContext::newRunId();

        $this->assertQueueLeaseColumnsPresent();

        $inserted = $this->table()->insertOrIgnore(array_merge(
            ['run_id' => $runId],
            $this->queuedStartPayload(
                swarmClass: $swarmClass,
                topology: $topology,
                context: $context,
                metadata: $metadata,
                timestamp: $timestamp,
                ttlSeconds: $ttlSeconds,
                executionToken: $executionToken,
                leaseSeconds: $leaseSeconds,
            ),
        ));

        if ($inserted === 1) {
            return QueuedRunAcquisition::fresh($executionToken);
        }

        $stolen = $this->table()
            ->where('run_id', $runId)
            ->where('status', 'running')
            ->whereNotNull('leased_until')
            ->where('leased_until', '<', $timestamp)
            ->update([
                'execution_token' => $executionToken,
                'leased_until' => $timestamp->copy()->addSeconds($leaseSeconds),
                'updated_at' => $timestamp,
                'expires_at' => DatabaseTtl::expiresAt($ttlSeconds),
            ]);

        if ($stolen === 1) {
            return QueuedRunAcquisition::reclaimed($executionToken);
        }

        $record = $this->find($runId);

        if (($record['status'] ?? null) === 'completed') {
            return QueuedRunAcquisition::duplicateCompleted();
        }

        if (($record['status'] ?? null) === 'failed') {
            return QueuedRunAcquisition::duplicateFailed();
        }

        return QueuedRunAcquisition::duplicateRunning();
    }

    public function acquireQueuedRunContinuationLease(string $runId, int $ttlSeconds, int $leaseSeconds): QueuedRunAcquisition
    {
        $this->assertQueueLeaseColumnsPresent();
        $timestamp = Carbon::now('UTC');
        $executionToken = RunContext::newRunId();

        return $this->connection->transaction(function () use ($runId, $ttlSeconds, $leaseSeconds, $timestamp, $executionToken): QueuedRunAcquisition {
            // The continuation runs only for a run its join has released: the durable
            // coordination row is 'pending' from the release until the continuation's next
            // fan-out or its completion. Any other state — still 'waiting' at a boundary,
            // paused, terminal — means this delivery is a stray or a duplicate, and taking
            // the lease would run the continuation past an open wait or before the branches
            // are terminal. The release and its queued resume commit together, so a genuine
            // resume always finds the row released.
            //
            // The durable row is locked first and exclusively. A locking read is current on
            // both engines (an ordinary MySQL read could reuse an older snapshot) and waits
            // for a release still in flight instead of reading it as 'waiting'. Durable row
            // before history row is the order every transaction that writes both takes
            // (fan-out, pause/resume/cancel, the wait closers); exclusive, not shared, so a
            // holder that later writes the durable row is never an upgrade two deliveries
            // could deadlock on.
            if (! $this->lockQueueHierarchicalRunReleasedToJoin($runId)) {
                return QueuedRunAcquisition::notReleased();
            }

            // At index 0 no fan-out was ever saved: it rolled back, or its worker died in it
            // (#756). While the durable lease taken for it is live, that worker may still be
            // saving it, so nothing is taken.
            $firstFanOut = $this->unsavedFirstFanOut($runId, $timestamp);

            if ($firstFanOut === 'leased') {
                return QueuedRunAcquisition::notReleased();
            }

            /** @var object|null $record */
            $record = $this->table()->where('run_id', $runId)->lockForUpdate()->first();

            if ($record === null) {
                return QueuedRunAcquisition::duplicateRunning();
            }

            // Crash-recovery reclaim: a worker that died after acquiring the
            // continuation lease leaves the run stranded in 'running'. Once the
            // lease expires, re-drive it under a fresh token — but only for the
            // queued-hierarchical coordination profile, whose post-join writes are
            // all execution-token-guarded (recordStep/complete) or outbox-transactional
            // (the parallel boundary). Rotating the token here makes the stale worker's
            // first guarded write fail with LostSwarmLeaseException, so a reclaim of a
            // merely-slow worker can never let two run the continuation concurrently.
            //
            // The UPDATE matches the row exactly as this read saw it (status, token and
            // lease), so a write nested on this connection between the read and the write
            // (a cancel, a renewal, another reclaim) is kept and this reclaim loses (#745).
            // It does not re-derive expiry in SQL: a bound Carbon is compared at whole
            // seconds, which would refuse a lease that expired less than a second ago. The
            // new token always changes a matched row, so 0 affected rows means it no
            // longer matched, on MySQL too.
            if (($record->status ?? null) === 'running'
                && ($record->leased_until ?? null) !== null
                && $timestamp->gt(Carbon::parse((string) $record->leased_until))
            ) {
                $reclaimed = $this->table()
                    ->where('run_id', $runId)
                    ->where('status', 'running')
                    ->where('execution_token', $record->execution_token ?? null)
                    ->where('leased_until', $record->leased_until)
                    ->update([
                        'execution_token' => $executionToken,
                        'leased_until' => $timestamp->copy()->addSeconds($leaseSeconds),
                        'updated_at' => $timestamp,
                        'expires_at' => DatabaseTtl::expiresAt($ttlSeconds),
                    ]);

                return $reclaimed === 1
                    ? QueuedRunAcquisition::reclaimed($executionToken, replaysFirstFanOut: $firstFanOut === 'free')
                    : QueuedRunAcquisition::duplicateRunning();
            }

            if (($record->status ?? null) !== 'waiting') {
                return QueuedRunAcquisition::duplicateRunning();
            }

            $metadata = $this->decodeJson($record->metadata ?? null, []);

            if (! ($metadata['queue_hierarchical_waiting_parallel'] ?? false)) {
                return QueuedRunAcquisition::duplicateRunning();
            }

            $metadata['queue_hierarchical_waiting_parallel'] = false;

            // Taken only while the history is still 'waiting', decided in this UPDATE, so a
            // cancel or failure nested on this connection after the read is kept and no
            // continuation runs (#745). The write always changes a matched row (status and
            // token), so 0 affected rows means the history is no longer waiting.
            $taken = $this->table()->where('run_id', $runId)->where('status', 'waiting')->update([
                'status' => 'running',
                'execution_token' => $executionToken,
                'leased_until' => $timestamp->copy()->addSeconds($leaseSeconds),
                'metadata' => $this->encodeJson($metadata),
                'updated_at' => $timestamp,
                'expires_at' => DatabaseTtl::expiresAt($ttlSeconds),
            ]);

            return $taken === 1
                ? QueuedRunAcquisition::fresh($executionToken)
                : QueuedRunAcquisition::duplicateRunning();
        });
    }

    /**
     * Put a stranded queued-hierarchical run's history back at its parallel boundary
     * (#615): `pending` -> `waiting`, with the waiting-parallel flag the continuation
     * lease needs set and any lease a stray ordinary step left cleared. Every other
     * metadata key is kept. Returns false, writing nothing, unless the row is `pending`.
     *
     * Call it only inside {@see DatabaseDurableRunStore::restoreStrandedQueuedHierarchicalJoin()},
     * after the durable row is locked: durable row before history row is the order every
     * transaction that writes both takes.
     */
    public function restoreQueuedHierarchicalBoundaryWait(string $runId): bool
    {
        /** @var object|null $record */
        $record = $this->table()->where('run_id', $runId)->lockForUpdate()->first(['status', 'metadata']);

        if ($record === null || ($record->status ?? null) !== 'pending') {
            return false;
        }

        $metadata = $this->decodeJson($record->metadata ?? null, []);
        $metadata = is_array($metadata) ? $metadata : [];
        $metadata['queue_hierarchical_waiting_parallel'] = true;

        return $this->table()
            ->where('run_id', $runId)
            ->where('status', 'pending')
            ->update([
                'status' => 'waiting',
                'execution_token' => null,
                'leased_until' => null,
                'metadata' => $this->encodeJson($metadata),
                'updated_at' => Carbon::now('UTC'),
            ]) === 1;
    }

    public function recordStep(string $runId, SwarmStep $step, int $ttlSeconds, ?string $executionToken = null, ?int $leaseSeconds = null): void
    {
        $this->persistStep($runId, $step, $ttlSeconds, $executionToken, $leaseSeconds);
    }

    public function recordStepWithContext(string $runId, SwarmStep $step, int $ttlSeconds, ?string $executionToken, ?int $leaseSeconds, RunContext $context): void
    {
        $this->persistStep($runId, $step, $ttlSeconds, $executionToken, $leaseSeconds, $context);
    }

    protected function persistStep(string $runId, SwarmStep $step, int $ttlSeconds, ?string $executionToken, ?int $leaseSeconds, ?RunContext $context = null): void
    {
        if ($this->hasNormalizedStepTable()) {
            $this->connection->transaction(function () use ($runId, $step, $ttlSeconds, $executionToken, $leaseSeconds, $context): void {
                $updated = $this->update($runId, [
                    'expires_at' => DatabaseTtl::expiresAt($ttlSeconds),
                ], $executionToken, $leaseSeconds);

                if ($executionToken !== null && $updated === 0) {
                    throw new LostSwarmLeaseException("Queued swarm run [{$runId}] no longer owns the execution lease.");
                }

                $payload = $this->stepPayload($runId, $step, $ttlSeconds, $context);

                $this->stepTable()->upsert(
                    [$payload],
                    ['run_id', 'step_index'],
                    ['agent_class', 'input', 'output', 'citation_evidence', 'native_result_status', 'native_result', 'artifacts', 'metadata', 'expires_at', 'updated_at'],
                );
            });

            return;
        }

        $history = $this->find($runId) ?? [];
        $history['steps'] ??= [];
        $history['steps'][] = $this->capture->stepToPersistedArray($step, $context);

        $updated = $this->update($runId, [
            'steps' => $this->encodeJson(array_map(
                fn (array $storedStep): array => $this->nativeResults->sealPayload($this->citations->sealPayload($this->cipher->sealStepIo($storedStep))),
                $history['steps'],
            )),
            'expires_at' => DatabaseTtl::expiresAt($ttlSeconds),
        ], $executionToken, $leaseSeconds);

        if ($executionToken !== null && $updated === 0) {
            throw new LostSwarmLeaseException("Queued swarm run [{$runId}] no longer owns the execution lease.");
        }
    }

    public function complete(string $runId, SwarmResponse $response, int $ttlSeconds, ?string $executionToken = null, ?int $leaseSeconds = null): void
    {
        // The terminal status write and the callback settle share one transaction so
        // a crash between them cannot leave a settled run with un-armed then callbacks.
        $this->withTerminalTransaction($runId, function (bool $callbacksAvailable) use ($runId, $response, $ttlSeconds, $executionToken, $leaseSeconds): void {
            $updated = $this->update($runId, [
                'status' => 'completed',
                'citation_evidence' => $this->citations->encode($this->capture->citationEvidence($response->citationEvidence, $response->context)),
                'output' => $this->capture->outputsDecision($response->context) === CaptureDecision::Skip ? null : $this->cipher->seal($response->output),
                'usage' => $this->encodeJson($response->usage),
                'context' => $this->encodeJson($response->context !== null ? $this->cipher->sealContextTopLevelInput($this->capture->omitSkippedHistoryContextKeys($response->context->toArray(), $response->context)) : null),
                'artifacts' => $this->encodeJson(collect($response->artifacts)->map(static fn ($artifact): array => $artifact->toArray())->all()),
                'metadata' => $this->encodeJson($response->metadata),
                'finished_at' => Carbon::now('UTC'),
                'expires_at' => DatabaseTtl::expiresAt($ttlSeconds),
                'execution_token' => null,
                'leased_until' => null,
            ], $executionToken, $leaseSeconds);

            if ($executionToken !== null && $updated === 0) {
                throw new LostSwarmLeaseException("Queued swarm run [{$runId}] no longer owns the execution lease.");
            }

            if ($updated === 1) {
                $this->settleCallbacks($runId, CallbackSlot::Then, callbacksAvailable: $callbacksAvailable);
            }
        });
    }

    public function fail(string $runId, Throwable $exception, int $ttlSeconds, ?string $executionToken = null, ?int $leaseSeconds = null): void
    {
        $this->withTerminalTransaction($runId, function (bool $callbacksAvailable) use ($runId, $exception, $ttlSeconds, $executionToken, $leaseSeconds): void {
            $updated = $this->update($runId, [
                'status' => 'failed',
                'error' => $this->encodeJson($this->failurePayload($exception)),
                'finished_at' => Carbon::now('UTC'),
                'expires_at' => DatabaseTtl::expiresAt($ttlSeconds),
                'execution_token' => null,
                'leased_until' => null,
            ], $executionToken, $leaseSeconds);

            if ($executionToken !== null && $updated === 0) {
                throw new LostSwarmLeaseException("Queued swarm run [{$runId}] no longer owns the execution lease.");
            }

            if ($updated === 1) {
                $this->settleCallbacks($runId, CallbackSlot::Catch, $exception, $callbacksAvailable);
            }
        });
    }

    /**
     * Keep terminal history writes and callback settlement atomic when callbacks are
     * enabled. When disabled, perform one indexed existence check outside a transaction:
     * registration is impossible after that check, so a callback-free write can retain
     * its pre-feature transaction path while a previously registered row still settles
     * atomically.
     *
     * @param  \Closure(bool): void  $work
     */
    protected function withTerminalTransaction(string $runId, \Closure $work, bool $alwaysTransactional = false): void
    {
        $callbacksAvailable = $this->callbacksAvailable();
        $callbacksRequireTransaction = $callbacksAvailable && (
            $this->callbacksEnabled()
            || $this->callbacks?->hasFor($runId) === true
        );

        if ($callbacksRequireTransaction || $alwaysTransactional) {
            $this->connection->transaction(fn () => $work($callbacksRequireTransaction));

            return;
        }

        $work(false);
    }

    protected function callbacksAvailable(): bool
    {
        return $this->callbacks !== null;
    }

    protected function callbacksEnabled(): bool
    {
        return (bool) $this->config->get('swarm.callbacks.enabled', false);
    }

    /**
     * Arm the run's registered callbacks for its terminal outcome, inside the
     * terminal transaction. A no-op when the feature is inactive or the run
     * registered no callbacks — the hasFor() existence check keeps a callback-free
     * run from paying a no-match DELETE/UPDATE (and its gap locks) on the hot path.
     *
     * The exception message is routed through the same redaction the history `error`
     * column uses (swarm.audit.redact_exception_messages), so a callback never
     * receives a raw message an operator asked to have redacted.
     */
    protected function settleCallbacks(string $runId, CallbackSlot $slot, ?Throwable $exception = null, bool $callbacksAvailable = false): void
    {
        $callbacks = $this->callbacks;

        if ($callbacks === null || ! $callbacksAvailable || ! $callbacks->hasFor($runId)) {
            return;
        }

        $row = $this->table()->where('run_id', $runId)->first(['swarm_class', 'topology']);
        $message = $exception !== null ? $this->capture->applyFailureMessage($exception) : null;

        $callbacks->settle($runId, new SwarmTerminalContext(
            runId: $runId,
            slot: $slot,
            swarmClass: is_object($row) && isset($row->swarm_class) ? (string) $row->swarm_class : 'unknown',
            topology: is_object($row) && isset($row->topology) ? (string) $row->topology : null,
            exceptionClass: $exception !== null ? $exception::class : null,
            exceptionMessage: is_string($message) ? mb_substr($message, 0, 1000) : null,
        ));
    }

    protected function discardCallbacks(string $runId, bool $callbacksAvailable): void
    {
        $callbacks = $this->callbacks;

        if ($callbacks === null || ! $callbacksAvailable || ! $callbacks->hasFor($runId)) {
            return;
        }

        $callbacks->discard($runId);
    }

    /**
     * Record a durable run as waiting with its step's retry held (#653): status waiting,
     * no history ownership left (execution_token and leased_until cleared), and $metadata
     * merged over the metadata already stored. The stored context, artifacts and other
     * metadata keys are not rewritten. A terminal row is left as it is. The caller holds
     * the durable run row (see DurableRetryHandler::scheduleRunRetryIfAllowed()).
     *
     * @param  array<string, mixed>  $metadata
     */
    public function holdDurableRetryWhileWaiting(string $runId, array $metadata, int $ttlSeconds): void
    {
        $record = $this->table()->where('run_id', $runId)->lockForUpdate()->first(['metadata', 'status']);

        if ($record === null || $this->isTerminalStatus((string) $record->status)) {
            return;
        }

        $this->update($runId, [
            'status' => 'waiting',
            'metadata' => $this->encodeJson(array_replace($this->decodeJson($record->metadata, []), $metadata)),
            'expires_at' => DatabaseTtl::expiresAt($ttlSeconds),
            'execution_token' => null,
            'leased_until' => null,
        ]);
    }

    public function failWithMetadata(string $runId, Throwable $exception, array $metadata, int $ttlSeconds): void
    {
        $this->withTerminalTransaction($runId, function (bool $callbacksAvailable) use ($exception, $metadata, $runId, $ttlSeconds): void {
            $record = $this->table()->where('run_id', $runId)->lockForUpdate()->first(['metadata', 'status']);

            if ($record !== null && $this->isTerminalStatus((string) $record->status)) {
                return;
            }

            $existing = $record !== null ? $this->decodeJson($record->metadata, []) : [];

            $updated = $this->update($runId, [
                'status' => 'failed',
                'error' => $this->encodeJson($this->failurePayload($exception)),
                'metadata' => $this->encodeJson(array_replace($existing, $metadata)),
                'finished_at' => Carbon::now('UTC'),
                'expires_at' => DatabaseTtl::expiresAt($ttlSeconds),
                'execution_token' => null,
                'leased_until' => null,
            ]);

            // failWithMetadata is a terminal `failed` write too (e.g. ParallelStreamRunner),
            // so it must arm catch callbacks like fail() does — otherwise a run terminating
            // here would leave registered catch callbacks that never fire. Already inside
            // this method's transaction, so the flip stays atomic with the status write.
            if ($updated === 1) {
                $this->settleCallbacks($runId, CallbackSlot::Catch, $exception, $callbacksAvailable);
            }
        }, alwaysTransactional: true);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function recordPreflightFailure(string $runId, string $swarmClass, string $topology, RunContext $context, array $metadata, Throwable $exception, int $ttlSeconds): void
    {
        $timestamp = Carbon::now('UTC');

        // A preflight failure is also a terminal `failed` write. It normally precedes
        // callback registration (dispatch-time preflight throws before a response is
        // returned), but a non-deterministic input guardrail / native-recipient check
        // can pass at dispatch and fail in the worker — after ->then()/->catch() were
        // registered. Arm catch here too so that run's callback is not stranded.
        $this->withTerminalTransaction($runId, function (bool $callbacksAvailable) use ($runId, $swarmClass, $topology, $context, $metadata, $exception, $ttlSeconds, $timestamp): void {
            $existing = $this->table()->where('run_id', $runId)->lockForUpdate()->first(['status']);

            if ($existing !== null && $this->isTerminalStatus((string) $existing->status)) {
                return;
            }

            $values = [
                'swarm_class' => $swarmClass,
                'topology' => $topology,
                'status' => 'failed',
                'context' => $this->encodeJson($this->cipher->sealContextTopLevelInput($this->capture->omitSkippedHistoryContextKeys($context->toArray(), $context))),
                'metadata' => $this->encodeJson($metadata),
                'steps' => $this->encodeJson([]),
                'output' => null,
                'usage' => $this->encodeJson([]),
                'error' => $this->encodeJson($this->failurePayload($exception)),
                'artifacts' => $this->encodeJson([]),
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
                'expires_at' => DatabaseTtl::expiresAt($ttlSeconds),
                'finished_at' => $timestamp,
                'execution_token' => null,
                'leased_until' => null,
            ];

            // The failure is written only to an open or missing history, decided in the
            // write itself, so a terminal status written after the read above is kept
            // (#745). An open row is never 'failed' and the write sets it, so 0 affected
            // rows means the history has ended, on MySQL too.
            $recorded = $existing === null
                ? $this->insertPreflightFailure($runId, $values)
                : $this->updateOpenHistory($runId, $values) === 1;

            // Catch is armed only for a failure this write recorded: a run that ended
            // first keeps the outcome it ended with, and a callback registered since then
            // is not settled for the losing failure.
            if ($recorded) {
                $this->settleCallbacks($runId, CallbackSlot::Catch, $exception, $callbacksAvailable);
            }
        }, alwaysTransactional: true);
    }

    /**
     * Write the preflight failure for a run the locking read found no history row for,
     * and report whether it was recorded. A row created since that read (a write nested
     * on this connection) is written only while it is open, so its terminal status is
     * kept (#745). With no row, the failure is inserted. A row created between the check
     * and the insert makes the insert raise, and nothing is caught: the error, like any
     * other insert or query listener error, reaches the caller.
     *
     * @param  array<string, mixed>  $values
     */
    protected function insertPreflightFailure(string $runId, array $values): bool
    {
        if ($this->table()->where('run_id', $runId)->exists()) {
            return $this->updateOpenHistory($runId, $values) === 1;
        }

        return $this->table()->insert(['run_id' => $runId] + $values);
    }

    /**
     * Whether the run's history says it is waiting.
     *
     * @internal
     */
    public function isPublishedAsWaiting(string $runId): bool
    {
        return $this->table()->useWritePdo()->where('run_id', $runId)->where('status', 'waiting')->exists();
    }

    /**
     * With an execution token, the write is guarded by the step's lease. Without one it is
     * not, and it ends that lease: the row is owned by nobody afterwards. Pass
     * KEEP_STEP_LEASE as $leaseSeconds to publish a wait that opened or closed while a step
     * may be running, and leave the lease to that step (#638).
     *
     * A tokenless sync that does not finish the history never fails or cancels it (#737).
     * Asked for failed or cancelled with $finished false, it writes the context, metadata,
     * artifacts and expiry only, and only while the history is still open. The status, the
     * finish time, the error and the callbacks are left to the run's own terminal write. A
     * child outcome can be delivered inside that writer's transaction, after the run row is
     * already failed or cancelled; ending the history there would make the writer's own
     * write find an ended history and leave it with no finish.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function syncDurableState(string $runId, string $status, RunContext $context, array $metadata, int $ttlSeconds, bool $finished, ?string $executionToken = null, ?int $leaseSeconds = null): void
    {
        $values = [
            'status' => $status,
            'context' => $this->encodeJson($this->cipher->sealContextTopLevelInput($this->capture->omitSkippedHistoryContextKeys($context->toArray(), $context))),
            'metadata' => $this->encodeJson($metadata),
            'artifacts' => $this->encodeJson(collect($context->artifacts)->map(static fn ($artifact): array => $artifact->toArray())->all()),
            'expires_at' => DatabaseTtl::expiresAt($ttlSeconds),
        ];

        if ($finished) {
            $values['finished_at'] = Carbon::now('UTC');
        }

        if ($executionToken === null) {
            if ($leaseSeconds !== self::KEEP_STEP_LEASE) {
                $values['execution_token'] = null;
                $values['leased_until'] = null;
            }

            if (! $finished && in_array($status, ['failed', 'cancelled'], true)) {
                unset($values['status']);
                $this->updateOpenHistory($runId, $values);
                $this->keepNestedCloses($runId);

                return;
            }

            if ($status === 'cancelled') {
                // A cancelled run settles as neither completion nor failure: drop its
                // registered then/catch callbacks so none is ever delivered, atomically
                // with the terminal state write.
                $this->withTerminalTransaction($runId, function (bool $callbacksAvailable) use ($runId, $values): void {
                    $updated = $this->update($runId, $values);

                    if ($updated === 1) {
                        $this->discardCallbacks($runId, $callbacksAvailable);
                    }
                });

                return;
            }

            $this->update($runId, $values);
            $this->keepNestedCloses($runId, followRun: true);

            return;
        }

        if ($status === 'running') {
            $values['execution_token'] = $executionToken;
            $values['leased_until'] = Carbon::now('UTC')->addSeconds($leaseSeconds ?? 0);
            $this->update($runId, $values);
            $this->keepNestedCloses($runId);

            return;
        }

        $values['execution_token'] = null;
        $values['leased_until'] = null;

        $updated = $this->update($runId, $values, $executionToken, $leaseSeconds);

        if ($updated === 0) {
            throw new LostSwarmLeaseException("Durable swarm run [{$runId}] no longer owns the execution lease.");
        }

        $this->keepNestedCloses($runId);
    }

    /**
     * Whether the run's history is still open, with a locking read.
     *
     * @internal
     */
    public function isOpen(string $runId): bool
    {
        $status = $this->lockRow($this->table()->where('run_id', $runId))->value('status');

        return $status !== null && ! $this->isTerminalStatus((string) $status);
    }

    /**
     * Bring the stored history up to the closes that ran inside the caller's transaction
     * since the caller read what it published (#735): a query listener or a hook can close
     * a wait there, and the caller's own write then covers the one that close made. Call it
     * after the write, inside that transaction, with the run and context rows held.
     *
     * The stored row is compared with the context row and the run row, not with what the
     * caller published, and is written only where they differ: the closer keys in `metadata`
     * and `context.metadata`, and with $followRun the status, where a close moved the run on
     * (running, waiting, pending, in that order) or the run is paused. The write lands only on the row as it was
     * read, so a change made by a hook on it is read again, not overwritten.
     *
     * An ended history is left alone unless the caller ended it: $endedAs is that status.
     *
     * @internal
     */
    public function keepNestedCloses(string $runId, bool $followRun = false, ?string $endedAs = null): void
    {
        $contexts = $this->boundContextStore();

        for ($round = 0; $contexts !== null && $round < self::NESTED_CLOSE_ROUNDS; $round++) {
            // The writer already holds the run and context locks before this history read, so
            // reading the context last preserves the lock order (#655). It is last because a
            // close that a listener fires on an earlier read is then in it, also when the
            // history has ended and refused that close. A run being dispatched has no row yet,
            // so no close to keep.
            $run = $this->lockedRunStatus($runId);

            if ($run === null) {
                return;
            }

            $history = $this->lockRow($this->table()->where('run_id', $runId))->first(['status', 'metadata', 'context']);
            $context = $contexts->findMetadataForWrite($runId);

            if ($context === null || $history === null) {
                return;
            }

            $status = (string) $history->status;

            if ($this->isTerminalStatus($status) && $status !== $endedAs) {
                return;
            }

            $values = $this->closerKeysMissingFrom($history, $context['metadata'], $context['metadata_text']);

            if ($followRun && ($moved = $this->statusAfterNestedClose($run, $status)) !== null) {
                $values['status'] = $moved;
            }

            if ($values === []) {
                return;
            }

            $query = $this->table()->where('run_id', $runId)->where('status', $status);
            $this->whereColumnTextIs($query, 'metadata', (string) $history->metadata);
            $history->context === null
                ? $query->whereNull('context')
                : $this->whereColumnTextIs($query, 'context', (string) $history->context);
            $query->update([...$values, 'updated_at' => Carbon::now('UTC')]);
        }
    }

    /**
     * The status a close nested in this transaction left the run in, when it is further on
     * than the history's, and 'paused' for a paused run that a wait or child opened on it
     * published as waiting. Null for every other pair: a running or ended run, and a history
     * already past it, are the writers' own to publish.
     */
    protected function statusAfterNestedClose(string $run, string $status): ?string
    {
        return match (true) {
            $run === 'pending' && in_array($status, ['running', 'waiting'], true),
            $run === 'waiting' && $status === 'running',
            $run === 'paused' && $status === 'waiting' => $run,
            default => null,
        };
    }

    protected function lockedRunStatus(string $runId): ?string
    {
        $run = $this->connection
            ->table((string) $this->config->get('swarm.tables.durable', 'swarm_durable_runs'))
            ->where('run_id', $runId);

        // Not a locking read of a missing row: a run is dispatched by the same transaction
        // that then inserts it, and MySQL's gap locks would deadlock two such dispatches.
        if (! $run->clone()->useWritePdo()->exists()) {
            return null;
        }

        $status = $this->lockRow($run)->value('status');

        return $status === null ? null : (string) $status;
    }

    /**
     * The lock an UPDATE of the row takes, as DatabaseDurableRunStore::lockRunRow() does.
     * On Postgres FOR UPDATE is stronger: it would wait for every open transaction that
     * inserted a row referring to this one (a signal, a label, a run step), and deadlock
     * with one that then updates the run.
     */
    protected function lockRow(Builder $query): Builder
    {
        return $this->connection->getDriverName() === 'pgsql'
            ? $query->lock('for no key update')
            : $query->lockForUpdate();
    }

    /**
     * @param  array<string, mixed>  $current  the context row's metadata
     * @return array<string, string> the history columns to write, encoded; empty when both hold every closer key
     */
    protected function closerKeysMissingFrom(object $history, array $current, string $currentText): array
    {
        $current = array_intersect_key($current, array_flip(DurableCloserOutcomes::KEYS));
        $entries = $this->asObjects($currentText);

        if (! is_object($entries) || self::sorted(array_intersect_key($this->asArray($currentText), $current)) !== self::sorted($current)) {
            // A context store that decodes the column its own way: its values are the ones.
            $entries = (object) $current;
        }

        $values = [];
        $missing = $this->missingEntries($current, $this->asArray((string) $history->metadata));

        if ($missing !== []) {
            $target = $this->asObjects((string) $history->metadata);
            $target = is_object($target) ? $target : new \stdClass;
            $this->putEntries($target, $missing, $entries);
            $values['metadata'] = $this->encodeStored($target);
        }

        $context = $history->context === null ? [] : $this->asArray((string) $history->context);

        if (is_array($context['metadata'] ?? null) && ($missing = $this->missingEntries($current, $context['metadata'])) !== []) {
            $target = $this->asObjects((string) $history->context);
            $target->metadata = (object) $target->metadata;
            $this->putEntries($target->metadata, $missing, $entries);
            $values['context'] = $this->encodeStored($target);
        }

        return $values;
    }

    /**
     * The entries of each closer key that $stored lacks or holds with another value, by name.
     * Entries only $stored has are its own and stay, as in DurableCloserOutcomes::mergeInto().
     *
     * @param  array<string, mixed>  $current
     * @param  array<array-key, mixed>  $stored
     * @return array<string, list<array-key>>
     */
    private function missingEntries(array $current, array $stored): array
    {
        $missing = [];

        foreach ($current as $key => $map) {
            foreach (is_array($map) ? $map : [] as $name => $entry) {
                $held = is_array($stored[$key] ?? null) ? $stored[$key] : [];

                if (! array_key_exists($name, $held) || self::sorted($held[$name]) !== self::sorted($entry)) {
                    $missing[$key][] = $name;
                }
            }
        }

        return $missing;
    }

    /**
     * @param  array<string, list<array-key>>  $missing
     */
    private function putEntries(object $target, array $missing, object $source): void
    {
        foreach ($missing as $key => $names) {
            $stored = $target->{$key} ?? null;
            $shape = is_array($stored) || is_object($stored) ? $stored : $source->{$key};
            $held = $shape === $stored ? (array) $stored : [];
            $from = (array) $source->{$key};

            foreach ($names as $name) {
                $held[$name] = $from[$name];
            }

            $target->{$key} = is_array($shape) && array_is_list($held) ? $held : (object) $held;
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    private function asArray(string $json): array
    {
        $decoded = json_decode($json, true, self::STORED_JSON_DEPTH, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * JSON decoded with objects as objects. PHP refuses a member name that begins with a
     * NUL that way; such a document is read as arrays, as every other reader reads it.
     */
    private function asObjects(string $json): mixed
    {
        try {
            return json_decode($json, false, self::STORED_JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $decoded = $this->asArray($json);

            if (is_array($decoded['metadata'] ?? null)) {
                $decoded['metadata'] = (object) $decoded['metadata'];
            }

            return (object) $decoded;
        }
    }

    private function encodeStored(object $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION, self::STORED_JSON_DEPTH);
    }

    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        ksort($value);

        return array_map(self::sorted(...), $value);
    }

    /**
     * The bound context store, when it is a DatabaseContextStore on this connection.
     * Durable dispatch requires one; resolved on each call, as the binding may change.
     */
    private function boundContextStore(): ?DatabaseContextStore
    {
        $container = Container::getInstance();

        return $container->bound(ContextStore::class) ? $this->contextStoreOnThisConnection($container->make(ContextStore::class)) : null;
    }

    private function contextStoreOnThisConnection(ContextStore $store): ?DatabaseContextStore
    {
        return $store instanceof DatabaseContextStore && $store->connection() === $this->connection ? $store : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $runId): ?array
    {
        /** @var object|null $record */
        $record = $this->table()->where('run_id', $runId)->first();

        if ($record === null) {
            return null;
        }

        return $this->mapRecord($record);
    }

    public function findForDisplay(string $runId): ?array
    {
        /** @var object|null $record */
        $record = $this->table()->where('run_id', $runId)->first();

        if ($record === null) {
            return null;
        }

        return $this->mapRecord($record, forDisplay: true);
    }

    /**
     * A run's output alone, so that nothing else in its history can keep it from being read:
     * null, with false beside it, when it cannot be decrypted. Never from a read replica,
     * where a run just completed could still have none.
     *
     * @param  bool  $latest  Read the latest committed row, which locks it.
     * @return array{0: ?string, 1: bool}
     *
     * @internal
     */
    public function outputForDisplay(string $runId, bool $latest = false): array
    {
        $output = $this->table()
            ->where('run_id', $runId)
            ->useWritePdo()
            ->when($latest, fn ($query) => $query->lockForUpdate())
            ->value('output');

        try {
            return $this->cipher->openForDisplay($output === null ? null : (string) $output);
        } catch (Throwable) {
            // The application's logger failed to report the value that cannot be decrypted.
            return [null, false];
        }
    }

    public function findMatching(string $swarmClass, ?string $status, ?array $contextSubset): iterable
    {
        $query = $this->table()
            ->where('swarm_class', $swarmClass)
            ->orderByDesc('created_at');

        if ($status !== null) {
            $query->where('status', $status);
        }

        if ($contextSubset !== null && ! $this->cipher->enabled()) {
            $this->applyContextSubsetFilters($query, $contextSubset);
        }

        foreach ($query->cursor() as $record) {
            $mapped = $this->mapRecord($record);

            if ($contextSubset !== null && ! PersistedRunContextMatcher::matchesRecord($contextSubset, $mapped)) {
                continue;
            }

            yield $mapped;
        }
    }

    public function query(?string $swarmClass = null, ?string $status = null, int $limit = 25): array
    {
        $query = $this->table()->orderByDesc('created_at')->limit($limit);

        if ($swarmClass !== null) {
            $query->where('swarm_class', $swarmClass);
        }

        if ($status !== null) {
            $query->where('status', $status);
        }

        $records = $query->get();

        // List views render only the step COUNT per run, so we skip the
        // per-step cipher decryption full hydration performs. The count is
        // the size of the union of the legacy-JSON step indices and the
        // normalized-row step indices — never COUNT(*), which would
        // under-count legacy-only runs and mis-count overlapping indices.
        $normalizedIndexSets = $this->normalizedStepIndexSets(
            $records->pluck('run_id')->all(),
        );

        return $records
            ->map(fn (object $record): array => $this->mapRecordLean(
                $record,
                $this->stepCountForRecord($record, $normalizedIndexSets[$record->run_id] ?? []),
            ))
            ->all();
    }

    /**
     * With an execution token, the write is lease-guarded and a write that changed
     * no row is re-checked with stillHoldsLease(): a lease still held returns 1,
     * the one row the guard matched, so callers treat it as written. Callers that
     * take a side effect on 1 (callback settlement in complete() and fail()) are
     * safe because those writes clear execution_token and so always change the
     * row; a lease-guarded write that keeps the token must not arm anything on 1.
     *
     * Without an execution token, a write that sets a status goes through
     * updateOpenHistory(): once the stored status is completed, failed or cancelled,
     * it writes nothing and returns 0. A history that has ended is never set back to
     * waiting, paused, pending or running by a later publish (for example wait() on a
     * cancelled run). start() resets a reused run id through its own updateOrInsert(),
     * so a new run under an old id is unaffected.
     *
     * @param  array<string, mixed>  $values
     */
    protected function update(string $runId, array $values, ?string $executionToken = null, ?int $leaseSeconds = null): int
    {
        $timestamp = Carbon::now('UTC');
        $values['updated_at'] = $timestamp;

        $query = $this->table()->where('run_id', $runId);

        if ($executionToken !== null) {
            $query->where('execution_token', $executionToken);
            $query->whereNotNull('leased_until');
            $query->where('leased_until', '>=', $timestamp);

            if ($leaseSeconds !== null) {
                $values['leased_until'] = $timestamp->copy()->addSeconds($leaseSeconds);
            }

            $updated = (clone $query)->update($values);

            return $updated === 0 && $this->stillHoldsLease($query) ? 1 : $updated;
        }

        if (array_key_exists('status', $values)) {
            return $this->updateOpenHistory($runId, $values);
        }

        return $query->update($values);
    }

    /**
     * Write $values to the run's history only while its stored status is not
     * completed, failed or cancelled, decided in this one UPDATE so a write nested
     * on the same connection cannot slip between a check and the write. Stamps
     * updated_at when $values has none. Returns the database's affected-row count.
     * An ended or missing history returns 0. On MySQL, an unchanged open row can
     * also return 0.
     *
     * @param  array<string, mixed>  $values
     */
    protected function updateOpenHistory(string $runId, array $values): int
    {
        $values['updated_at'] ??= Carbon::now('UTC');

        return $this->table()
            ->where('run_id', $runId)
            ->whereNotIn('status', ['completed', 'failed', 'cancelled'])
            ->update($values);
    }

    protected function isTerminalStatus(string $status): bool
    {
        return in_array($status, ['completed', 'failed', 'cancelled'], true);
    }

    protected function table(): Builder
    {
        return $this->connection->table((string) $this->config->get('swarm.tables.history', 'swarm_run_histories'));
    }

    /**
     * Take an exclusive lock on the run's durable coordination row and report whether
     * it is a queued-hierarchical run released to its join ('pending'). Call it only
     * inside the continuation-lease transaction and before the history row is locked:
     * the lock is held until that transaction ends, and the continuation lease's lock
     * order (durable row, then history row) depends on it. The profile lives on the
     * durable runs table (the history row has no coordination_profile column); scoping
     * the continuation lease — fresh and reclaim alike — to it keeps every other
     * profile, which resumes through the durable lease path, out.
     */
    protected function lockQueueHierarchicalRunReleasedToJoin(string $runId): bool
    {
        /** @var object|null $run */
        $run = $this->connection
            ->table((string) $this->config->get('swarm.tables.durable', 'swarm_durable_runs'))
            ->where('run_id', $runId)
            ->lockForUpdate()
            ->first(['status', 'coordination_profile']);

        return $run !== null
            && ($run->coordination_profile ?? null) === CoordinationProfile::QueueHierarchicalParallel->value
            && ($run->status ?? null) === 'pending';
    }

    /**
     * Whether the run's first fan-out was never saved (its durable row is still at step
     * index 0): 'leased' while the durable lease taken to save it is live, 'free' once it is
     * not, null when a fan-out was saved. Call it only after
     * {@see lockQueueHierarchicalRunReleasedToJoin()} has locked the row; it locks again so
     * that the read is current and not an older MySQL snapshot. Expiry is compared in SQL, as
     * DurableRunStore::acquireLease() compares it.
     *
     * @return 'leased'|'free'|null
     */
    private function unsavedFirstFanOut(string $runId, Carbon $now): ?string
    {
        $row = fn (): Builder => $this->connection
            ->table((string) $this->config->get('swarm.tables.durable', 'swarm_durable_runs'))
            ->where('run_id', $runId)
            ->where('next_step_index', 0)
            ->whereNull('finished_at')
            ->lockForUpdate();

        if ($row()->first(['run_id']) === null) {
            return null;
        }

        return $row()->where('leased_until', '>=', $now)->first(['run_id']) !== null ? 'leased' : 'free';
    }

    /**
     * Throw unless $executionToken still holds the run's queue lease, and renew the lease.
     * The replay of a first fan-out calls it before each worker call and each write that the
     * token does not guard itself (#756).
     *
     * @internal
     *
     * @throws LostSwarmLeaseException
     */
    public function assertQueuedLeaseHeld(string $runId, string $executionToken, int $leaseSeconds): void
    {
        if ($this->update($runId, [], $executionToken, $leaseSeconds) === 0) {
            throw new LostSwarmLeaseException("Queued swarm run [{$runId}] no longer owns the execution lease.");
        }
    }

    protected function stepTable(): Builder
    {
        return $this->connection->table((string) $this->config->get('swarm.tables.history_steps', 'swarm_run_steps'));
    }

    /**
     * @return array<string, mixed>
     */
    protected function mapRecord(object $record, bool $forDisplay = false): array
    {
        $steps = $this->stepsForRecord($record, $forDisplay);
        $rawContext = $this->decodeJson($record->context, []);
        $rawOutput = $record->output === null ? null : (string) $record->output;

        // The operational path (forDisplay=false) keeps the policy-aware open() —
        // shared with resume/guardrail consumers that must fail loud under the
        // `throw` policy. The display path degrades per field: never throws, never
        // leaks sw0: ciphertext, and stamps *_available flags (record 632).
        if ($forDisplay) {
            [$context, $contextAvailable] = $this->cipher->openContextTopLevelInputForDisplay($rawContext);
            [$output, $outputAvailable] = $this->cipher->openForDisplay($rawOutput);
        } else {
            $context = $this->cipher->openContextTopLevelInput($rawContext);
            $output = $rawOutput !== null ? $this->cipher->open($rawOutput) : null;
        }

        $mapped = [
            ...$this->citations->decode($record->citation_evidence ?? null)->toArray(),
            'run_id' => $record->run_id,
            'swarm_class' => $record->swarm_class,
            'topology' => $record->topology,
            'status' => $record->status,
            'context' => $context,
            'metadata' => $this->decodeJson($record->metadata, []),
            'steps' => $steps,
            'output' => $output,
            'usage' => $this->decodeJson($record->usage, []),
            'error' => $this->decodeJson($record->error, null),
            'artifacts' => $this->decodeJson($record->artifacts, []),
            'started_at' => $record->created_at,
            'finished_at' => $record->finished_at,
            'execution_token' => $record->execution_token ?? null,
            'leased_until' => $record->leased_until ?? null,
            'updated_at' => $record->updated_at,
        ];

        if ($forDisplay) {
            $mapped['context_available'] = $contextAvailable;
            $mapped['output_available'] = $outputAvailable;
        }

        return $mapped;
    }

    /**
     * Lean projection for list views (swarm:history, multi-run swarm:status):
     * the columns operators see plus a precomputed step count, with NO cipher
     * calls. Step IO, context, and output are never decrypted here — listing
     * never renders their plaintext. `metadata` is retained because
     * {@see SwarmRunPhase::cliLabel()} reads it for the Phase column.
     *
     * @return array<string, mixed>
     */
    protected function mapRecordLean(object $record, int $stepCount): array
    {
        return [
            'run_id' => $record->run_id,
            'swarm_class' => $record->swarm_class,
            'topology' => $record->topology,
            'status' => $record->status,
            'metadata' => $this->decodeJson($record->metadata, []),
            'started_at' => $record->created_at,
            'finished_at' => $record->finished_at,
            'step_count' => $stepCount,
        ];
    }

    /**
     * Batch-load the normalized `(run_id, step_index)` pairs for every listed
     * run in a single query, grouped by run_id, so the list path issues one
     * step query regardless of run count.
     *
     * @param  array<int, mixed>  $runIds
     * @return array<string, array<int, int>>
     */
    protected function normalizedStepIndexSets(array $runIds): array
    {
        if ($runIds === [] || ! $this->hasNormalizedStepTable()) {
            return [];
        }

        $sets = [];

        foreach ($this->stepTable()->whereIn('run_id', $runIds)->get(['run_id', 'step_index']) as $row) {
            $sets[$row->run_id][] = (int) $row->step_index;
        }

        return $sets;
    }

    /**
     * Reproduce the step count {@see stepsForRecord()} would yield without
     * hydrating or decrypting any step: the size of the union of the legacy
     * JSON step indices and the normalized step indices. Mirrors the
     * stepsForRecord index keying exactly (same index overwrites), so the
     * lean count matches full hydration for legacy-only, normalized-only, and
     * overlapping-index runs.
     *
     * @param  array<int, int>  $normalizedIndices
     */
    protected function stepCountForRecord(object $record, array $normalizedIndices): int
    {
        $indices = [];

        foreach ($this->decodeJson($record->steps, []) as $step) {
            if (! is_array($step)) {
                continue;
            }

            $indices[$this->stepSortIndex($step, count($indices))] = true;
        }

        foreach ($normalizedIndices as $stepIndex) {
            $indices[$stepIndex] = true;
        }

        return count($indices);
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    protected function startPayload(string $swarmClass, string $topology, RunContext $context, array $metadata, Carbon $timestamp, int $ttlSeconds): array
    {
        return [
            'swarm_class' => $swarmClass,
            'topology' => $topology,
            'status' => 'running',
            'context' => $this->encodeJson($this->cipher->sealContextTopLevelInput($this->capture->omitSkippedHistoryContextKeys($context->toArray(), $context))),
            'metadata' => $this->encodeJson($metadata),
            'steps' => $this->encodeJson([]),
            'output' => null,
            'usage' => $this->encodeJson([]),
            'error' => null,
            'artifacts' => $this->encodeJson([]),
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
            'expires_at' => DatabaseTtl::expiresAt($ttlSeconds),
        ];
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    protected function queuedStartPayload(
        string $swarmClass,
        string $topology,
        RunContext $context,
        array $metadata,
        Carbon $timestamp,
        int $ttlSeconds,
        string $executionToken,
        int $leaseSeconds,
    ): array {
        return array_merge($this->startPayload($swarmClass, $topology, $context, $metadata, $timestamp, $ttlSeconds), [
            'execution_token' => $executionToken,
            'leased_until' => $timestamp->copy()->addSeconds($leaseSeconds),
        ]);
    }

    protected function assertQueueLeaseColumnsPresent(): void
    {
        $table = (string) $this->config->get('swarm.tables.history', 'swarm_run_histories');

        if (! $this->connection->getSchemaBuilder()->hasColumns($table, ['execution_token', 'leased_until'])) {
            throw new MissingQueueLeaseSchemaException('Database-backed queued swarms require [execution_token] and [leased_until] columns on the history table.');
        }
    }

    /**
     * The citations of the run's last recorded step. With the steps table it reads only that
     * step's citations, so an earlier step that cannot be decrypted does not matter.
     */
    public function lastStepCitations(string $runId): CitationEvidence
    {
        if (! $this->hasNormalizedStepTable()) {
            $steps = $this->find($runId)['steps'] ?? [];

            return CitationEvidence::fromArray($steps === [] ? [] : $steps[array_key_last($steps)]);
        }

        return $this->citations->decode($this->stepTable()
            ->useWritePdo()
            ->where('run_id', $runId)
            ->orderByDesc('step_index')
            ->value('citation_evidence'));
    }

    public function assertCitationStorageReady(): void
    {
        $schema = $this->connection->getSchemaBuilder();
        foreach (['history' => 'swarm_run_histories', 'history_steps' => 'swarm_run_steps'] as $key => $default) {
            $table = (string) $this->config->get('swarm.tables.'.$key, $default);
            if (! $schema->hasTable($table)) {
                continue;
            }
            if (! $schema->hasColumn($table, 'citation_evidence')) {
                throw new SwarmException("Citation storage requires [{$table}.citation_evidence]. Run migrations and restart workers before invoking agents.");
            }
        }
    }

    public function assertNativeStepResultStorageReady(): void
    {
        $schema = $this->connection->getSchemaBuilder();
        $table = (string) $this->config->get('swarm.tables.history_steps', 'swarm_run_steps');
        if ($schema->hasTable($table) && ! $schema->hasColumns($table, ['native_result_status', 'native_result'])) {
            throw new SwarmException("Native step result storage requires [{$table}.native_result_status] and [{$table}.native_result]. Run migrations and restart workers before invoking agents.");
        }
    }

    public function assertReady(): void
    {
        $table = (string) $this->config->get('swarm.tables.history', 'swarm_run_histories');
        $schema = $this->connection->getSchemaBuilder();

        if (! $schema->hasTable($table)) {
            throw new SwarmException("Database-backed durable swarms require the [{$table}] table.");
        }

        if (! $schema->hasColumns($table, [
            'run_id',
            'swarm_class',
            'topology',
            'status',
            'context',
            'metadata',
            'steps',
            'output',
            'usage',
            'error',
            'artifacts',
            'finished_at',
            'created_at',
            'updated_at',
            'expires_at',
            'execution_token',
            'leased_until',
        ])) {
            throw new SwarmException("Database-backed durable swarms require runtime columns on [{$table}] for persisted run history.");
        }

        $stepsTable = (string) $this->config->get('swarm.tables.history_steps', 'swarm_run_steps');

        if (! $schema->hasTable($stepsTable)) {
            throw new SwarmException("Database-backed durable swarms require the [{$stepsTable}] table.");
        }

        if (! $schema->hasColumns($stepsTable, [
            'id',
            'run_id',
            'step_index',
            'agent_class',
            'input',
            'output',
            'artifacts',
            'metadata',
            'created_at',
            'updated_at',
            'expires_at',
        ])) {
            throw new SwarmException("Database-backed durable swarms require runtime columns on [{$stepsTable}] for normalized run steps.");
        }
    }

    /**
     * @param  array<string, mixed>  $contextSubset
     */
    protected function applyContextSubsetFilters(Builder $query, array $contextSubset, string $prefix = 'context'): void
    {
        foreach ($contextSubset as $key => $value) {
            if ($prefix === 'context' && $key !== 'input' && $key !== 'metadata') {
                $this->applyContextSubsetFilters($query, [$key => $value], 'context->data');

                continue;
            }

            $path = "{$prefix}->{$key}";

            if (is_array($value)) {
                $this->applyContextSubsetFilters($query, $value, $path);

                continue;
            }

            $query->where($path, $value);
        }
    }

    protected function hasNormalizedStepTable(): bool
    {
        return $this->connection->getSchemaBuilder()->hasTable((string) $this->config->get('swarm.tables.history_steps', 'swarm_run_steps'));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function normalizedSteps(string $runId, bool $forDisplay = false): array
    {
        if (! $this->hasNormalizedStepTable()) {
            return [];
        }

        return $this->stepTable()
            ->where('run_id', $runId)
            ->orderBy('step_index')
            ->orderBy('id')
            ->get()
            ->map(function (object $record) use ($forDisplay): array {
                $step = [
                    'step_index' => (int) $record->step_index,
                    'agent_class' => $record->agent_class,
                ];

                // A NULL column is a CaptureDecision::Skip omission — keep the
                // key absent so the reconstructed step shape matches the
                // persisted-array contract (present only when captured). The
                // display path degrades per field (never throws / leaks) and
                // stamps *_available; the operational path keeps open().
                if ($record->input !== null) {
                    if ($forDisplay) {
                        [$step['input'], $step['input_available']] = $this->cipher->openForDisplay((string) $record->input);
                    } else {
                        $step['input'] = $this->cipher->open((string) $record->input);
                    }
                }

                if ($record->output !== null) {
                    if ($forDisplay) {
                        [$step['output'], $step['output_available']] = $this->cipher->openForDisplay((string) $record->output);
                    } else {
                        $step['output'] = $this->cipher->open((string) $record->output);
                    }
                }

                $step += $this->citations->decode($record->citation_evidence ?? null)->toArray();
                $native = $this->nativeResults->decode(
                    $record->native_result ?? null,
                    is_string($record->native_result_status ?? null) ? $record->native_result_status : null,
                );
                $step['native_result_status'] = $native->status;
                $step['native_result'] = $native->toArray();
                $step['artifacts'] = $this->decodeJson($record->artifacts, []);
                $step['metadata'] = $this->decodeJson($record->metadata, []);

                return $step;
            })
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    protected function stepPayload(string $runId, SwarmStep $step, int $ttlSeconds, ?RunContext $context = null): array
    {
        $timestamp = Carbon::now('UTC');
        $payload = $this->cipher->sealStepIo($this->capture->stepToPersistedArray($step, $context));
        $stepIndex = $step->metadata['index'] ?? null;

        if (! is_int($stepIndex)) {
            throw new SwarmException('Normalized database run history steps require an integer [index] metadata value.');
        }

        return [
            'run_id' => $runId,
            'step_index' => $stepIndex,
            'agent_class' => $payload['agent_class'],
            // A Skip omission leaves the key absent; persist NULL on the column.
            'input' => $payload['input'] ?? null,
            'output' => $payload['output'] ?? null,
            'citation_evidence' => $this->citations->encode(CitationEvidence::fromArray($payload)),
            'native_result_status' => $payload['native_result_status'] ?? null,
            'native_result' => isset($payload['native_result']) && is_array($payload['native_result'])
                ? $this->nativeResults->encode(NativeStepResult::fromArray($payload['native_result']))
                : null,
            'artifacts' => $this->encodeJson($payload['artifacts']),
            'metadata' => $this->encodeJson($payload['metadata']),
            'expires_at' => DatabaseTtl::expiresAt($ttlSeconds),
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ];
    }

    /**
     * Build the persisted `error` payload. CaptureDecision::Skip omits the
     * `message` key entirely (keeping `class`); Full/Redact keep a `message`.
     *
     * @return array{message?: string, class: class-string<Throwable>, child_run_id?: string, child_swarm_class?: string}
     */
    protected function failurePayload(Throwable $exception): array
    {
        return $this->capture->failureArray($exception);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function stepsForRecord(object $record, bool $forDisplay = false): array
    {
        $steps = [];

        foreach ($this->decodeJson($record->steps, []) as $step) {
            if (! is_array($step)) {
                continue;
            }

            $steps[$this->stepSortIndex($step, count($steps))] = $forDisplay
                ? $this->nativeResults->openPayload($this->citations->openPayload($this->cipher->openStepIoForDisplay($step)))
                : $this->nativeResults->openPayload($this->citations->openPayload($this->cipher->openStepIo($step)));
        }

        foreach ($steps as &$legacyStep) {
            $legacyStep += CitationEvidence::fromArray($legacyStep)->toArray();
        }
        unset($legacyStep);

        foreach ($this->normalizedSteps($record->run_id, $forDisplay) as $step) {
            $stepIndex = $step['step_index'];
            unset($step['step_index']);

            $steps[$stepIndex] = $step;
        }

        ksort($steps);

        return array_values($steps);
    }

    /**
     * @param  array<string, mixed>  $step
     */
    protected function stepSortIndex(array $step, int $fallback): int
    {
        $index = $step['metadata']['index'] ?? null;

        return is_int($index) ? $index : $fallback;
    }
}
