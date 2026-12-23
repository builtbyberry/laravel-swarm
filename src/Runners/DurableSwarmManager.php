<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Runners;

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\Swarm;
use BuiltByBerry\LaravelSwarm\Contracts\SwarmOperator;
use BuiltByBerry\LaravelSwarm\Enums\CoordinationProfile;
use BuiltByBerry\LaravelSwarm\Enums\DurableParallelFailurePolicy;
use BuiltByBerry\LaravelSwarm\Enums\Topology;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Responses\DurableCancelResult;
use BuiltByBerry\LaravelSwarm\Responses\DurableChildRun;
use BuiltByBerry\LaravelSwarm\Responses\DurablePauseResult;
use BuiltByBerry\LaravelSwarm\Responses\DurableResumeResult;
use BuiltByBerry\LaravelSwarm\Responses\DurableRunDetail;
use BuiltByBerry\LaravelSwarm\Responses\DurableSignalResult;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableBoundaryCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableBranchAdvancer;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableBranchCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableChildSwarmCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableJobDispatcher;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableLifecycleController;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableManagerCollaboratorFactory;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableRecoveryCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableRetryHandler;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableRunInspector;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableSignalHandler;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableStepAdvancer;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableSwarmStarter;
use BuiltByBerry\LaravelSwarm\Runners\Durable\QueuedHierarchicalDurableCoordinator;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Support\SwarmCapture;
use BuiltByBerry\LaravelSwarm\Support\SwarmExecutionState;
use BuiltByBerry\LaravelSwarm\Support\SwarmPayloadLimits;
use Closure;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;

// DurableSignalHandler, DurableRetryHandler, DurableRunInspector, and DurableRunRecorder are
// intentionally NOT constructor-injected. They are built by DurableManagerCollaboratorFactory
// so that all graph members share a single DurableRunContext and DurablePayloadCapture instance.

/**
 * @phpstan-import-type SwarmTaskInput from \BuiltByBerry\LaravelSwarm\Support\PhpStanTypeAliases
 *
 * @internal
 */
class DurableSwarmManager
{
    protected DurableSignalHandler $signalHandler;

    protected DurableRetryHandler $retryHandler;

    protected DurableRunInspector $inspector;

    protected DurableRunRecorder $recorder;

    protected DurableJobDispatcher $jobs;

    protected DurableSwarmStarter $starter;

    protected QueuedHierarchicalDurableCoordinator $queuedHierarchical;

    protected DurableBoundaryCoordinator $boundary;

    protected DurableBranchCoordinator $branches;

    protected DurableChildSwarmCoordinator $children;

    protected DurableLifecycleController $lifecycle;

    protected DurableRecoveryCoordinator $recovery;

    protected DurableHierarchicalCoordinator $hierarchicalCoordinator;

    protected DurableStepAdvancer $advancer;

    protected DurableBranchAdvancer $branchAdvancer;

    public function __construct(
        protected ConfigRepository $config,
        protected DurableRunStore $durableRuns,
        protected DatabaseRunHistoryStore $historyStore,
        protected ContextStore $contextStore,
        protected ArtifactRepository $artifactRepository,
        protected Dispatcher $events,
        protected SequentialRunner $sequential,
        protected HierarchicalRunner $hierarchical,
        protected StaticHierarchicalRunner $staticHierarchical,
        protected SwarmStepRecorder $stepsRecorder,
        protected Connection $connection,
        protected SwarmCapture $capture,
        protected SwarmPayloadLimits $limits,
        protected Application $application,
    ) {
        $collaborators = $this->application->make(DurableManagerCollaboratorFactory::class)->make(
            $this->config,
            $this->durableRuns,
            $this->historyStore,
            $this->contextStore,
            $this->artifactRepository,
            $this->events,
            $this->sequential,
            $this->hierarchical,
            $this->staticHierarchical,
            $this->stepsRecorder,
            $this->connection,
            $this->capture,
            $this->limits,
            $this->application,
        );

        $this->signalHandler = $collaborators->signalHandler;
        $this->retryHandler = $collaborators->retryHandler;
        $this->inspector = $collaborators->inspector;
        $this->recorder = $collaborators->recorder;
        $this->jobs = $collaborators->jobs;
        $this->starter = $collaborators->starter;
        $this->queuedHierarchical = $collaborators->queuedHierarchical;
        $this->boundary = $collaborators->boundary;
        $this->branches = $collaborators->branches;
        $this->children = $collaborators->children;
        $this->lifecycle = $collaborators->lifecycle;
        $this->recovery = $collaborators->recovery;
        $this->hierarchicalCoordinator = $collaborators->hierarchical;
        $this->advancer = $collaborators->advancer;
        $this->branchAdvancer = $collaborators->branchAdvancer;
    }

    public function start(Swarm $swarm, RunContext $context, Topology $topology, int $timeoutSeconds, int $totalSteps, DurableParallelFailurePolicy $parallelFailurePolicy = DurableParallelFailurePolicy::CollectFailures): DurableSwarmStart
    {
        return $this->starter->start($swarm, $context, $topology, $timeoutSeconds, $totalSteps, $parallelFailurePolicy);
    }

    public function enterQueueHierarchicalParallelCoordination(SwarmExecutionState $state, QueueHierarchicalParallelBoundary $boundary): void
    {
        $this->queuedHierarchical->enter($state, $boundary);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $runId): ?array
    {
        return $this->inspector->find($runId);
    }

    public function inspect(string $runId): DurableRunDetail
    {
        return $this->inspector->inspect($runId);
    }

    /**
     * @param  array<string, bool|int|float|string|null>  $labels
     * @return array<int, DurableRunDetail>
     */
    public function inspectByLabels(array $labels, int $limit = 50): array
    {
        return $this->inspector->inspectByLabels($labels, $limit);
    }

    /**
     * @param  array<string, bool|int|float|string|null>  $labels
     */
    public function updateLabels(string $runId, array $labels): void
    {
        $this->inspector->updateLabels($runId, $labels);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public function updateDetails(string $runId, array $details): void
    {
        $this->inspector->updateDetails($runId, $details);
    }

    public function signal(string $runId, string $name, mixed $payload = null, ?string $idempotencyKey = null): DurableSignalResult
    {
        return $this->signalHandler->signal($runId, $name, $payload, $idempotencyKey);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function wait(string $runId, string $name, ?string $reason = null, ?int $timeoutSeconds = null, array $metadata = []): void
    {
        $this->signalHandler->wait($runId, $name, $reason, $timeoutSeconds, $metadata);
    }

    /**
     * @param  array<string, mixed>  $progress
     */
    public function recordProgress(string $runId, ?string $branchId = null, array $progress = []): void
    {
        $this->inspector->recordProgress($runId, $branchId, $progress);
    }

    /**
     * @param  string|array<string, mixed>|RunContext  $task
     * @param  bool  $required  Fail the parent if this child fails or is cancelled, instead of continuing it.
     */
    public function dispatchChildSwarm(string $parentRunId, string $childSwarmClass, string|array|RunContext $task, ?string $dedupeKey = null, bool $required = false): DurableChildRun
    {
        return $this->children->dispatchChildSwarm($parentRunId, $childSwarmClass, $task, $dedupeKey, required: $required);
    }

    public function pause(string $runId): DurablePauseResult
    {
        return $this->lifecycle->pause($runId);
    }

    public function resume(string $runId): DurableResumeResult
    {
        return $this->lifecycle->resume($runId, function (array $waiting): bool {
            $this->dispatchWaitingBoundary($waiting, true);

            return true;
        });
    }

    public function cancel(string $runId): DurableCancelResult
    {
        return $this->lifecycle->cancel($runId, function (string $childRunId): bool {
            $this->cancel($childRunId);

            return true;
        });
    }

    /**
     * See {@see SwarmOperator::recover()}
     * for when a failure inside an application transaction is rethrown.
     *
     * @return array<int, string>
     *
     * @throws \Throwable when a join step loses the application's transaction, or a
     *                    wait-timeout close inside it fails and its savepoint cannot be
     *                    rolled back
     */
    public function recover(?string $runId = null, ?string $swarmClass = null, int $limit = 50): array
    {
        // Ordinary recovery redispatches committed work directly. Waiting-join releases
        // instead commit their new continuation intent through the shared join release:
        // see DurableRecoveryCoordinator::recover() and DurableJoinRelease::releaseIfReady().
        return $this->recovery->recover(
            $runId,
            $swarmClass,
            $limit,
            fn (string $runId, int $stepIndex, ?string $connection = null, ?string $queue = null) => $this->jobs->dispatchStep($runId, $stepIndex, $connection, $queue),
            fn (string $runId, string $branchId, ?string $connection = null, ?string $queue = null) => $this->jobs->dispatchBranch($runId, $branchId, $connection, $queue),
            // A fail_run branch failure whose worker never failed the parent: fail it the
            // same way that worker would have.
            fn (array $run, RunContext $context, int $stepLeaseSeconds) => $this->hierarchicalCoordinator->failWaitingParentFromBranches(
                $run,
                $context,
                $stepLeaseSeconds,
                fn (array $freshRun, string $token, RunContext $context, int $stepLeaseSeconds, ?string $parentNodeId) => $this->advancer->failCurrentRunFromBranchFailures($freshRun, $token, $context, $stepLeaseSeconds, $parentNodeId),
            ),
        );
    }

    /**
     * Apply the durable parallel failure policy at a queued-hierarchical join before
     * its continuation runs, as DurableHierarchicalCoordinator::runStep() does for the
     * step-durable join: the same branchJoinShouldFail() decides, and the same
     * DurableRunTerminalHandler::failCurrentRunFromBranchFailures() writes the failure,
     * so both profiles leave the same record and events.
     *
     * Returns true when the join must fail, whether or not this call failed it: the
     * caller must then not run the continuation. The run is failed under the durable
     * row's lease, taken with LeaseManager::acquireCoordinationLease(). When
     * another holder has that lease nothing is written; the caller's history
     * continuation lease stays held until it expires, and swarm:recover then
     * re-dispatches the resume, which decides again. A worker that dies between taking
     * the durable lease and the failure commit leaves the same shape: nothing written,
     * both leases left to expire, and the run failed by the resume recovery sends.
     *
     * @internal Called by SwarmRunner::resumeQueuedHierarchicalAfterJoin().
     */
    public function failQueueHierarchicalJoinIfPolicyFails(string $runId, RunContext $context): bool
    {
        $run = $this->durableRuns->find($runId);

        if ($run === null
            || ($run['coordination_profile'] ?? '') !== CoordinationProfile::QueueHierarchicalParallel->value
            || ! is_string($run['current_node_id'] ?? null)) {
            return false;
        }

        $parentNodeId = $run['current_node_id'];

        if (! $this->hierarchicalCoordinator->branchJoinShouldFail($run, $context, $parentNodeId)) {
            return false;
        }

        $lease = LeaseManager::acquireCoordinationLease($this->durableRuns, $run);

        if ($lease === null) {
            return true;
        }

        $fresh = $this->durableRuns->find($runId) ?? $run;
        $this->advancer->failCurrentRunFromBranchFailures($fresh, $lease['token'], $context, $lease['step_timeout'], $parentNodeId);

        return true;
    }

    /**
     * Mark a queued-hierarchical coordination run completed under a freshly
     * acquired durable lease, sealing its streamed events when it pinned durable
     * streaming (#678). No-op when no durable row exists or another worker holds
     * the lease.
     *
     * @internal Called by SwarmRunner::resumeQueuedHierarchicalAfterJoin().
     */
    public function completeQueueHierarchicalCoordination(string $runId): void
    {
        $run = $this->durableRuns->find($runId);

        if ($run === null) {
            return;
        }

        $lease = LeaseManager::acquireCoordinationLease($this->durableRuns, $run);

        if ($lease !== null) {
            $this->recorder->completeCoordination($runId, $lease['token'], (bool) ($run['durable_streaming'] ?? false));
        }
    }

    public function updateQueueRouting(string $runId, ?string $connection, ?string $queue): void
    {
        $this->lifecycle->updateQueueRouting($runId, $connection, $queue);
    }

    /**
     * @internal Testing hook for crash/recovery coverage. Not part of the public package API.
     */
    public function afterStepCheckpointForTesting(?callable $hook): void
    {
        $this->advancer->afterStepCheckpointForTesting($hook);
    }

    /**
     * @internal Testing hook for crash/recovery coverage. Not part of the public package API.
     */
    public function beforeStepCheckpointForTesting(?callable $hook): void
    {
        $this->advancer->beforeStepCheckpointForTesting($hook);
    }

    /**
     * @internal Testing hook for crash/recovery coverage. Not part of the public package API.
     */
    public function afterChildIntentForTesting(?callable $hook): void
    {
        $this->children->afterChildIntentForTesting($hook);
    }

    public function advance(string $runId, int $expectedStepIndex, ?int $outboxEntryId = null, int $retryDueRedeliveries = 0): void
    {
        $this->advancer->advance(
            $runId,
            $expectedStepIndex,
            fn (array $run, Swarm $swarm, RunContext $context, int $nextStepIndex, ?Closure $deferEffects = null): bool => $this->enterDeclaredDurableBoundary($run, $swarm, $context, $deferEffects),
            $outboxEntryId,
            $retryDueRedeliveries,
        );
    }

    public function advanceBranch(string $runId, string $branchId, ?int $outboxEntryId = null, int $retryDueRedeliveries = 0): void
    {
        $this->branchAdvancer->advanceBranch($runId, $branchId, $outboxEntryId, $retryDueRedeliveries);
    }

    /**
     * @param  array<string, mixed>  $run
     */
    protected function dispatchWaitingBoundary(array $run, bool $dispatchRecoverableBranches = false): void
    {
        $this->hierarchicalCoordinator->dispatchWaitingBoundary($run, $dispatchRecoverableBranches);
    }

    /**
     * @param  array<string, mixed>  $run
     */
    protected function enterDeclaredDurableBoundary(array $run, Swarm $swarm, RunContext $context, ?Closure $deferEffects = null): bool
    {
        return $this->boundary->enterDeclaredBoundary($run, $swarm, $context, $deferEffects);
    }
}
