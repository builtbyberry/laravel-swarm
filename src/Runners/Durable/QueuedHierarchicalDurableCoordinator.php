<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Runners\Durable;

use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\StoresDurableCitationEvidence;
use BuiltByBerry\LaravelSwarm\Enums\CoordinationProfile;
use BuiltByBerry\LaravelSwarm\Enums\ExecutionMode;
use BuiltByBerry\LaravelSwarm\Enums\Topology;
use BuiltByBerry\LaravelSwarm\Exceptions\LostDurableLeaseException;
use BuiltByBerry\LaravelSwarm\Exceptions\LostSwarmLeaseException;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Runners\QueueHierarchicalParallelBoundary;
use BuiltByBerry\LaravelSwarm\Runners\SwarmAttributeResolver;
use BuiltByBerry\LaravelSwarm\Support\BranchWaitPayload;
use BuiltByBerry\LaravelSwarm\Support\DurableCloserOutcomes;
use BuiltByBerry\LaravelSwarm\Support\NativeInputManager;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Support\SafeReporting;
use BuiltByBerry\LaravelSwarm\Support\SwarmCapture;
use BuiltByBerry\LaravelSwarm\Support\SwarmExecutionState;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Connection;
use JsonException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * @internal
 */
class QueuedHierarchicalDurableCoordinator
{
    use SafeReporting;

    public function __construct(
        protected ConfigRepository $config,
        protected DurableRunStore $durableRuns,
        protected DatabaseRunHistoryStore $historyStore,
        protected ContextStore $contextStore,
        protected SwarmCapture $capture,
        protected DurableRunContext $runs,
        protected DurableBranchCoordinator $branches,
        protected DurableJobDispatcher $jobs,
        protected DurableEagerDispatcher $eager,
        protected Connection $connection,
        protected SwarmAttributeResolver $resolver,
        protected NativeInputManager $nativeInputs,
        protected QueuedFanOutScope $fanOuts,
        protected LoggerInterface $logger,
    ) {}

    public function enter(SwarmExecutionState $state, QueueHierarchicalParallelBoundary $boundary): void
    {
        $swarm = $state->swarm;
        $context = $state->context;
        $runId = $context->runId;

        if ($state->executionToken === null || $state->leaseSeconds === null) {
            throw new SwarmException('Queued hierarchical coordination requires a queue execution token and lease.');
        }

        $stepTimeoutSeconds = (int) $this->config->get('swarm.durable.step_timeout', 300);
        $orchestrationTimeout = (int) $this->config->get('swarm.timeout', 300);
        $queueConnection = $this->config->get('swarm.queue.hierarchical_parallel.connection')
            ?? $this->config->get('swarm.queue.connection');
        $queueName = $this->config->get('swarm.queue.hierarchical_parallel.name')
            ?? $this->config->get('swarm.queue.name');

        $existing = $this->durableRuns->find($runId);

        if ($existing === null) {
            // The row and its route plan are two writes. Recovery replays from that plan, so
            // neither is ever seen without the other (#756).
            $this->connection->transaction(fn () => $this->durableRuns->create([
                'run_id' => $runId,
                'swarm_class' => $swarm::class,
                'topology' => Topology::Hierarchical->value,
                'execution_mode' => ExecutionMode::Queue->value,
                'coordination_profile' => CoordinationProfile::QueueHierarchicalParallel->value,
                // Pin the per-swarm durable-streaming opt-in at run-start (#310),
                // mirroring DurableSwarmStarter, so a hierarchical run carries the
                // same pinned decision every resume reads.
                'durable_streaming' => $this->resolver->resolveDurableStreaming($swarm),
                'status' => 'pending',
                'next_step_index' => 0,
                'current_step_index' => null,
                'total_steps' => $boundary->totalSteps,
                'route_plan' => $this->encodeJsonForDurableInsert($boundary->routePlan),
                'route_cursor' => $this->encodeJsonForDurableInsert($boundary->routeCursor),
                'route_start_node_id' => $boundary->routeCursor['route_plan_start'] ?? null,
                'current_node_id' => null,
                'completed_node_ids' => null,
                'node_states' => null,
                'failure' => null,
                'timeout_at' => now('UTC')->addSeconds($orchestrationTimeout),
                'step_timeout_seconds' => $stepTimeoutSeconds,
                'execution_token' => null,
                'leased_until' => null,
                'pause_requested_at' => null,
                'cancel_requested_at' => null,
                'queue_connection' => $queueConnection,
                'queue_name' => $queueName,
                'finished_at' => null,
            ]));
        } elseif (($existing['coordination_profile'] ?? CoordinationProfile::StepDurable->value) !== CoordinationProfile::QueueHierarchicalParallel->value) {
            throw new SwarmException("Swarm run [{$runId}] already has a durable record that is not queued hierarchical coordination.");
        }

        $runRow = $this->runs->requireRun($runId);
        // A first fan-out is saved at index 0 or not at all: a worker whose run was recovered
        // and moved on must not take the lease of a later step.
        $stepIndex = $boundary->firstFanOut ? 0 : (int) $runRow['next_step_index'];

        try {
            $token = $this->durableRuns->acquireLease($runId, $stepIndex, $this->runs->validateStepTimeoutSeconds((int) $runRow['step_timeout_seconds']));
        } catch (LostDurableLeaseException $exception) {
            throw $boundary->firstFanOut ? $this->lostFirstFanOut($runId, $exception) : $exception;
        }

        if ($token === null && $boundary->firstFanOut) {
            throw $this->lostFirstFanOut($runId);
        }

        if ($token === null) {
            throw new SwarmException("Unable to acquire coordination lease for queued hierarchical run [{$runId}].");
        }

        $branches = array_map(
            fn (array $branch): array => $this->branches->withBranchRouting($swarm, $context, $branch, $runRow),
            $boundary->branchDefinitions,
        );

        // A replayed first fan-out has no coordinator step in stepsSoFar, and still counts it.
        $stepsSoFar = $boundary->firstFanOut
            ? $boundary->nextStepIndexAfterJoin - count($boundary->branchDefinitions)
            : count($boundary->stepsSoFar);

        $context
            ->mergeData([
                'steps' => $stepsSoFar,
                'hierarchical_node_outputs' => $boundary->nodeOutputs,
            ])
            ->mergeMetadata([
                'topology' => Topology::Hierarchical->value,
                'coordinator_agent_class' => $boundary->coordinatorClass,
                'route_plan_start' => $boundary->routeCursor['route_plan_start'] ?? null,
                'current_node_id' => $boundary->parentParallelNodeId,
                'completed_node_ids' => $boundary->routeCursor['completed_node_ids'] ?? [],
                'executed_node_ids' => $boundary->executedNodeIds,
                'executed_agent_classes' => $boundary->executedAgentClasses,
                'parallel_groups' => $boundary->parallelGroups,
                'executed_steps' => $stepsSoFar,
                'total_steps' => $boundary->totalSteps,
                'usage' => $boundary->mergedUsage,
                'execution_mode' => ExecutionMode::Queue->value,
                'queue_hierarchical_waiting_parallel' => true,
            ]);

        $written = false;
        $fanOut = function () use ($runId, $token, $context, $boundary, $branches, $state, &$written): void {
            $captured = $this->capture->activeContext($context);
            $this->durableRuns->waitForBranches($runId, new BranchWaitPayload(
                executionToken: $token,
                nextStepIndex: $boundary->nextStepIndexAfterJoin,
                parentNodeId: $boundary->parentParallelNodeId,
                context: $captured,
                ttlSeconds: $this->runs->ttlSeconds(),
                routeCursor: $boundary->routeCursor,
                routePlan: $boundary->routePlan,
                totalSteps: $boundary->totalSteps,
                branches: $branches,
            ));
            // waitForBranches() merged what a wait closer committed into the captured
            // context; a capture that returned a separate object hands it back here (#652).
            if ($captured !== $context) {
                DurableCloserOutcomes::mergeInto($context, $captured->metadata);
            }
            // The context is written again, as before, but conditionally: a write of the run
            // nested in this transaction since waitForBranches() wrote it is merged in and
            // kept, as at a sequential checkpoint (#733). Written before the history, so the
            // history below carries it too.
            $this->runs->mergeAndPutContext($context, $this->contextStore, fn (RunContext $context): RunContext => $this->capture->activeContext($context));

            if ($this->durableRuns instanceof StoresDurableCitationEvidence) {
                foreach ($boundary->stepsSoFar as $step) {
                    $nodeId = $step->metadata['node_id'] ?? null;
                    if (is_string($nodeId)) {
                        $this->durableRuns->storeHierarchicalNodeOutputWithCitations($runId, $nodeId, $step->output,
                            $this->runs->ttlSeconds(), $this->capture->citationEvidence($step->citationEvidence, $context));
                    }
                }
            }

            $this->historyStore->syncDurableState(
                $runId,
                'waiting',
                $this->capture->context($context),
                $context->metadata,
                $this->runs->ttlSeconds(),
                false,
                $state->executionToken,
                $state->leaseSeconds,
            );

            $this->nativeInputs->commitConsumedMessages($context, $state->nativeSettingsAttempt);

            $run = $this->runs->requireRun($runId);

            foreach ($this->durableRuns->branchesFor($runId, $boundary->parentParallelNodeId) as $branch) {
                $connection = $branch['queue_connection'] ?? $run['queue_connection'];
                $queue = $branch['queue_name'] ?? $run['queue_name'];
                $this->eager->enqueueBranch($runId, (string) $branch['branch_id'], $connection, $queue);
            }

            $written = true;
        };

        try {
            // The run is marked as fanning out while the callback runs, and no longer: the
            // mark is gone before the commit and the after-commit callbacks.
            $this->connection->transaction(fn () => $this->fanOuts->during($runId, $fanOut));
        } catch (LostSwarmLeaseException $exception) {
            // SwarmRunner stops on it, and logs it there.
            throw $exception;
        } catch (Throwable $exception) {
            $this->logFailedFanOut($runId, $swarm::class, $boundary->parentParallelNodeId, $exception, rolledBack: ! $written);

            throw $boundary->firstFanOut && $exception instanceof LostDurableLeaseException
                ? $this->lostFirstFanOut($runId, $exception)
                : $exception;
        }
    }

    /**
     * Another worker has the durable lease of a first fan-out, or this one's expired. That is
     * a lost run, not a failed one: swarm:recover replays it (#756), so the caller stops as it
     * does when its queue lease is gone.
     */
    protected function lostFirstFanOut(string $runId, ?LostDurableLeaseException $exception = null): LostSwarmLeaseException
    {
        return new LostSwarmLeaseException(
            "Queued swarm run [{$runId}] no longer owns the durable lease its first parallel group is saved under.",
            previous: $exception,
        );
    }

    /**
     * A signal sent from inside the fan-out can have been answered as accepted and then
     * rolled back with it, and its sender has no other way to learn that (#740).
     */
    protected function logFailedFanOut(string $runId, string $swarmClass, string $nodeId, Throwable $exception, bool $rolledBack): void
    {
        $this->safeLog($this->logger, 'warning', $rolledBack
            ? 'laravel-swarm: a queued hierarchical fan-out failed and was rolled back, with any wait opened or signal accepted inside it. A signal sent again is accepted only once its wait is opened again.'
            : 'laravel-swarm: a queued hierarchical fan-out reported an error after its writes were made, so it may have been saved. Check the run before repeating any wait or signal made inside it.', [
                'run_id' => $runId,
                'swarm_class' => $swarmClass,
                'node_id' => $nodeId,
                'exception' => $exception::class,
            ]);
    }

    /**
     * @param  array<string, mixed>|list<mixed>  $value
     */
    protected function encodeJsonForDurableInsert(array $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new SwarmException('Failed to encode coordination payload for durable insert.', previous: $exception);
        }
    }
}
