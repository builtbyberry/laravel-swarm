<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Runners;

use BuiltByBerry\LaravelSwarm\Audit\SwarmAuditDispatcher;
use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\StoresDurableNativeStepResults;
use BuiltByBerry\LaravelSwarm\Exceptions\RequiredChildSwarmFailedException;
use BuiltByBerry\LaravelSwarm\Exceptions\RequiredChildSwarmOpenException;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Responses\SwarmResponse;
use BuiltByBerry\LaravelSwarm\Responses\SwarmStep;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableNodeStreamRecorder;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableRunContext;
use BuiltByBerry\LaravelSwarm\Support\DurableCloserOutcomes;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Support\SwarmCapture;
use Illuminate\Database\Connection;
use Throwable;

/**
 * @internal Durable execution persistence coordinator. Not part of the public package API.
 */
class DurableRunRecorder
{
    public function __construct(
        protected DurableRunStore $durableRuns,
        protected DatabaseRunHistoryStore $historyStore,
        protected ContextStore $contextStore,
        protected ArtifactRepository $artifactRepository,
        protected Connection $connection,
        protected SwarmCapture $capture,
        protected DurableRunContext $runs,
        protected SwarmAuditDispatcher $audit,
        protected DurableNodeStreamRecorder $nodeStream,
    ) {}

    public function fail(string $runId, string $token, Throwable $exception, RunContext $context, int $stepLeaseSeconds): void
    {
        $this->connection->transaction(function () use ($runId, $token, $exception, $context): void {
            $this->durableRuns->markFailed($runId, $token, $this->capture->failureArray($exception, [
                'timed_out' => $this->isTimeout($exception),
            ], $context));
            // A wait closer may have committed since this context was loaded; merged in
            // under the run row markFailed() holds, so the terminal context keeps it (#652).
            // Written conditionally (#733): a child's outcome can still be delivered inside
            // this transaction, as no status gates it, and is kept.
            $this->runs->mergeAndPutContext($context, $this->contextStore, fn (RunContext $context): RunContext => $this->capture->terminalContext($context));
            // Not guarded by the history row's own lease (#720): it may be one a dead worker,
            // or a fan-out that began long ago, left to expire. markFailed() has checked the
            // durable lease, which decides who may end the run, and a history that has
            // already ended is left alone.
            $open = $this->historyStore->isOpen($runId);
            $this->historyStore->fail($runId, $exception, $this->ttlSeconds());

            if ($open) {
                $this->historyStore->keepNestedCloses($runId, endedAs: 'failed');
            }
        });
        $this->audit->emit('durable.failed', [
            'run_id' => $runId,
            'parent_run_id' => $context->metadata['parent_run_id'] ?? null,
            'swarm_class' => $this->runs->swarmClassFor($runId),
            'topology' => $this->runs->topologyFor($runId),
            'execution_mode' => 'durable',
            'status' => 'failed',
            'exception_class' => $exception::class,
            'timed_out' => $this->isTimeout($exception),
            'duration_ms' => $this->runs->durationMillisecondsFor($runId),
        ]);
    }

    protected function isTimeout(Throwable $exception): bool
    {
        // Its message carries a class name and a run id, either of which may say "timeout".
        return ! $exception instanceof RequiredChildSwarmFailedException
            && str_contains(strtolower($exception->getMessage()), 'timeout');
    }

    public function cancel(string $runId, string $token, RunContext $context, ?SwarmStep $step = null): void
    {
        $this->connection->transaction(function () use ($runId, $token, $context, $step): void {
            $this->persistStepArtifacts($runId, $step);
            $this->durableRuns->markCancelled($runId, $token);
            // A wait closer may have committed since this context was loaded; merged in
            // under the run row markCancelled() holds, so the terminal context and the
            // history below keep it (#652). Written conditionally (#733): a child's outcome
            // can still be delivered inside this transaction, as no status gates it, and is
            // kept.
            $this->runs->mergeAndPutContext($context, $this->contextStore, fn (RunContext $context): RunContext => $this->capture->terminalContext($context));
            $open = $this->historyStore->isOpen($runId);
            $this->historyStore->syncDurableState($runId, 'cancelled', $this->capture->context($context), $context->metadata, $this->ttlSeconds(), true);

            if ($open) {
                $this->historyStore->keepNestedCloses($runId, endedAs: 'cancelled');
            }
        });
        $this->audit->emit('durable.cancelled', [
            'run_id' => $runId,
            'parent_run_id' => $context->metadata['parent_run_id'] ?? null,
            'swarm_class' => $this->runs->swarmClassFor($runId),
            'topology' => $this->runs->topologyFor($runId),
            'execution_mode' => 'durable',
            'status' => 'cancelled',
            'duration_ms' => $this->runs->durationMillisecondsFor($runId),
        ]);
    }

    public function pauseAtBoundary(string $runId, string $token, RunContext $context): void
    {
        $this->connection->transaction(function () use ($runId, $token, $context): void {
            $this->durableRuns->markPaused($runId, $token);
            $this->runs->mergeCloserOutcomes($context);
            $this->historyStore->syncDurableState($runId, 'paused', $this->capture->context($context), $context->metadata, $this->ttlSeconds(), false);
        });
        $this->audit->emit('durable.paused', [
            'run_id' => $runId,
            'parent_run_id' => $context->metadata['parent_run_id'] ?? null,
            'swarm_class' => $this->runs->swarmClassFor($runId),
            'topology' => $this->runs->topologyFor($runId),
            'execution_mode' => 'durable',
            'status' => 'paused',
        ]);
    }

    /**
     * Complete the run, unless a child it requires decides otherwise. That is settled here,
     * with the run row held and before anything is written, so a child that is opened or
     * ends while the last step finishes is never missed (#638).
     *
     * @throws RequiredChildSwarmFailedException a required child failed or was cancelled
     * @throws RequiredChildSwarmOpenException a required child has not ended
     */
    public function complete(string $runId, string $token, RunContext $context, SwarmResponse $capturedResponse, int $stepLeaseSeconds, ?SwarmStep $step = null, ?callable $withTransaction = null, bool $durableStreaming = false): void
    {
        $this->connection->transaction(function () use ($runId, $token, $context, $capturedResponse, $stepLeaseSeconds, $step, $withTransaction, $durableStreaming): void {
            $this->lockOwnedRun($runId, $token);
            $this->assertNoRequiredChildOutstanding($runId);
            // A wait may have closed since the step loaded its context (#638).
            $metadataText = $this->runs->mergeCloserOutcomes($context);
            $this->persistStepArtifacts($runId, $step);
            $this->durableRuns->markCompleted($runId, $token);
            // A close nested in this transaction since that read is merged in too (#733).
            $this->runs->putMergedContext($context, $metadataText, $this->contextStore, fn (RunContext $context): RunContext => $this->capture->terminalContext($context));
            $capturedResponse = DurableCloserOutcomes::inResponse($capturedResponse, $context);
            $this->historyStore->complete($runId, $capturedResponse, $this->ttlSeconds(), $token, $stepLeaseSeconds);
            // Seal the final node (#678). The terminal step completes the run instead
            // of checkpointing it, so without this barrier its streamed events, and a
            // fan-out generation whose join completes the run, would stay above every
            // barrier and never graduate. It is written in the same lease-fenced
            // transaction as markCompleted(), after it, so a worker that lost its lease
            // writes no barrier. Only the step advancer passes the pinned value: a
            // top-level Topology::Parallel run keeps its documented unsealed branch
            // events (docs/durable-execution.md).
            $this->nodeStream->sealNodeBoundary($runId, $durableStreaming);
            if ($withTransaction !== null) {
                ($withTransaction)();
            }
            $this->historyStore->keepNestedCloses($runId, endedAs: 'completed');
        });
        $this->audit->emit('durable.completed', [
            'run_id' => $runId,
            'parent_run_id' => $context->metadata['parent_run_id'] ?? null,
            'swarm_class' => $this->runs->swarmClassFor($runId),
            'topology' => $this->runs->topologyFor($runId),
            'execution_mode' => 'durable',
            'status' => 'completed',
            'duration_ms' => $this->runs->durationMillisecondsFor($runId),
        ]);
    }

    /**
     * Complete a queued-hierarchical coordination run after its join (#678). The
     * branches ran through the durable branch advancer and the post-join walk ran
     * on the queue, so the run is completed here rather than by complete(). The
     * seal is written in the same transaction as markCompleted(), after it, so a
     * lease lost to another worker writes neither. `$durableStreaming` is the value
     * pinned on the run row (#310). No-op seal unless the run pinned it on.
     */
    public function completeCoordination(string $runId, string $token, bool $durableStreaming): void
    {
        $this->connection->transaction(function () use ($runId, $token, $durableStreaming): void {
            $this->durableRuns->markCompleted($runId, $token);
            $this->nodeStream->sealNodeBoundary($runId, $durableStreaming);
        });
    }

    public function checkpointHierarchical(
        string $runId,
        string $token,
        int $nextStepIndex,
        RunContext $context,
        int $stepLeaseSeconds,
        DurableHierarchicalStepResult $result,
        ?SwarmStep $step = null,
        ?callable $withTransaction = null,
        bool $durableStreaming = false,
    ): void {
        $this->connection->transaction(function () use ($runId, $token, $nextStepIndex, $context, $stepLeaseSeconds, $result, $step, $withTransaction, $durableStreaming): void {
            // The run row first, then context and history (#655). See lockOwnedRun().
            $this->lockOwnedRun($runId, $token);
            $waitsUncounted = $this->waitsUncounted($runId);
            // A wait may have closed since the step loaded its context (#638).
            $this->runs->mergeCloserOutcomes($context);
            $method = $this->durableRuns instanceof StoresDurableNativeStepResults
                ? 'checkpointHierarchicalStepWithNativeResult'
                : 'checkpointHierarchicalStep';
            $captured = $this->capture->activeContext($context);
            $this->durableRuns->{$method}(
                runId: $runId,
                executionToken: $token,
                nextStepIndex: $nextStepIndex,
                context: $captured,
                ttlSeconds: $this->ttlSeconds(),
                routeCursor: $result->routeCursor,
                routePlan: $result->routePlan,
                nodeOutput: $result->nodeOutput,
                totalSteps: $result->totalSteps,
                clearBranchParentNodeIds: $result->clearBranchParentNodeIds,
            );
            // The store merges into what it writes any close nested in this transaction since
            // that read (#733); the history below carries it too.
            if ($captured !== $context) {
                DurableCloserOutcomes::mergeInto($context, $captured->metadata);
            }
            $this->historyStore->syncDurableState($runId, 'pending', $this->capture->context($context), $context->metadata, $this->ttlSeconds(), false, $token, $stepLeaseSeconds);
            $this->persistStepArtifacts($runId, $step);
            // Seal the just-committed node's streamed events in the SAME lease-fenced
            // transaction as the cursor advance (#298 F1/F5) — the hierarchical twin
            // of checkpointSequential's seal. An uncommitted (crashed) node can never
            // be sealed beside its fresh attempt: its events stay above the last
            // committed barrier, unsealed and retractable on resume. `$durableStreaming`
            // is the value pinned on the run row (#310), threaded in by the caller so
            // the seal and the advancer's void share one source of truth and never
            // disagree. No-op unless the run pinned the opt-in on.
            //
            // Seal-on-join (#312 gate H2): this same checkpoint also seals durable
            // PARALLEL branches — the branch generation is sealed by the parent's NEXT
            // hierarchical checkpoint after the join, never at branch commit. The
            // run-scoped barrier graduates everything below it, so this single seal
            // fences every committed branch attempt. Safe because the join gate
            // (DurableHierarchicalCoordinator::dispatchWaitingBoundary) only releases the
            // parent once branchesAreTerminal() — a retrying branch stays pending and
            // blocks the join, so nothing is in-flight at seal time. A per-branch seal
            // would prematurely seal a concurrent sibling's in-flight window.
            $this->nodeStream->sealNodeBoundary($runId, $durableStreaming);
            if ($withTransaction !== null) {
                ($withTransaction)($waitsUncounted);
            }
            $this->historyStore->keepNestedCloses($runId, followRun: true);
        }, attempts: 3);
        $this->audit->emit('durable.checkpointed_hierarchical', [
            'run_id' => $runId,
            'parent_run_id' => $context->metadata['parent_run_id'] ?? null,
            'swarm_class' => $this->runs->swarmClassFor($runId),
            'topology' => $this->runs->topologyFor($runId),
            'execution_mode' => 'durable',
            'status' => 'checkpointed',
            'next_step_index' => $nextStepIndex,
        ]);
    }

    public function checkpointSequential(string $runId, string $token, int $nextStepIndex, RunContext $context, int $stepLeaseSeconds, bool $durableStreaming, ?callable $withTransaction = null): void
    {
        $this->connection->transaction(function () use ($runId, $token, $nextStepIndex, $context, $stepLeaseSeconds, $durableStreaming, $withTransaction): void {
            // The run row before the history row (#655). See lockOwnedRun().
            $this->lockOwnedRun($runId, $token);
            $waitsUncounted = $this->waitsUncounted($runId);
            // A wait may have closed since the step loaded its context (#638).
            $metadataText = $this->runs->mergeCloserOutcomes($context);
            // The step's output becomes the next input in the transaction that moves the run
            // past the step. Saved any earlier, a step that runs again because its checkpoint
            // did not commit would receive its own output (#726). A close nested in this
            // transaction since that read is merged in too (#733).
            $this->runs->putMergedContext($context, $metadataText, $this->contextStore, fn (RunContext $context): RunContext => $this->capture->activeContext($context));
            $this->historyStore->syncDurableState($runId, 'pending', $this->capture->context($context), $context->metadata, $this->ttlSeconds(), false, $token, $stepLeaseSeconds);
            $this->durableRuns->releaseForNextStep($runId, $token, $nextStepIndex);
            // Seal the just-committed node's streamed events in the SAME lease-fenced
            // transaction as the cursor advance (#298 F1/F5), so an uncommitted node
            // can never be sealed beside its fresh attempt. `$durableStreaming` is the
            // value pinned on the run row (#310), threaded in from the already-loaded
            // run by the caller — the single source of truth this seal shares with the
            // advancer's void, so seal and void never disagree and the commit txn does
            // not re-hydrate the run just to read one bool. No-op unless it pinned on.
            $this->nodeStream->sealNodeBoundary($runId, $durableStreaming);
            if ($withTransaction !== null) {
                ($withTransaction)($waitsUncounted);
            }
            $this->historyStore->keepNestedCloses($runId, followRun: true);
        }, attempts: 3);
        $this->audit->emit('durable.checkpointed', [
            'run_id' => $runId,
            'parent_run_id' => $context->metadata['parent_run_id'] ?? null,
            'swarm_class' => $this->runs->swarmClassFor($runId),
            'topology' => $this->runs->topologyFor($runId),
            'execution_mode' => 'durable',
            'status' => 'checkpointed',
            'next_step_index' => $nextStepIndex,
        ]);
    }

    /**
     * Keep a run that has just checkpointed waiting while one of its waits is open, and
     * publish that to its history. Returns whether the run is held; a held run's next step
     * is dispatched by the close of its last open wait, not by this checkpoint (#658). Not
     * called once a required child has failed (#638).
     *
     * Called inside the checkpoint transaction, after the cursor is written. A run on any
     * store but the bundled one is never held.
     */
    public function holdForOpenWait(string $runId, RunContext $context): bool
    {
        if (! $this->durableRuns instanceof DatabaseDurableRunStore || ! $this->durableRuns->holdNextStepForOpenWait($runId)) {
            return false;
        }

        $this->publishHeld($runId, $context);

        return true;
    }

    /**
     * holdForOpenWait() for a run that does not count its waits (#638).
     */
    public function holdUncountedRun(string $runId, RunContext $context): bool
    {
        if (! $this->durableRuns instanceof DatabaseDurableRunStore || ! $this->durableRuns->holdUncountedRun($runId)) {
            return false;
        }

        $this->publishHeld($runId, $context);

        return true;
    }

    /**
     * holdForOpenWait() for a run whose last step is saved and that still waits for a
     * required child (#638).
     */
    public function holdForRequiredChild(string $runId, RunContext $context): bool
    {
        if (! $this->durableRuns instanceof DatabaseDurableRunStore || ! $this->durableRuns->holdForRequiredChild($runId)) {
            return false;
        }

        $this->publishHeld($runId, $context);

        return true;
    }

    private function publishHeld(string $runId, RunContext $context): void
    {
        $this->historyStore->syncDurableState($runId, 'waiting', $this->capture->context($context), $context->metadata, $this->ttlSeconds(), false);
    }

    /**
     * The first required child of the run that failed or was cancelled. Only the bundled
     * store can require a child.
     *
     * @return array{child_run_id: string, child_swarm_class: string, status: 'failed'|'cancelled'}|null
     */
    public function failedRequiredChild(string $runId): ?array
    {
        return $this->durableRuns instanceof DatabaseDurableRunStore ? $this->durableRuns->failedRequiredChild($runId) : null;
    }

    /**
     * Whether the run was published as waiting while its step ran, and does not count its
     * waits, so that holdForOpenWait() would not hold it (#638). Read before the checkpoint
     * writes the run and its history. A wait opened before the step, or through the store
     * alone, publishes nothing, and does not by itself hold such a run.
     */
    private function waitsUncounted(string $runId): bool
    {
        return $this->durableRuns instanceof DatabaseDurableRunStore
            && $this->durableRuns->waitsUncounted($runId)
            && $this->historyStore->isPublishedAsWaiting($runId);
    }

    private function assertNoRequiredChildOutstanding(string $runId): void
    {
        if (! $this->durableRuns instanceof DatabaseDurableRunStore) {
            return;
        }

        $child = $this->durableRuns->failedRequiredChild($runId);

        if ($child !== null) {
            throw new RequiredChildSwarmFailedException($child['child_run_id'], $child['child_swarm_class'], $child['status']);
        }

        if ($this->durableRuns->awaitsRequiredChild($runId)) {
            throw new RequiredChildSwarmOpenException($runId);
        }
    }

    /**
     * Take the run row under the step's lease, as the first write of a checkpoint
     * transaction, so this checkpoint holds the run row before it writes the context
     * and history rows. Written history-first, the checkpoint deadlocked with a wait
     * closing on the same run (#655). A lost lease throws LostDurableLeaseException
     * here, before this checkpoint writes anything.
     */
    protected function lockOwnedRun(string $runId, string $token): void
    {
        if ($this->durableRuns instanceof DatabaseDurableRunStore) {
            $this->durableRuns->lockOwnedRun($runId, $token);

            return;
        }

        // An ownership check only: it takes no lock. Durable dispatch requires a
        // DatabaseDurableRunStore (DispatchValidator::ensureDatabaseDurableInfrastructure()),
        // so only a run already in flight when the application rebinds the store gets here.
        $this->durableRuns->assertOwned($runId, $token);
    }

    protected function persistStepArtifacts(string $runId, ?SwarmStep $step): void
    {
        if ($step === null || ! $this->capture->capturesArtifacts()) {
            return;
        }

        $this->artifactRepository->storeMany($runId, $step->artifacts, $this->ttlSeconds());
    }

    protected function ttlSeconds(): int
    {
        return $this->runs->ttlSeconds();
    }
}
