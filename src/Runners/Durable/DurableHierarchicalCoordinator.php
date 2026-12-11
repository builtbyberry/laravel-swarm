<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Runners\Durable;

use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\ReleasesWaitingRunForFailure;
use BuiltByBerry\LaravelSwarm\Contracts\Swarm;
use BuiltByBerry\LaravelSwarm\Enums\DurableParallelFailurePolicy;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Memory\MemoryReplayCoordinator;
use BuiltByBerry\LaravelSwarm\Memory\MemorySnapshot;
use BuiltByBerry\LaravelSwarm\Memory\ReplaySwarmMemory;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Runners\DurableHierarchicalStepResult;
use BuiltByBerry\LaravelSwarm\Runners\HierarchicalRunner;
use BuiltByBerry\LaravelSwarm\Support\BranchWaitPayload;
use BuiltByBerry\LaravelSwarm\Support\DurableCloserOutcomes;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Support\SwarmCapture;
use BuiltByBerry\LaravelSwarm\Support\SwarmExecutionState;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;

/**
 * @internal
 */
class DurableHierarchicalCoordinator
{
    public function __construct(
        protected DurableRunStore $durableRuns,
        protected DatabaseRunHistoryStore $historyStore,
        protected ContextStore $contextStore,
        protected Connection $connection,
        protected SwarmCapture $capture,
        protected Application $application,
        protected DurableRunContext $runs,
        protected DurableBranchCoordinator $branches,
        protected HierarchicalRunner $hierarchical,
        protected DurableEagerDispatcher $eager,
        protected MemoryReplayCoordinator $coordinator,
        protected DurableBranchAdmission $admission,
        protected DurableJoinRelease $joinRelease,
    ) {}

    /**
     * @param  array<string, mixed>  $run
     */
    public function runStep(SwarmExecutionState $state, array $run, string $token, RunContext $context, int $stepLeaseSeconds, int $expectedStepIndex, callable $failCurrentRun): ?DurableHierarchicalStepResult
    {
        if (is_string($run['current_node_id'] ?? null) && $this->branchJoinShouldFail($run, $context, $run['current_node_id'])) {
            $failCurrentRun($run, $token, $context, $stepLeaseSeconds, $run['current_node_id']);

            return null;
        }

        /** @var DurableHierarchicalStepResult */
        return $this->coordinator->during(
            $state->swarm::class,
            $state->context->runId,
            $expectedStepIndex,
            function (?MemorySnapshot $existing, ?ReplaySwarmMemory $replay) use ($state, $expectedStepIndex, $run): DurableHierarchicalStepResult {
                $result = $this->hierarchical->runDurableStep($state, $expectedStepIndex, $run);
                $this->coordinator->commitMemory($replay, $state->context->runId);

                return $result;
            },
            $state->context,
        );
    }

    /**
     * @param  array<string, mixed>  $run
     */
    public function checkpointBranchWait(array $run, string $token, int $nextStepIndex, RunContext $context, int $stepLeaseSeconds, DurableHierarchicalStepResult $result, ?callable $withTransaction = null): void
    {
        $swarm = $this->application->make($run['swarm_class']);

        if (! $swarm instanceof Swarm) {
            throw new SwarmException("Unable to resolve durable swarm [{$run['swarm_class']}] from the container.");
        }

        $branches = array_map(fn (array $branch): array => $this->branches->withBranchRouting($swarm, $context, $branch, $run), $result->branches);

        $this->connection->transaction(function () use ($run, $token, $nextStepIndex, $context, $stepLeaseSeconds, $result, $branches, $withTransaction): void {
            // waitForBranches() first, and the history row after it: nothing the wait
            // closers write may be written before it in this transaction (the lock-order
            // rule on DurableRunStore::waitForBranches()).
            $captured = $this->capture->activeContext($context);
            $this->durableRuns->waitForBranches($run['run_id'], new BranchWaitPayload(
                executionToken: $token,
                nextStepIndex: $nextStepIndex,
                parentNodeId: (string) $result->waitingParentNodeId,
                context: $captured,
                ttlSeconds: $this->runs->ttlSeconds(),
                routeCursor: $result->routeCursor,
                routePlan: $result->routePlan,
                totalSteps: $result->totalSteps,
                branches: $branches,
            ));
            // waitForBranches() merged what a wait closer committed into the captured
            // context; a capture that returned a separate object hands it back here, so
            // the history and the boundary decision below keep it too (#652).
            if ($captured !== $context) {
                DurableCloserOutcomes::mergeInto($context, $captured->metadata);
            }
            $this->historyStore->syncDurableState($run['run_id'], 'running', $this->capture->context($context), $context->metadata, $this->runs->ttlSeconds(), false, $token, $stepLeaseSeconds);
            if ($withTransaction !== null) {
                ($withTransaction)();
            }
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $run
     */
    public function dispatchWaitingBoundary(array $run, bool $dispatchRecoverableBranches): void
    {
        if ($run['status'] !== 'waiting') {
            return;
        }

        $parentNodeId = $run['current_node_id'];

        if (! is_string($parentNodeId)) {
            return;
        }

        $branches = $this->durableRuns->branchesFor($run['run_id'], $parentNodeId);

        if ($this->branches->branchesAreTerminal($branches)) {
            // The join release owns the rest of the decision (open waits, an owed
            // fail_run failure); it reuses the branch rows read here.
            $this->joinRelease->releaseIfReady($run, $branches);

            return;
        }

        if (! $dispatchRecoverableBranches) {
            return;
        }

        // Branches the fan-out cap holds are not redispatched: the reconcile below
        // releases them into free slots (and the lease refuses them regardless).
        $held = $this->admission->heldBranchIds($run['run_id']);

        foreach ($branches as $branch) {
            if (! $this->branches->branchShouldBeRedispatched($branch) || in_array((string) $branch['branch_id'], $held, true)) {
                continue;
            }

            $connection = $branch['queue_connection'] ?? $run['queue_connection'];
            $queue = $branch['queue_name'] ?? $run['queue_name'];
            $this->eager->enqueueBranch($run['run_id'], (string) $branch['branch_id'], $connection, $queue);
        }

        if ($held !== []) {
            $this->admission->reconcileAfterCommit($run['run_id']);
        }
    }

    /**
     * @param  array<string, mixed>  $run
     */
    public function failWaitingParentFromBranches(array $run, RunContext $context, int $stepLeaseSeconds, callable $failCurrentRun): void
    {
        if ($run['status'] !== 'waiting') {
            return;
        }

        $parentNodeId = is_string($run['current_node_id'] ?? null) ? $run['current_node_id'] : null;
        $branches = $this->durableRuns->branchesFor($run['run_id'], $parentNodeId);
        $failed = array_values(array_filter($branches, static fn (array $branch): bool => ($branch['status'] ?? null) === 'failed'));

        if ($failed === []) {
            return;
        }

        // fail_run fails the parent at once, even while it has an open wait: failing is
        // terminal, not a move past the wait. Only the successful join waits for waits.
        // A store without the ReleasesWaitingRunForFailure capability falls back to the
        // join release, which refuses while a wait is open; a later swarm:recover sweep
        // can fail the parent once its waits have closed.
        $released = $this->durableRuns instanceof ReleasesWaitingRunForFailure
            ? $this->durableRuns->releaseWaitingRunForFailure($run['run_id'], (int) $run['next_step_index'])
            : $this->durableRuns->releaseWaitingRunForJoin($run['run_id'], (int) $run['next_step_index']);

        if (! $released) {
            return;
        }

        $fresh = $this->runs->requireRun($run['run_id']);
        $token = $this->durableRuns->acquireLease($run['run_id'], (int) $fresh['next_step_index'], $stepLeaseSeconds);

        if ($token === null) {
            return;
        }

        $failCurrentRun($fresh, $token, $context, $stepLeaseSeconds, $parentNodeId);
    }

    /**
     * @param  array<string, mixed>  $run
     */
    public function branchJoinShouldFail(array $run, RunContext $context, string $parentNodeId): bool
    {
        $branches = $this->durableRuns->branchesFor($run['run_id'], $parentNodeId);

        if (! $this->branches->branchesAreTerminal($branches)) {
            return false;
        }

        $failed = array_values(array_filter($branches, static fn (array $branch): bool => ($branch['status'] ?? null) === 'failed'));

        if ($failed === []) {
            return false;
        }

        $completed = array_values(array_filter($branches, static fn (array $branch): bool => ($branch['status'] ?? null) === 'completed'));
        $policy = $this->branches->parallelFailurePolicy($context);

        return $policy !== DurableParallelFailurePolicy::PartialSuccess || $completed === [];
    }
}
