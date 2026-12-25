<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Runners\Durable;

use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Enums\CoordinationProfile;
use BuiltByBerry\LaravelSwarm\Enums\ExecutionMode;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseContextStore;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Responses\CitationEvidence;
use BuiltByBerry\LaravelSwarm\Support\DurableCloserOutcomes;
use BuiltByBerry\LaravelSwarm\Support\DurableContextWrite;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use Closure;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Carbon;

/**
 * Shared context helper for the durable manager graph.
 *
 * This class holds no state of its own — it delegates entirely to its constructor
 * dependencies (ConfigRepository, DurableRunStore, ContextStore,
 * DatabaseRunHistoryStore, QueuedFanOutScope). QueuedFanOutScope is the one that
 * changes: instances behave identically only when they share it, so take this class
 * from the manager graph, never from the container.
 *
 * Do NOT add mutable, run-scoped, or request-scoped fields here. Any such
 * addition would break the single-construction-path contract enforced by
 * DurableManagerCollaboratorFactory, where one DurableRunContext instance
 * is shared across every manager collaborator.
 *
 * @internal
 */
class DurableRunContext
{
    public function __construct(
        protected ConfigRepository $config,
        protected DurableRunStore $durableRuns,
        protected ContextStore $contextStore,
        protected DatabaseRunHistoryStore $historyStore,
        protected QueuedFanOutScope $fanOuts,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function requireRun(string $runId): array
    {
        $run = $this->durableRuns->find($runId);

        if ($run === null) {
            throw new SwarmException("Durable run [{$runId}] was not found.");
        }

        return $run;
    }

    /**
     * Whether a wait closer that has just closed a wait of this run (and holds the row it
     * returned) queues the run's next step: the run is pending and carries no retry
     * deadline. A pending run that still carries one is left to recovery's due-retry
     * dispatch (DurableRecoveryCoordinator::recover(), which selects it through
     * DatabaseDurableRunStore::dueRetries() once the deadline has passed). How a deadline
     * comes to survive a close is DatabaseDurableRunStore::releaseAfterLastWaitClosed()'s
     * to say.
     *
     * @param  array<string, mixed>  $run
     */
    public function closerDispatchesStep(array $run): bool
    {
        return ($run['status'] ?? null) === 'pending'
            && (($run['next_retry_at'] ?? null) === null || $run['next_retry_at'] === '');
    }

    public function loadContext(string $runId): RunContext
    {
        return $this->contextFromPayload($runId, $this->contextStore->find($runId));
    }

    /**
     * The context a caller writes back or publishes from: read with a locking read
     * (DatabaseContextStore::findForWrite(), through a subclass's findForUpdate()), so it
     * is the latest committed row and not an application transaction's older MySQL
     * snapshot. Call it inside the caller's transaction, once the run row is locked.
     *
     * Durable dispatch requires a DatabaseContextStore
     * (DispatchValidator::ensureDatabaseDurableInfrastructure()), so every durable run
     * reads this way. Any other ContextStore is read with find(), with no lock: that is
     * safe only while durable dispatch keeps that requirement. A change that lets
     * another ContextStore run durable swarms must give it a locking read here, or #636
     * (a closer erasing a fan-out's context on MySQL) returns for it.
     */
    public function loadContextForUpdate(string $runId): RunContext
    {
        return $this->contextFromPayload($runId, $this->contextStore instanceof DatabaseContextStore
            ? $this->contextStore->findForWrite($runId)['payload'] ?? null
            : $this->contextStore->find($runId));
    }

    /**
     * Merge what wait closers committed to the run's context row (signal payloads, wait
     * outcomes, child statuses, dispatched children: DurableCloserOutcomes::KEYS) into a
     * step's own copy of the context, in place, before the step publishes or writes that
     * copy back (#652). Returns the row's metadata text for putMergedContext(), or null
     * when the run has no context row (the write is then an insert, as before).
     *
     * Only the row's metadata is read, with a locking read
     * (DatabaseContextStore::findMetadataForWrite()). Call it only inside a transaction
     * that has already WRITTEN the run row (a guarded update under the step's lease):
     * that holds the run row on MySQL and Postgres before the context row (the closers'
     * order, run then context), and gives the transaction SQLite's write lock before
     * this read, so no closer in another transaction can commit between this read and
     * the caller's own write on any engine. On MySQL the locking read also returns the
     * latest committed row when the transaction's snapshot was taken before the closer
     * committed. A write of the run nested inside this transaction after this read is
     * kept only when the returned text is passed to putMergedContext() (#733), or by
     * mergeAndPutContext(), which makes both calls.
     */
    public function mergeCloserOutcomes(RunContext $context): ?string
    {
        // Durable dispatch requires a DatabaseContextStore
        // (DispatchValidator::ensureDatabaseDurableInfrastructure()), so the plain find()
        // below is never reached by a durable run; see loadContextForUpdate().
        if (! $this->contextStore instanceof DatabaseContextStore) {
            $metadata = $this->contextStore->find($context->runId)['metadata'] ?? null;

            if (is_array($metadata)) {
                DurableCloserOutcomes::mergeInto($context, $metadata);
            }

            return null;
        }

        $row = $this->contextStore->findMetadataForWrite($context->runId);

        if ($row === null) {
            return null;
        }

        DurableCloserOutcomes::mergeInto($context, $row['metadata']);

        return $row['metadata_text'];
    }

    /**
     * Write a step's copy of the context, after mergeCloserOutcomes() (#733). The write lands
     * only while the row's metadata is still the text that read returned. If another write
     * of the run ran inside this transaction since then (a query listener or a hook that
     * closed a wait or dispatched a child), the row is read again, its closer keys are
     * merged into the copy as mergeCloserOutcomes() merges them, and the copy is written
     * over the newer row: that write is kept, and the copy (and the history and response
     * built from it afterwards) carries it. Nothing else in the copy is taken from the row.
     *
     * With no metadata text (no row was read), or a $store that is not the database store,
     * the copy is written with put(), as before. $store is the caller's own context store.
     *
     * @param  Closure(RunContext): RunContext  $capture  the context as it is stored (SwarmCapture::activeContext() or terminalContext())
     */
    public function putMergedContext(RunContext $context, ?string $metadataText, ContextStore $store, Closure $capture): void
    {
        if ($metadataText === null || ! $store instanceof DatabaseContextStore) {
            $store->put($capture($context), $this->ttlSeconds());

            return;
        }

        $stored = $capture($context);

        DurableContextWrite::write(
            $store->connection(),
            $context->runId,
            $metadataText,
            $stored->metadata,
            function (string $expected) use ($store, &$stored): int {
                return $store->putIfMetadataUnchanged($stored, $this->ttlSeconds(), $expected);
            },
            fn (): ?array => $store->findMetadataForWrite($context->runId),
            function (array $row) use ($context, $capture, &$stored): array {
                DurableCloserOutcomes::mergeInto($context, $row['metadata']);
                $stored = $capture($context);

                return $stored->metadata;
            },
        );
    }

    /**
     * mergeCloserOutcomes() and then putMergedContext(), for a caller that does nothing
     * between them.
     *
     * @param  Closure(RunContext): RunContext  $capture  the context as it is stored
     */
    public function mergeAndPutContext(RunContext $context, ContextStore $store, Closure $capture): void
    {
        $this->putMergedContext($context, $this->mergeCloserOutcomes($context), $store, $capture);
    }

    /**
     * Read the run's context with a locking read, apply $change to it and write only the
     * row's metadata back (#733); nothing else of the row is written. The write lands
     * only while the metadata is still the text the read returned. If another write of
     * the run ran inside this transaction since then (a query listener or a hook that
     * closed another wait or dispatched a child), the row is read again, $change is
     * applied to it, and that is written: the other write is kept. Returns the context as written, for the history
     * the caller publishes from it.
     *
     * Call it inside the caller's transaction, once the run row is locked, as
     * loadContextForUpdate(). $change may run more than once, each time on a newer row.
     * A run with no context row fails, as loadContextForUpdate() does. $store is the caller's
     * own context store; one that is not the database store reads with loadContextForUpdate()
     * and writes with $put, as before.
     *
     * @param  Closure(RunContext): void  $change
     * @param  Closure(RunContext): void  $put  writes the whole context with a store that is not the database store
     */
    public function writeContextMetadata(string $runId, ContextStore $store, Closure $change, Closure $put): RunContext
    {
        if (! $store instanceof DatabaseContextStore) {
            $context = $this->loadContextForUpdate($runId);
            $change($context);
            $put($context);

            return $context;
        }

        $read = $store->findForWrite($runId);
        $context = $this->contextFromPayload($runId, $read['payload'] ?? null);
        $change($context);

        DurableContextWrite::write(
            $store->connection(),
            $runId,
            (string) $read['metadata_text'],
            $context->metadata,
            function (string $expected) use ($store, $runId, &$context): int {
                return $store->putMetadataIfUnchanged($runId, $context->metadata, $this->ttlSeconds(), $expected);
            },
            function () use ($store, $runId): ?array {
                $row = $store->findForWrite($runId);

                return $row === null ? null : ['metadata' => (array) $row['payload']['metadata'], 'metadata_text' => $row['metadata_text'], 'payload' => $row['payload']];
            },
            function (array $row) use ($runId, $change, &$context): array {
                $context = $this->contextFromPayload($runId, $row['payload']);
                $change($context);

                return $context->metadata;
            },
        );

        return $context;
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function contextFromPayload(string $runId, ?array $payload): RunContext
    {
        if ($payload === null) {
            throw new SwarmException("Durable run [{$runId}] is missing its persisted context.");
        }

        return RunContext::fromPayload($payload);
    }

    /**
     * What a wait opener or closer passes syncDurableState() as its lease. A step of the run
     * may be running, and its own history writes need the lease it holds (#638).
     *
     * Null releases the history lease, as before, where keeping it would do harm. Another
     * store cannot hold the run at its checkpoint, so the run would go past the open wait
     * once that commits; it repeats the step after the wait instead.
     *
     * A queued-hierarchical run's lease is its coordination lease. It is kept only for a
     * publish nested in the run's own fan-out, whose last history write needs it and then
     * clears it: released there, that write failed and the fan-out rolled back, taking the
     * published wait or signal with it (#740). Everywhere else the release is what stops a
     * worker that read the context before the publish from writing its older copy over it.
     * The status alone does not tell the two apart: a run released to fail with waits still
     * open is `waiting` again when one of them closes.
     *
     * @param  array<string, mixed>  $run
     */
    public function waitPublishLease(array $run): ?int
    {
        $keeps = $this->durableRuns instanceof DatabaseDurableRunStore
            && (! $this->isQueueHierarchicalParallel($run)
                || ($run['status'] === 'waiting' && $this->fanOuts->contains((string) $run['run_id'])));

        return $keeps ? DatabaseRunHistoryStore::KEEP_STEP_LEASE : null;
    }

    public function lastStepCitations(string $runId): CitationEvidence
    {
        return $this->historyStore->lastStepCitations($runId);
    }

    public function ttlSeconds(): int
    {
        return (int) $this->config->get('swarm.context.ttl', 3600);
    }

    /**
     * @param  array<string, mixed>  $run
     */
    public function hasTimedOut(array $run): bool
    {
        return Carbon::parse($run['timeout_at'], 'UTC')->isPast();
    }

    public function validateStepTimeoutSeconds(int $seconds): int
    {
        if ($seconds <= 0) {
            throw new SwarmException('Durable swarm step timeout must be a positive integer.');
        }

        return $seconds;
    }

    /**
     * Public lifecycle events keep `execution_mode: queue` for coordinated queued hierarchical runs.
     *
     * @param  array<string, mixed>  $run
     */
    public function publicLifecycleExecutionMode(array $run): string
    {
        if ($this->isQueueHierarchicalParallel($run)) {
            return ExecutionMode::Queue->value;
        }

        return ExecutionMode::Durable->value;
    }

    /**
     * @param  array<string, mixed>  $run
     */
    public function isQueueHierarchicalParallel(array $run): bool
    {
        return ($run['coordination_profile'] ?? CoordinationProfile::StepDurable->value) === CoordinationProfile::QueueHierarchicalParallel->value;
    }

    public function durationMillisecondsFor(string $runId): int
    {
        $history = $this->historyStore->find($runId);
        $startedAt = isset($history['started_at']) ? Carbon::parse($history['started_at'], 'UTC') : null;

        if ($startedAt === null) {
            return 1;
        }

        return max((int) $startedAt->diffInMilliseconds(Carbon::now('UTC')), 1);
    }

    /**
     * Resolve swarm_class from the durable run row.
     *
     * Used by DurableRunRecorder to source non-null swarm_class on every
     * durable.* audit emit rather than relying on the optional
     * RunContext::metadata['swarm_class'] mirror.
     */
    public function swarmClassFor(string $runId): string
    {
        return (string) $this->requireRun($runId)['swarm_class'];
    }

    /**
     * Resolve topology from the durable run row.
     *
     * Used by DurableRunRecorder to source non-null topology on every
     * durable.* audit emit rather than relying on the optional
     * RunContext::metadata['topology'] mirror.
     */
    public function topologyFor(string $runId): string
    {
        return (string) $this->requireRun($runId)['topology'];
    }
}
