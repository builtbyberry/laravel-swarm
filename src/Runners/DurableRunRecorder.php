<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Runners;

use BuiltByBerry\LaravelSwarm\Audit\SwarmAuditDispatcher;
use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\StoresDurableNativeStepResults;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Responses\SwarmResponse;
use BuiltByBerry\LaravelSwarm\Responses\SwarmStep;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableNodeStreamRecorder;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableRunContext;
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
        $this->connection->transaction(function () use ($runId, $token, $exception, $context, $stepLeaseSeconds): void {
            $this->durableRuns->markFailed($runId, $token, $this->capture->failureArray($exception, [
                'timed_out' => str_contains(strtolower($exception->getMessage()), 'timeout'),
            ], $context));
            // A wait closer may have committed since this context was loaded; merged in
            // under the run row markFailed() holds, so the terminal context keeps it (#652).
            $this->runs->mergeCloserOutcomes($context);
            $this->contextStore->put($this->capture->terminalContext($context), $this->ttlSeconds());
            $historyRow = $this->historyStore->find($runId);
            $historyToken = is_array($historyRow) ? ($historyRow['execution_token'] ?? null) : null;
            $this->historyStore->fail($runId, $exception, $this->ttlSeconds(), $historyToken, $stepLeaseSeconds);
        });
        $this->audit->emit('durable.failed', [
            'run_id' => $runId,
            'parent_run_id' => $context->metadata['parent_run_id'] ?? null,
            'swarm_class' => $this->runs->swarmClassFor($runId),
            'topology' => $this->runs->topologyFor($runId),
            'execution_mode' => 'durable',
            'status' => 'failed',
            'exception_class' => $exception::class,
            'timed_out' => str_contains(strtolower($exception->getMessage()), 'timeout'),
            'duration_ms' => $this->runs->durationMillisecondsFor($runId),
        ]);
    }

    public function cancel(string $runId, string $token, RunContext $context, ?SwarmStep $step = null): void
    {
        $this->connection->transaction(function () use ($runId, $token, $context, $step): void {
            $this->persistStepArtifacts($runId, $step);
            $this->durableRuns->markCancelled($runId, $token);
            // A wait closer may have committed since this context was loaded; merged in
            // under the run row markCancelled() holds, so the terminal context and the
            // history below keep it (#652).
            $this->runs->mergeCloserOutcomes($context);
            $this->contextStore->put($this->capture->terminalContext($context), $this->ttlSeconds());
            $this->historyStore->syncDurableState($runId, 'cancelled', $this->capture->context($context), $context->metadata, $this->ttlSeconds(), true);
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

    public function complete(string $runId, string $token, RunContext $context, SwarmResponse $capturedResponse, int $stepLeaseSeconds, ?SwarmStep $step = null, ?callable $withTransaction = null): void
    {
        $this->connection->transaction(function () use ($runId, $token, $context, $capturedResponse, $stepLeaseSeconds, $step, $withTransaction): void {
            $this->persistStepArtifacts($runId, $step);
            $this->durableRuns->markCompleted($runId, $token);
            $this->contextStore->put($this->capture->terminalContext($context), $this->ttlSeconds());
            $this->historyStore->complete($runId, $capturedResponse, $this->ttlSeconds(), $token, $stepLeaseSeconds);
            if ($withTransaction !== null) {
                ($withTransaction)();
            }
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
            // Run, then context, then history: the order every wait closer takes (#655).
            // The store's checkpoint writes the context row before its run update, so the
            // run row is taken first, here.
            $this->lockOwnedRun($runId, $token);
            $method = $this->durableRuns instanceof StoresDurableNativeStepResults
                ? 'checkpointHierarchicalStepWithNativeResult'
                : 'checkpointHierarchicalStep';
            $this->durableRuns->{$method}(
                runId: $runId,
                executionToken: $token,
                nextStepIndex: $nextStepIndex,
                context: $this->capture->activeContext($context),
                ttlSeconds: $this->ttlSeconds(),
                routeCursor: $result->routeCursor,
                routePlan: $result->routePlan,
                nodeOutput: $result->nodeOutput,
                totalSteps: $result->totalSteps,
                clearBranchParentNodeIds: $result->clearBranchParentNodeIds,
            );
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
                ($withTransaction)();
            }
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
            // The run row before the history row: the order every wait closer takes (#655).
            $this->lockOwnedRun($runId, $token);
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
                ($withTransaction)();
            }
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
     * Take the run row under the step's lease, as the first write of a checkpoint
     * transaction, so the checkpoint holds the run row before the context and history
     * rows: the order every wait closer takes (it closes its wait, then takes the run row,
     * then publishes to the context and history). A checkpoint that wrote the history row
     * first deadlocked with a closer that held the run row and asked for history (#655).
     * A lost lease throws LostDurableLeaseException here, before anything is written.
     */
    protected function lockOwnedRun(string $runId, string $token): void
    {
        if ($this->durableRuns instanceof DatabaseDurableRunStore) {
            $this->durableRuns->lockOwnedRun($runId, $token);

            return;
        }

        // An ownership check only: it takes no lock. Not reached by a durable run, which
        // requires a DatabaseDurableRunStore (DispatchValidator::ensureDatabaseDurableInfrastructure()).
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
