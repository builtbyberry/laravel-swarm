<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Runners;

use BuiltByBerry\LaravelSwarm\Concerns\MergesAgentUsage;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\SnapshotsMemory;
use BuiltByBerry\LaravelSwarm\Contracts\StoresDurableCitationEvidence;
use BuiltByBerry\LaravelSwarm\Contracts\Swarm;
use BuiltByBerry\LaravelSwarm\Enums\ExecutionMode;
use BuiltByBerry\LaravelSwarm\Enums\GuardrailParallelFailurePolicy;
use BuiltByBerry\LaravelSwarm\Enums\Topology;
use BuiltByBerry\LaravelSwarm\Exceptions\StructuredOutputStreamingException;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmTimeoutException;
use BuiltByBerry\LaravelSwarm\Memory\AgentVisibleMemoryView;
use BuiltByBerry\LaravelSwarm\Memory\SnapshotToolCallNormalizer;
use BuiltByBerry\LaravelSwarm\Responses\CitationEvidence;
use BuiltByBerry\LaravelSwarm\Responses\NativeStepResult;
use BuiltByBerry\LaravelSwarm\Responses\SwarmResponse;
use BuiltByBerry\LaravelSwarm\Responses\SwarmStep;
use BuiltByBerry\LaravelSwarm\Routing\HierarchicalFinishNode;
use BuiltByBerry\LaravelSwarm\Routing\HierarchicalParallelNode;
use BuiltByBerry\LaravelSwarm\Routing\HierarchicalRoutePlan;
use BuiltByBerry\LaravelSwarm\Routing\HierarchicalRoutePlanner;
use BuiltByBerry\LaravelSwarm\Routing\HierarchicalWorkerNode;
use BuiltByBerry\LaravelSwarm\Runners\Concerns\AlignsQueuedHierarchicalParallelCursor;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableNodeStreamRecorder;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableNodeStreamSink;
use BuiltByBerry\LaravelSwarm\Streaming\Events\SwarmNodeChildrenDecided;
use BuiltByBerry\LaravelSwarm\Streaming\Events\SwarmNodeClosed;
use BuiltByBerry\LaravelSwarm\Streaming\Events\SwarmNodeOpened;
use BuiltByBerry\LaravelSwarm\Streaming\Events\SwarmStreamEvent;
use BuiltByBerry\LaravelSwarm\Streaming\StreamEventMapper;
use BuiltByBerry\LaravelSwarm\Streaming\StreamStepAccumulator;
use BuiltByBerry\LaravelSwarm\Support\ActiveRunContext;
use BuiltByBerry\LaravelSwarm\Support\AdHocSwarm;
use BuiltByBerry\LaravelSwarm\Support\AgentResponseOutput;
use BuiltByBerry\LaravelSwarm\Support\GuardrailStepContext;
use BuiltByBerry\LaravelSwarm\Support\MonotonicTime;
use BuiltByBerry\LaravelSwarm\Support\NativeAgentInvoker;
use BuiltByBerry\LaravelSwarm\Support\NativeAgentSettingsAttempt;
use BuiltByBerry\LaravelSwarm\Support\NativeStepResultProjector;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Support\SwarmCapture;
use BuiltByBerry\LaravelSwarm\Support\SwarmExecutionState;
use Illuminate\Concurrency\ConcurrencyManager;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\BindingResolutionException;
use Laravel\Ai\Contracts\Agent;
use Throwable;

/**
 * @internal
 */
class HierarchicalRunner
{
    use AlignsQueuedHierarchicalParallelCursor;
    use MergesAgentUsage;

    /**
     * The synthetic node id the durable coordinator step (index 0) streams under
     * (gate M3). Worker steps stream under their plan node id; the coordinator has
     * no plan node yet — it is the agent that produces the plan — so it brackets
     * its structural events under this stable, reserved id. The void-on-resume and
     * the seal share it by construction, so a re-executed coordinator retracts its
     * own crashed attempt and never a worker's.
     */
    public const COORDINATOR_NODE_ID = '__coordinator__';

    public function __construct(
        protected HierarchicalRoutePlanner $planner,
        protected ConcurrencyManager $concurrency,
        protected SwarmStepRecorder $stepsRecorder,
        protected SwarmCapture $capture,
        protected DurableRunStore $durableRuns,
        protected SwarmGuardrailRunner $guardrails,
        protected ConfigRepository $config,
        protected SnapshotsMemory $snapshots,
        protected AgentVisibleMemoryView $view,
        protected StreamEventMapper $mapper,
        protected DurableNodeStreamRecorder $nodeStream,
        protected NativeOutcomeValidator $outcomes,
        protected NativeCitationEvidence $citations,
    ) {}

    public function run(SwarmExecutionState $state): SwarmResponse
    {
        $agents = $state->swarm->agents();

        if ($agents === []) {
            throw new SwarmException('Hierarchical swarms must define at least one agent.');
        }

        /** @var Agent $coordinator */
        $coordinator = array_shift($agents);
        $this->planner->assertCoordinatorCanPlan($coordinator);
        $this->ensureUniqueWorkerClasses($state->swarm::class, $agents);
        $workerMap = $this->workerMap($agents);

        $steps = [];
        $mergedUsage = [];
        $executedNodeIds = [];
        $executedAgentClasses = [];
        $parallelGroups = [];
        $nodeOutputs = [];
        $nextIndex = 1;

        $coordinatorStep = $this->executeAgent(
            state: $state,
            agent: $coordinator,
            input: $state->context->input,
            index: 0,
            metadata: ['node_role' => 'coordinator'],
        );

        $steps[] = $coordinatorStep;
        $mergedUsage = $this->mergeUsageReport($mergedUsage, (array) ($coordinatorStep->metadata['usage'] ?? []));

        $plan = $this->planner->fromCoordinatorOutput($coordinator, $agents, $coordinatorStep->output, $state->swarm::class);
        $state->context->assertNativeNodeRecipients('generated:', $plan->workerNodeIds());
        $this->ensurePlanWithinExecutionBudget($state, $plan);

        $deferral = null;
        $finalOutput = $this->executePlan(
            $state,
            $plan,
            $coordinator::class,
            $workerMap,
            $steps,
            $mergedUsage,
            $executedNodeIds,
            $executedAgentClasses,
            $parallelGroups,
            $nodeOutputs,
            $nextIndex,
            $deferral,
            null,
        );

        $state->context
            ->mergeData([
                'last_output' => $finalOutput,
                'steps' => count($steps),
                'hierarchical_node_outputs' => $nodeOutputs,
            ])
            ->mergeMetadata([
                'topology' => $state->topology->value,
                'coordinator_agent_class' => $coordinator::class,
                'route_plan_start' => $plan->startAt,
                'executed_node_ids' => $executedNodeIds,
                'executed_agent_classes' => $executedAgentClasses,
                'parallel_groups' => $parallelGroups,
                'executed_steps' => count($steps),
                'execution_mode' => $state->executionMode->value,
            ]);

        $state->contextStore->put($this->capture->activeContext($state->context), $state->ttlSeconds);

        return new SwarmResponse(
            output: $finalOutput,
            steps: $steps,
            citationEvidence: $this->finalCitationEvidence($state, $steps),
            usage: $mergedUsage,
            context: $state->context,
            artifacts: $state->context->artifacts,
            metadata: [
                'run_id' => $state->context->runId,
                'topology' => $state->topology->value,
                'coordinator_agent_class' => $coordinator::class,
                'route_plan_start' => $plan->startAt,
                'executed_node_ids' => $executedNodeIds,
                'executed_agent_classes' => $executedAgentClasses,
                'parallel_groups' => $parallelGroups,
                'executed_steps' => count($steps),
                'execution_mode' => $state->executionMode->value,
            ],
        );
    }

    /**
     * Queued hierarchical execution with multi-worker parallel route segments.
     * Returns a boundary when the plan reaches a parallel node; otherwise returns the completed response.
     */
    public function runQueuedWithCoordination(SwarmExecutionState $state): SwarmResponse|QueueHierarchicalParallelBoundary
    {
        $agents = $state->swarm->agents();

        if ($agents === []) {
            throw new SwarmException('Hierarchical swarms must define at least one agent.');
        }

        /** @var Agent $coordinator */
        $coordinator = array_shift($agents);
        $this->planner->assertCoordinatorCanPlan($coordinator);
        $this->ensureUniqueWorkerClasses($state->swarm::class, $agents);
        $workerMap = $this->workerMap($agents);

        $steps = [];
        $mergedUsage = [];
        $executedNodeIds = [];
        $executedAgentClasses = [];
        $parallelGroups = [];
        $nodeOutputs = [];
        $nextIndex = 1;

        $coordinatorStep = $this->executeAgent(
            state: $state,
            agent: $coordinator,
            input: $state->context->input,
            index: 0,
            metadata: ['node_role' => 'coordinator'],
        );

        $steps[] = $coordinatorStep;
        $mergedUsage = $this->mergeUsageReport($mergedUsage, (array) ($coordinatorStep->metadata['usage'] ?? []));

        $plan = $this->planner->fromCoordinatorOutput($coordinator, $agents, $coordinatorStep->output, $state->swarm::class);
        $state->context->assertNativeNodeRecipients('generated:', $plan->workerNodeIds());
        $this->ensurePlanWithinExecutionBudget($state, $plan);

        $deferral = null;
        $finalOutput = $this->executePlan(
            $state,
            $plan,
            $coordinator::class,
            $workerMap,
            $steps,
            $mergedUsage,
            $executedNodeIds,
            $executedAgentClasses,
            $parallelGroups,
            $nodeOutputs,
            $nextIndex,
            $deferral,
            null,
        );

        if ($deferral instanceof QueueHierarchicalParallelBoundary) {
            return $deferral;
        }

        $state->context
            ->mergeData([
                'last_output' => $finalOutput,
                'steps' => count($steps),
                'hierarchical_node_outputs' => $nodeOutputs,
            ])
            ->mergeMetadata([
                'topology' => $state->topology->value,
                'coordinator_agent_class' => $coordinator::class,
                'route_plan_start' => $plan->startAt,
                'executed_node_ids' => $executedNodeIds,
                'executed_agent_classes' => $executedAgentClasses,
                'parallel_groups' => $parallelGroups,
                'executed_steps' => count($steps),
                'execution_mode' => $state->executionMode->value,
            ]);

        $state->contextStore->put($this->capture->activeContext($state->context), $state->ttlSeconds);

        return new SwarmResponse(
            output: $finalOutput,
            steps: $steps,
            citationEvidence: $this->finalCitationEvidence($state, $steps),
            usage: $mergedUsage,
            context: $state->context,
            artifacts: $state->context->artifacts,
            metadata: [
                'run_id' => $state->context->runId,
                'topology' => $state->topology->value,
                'coordinator_agent_class' => $coordinator::class,
                'route_plan_start' => $plan->startAt,
                'executed_node_ids' => $executedNodeIds,
                'executed_agent_classes' => $executedAgentClasses,
                'parallel_groups' => $parallelGroups,
                'executed_steps' => count($steps),
                'execution_mode' => $state->executionMode->value,
            ],
        );
    }

    /**
     * Resume a queued hierarchical run after coordinated parallel branches join, or, when
     * its first fan-out was never saved, replay the plan up to it (#756).
     *
     * @param  array<string, mixed>  $durableRun
     */
    public function continueQueuedAfterParallelJoin(SwarmExecutionState $state, array $durableRun): SwarmResponse|QueueHierarchicalParallelBoundary
    {
        $agents = $state->swarm->agents();

        if ($agents === []) {
            throw new SwarmException('Hierarchical swarms must define at least one agent.');
        }

        /** @var Agent $coordinator */
        $coordinator = array_shift($agents);
        $this->planner->assertCoordinatorCanPlan($coordinator);
        $this->ensureUniqueWorkerClasses($state->swarm::class, $agents);
        $workerMap = $this->workerMap($agents);

        $planPayload = $durableRun['route_plan'] ?? null;
        if (! is_array($planPayload)) {
            throw new SwarmException("Queued hierarchical coordination run [{$state->context->runId}] is missing its route plan.");
        }
        $plan = HierarchicalRoutePlan::fromArray($planPayload);

        if ((int) $durableRun['next_step_index'] === 0) {
            return $this->replayToFirstFanOut($state, $plan, $coordinator, $workerMap);
        }

        $cursor = $this->durableCursor($state, $durableRun);
        $parentNodeId = (string) ($durableRun['current_node_id'] ?? '');

        if ($parentNodeId === '' || ! ($plan->node($parentNodeId) instanceof HierarchicalParallelNode)) {
            throw new SwarmException('Queued hierarchical resume requires a valid parallel parent node id on the coordination run.');
        }

        /** @var HierarchicalParallelNode $parallel */
        $parallel = $plan->node($parentNodeId);
        $branches = $this->durableRuns->branchesFor($state->context->runId, $parallel->id);

        if (! $this->branchesAreTerminal($branches)) {
            throw new SwarmException('Queued hierarchical resume invoked before parallel branches are terminal.');
        }

        $nodeOutputs = $this->durableNodeOutputsForCursor($state, $plan, $cursor);
        $branchUsage = [];
        foreach ($branches as $branch) {
            if (($branch['status'] ?? null) === 'completed' && is_string($branch['node_id'] ?? null) && is_string($branch['output'] ?? null)) {
                $nodeOutputs[$branch['node_id']] = $branch['output'];
            }

            if (($branch['status'] ?? null) === 'completed' && is_array($branch['usage'] ?? null)) {
                $branchUsage = $this->mergeUsageReport($branchUsage, $branch['usage']);
            }
        }
        $nodeOutputs = array_merge(
            is_array($state->context->data['hierarchical_node_outputs'] ?? null)
                ? $state->context->data['hierarchical_node_outputs']
                : [],
            $nodeOutputs,
        );

        $cursor['executed_node_ids'][] = $parallel->id;
        $cursor['completed_node_ids'][] = $parallel->id;
        $cursor['parallel_groups'][] = ['node_id' => $parallel->id, 'branches' => $parallel->branches];
        foreach ($branches as $branch) {
            if (($branch['status'] ?? null) !== 'completed') {
                continue;
            }

            if (is_string($branch['node_id'] ?? null)) {
                $cursor['executed_node_ids'][] = $branch['node_id'];
                $cursor['completed_node_ids'][] = $branch['node_id'];
            }

            if (is_string($branch['agent_class'] ?? null)) {
                $cursor['executed_agent_classes'][] = $branch['agent_class'];
            }
        }
        $cursor['offset'] += 1 + count($parallel->branches);

        $this->advanceDurableCursorToNextWorker($state, $plan, $cursor, $nodeOutputs);
        $this->applyDurableCursorToContext($state, $cursor);
        $state->context->mergeMetadata([
            'usage' => $this->mergeUsage(
                is_array($state->context->metadata['usage'] ?? null) ? $state->context->metadata['usage'] : [],
                $branchUsage,
            ),
        ]);

        $steps = [];
        $history = $state->historyStore->find($state->context->runId);
        $priorStepCount = 0;
        if (is_array($history) && isset($history['steps']) && is_array($history['steps'])) {
            $priorStepCount = count($history['steps']);
        }

        $mergedUsage = is_array($state->context->metadata['usage'] ?? null) ? $state->context->metadata['usage'] : [];
        $executedNodeIds = is_array($state->context->metadata['executed_node_ids'] ?? null) ? $state->context->metadata['executed_node_ids'] : [];
        $executedAgentClasses = is_array($state->context->metadata['executed_agent_classes'] ?? null) ? $state->context->metadata['executed_agent_classes'] : [];
        $parallelGroups = is_array($state->context->metadata['parallel_groups'] ?? null) ? $state->context->metadata['parallel_groups'] : [];
        $nextIndex = $priorStepCount;

        $deferral = null;
        $currentNodeId = $cursor['current_node_id'] !== null ? (string) $cursor['current_node_id'] : null;

        if ($currentNodeId === null && $this->isDurableCursorComplete($cursor)) {
            $finalOutput = (string) ($cursor['final_output'] ?? $state->context->data['last_output'] ?? '');

            return $this->finalizeQueuedHierarchicalResponse(
                $state,
                $plan,
                $coordinator,
                $steps,
                $mergedUsage,
                $executedNodeIds,
                $executedAgentClasses,
                $parallelGroups,
                $nodeOutputs,
                $finalOutput,
            );
        }

        if ($currentNodeId === null) {
            throw new SwarmException('Queued hierarchical resume reached an unexpected cursor state.');
        }

        $finalOutput = $this->executePlan(
            $state,
            $plan,
            $coordinator::class,
            $workerMap,
            $steps,
            $mergedUsage,
            $executedNodeIds,
            $executedAgentClasses,
            $parallelGroups,
            $nodeOutputs,
            $nextIndex,
            $deferral,
            $currentNodeId,
            // Seed the persisted per-node loop counters so a looping join node
            // resumed mid-loop continues from its real iteration and exits at the
            // bound, instead of restarting from iteration 1 and never converging.
            is_array($cursor['loop_iterations'] ?? null) ? $cursor['loop_iterations'] : [],
        );

        if ($deferral instanceof QueueHierarchicalParallelBoundary) {
            return $deferral;
        }

        return $this->finalizeQueuedHierarchicalResponse(
            $state,
            $plan,
            $coordinator,
            $steps,
            $mergedUsage,
            $executedNodeIds,
            $executedAgentClasses,
            $parallelGroups,
            $nodeOutputs,
            $finalOutput,
        );
    }

    /**
     * Run the stored plan from its start to its first parallel group again. The coordinator
     * is not called: its plan was saved before the fan-out that was lost. The workers before
     * the group are, because nothing of theirs was saved with that plan.
     *
     * Of the coordinator's own step only the usage is read back. The rest of a stored step is
     * its capture view, which may be redacted (#455), so no step is rebuilt from it.
     *
     * @param  array<class-string, Agent>  $workerMap
     */
    protected function replayToFirstFanOut(SwarmExecutionState $state, HierarchicalRoutePlan $plan, Agent $coordinator, array $workerMap): QueueHierarchicalParallelBoundary
    {
        // The coordinator's one-shot messages were sent on the first attempt, and are marked
        // used when a fan-out is saved.
        $recipient = $state->context->nativeRecipient('generated:coordinator');

        if ($recipient !== null && $recipient->messages !== []) {
            $state->nativeSettingsAttempt->stage($recipient->settingsId());
        }

        // The lost attempt left its workers' outputs in the run's memory. A worker that runs
        // again must not be shown its own output, or that of a worker after it.
        if ($state->verifyOwnership !== null) {
            ($state->verifyOwnership)();
        }

        $state->context->rewindToCoordinator(json_encode($plan->toArray(), JSON_THROW_ON_ERROR));

        $coordinatorUsage = [];

        foreach ((array) ($state->historyStore->find($state->context->runId)['steps'] ?? []) as $step) {
            $metadata = (array) ($step['metadata'] ?? []);

            if (($metadata['index'] ?? null) === 0 && ($metadata['node_role'] ?? null) === 'coordinator') {
                $coordinatorUsage = (array) ($metadata['usage'] ?? []);
            }
        }

        $steps = [];
        $mergedUsage = $this->mergeUsageReport([], $coordinatorUsage);
        $executedNodeIds = [];
        $executedAgentClasses = [];
        $parallelGroups = [];
        $nodeOutputs = [];
        $nextIndex = 1;
        $deferral = null;

        $this->executePlan(
            $state,
            $plan,
            $coordinator::class,
            $workerMap,
            $steps,
            $mergedUsage,
            $executedNodeIds,
            $executedAgentClasses,
            $parallelGroups,
            $nodeOutputs,
            $nextIndex,
            $deferral,
            null,
        );

        if (! $deferral instanceof QueueHierarchicalParallelBoundary) {
            throw new SwarmException("Queued hierarchical run [{$state->context->runId}] was replayed to its first parallel group, but its stored route plan has none.");
        }

        return $deferral;
    }

    /**
     * @param  array<int, SwarmStep>  $steps
     * @param  array<string, int|null>  $mergedUsage
     * @param  array<int, string>  $executedNodeIds
     * @param  array<int, string>  $executedAgentClasses
     * @param  array<int, array{node_id: string, branches: array<int, string>}>  $parallelGroups
     * @param  array<string, string>  $nodeOutputs
     */
    protected function finalizeQueuedHierarchicalResponse(
        SwarmExecutionState $state,
        HierarchicalRoutePlan $plan,
        Agent $coordinator,
        array $steps,
        array $mergedUsage,
        array $executedNodeIds,
        array $executedAgentClasses,
        array $parallelGroups,
        array $nodeOutputs,
        string $finalOutput,
    ): SwarmResponse {
        $executedSteps = count($executedAgentClasses) + 1;

        $state->context
            ->mergeData([
                'last_output' => $finalOutput,
                'steps' => $executedSteps,
                'hierarchical_node_outputs' => $nodeOutputs,
            ])
            ->mergeMetadata([
                'topology' => $state->topology->value,
                'coordinator_agent_class' => $coordinator::class,
                'route_plan_start' => $plan->startAt,
                'executed_node_ids' => $executedNodeIds,
                'executed_agent_classes' => $executedAgentClasses,
                'parallel_groups' => $parallelGroups,
                'executed_steps' => $executedSteps,
                'execution_mode' => $state->executionMode->value,
            ]);

        $state->contextStore->put($this->capture->activeContext($state->context), $state->ttlSeconds);

        return new SwarmResponse(
            output: $finalOutput,
            steps: $steps,
            citationEvidence: $this->finalCitationEvidence($state, $steps),
            usage: $mergedUsage,
            context: $state->context,
            artifacts: $state->context->artifacts,
            metadata: [
                'run_id' => $state->context->runId,
                'topology' => $state->topology->value,
                'coordinator_agent_class' => $coordinator::class,
                'route_plan_start' => $plan->startAt,
                'executed_node_ids' => $executedNodeIds,
                'executed_agent_classes' => $executedAgentClasses,
                'parallel_groups' => $parallelGroups,
                'executed_steps' => $executedSteps,
                'execution_mode' => $state->executionMode->value,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $run
     */
    public function runDurableStep(SwarmExecutionState $state, int $stepIndex, array $run): DurableHierarchicalStepResult
    {
        [$coordinator, $workers, $workerMap] = $this->resolveCoordinatorAndWorkers($state);

        // The streaming opt-in and attempt epoch are read from the run row the
        // caller already loaded (#310 pinned value, never live config; #298 epoch
        // = recovery count). The advancer's replay coordinator wraps this call, so
        // the per-node void/seal/emit all run inside that deterministic boundary.
        $durableStreaming = (bool) ($run['durable_streaming'] ?? false);
        $attemptEpoch = (int) ($run['recovery_count'] ?? 0);

        return $stepIndex === 0
            ? $this->runDurableCoordinatorStep($state, $coordinator, $workers, $durableStreaming, $attemptEpoch)
            : $this->runDurableWorkerStep($state, $stepIndex, $run, $workerMap, $durableStreaming, $attemptEpoch);
    }

    /**
     * @param  array<int, Agent>  $workers
     */
    protected function runDurableCoordinatorStep(SwarmExecutionState $state, Agent $coordinator, array $workers, bool $durableStreaming = false, int $attemptEpoch = 0): DurableHierarchicalStepResult
    {
        // Coordinator step ships STRUCTURAL-ONLY (#311 decoupling): it runs via the
        // blocking prompt() path and, when streaming is on, brackets the run with
        // node-structure events on the causal log (open → children-decided → close)
        // under the reserved __coordinator__ node id. Token streaming is deferred to
        // #314 — the coordinator returns structured output the streamed-tokens path
        // is being redesigned around. The void-on-resume + seal still fence its
        // window so a crashed coordinator's events stay retractable.

        // Integrity first (#310 KS1): retract a crashed prior coordinator attempt
        // even when the kill-switch has paused emission, so a re-planned coordinator
        // never leaves its earlier structural open orphaned in the clean fold. A
        // no-op off the opt-in or on a first attempt.
        $this->nodeStream->voidPriorAttempt($state->context->runId, self::COORDINATOR_NODE_ID, $attemptEpoch, $durableStreaming);

        $sink = $this->durableNodeSink($state, self::COORDINATOR_NODE_ID, $durableStreaming, $attemptEpoch);

        if ($sink !== null) {
            // The event uuid (`id`) is a fresh per-attempt id, never the node id —
            // the sink stamps `node_id` separately. A unique uuid is what lets a
            // void-edge address exactly one attempt's open event on resume; the
            // causal-log fold groups by the `node_id` tag, not the uuid.
            $sink(new SwarmNodeOpened(
                id: SwarmStreamEvent::newId(),
                runId: $state->context->runId,
                parentNodeId: null,
                role: 'coordinator',
                rationale: null,
                timestamp: SwarmStreamEvent::timestamp(),
            ));
        }

        $coordinatorStep = $this->executeAgent(
            state: $state,
            agent: $coordinator,
            input: $state->context->input,
            index: 0,
            metadata: ['node_role' => 'coordinator'],
            storeContext: false,
            storeArtifacts: false,
        );

        $plan = $this->planner->fromCoordinatorOutput($coordinator, $workers, $coordinatorStep->output, $state->swarm::class);
        $state->context->assertNativeNodeRecipients('generated:', $plan->workerNodeIds());
        $this->ensurePlanWithinExecutionBudget($state, $plan);

        $cursor = $this->buildDurableCursor($plan, $coordinator::class);
        $nodeOutputs = [];
        $this->mergeDurableUsage($state, $coordinatorStep);
        $this->advanceDurableCursorToNextWorker($state, $plan, $cursor, $nodeOutputs);
        $this->applyDurableCursorToContext($state, $cursor);

        if ($sink !== null) {
            // The coordinator's decision IS its children: declare the plan's start
            // node as the structural child the run walks into, then close the
            // coordinator's bracket. The plan's own worker nodes open under their
            // own ids on their durable steps (#284 structure-as-payload).
            $sink(new SwarmNodeChildrenDecided(
                id: SwarmStreamEvent::newId(),
                runId: $state->context->runId,
                childNodeIds: [$plan->startAt],
                rationale: null,
                timestamp: SwarmStreamEvent::timestamp(),
            ));
            $sink(new SwarmNodeClosed(
                id: SwarmStreamEvent::newId(),
                runId: $state->context->runId,
                result: null,
                timestamp: SwarmStreamEvent::timestamp(),
            ));
            // NodeClosed is never held, so this finds nothing to write today; it
            // keeps the write-before-seal order if that ever changes.
            $sink->flush();
        }

        return new DurableHierarchicalStepResult(
            step: $coordinatorStep,
            routeCursor: $cursor,
            routePlan: $plan->toArray(),
            complete: $this->isDurableCursorComplete($cursor),
            totalSteps: (int) $cursor['total_steps'],
        );
    }

    /**
     * @param  array<string, mixed>  $run
     * @param  array<class-string, Agent>  $workerMap
     */
    protected function runDurableWorkerStep(SwarmExecutionState $state, int $stepIndex, array $run, array $workerMap, bool $durableStreaming = false, int $attemptEpoch = 0): DurableHierarchicalStepResult
    {
        $cursor = $this->durableCursor($state, $run);
        $plan = HierarchicalRoutePlan::fromArray($this->routePlan($state, $run));
        $entry = $cursor['entries'][$cursor['offset']] ?? null;

        if (! is_array($entry) || ($entry['type'] ?? null) !== 'worker') {
            if (is_array($entry) && ($entry['type'] ?? null) === 'parallel') {
                /** @var HierarchicalParallelNode $parallel */
                $parallel = $plan->node((string) $entry['node_id']);
                $branches = $this->durableRuns->branchesFor($state->context->runId, $parallel->id);

                if ($branches === []) {
                    $requiredNodeOutputIds = [];
                    foreach ($parallel->branches as $branchNodeId) {
                        /** @var HierarchicalWorkerNode $branch */
                        $branch = $plan->node($branchNodeId);
                        $requiredNodeOutputIds = array_merge($requiredNodeOutputIds, array_values($branch->withOutputs));
                    }
                    $nodeOutputs = $this->durableRuns->hierarchicalNodeOutputsFor($state->context->runId, $requiredNodeOutputIds);
                    $branchDefinitions = [];

                    // Thread the enclosing loop's current iteration onto each
                    // branch step when the fan-out sits inside a bounded loop.
                    $enclosingLoopId = $plan->enclosingLoopNodeId($parallel->id);
                    $parallelLoopIteration = $enclosingLoopId !== null
                        ? (int) ($cursor['loop_iterations'][$enclosingLoopId] ?? 0) + 1
                        : null;

                    foreach ($parallel->branches as $ordinal => $branchNodeId) {
                        /** @var HierarchicalWorkerNode $branch */
                        $branch = $plan->node($branchNodeId);
                        $input = $this->composePrompt($branch->prompt, $branch->withOutputs, $nodeOutputs, $branch->id);

                        $branchDefinitions[] = [
                            'branch_id' => $parallel->id.':'.$branch->id,
                            'step_index' => $stepIndex + $ordinal,
                            'node_id' => $branch->id,
                            'agent_class' => $branch->agentClass,
                            'parent_node_id' => $parallel->id,
                            'input' => $input,
                            'metadata' => array_merge(
                                $branch->metadata,
                                $this->parallelBranchMetadata($branch->id, $parallel->id, $parallelLoopIteration),
                            ),
                        ];
                    }

                    $cursor['current_node_id'] = $parallel->id;
                    $this->applyDurableCursorToContext($state, $cursor);

                    return new DurableHierarchicalStepResult(
                        step: null,
                        routeCursor: $cursor,
                        complete: false,
                        branches: $branchDefinitions,
                        waitingParentNodeId: $parallel->id,
                        nextStepIndex: $stepIndex + count($branchDefinitions),
                    );
                }

                if (! $this->branchesAreTerminal($branches)) {
                    $this->applyDurableCursorToContext($state, $cursor);

                    return new DurableHierarchicalStepResult(
                        step: null,
                        routeCursor: $cursor,
                        complete: false,
                        waitingParentNodeId: $parallel->id,
                    );
                }

                $nodeOutputs = $this->durableNodeOutputsForCursor($state, $plan, $cursor);
                $branchUsage = [];
                foreach ($branches as $branch) {
                    if (($branch['status'] ?? null) === 'completed' && is_string($branch['node_id'] ?? null) && is_string($branch['output'] ?? null)) {
                        $nodeOutputs[$branch['node_id']] = $branch['output'];
                    }

                    if (($branch['status'] ?? null) === 'completed') {
                        $branchUsage = $this->mergeUsageReport($branchUsage, is_array($branch['usage'] ?? null) ? $branch['usage'] : []);
                    }
                }

                $cursor['executed_node_ids'][] = $parallel->id;
                $cursor['completed_node_ids'][] = $parallel->id;
                $cursor['parallel_groups'][] = ['node_id' => $parallel->id, 'branches' => $parallel->branches];
                foreach ($branches as $branch) {
                    if (($branch['status'] ?? null) !== 'completed') {
                        continue;
                    }

                    if (is_string($branch['node_id'] ?? null)) {
                        $cursor['executed_node_ids'][] = $branch['node_id'];
                        $cursor['completed_node_ids'][] = $branch['node_id'];
                    }

                    if (is_string($branch['agent_class'] ?? null)) {
                        $cursor['executed_agent_classes'][] = $branch['agent_class'];
                    }
                }
                $cursor['offset'] += 1 + count($parallel->branches);

                $this->advanceDurableCursorToNextWorker($state, $plan, $cursor, $nodeOutputs);
                $this->applyDurableCursorToContext($state, $cursor);
                $state->context->mergeMetadata([
                    'usage' => $this->mergeUsage(
                        is_array($state->context->metadata['usage'] ?? null) ? $state->context->metadata['usage'] : [],
                        $branchUsage,
                    ),
                ]);

                return new DurableHierarchicalStepResult(
                    step: null,
                    routeCursor: $cursor,
                    complete: $this->isDurableCursorComplete($cursor),
                    joinedBranches: true,
                );
            }

            $nodeOutputs = $this->durableNodeOutputsForCursor($state, $plan, $cursor);
            $this->advanceDurableCursorToNextWorker($state, $plan, $cursor, $nodeOutputs);
            $this->applyDurableCursorToContext($state, $cursor);

            return new DurableHierarchicalStepResult(
                step: null,
                routeCursor: $cursor,
                complete: $this->isDurableCursorComplete($cursor),
            );
        }

        /** @var HierarchicalWorkerNode $node */
        $node = $plan->node((string) $entry['node_id']);
        $nodeOutputs = $this->durableNodeOutputsForCursor($state, $plan, $cursor, $node);
        $parentParallelNodeId = $entry['parent_parallel_node_id'] ?? null;
        $iteration = (int) ($cursor['loop_iterations'][$node->id] ?? 0) + 1;
        $metadata = array_merge($node->metadata, ['node_id' => $node->id]);

        if ($node->hasLoop()) {
            $metadata['loop_iteration'] = $iteration;
        }

        if (is_string($parentParallelNodeId)) {
            $metadata['parent_parallel_node_id'] = $parentParallelNodeId;
        }

        $input = $this->composePrompt($node->prompt, $node->withOutputs, $nodeOutputs, $node->id);

        // The worker streams under its plan node id (gate M3). The void-on-resume
        // and the seal share that id by construction, so a re-executed node retracts
        // exactly its own crashed attempt. Off the opt-in this is a plain prompt().
        $step = $this->executeDurableWorkerAgent(
            $state,
            $workerMap[$node->agentClass],
            $input,
            $stepIndex,
            $node->id,
            $this->durableWorkerParentNodeId(),
            $metadata,
            $durableStreaming,
            $attemptEpoch,
        );

        $nodeOutputs[$node->id] = $step->output;
        $this->mergeDurableUsage($state, $step);
        $cursor['executed_node_ids'][] = $node->id;
        $cursor['completed_node_ids'][] = $node->id;
        $cursor['executed_agent_classes'][] = $step->agentClass;

        $clearBranchParentNodeIds = [];

        if ($node->loopsBackAt($iteration)) {
            $cursor['loop_iterations'][$node->id] = $iteration;
            $cursor['offset'] = $this->durableEntryOffsetForNode($cursor, (string) $node->loopTo);

            // Reset every inner loop's persisted counter on the back-edge so each
            // re-enters fresh on the next outer pass. This is part of the cursor
            // that gets checkpointed, so a crash-before-checkpoint replay recomputes
            // the same resets deterministically.
            $plan->clearInnerLoopCounters($cursor['loop_iterations'], (string) $node->loopTo, $node->id);

            // Clear the persisted branch rows of every parallel fan-out inside the
            // loop body. Pass-1's rows are still `completed`, so without this the
            // next pass would re-land on the fan-out entry, see non-empty branches,
            // and skip the dispatch arm — re-joining stale outputs instead of
            // re-running the branch agents. Deleting them is done atomically with
            // this checkpoint's cursor write (see checkpointHierarchicalStep), so a
            // crash before the commit replays the same deletion deterministically,
            // and a crash after the commit leaves the cursor already rewound past
            // this step with the rows gone — the dispatch arm fires cleanly either way.
            $clearBranchParentNodeIds = $plan->loopBodyParallelNodeIds((string) $node->loopTo, $node->id);
        } else {
            if ($node->hasLoop()) {
                $cursor['loop_iterations'][$node->id] = $iteration;
            }

            $cursor['offset']++;
        }

        $this->advanceDurableCursorToNextWorker($state, $plan, $cursor, $nodeOutputs);
        $this->applyDurableCursorToContext($state, $cursor);

        return new DurableHierarchicalStepResult(
            step: $step,
            routeCursor: $cursor,
            nodeOutput: [
                'node_id' => $node->id,
                'output' => $step->output,
                'citation_evidence' => $this->capture->citationEvidence($step->citationEvidence, $state->context)->toArray(),
                'native_result_status' => ($capturedNative = $this->capture->nativeResult($step->nativeResult, $state->context))?->status,
                'native_result' => $capturedNative?->toArray(),
            ],
            complete: $this->isDurableCursorComplete($cursor),
            clearBranchParentNodeIds: $clearBranchParentNodeIds,
        );
    }

    /**
     * @param  array<class-string, Agent>  $workerMap
     * @param  array<int, SwarmStep>  $steps
     * @param  array<string, int|null>  $mergedUsage
     * @param  array<int, string>  $executedNodeIds
     * @param  array<int, string>  $executedAgentClasses
     * @param  array<int, array{node_id: string, branches: array<int, string>}>  $parallelGroups
     * @param  array<string, string>  $nodeOutputs
     * @param  array<string, int>  $loopIterations  Per-node loop counters carried in from a
     *                                              persisted cursor so the queued resume path
     *                                              re-enters mid-loop with the correct iteration
     *                                              (without this a looping join node always reads
     *                                              iteration 1 on resume and never reaches its bound).
     */
    protected function executePlan(
        SwarmExecutionState $state,
        HierarchicalRoutePlan $plan,
        string $coordinatorClass,
        array $workerMap,
        array &$steps,
        array &$mergedUsage,
        array &$executedNodeIds,
        array &$executedAgentClasses,
        array &$parallelGroups,
        array &$nodeOutputs,
        int &$nextIndex,
        ?QueueHierarchicalParallelBoundary &$deferral = null,
        ?string $startNodeId = null,
        array $loopIterations = [],
    ): string {
        $currentNodeId = $startNodeId ?? $plan->startAt;
        $lastOutput = null;

        while ($currentNodeId !== null) {
            $node = $plan->node($currentNodeId);

            $executedNodeIds[] = $node->id;

            if ($node instanceof HierarchicalWorkerNode) {
                $iteration = ($loopIterations[$node->id] ?? 0) + 1;
                $metadata = array_merge($node->metadata, ['node_id' => $node->id]);

                if ($node->hasLoop()) {
                    $metadata['loop_iteration'] = $iteration;
                }

                $step = $this->executeAgent(
                    state: $state,
                    agent: $workerMap[$node->agentClass],
                    input: $this->composePrompt($node->prompt, $node->withOutputs, $nodeOutputs, $node->id),
                    index: $nextIndex,
                    metadata: $metadata,
                );

                $steps[] = $step;
                $mergedUsage = $this->mergeUsageReport($mergedUsage, (array) ($step->metadata['usage'] ?? []));
                $nodeOutputs[$node->id] = $step->output;
                $executedAgentClasses[] = $step->agentClass;
                $lastOutput = $step->output;
                $nextIndex++;
                $loopIterations[$node->id] = $iteration;
                $currentNodeId = $node->successor($iteration);

                // On a loop back-edge, reset every inner loop's counter so it can
                // run its full count again on the next outer pass. Without this a
                // nested loop would fire only once across all outer iterations.
                if ($node->hasLoop() && $currentNodeId === $node->loopTo) {
                    $plan->clearInnerLoopCounters($loopIterations, (string) $node->loopTo, $node->id);
                }

                continue;
            }

            if ($node instanceof HierarchicalParallelNode) {
                $parallelGroups[] = ['node_id' => $node->id, 'branches' => $node->branches];

                // If this fan-out sits inside a bounded loop, stamp each branch
                // step with the enclosing loop's current iteration so a parallel
                // group re-run is attributable to its pass. The enclosing looping
                // node fires at the end of each pass, so the current pass number
                // is its completed-count + 1.
                $enclosingLoopId = $plan->enclosingLoopNodeId($node->id);
                $parallelLoopIteration = $enclosingLoopId !== null
                    ? ($loopIterations[$enclosingLoopId] ?? 0) + 1
                    : null;

                if ($state->executionMode === ExecutionMode::Queue && $state->queueHierarchicalParallelCoordination === 'multi_worker') {
                    $routeCursor = $this->cursorAtQueueParallelBoundary($state, $plan, $coordinatorClass, $node, $nodeOutputs, $loopIterations);
                    $branchDefinitions = [];

                    foreach ($node->branches as $ordinal => $branchNodeId) {
                        /** @var HierarchicalWorkerNode $branch */
                        $branch = $plan->node($branchNodeId);
                        $input = $this->composePrompt($branch->prompt, $branch->withOutputs, $nodeOutputs, $branch->id);
                        $branchDefinitions[] = [
                            'branch_id' => $node->id.':'.$branch->id,
                            'step_index' => $nextIndex + $ordinal,
                            'node_id' => $branch->id,
                            'agent_class' => $branch->agentClass,
                            'parent_node_id' => $node->id,
                            'input' => $input,
                            'metadata' => array_merge(
                                $branch->metadata,
                                $this->parallelBranchMetadata($branch->id, $node->id, $parallelLoopIteration),
                            ),
                        ];
                    }

                    $deferral = new QueueHierarchicalParallelBoundary(
                        parentParallelNodeId: $node->id,
                        branchDefinitions: $branchDefinitions,
                        routeCursor: $routeCursor,
                        routePlan: $plan->toArray(),
                        nextStepIndexAfterJoin: $nextIndex + count($node->branches),
                        totalSteps: (int) $routeCursor['total_steps'],
                        stepsSoFar: array_values($steps),
                        mergedUsage: $mergedUsage,
                        executedNodeIds: $executedNodeIds,
                        executedAgentClasses: $executedAgentClasses,
                        parallelGroups: $parallelGroups,
                        nodeOutputs: $nodeOutputs,
                        coordinatorClass: $coordinatorClass,
                        firstFanOut: $startNodeId === null,
                    );

                    return '';
                }

                if ($state->executionMode === ExecutionMode::Queue) {
                    foreach ($node->branches as $branchNodeId) {
                        /** @var HierarchicalWorkerNode $branch */
                        $branch = $plan->node($branchNodeId);
                        $step = $this->executeAgent(
                            state: $state,
                            agent: $workerMap[$branch->agentClass],
                            input: $this->composePrompt($branch->prompt, $branch->withOutputs, $nodeOutputs, $branch->id),
                            index: $nextIndex,
                            metadata: array_merge(
                                $branch->metadata,
                                $this->parallelBranchMetadata($branch->id, $node->id, $parallelLoopIteration),
                            ),
                        );

                        $steps[] = $step;
                        $mergedUsage = $this->mergeUsageReport($mergedUsage, (array) ($step->metadata['usage'] ?? []));
                        $nodeOutputs[$branch->id] = $step->output;
                        $executedNodeIds[] = $branch->id;
                        $executedAgentClasses[] = $step->agentClass;
                        $lastOutput = $step->output;
                        $nextIndex++;
                    }
                } else {
                    $branchDefinitions = [];
                    $callbacks = [];
                    $citationLimits = ['max_count' => (int) $this->config->get('swarm.citations.max_count', 256),
                        'max_bytes' => (int) $this->config->get('swarm.citations.max_bytes', 262144)];

                    $branchSnapshots = [];
                    foreach ($node->branches as $branchNodeId) {
                        /** @var HierarchicalWorkerNode $branch */
                        $branch = $plan->node($branchNodeId);
                        $workerClass = $branch->agentClass;
                        if (! is_subclass_of($workerClass, Agent::class)) {
                            throw new SwarmException("Hierarchical parallel worker [{$workerClass}] must be a Laravel AI agent class.");
                        }
                        $worker = $this->resolveParallelWorker($state->swarm::class, $workerClass);
                        $input = $this->composePrompt($branch->prompt, $branch->withOutputs, $nodeOutputs, $branch->id);

                        $branchIndex = $nextIndex + count($branchDefinitions);
                        $this->stepsRecorder->started($state, $branchIndex, $branch->agentClass, $input);
                        $branchSnapshots[$branchNodeId] = $this->snapshots->snapshot(
                            $state->context->runId,
                            $branchIndex,
                            $this->view->present($state->swarm, $state->context, $worker),
                        );

                        $branchDefinitions[$branchNodeId] = [
                            'node' => $branch,
                            'input' => $input,
                            'index' => $branchIndex,
                        ];

                        $agentClass = $branch->agentClass;
                        $branchRunId = $state->context->runId;
                        $branchSwarmClass = $state->swarm::class;
                        $branchContextPayload = $state->context->toQueuePayload();
                        $nativeRecipient = ($state->topology === Topology::StaticHierarchical ? 'static:' : 'generated:').$branchNodeId;
                        $nativeSelection = $state->context->nativeRecipient($nativeRecipient);
                        if ($nativeSelection !== null) {
                            NativeAgentInvoker::assertCompatible($worker, $nativeSelection);
                        }
                        $adHoc = $state->swarm instanceof AdHocSwarm;
                        if ($adHoc
                            && (bool) $this->config->get('swarm.native_agent_settings.enabled', false)
                            && ! $state->context->hasNativeSettingsFor($nativeRecipient)) {
                            throw new SwarmException('Ad-hoc hierarchical parallel workers are reconstructed in worker processes, so live instance state cannot be preserved. Declare per-run native settings for every routed node with RunContext::withAgentConfiguration(), or use a container-resolvable authored swarm.');
                        }
                        $attemptIds = $state->nativeSettingsAttempt->ids();
                        $nativeResultLimits = Container::getInstance()->make(NativeStepResultProjector::class)->resolvedLimits();
                        $callbacks[$branchNodeId] = function () use ($agentClass, $input, $branchRunId, $branchSwarmClass, $branchContextPayload, $branchIndex, $branchNodeId, $citationLimits, $nativeResultLimits, $nativeRecipient, $attemptIds, $adHoc): array {
                            $worker = null;
                            $workerSwarm = $adHoc ? null : Container::getInstance()->make($branchSwarmClass);
                            if ($workerSwarm instanceof Swarm) {
                                foreach ($workerSwarm->agents() as $candidate) {
                                    if ($candidate::class === $agentClass) {
                                        $worker = $candidate;
                                        break;
                                    }
                                }
                            }
                            $worker ??= Container::getInstance()->make($agentClass);

                            if (! $worker instanceof Agent) {
                                throw new SwarmException("Hierarchical parallel worker [{$agentClass}] must resolve to a Laravel AI agent.");
                            }

                            $branchContext = RunContext::fromPayload($branchContextPayload, $branchRunId);
                            $attempt = new NativeAgentSettingsAttempt($attemptIds);
                            ActiveRunContext::enter($branchRunId, $branchSwarmClass, $branchContext);

                            try {
                                $startedAt = MonotonicTime::now();
                                $invocation = $branchContext->nativeInvocation($nativeRecipient, $input, $attempt);
                                $response = NativeAgentInvoker::prompt($worker, $invocation, $branchRunId);
                                Container::getInstance()->make(NativeOutcomeValidator::class)->validateResponse($response);

                                return [
                                    'output' => AgentResponseOutput::text($response),
                                    'citation_evidence' => NativeCitationEvidence::forConcurrentWorker($citationLimits)->response($response, $branchRunId, $branchIndex, $agentClass, $branchNodeId)->toArray(),
                                    'usage' => $response->usage->toArray(),
                                    'duration_ms' => MonotonicTime::elapsedMilliseconds($startedAt),
                                    'tool_calls' => SnapshotToolCallNormalizer::fromResponse($response),
                                    'native_settings_consumed' => $attempt->ids(),
                                    'native_result' => NativeStepResultProjector::fromResolvedLimits($nativeResultLimits)->fromResponse($response)->toArray(),
                                ];
                            } finally {
                                ActiveRunContext::exit($branchRunId);
                            }
                        };
                    }

                    $driver = $this->concurrency->driver();
                    $results = $driver->run(ConcurrentAgentResult::wrapCallbacks($driver, $callbacks));
                    /** @var array<string, array{output: string, citation_evidence: array<string, mixed>, usage: array<string, int|null>, duration_ms: int, tool_calls: array<int, array{name: string, arguments: array<string, mixed>, result: mixed, id: string|null, result_id: string|null}>, native_settings_consumed: list<string>, native_result: array<string, mixed>}> $results */
                    $results = $this->outcomes->validateConcurrentResults($results);

                    foreach ($results as $row) {
                        $state->nativeSettingsAttempt->merge(is_array($row['native_settings_consumed'] ?? null) ? $row['native_settings_consumed'] : []);
                    }

                    foreach ($results as $branchNodeId => $rowData) {
                        if (! isset($branchSnapshots[$branchNodeId])) {
                            continue;
                        }
                        $branchSnapshot = $branchSnapshots[$branchNodeId];
                        foreach ($rowData['tool_calls'] ?? [] as $toolCall) {
                            $branchSnapshot = $this->snapshots->appendToolCall($branchSnapshot, $toolCall);
                        }
                        $branchSnapshots[$branchNodeId] = $branchSnapshot;
                    }

                    $policy = GuardrailParallelFailurePolicy::tryFrom((string) $this->config->get(
                        'swarm.guardrails.parallel_failure_policy',
                        GuardrailParallelFailurePolicy::Existing->value,
                    )) ?? GuardrailParallelFailurePolicy::Existing;

                    if ($policy === GuardrailParallelFailurePolicy::BatchValidateBeforeRecord) {
                        foreach ($node->branches as $branchNodeId) {
                            /** @var HierarchicalWorkerNode $branch */
                            $branch = $branchDefinitions[$branchNodeId]['node'];
                            $input = $branchDefinitions[$branchNodeId]['input'];
                            $index = $branchDefinitions[$branchNodeId]['index'];

                            if (! array_key_exists($branchNodeId, $results)) {
                                throw new SwarmException($state->swarm::class.": hierarchical parallel execution did not return a result for branch node [{$branchNodeId}].");
                            }

                            $row = $results[$branchNodeId];

                            $this->guardrails->validateStep(
                                $state->swarm,
                                GuardrailStepContext::fromState(
                                    $state,
                                    $index,
                                    $branch->agentClass,
                                    $input,
                                    $row['output'],
                                    array_merge($branch->metadata, [
                                        'index' => $index,
                                        'usage' => $row['usage'],
                                    ], $this->parallelBranchMetadata($branch->id, $node->id, $parallelLoopIteration)),
                                ),
                                $state->context,
                            );
                        }
                    }

                    foreach ($node->branches as $branchNodeId) {
                        /** @var HierarchicalWorkerNode $branch */
                        $branch = $branchDefinitions[$branchNodeId]['node'];
                        $input = $branchDefinitions[$branchNodeId]['input'];
                        $index = $branchDefinitions[$branchNodeId]['index'];

                        if (! array_key_exists($branchNodeId, $results)) {
                            throw new SwarmException($state->swarm::class.": hierarchical parallel execution did not return a result for branch node [{$branchNodeId}].");
                        }

                        $row = $results[$branchNodeId];

                        $mergedMeta = array_merge($branch->metadata, [
                            'index' => $index,
                            'usage' => $row['usage'],
                        ], $this->parallelBranchMetadata($branch->id, $node->id, $parallelLoopIteration));

                        if ($policy === GuardrailParallelFailurePolicy::Existing) {
                            $this->guardrails->validateStep(
                                $state->swarm,
                                GuardrailStepContext::fromState($state, $index, $branch->agentClass, $input, $row['output'], $mergedMeta),
                                $state->context,
                            );
                        }

                        $step = $this->stepsRecorder->completed(
                            state: $state,
                            index: $index,
                            agentClass: $branch->agentClass,
                            input: $input,
                            output: $row['output'],
                            usage: $row['usage'],
                            durationMs: $row['duration_ms'],
                            metadata: $mergedMeta,
                            updateContext: false,
                            storeContext: false,
                            includeUsageInMetadata: false,
                            citationEvidence: CitationEvidence::fromArray($row['citation_evidence']),
                            nativeResult: NativeStepResult::fromArray($row['native_result']),
                        );

                        $steps[] = $step;
                        $mergedUsage = $this->mergeUsageReport($mergedUsage, $row['usage']);
                        $nodeOutputs[$branch->id] = $step->output;
                        $executedNodeIds[] = $branch->id;
                        $executedAgentClasses[] = $step->agentClass;
                        $lastOutput = $step->output;
                    }

                    $state->contextStore->put($this->capture->activeContext($state->context), $state->ttlSeconds);
                    $nextIndex += count($node->branches);
                }

                $currentNodeId = $node->next;

                continue;
            }

            /** @var HierarchicalFinishNode $node */
            $state->context->mergeData(['citation_output_node' => $node->output !== null ? null : $node->outputFrom]);

            return $node->output ?? $this->resolveOutputFromNode($node, $nodeOutputs);
        }

        return $lastOutput ?? '';
    }

    /** @param array<int, SwarmStep> $steps */
    protected function finalCitationEvidence(SwarmExecutionState $state, array $steps): CitationEvidence
    {
        if (array_key_exists('citation_output_node', $state->context->data)) {
            $nodeId = $state->context->data['citation_output_node'];
            if ($nodeId === null) {
                return CitationEvidence::available();
            }
            if (is_string($nodeId)) {
                foreach (array_reverse($steps) as $step) {
                    if (($step->metadata['node_id'] ?? null) === $nodeId) {
                        return $step->citationEvidence;
                    }
                }
                if ($this->durableRuns instanceof StoresDurableCitationEvidence) {
                    return $this->durableRuns->hierarchicalNodeCitations($state->context->runId, $nodeId);
                }
            }

            return new CitationEvidence;
        }

        return $steps === [] ? CitationEvidence::available() : $steps[array_key_last($steps)]->citationEvidence;
    }

    protected function ensurePlanWithinExecutionBudget(SwarmExecutionState $state, HierarchicalRoutePlan $plan): void
    {
        $requiredExecutions = 1 + $plan->reachableWorkerCount();

        if ($requiredExecutions <= $state->maxAgentExecutions) {
            return;
        }

        throw new SwarmException(sprintf(
            "%s: hierarchical route plan requires %d agent executions but the swarm allows %d. Increase #[MaxAgentSteps] or reduce the plan's worker nodes.",
            $state->swarm::class,
            $requiredExecutions,
            $state->maxAgentExecutions,
        ));
    }

    /**
     * @return array{0: Agent, 1: array<int, Agent>, 2: array<class-string, Agent>}
     */
    protected function resolveCoordinatorAndWorkers(SwarmExecutionState $state): array
    {
        $agents = $state->swarm->agents();

        if ($agents === []) {
            throw new SwarmException('Hierarchical swarms must define at least one agent.');
        }

        /** @var Agent $coordinator */
        $coordinator = array_shift($agents);
        $this->planner->assertCoordinatorCanPlan($coordinator);
        $this->ensureUniqueWorkerClasses($state->swarm::class, $agents);

        return [$coordinator, $agents, $this->workerMap($agents)];
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildDurableCursor(HierarchicalRoutePlan $plan, string $coordinatorClass): array
    {
        $entries = $this->durableEntries($plan);

        return [
            'entries' => $entries,
            'offset' => 0,
            'current_node_id' => null,
            'completed_node_ids' => [],
            'executed_node_ids' => [],
            'executed_agent_classes' => [],
            'parallel_groups' => [],
            'loop_iterations' => [],
            'final_output' => null,
            'coordinator_agent_class' => $coordinatorClass,
            'route_plan_start' => $plan->startAt,
            'total_steps' => 1 + $plan->reachableWorkerCount(),
        ];
    }

    /**
     * @return array<int, array{type: string, node_id: string, parent_parallel_node_id?: string}>
     */
    protected function durableEntries(HierarchicalRoutePlan $plan): array
    {
        $entries = [];
        $visited = [];
        $this->appendDurableEntries($plan, $plan->startAt, $entries, $visited);

        return $entries;
    }

    /**
     * Flatten the plan's forward control graph into a linear entry spine.
     *
     * A visited-set guards the recursive `next`-walk so a diamond-join node
     * (reachable from multiple predecessors) appears exactly once. Without it the
     * join would be emitted twice and durableEntryOffsetForNode would rewind a
     * loop to the wrong (first) occurrence. Parallel branch entries are appended
     * inline inside the parallel block — not via the recursive walk — so they are
     * never affected by this dedup.
     *
     * @param  array<int, array{type: string, node_id: string, parent_parallel_node_id?: string}>  $entries
     * @param  array<string, true>  $visited
     */
    protected function appendDurableEntries(HierarchicalRoutePlan $plan, string $nodeId, array &$entries, array &$visited): void
    {
        if (isset($visited[$nodeId])) {
            return;
        }

        $visited[$nodeId] = true;

        $node = $plan->node($nodeId);

        if ($node instanceof HierarchicalWorkerNode) {
            $entries[] = ['type' => 'worker', 'node_id' => $node->id];

            if ($node->next !== null) {
                $this->appendDurableEntries($plan, $node->next, $entries, $visited);
            }

            return;
        }

        if ($node instanceof HierarchicalParallelNode) {
            $entries[] = ['type' => 'parallel', 'node_id' => $node->id];

            foreach ($node->branches as $branchNodeId) {
                $entries[] = [
                    'type' => 'worker',
                    'node_id' => $branchNodeId,
                    'parent_parallel_node_id' => $node->id,
                ];
            }

            if ($node->next !== null) {
                $this->appendDurableEntries($plan, $node->next, $entries, $visited);
            }

            return;
        }

        $entries[] = ['type' => 'finish', 'node_id' => $node->id];
    }

    /**
     * Locate the flat-entry offset of a worker node id so a bounded loop can
     * rewind the durable cursor to its loop target. The loop target is always
     * a worker node and appears exactly once in the forward entry spine.
     *
     * @param  array<string, mixed>  $cursor
     */
    protected function durableEntryOffsetForNode(array $cursor, string $nodeId): int
    {
        $entries = is_array($cursor['entries'] ?? null) ? $cursor['entries'] : [];

        foreach ($entries as $offset => $entry) {
            if (is_array($entry) && ($entry['node_id'] ?? null) === $nodeId) {
                return (int) $offset;
            }
        }

        throw new SwarmException("Hierarchical loop target [{$nodeId}] is not present in the durable route cursor entries.");
    }

    /**
     * @param  array<string, mixed>  $cursor
     * @param  array<string, string>  $nodeOutputs
     */
    protected function advanceDurableCursorToNextWorker(SwarmExecutionState $state, HierarchicalRoutePlan $plan, array &$cursor, array $nodeOutputs): void
    {
        while (isset($cursor['entries'][$cursor['offset']])) {
            $entry = $cursor['entries'][$cursor['offset']];

            if (in_array($entry['type'] ?? null, ['worker', 'parallel'], true)) {
                $cursor['current_node_id'] = $entry['node_id'];

                return;
            }

            $node = $plan->node((string) $entry['node_id']);
            $cursor['executed_node_ids'][] = $node->id;
            $cursor['completed_node_ids'][] = $node->id;

            if ($node instanceof HierarchicalParallelNode) {
                $cursor['parallel_groups'][] = ['node_id' => $node->id, 'branches' => $node->branches];
            }

            if ($node instanceof HierarchicalFinishNode) {
                $cursor['citation_output_node'] = $node->output !== null ? null : $node->outputFrom;
                $state->context->mergeData(['citation_output_node' => $cursor['citation_output_node']]);
                $cursor['final_output'] = $node->output ?? $this->resolveOutputFromNode($node, $nodeOutputs);
                $state->context->mergeData(['last_output' => $cursor['final_output']]);
            }

            $cursor['offset']++;
        }

        $cursor['current_node_id'] = null;
    }

    /**
     * @param  array<string, mixed>  $cursor
     * @return array<string, string>
     */
    protected function durableNodeOutputsForCursor(SwarmExecutionState $state, HierarchicalRoutePlan $plan, array $cursor, ?HierarchicalWorkerNode $worker = null): array
    {
        $nodeIds = $worker !== null ? array_values($worker->withOutputs) : [];
        $offset = (int) ($cursor['offset'] ?? 0);

        if ($worker !== null) {
            $offset++;
        }

        while (isset($cursor['entries'][$offset])) {
            $entry = $cursor['entries'][$offset];

            if (($entry['type'] ?? null) === 'worker') {
                break;
            }

            $node = $plan->node((string) $entry['node_id']);

            if ($node instanceof HierarchicalFinishNode && $node->outputFrom !== null) {
                $nodeIds[] = $node->outputFrom;
            }

            $offset++;
        }

        return $this->durableRuns->hierarchicalNodeOutputsFor($state->context->runId, $nodeIds);
    }

    /**
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>
     */
    protected function durableCursor(SwarmExecutionState $state, array $run): array
    {
        $cursor = $run['route_cursor'] ?? null;

        if (! is_array($cursor)) {
            throw new SwarmException("Durable hierarchical run [{$state->context->runId}] is missing its persisted route cursor.");
        }

        return $cursor;
    }

    /**
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>
     */
    protected function routePlan(SwarmExecutionState $state, array $run): array
    {
        $plan = $run['route_plan'] ?? null;

        if (! is_array($plan)) {
            throw new SwarmException("Durable hierarchical run [{$state->context->runId}] is missing its persisted route plan.");
        }

        return $plan;
    }

    /**
     * @param  array<string, mixed>  $cursor
     */
    protected function applyDurableCursorToContext(SwarmExecutionState $state, array $cursor): void
    {
        $state->context
            ->mergeMetadata([
                'topology' => $state->topology->value,
                'coordinator_agent_class' => $cursor['coordinator_agent_class'],
                'route_plan_start' => $cursor['route_plan_start'],
                'current_node_id' => $cursor['current_node_id'],
                'completed_node_ids' => $cursor['completed_node_ids'],
                'executed_node_ids' => $cursor['executed_node_ids'],
                'executed_agent_classes' => $cursor['executed_agent_classes'],
                'parallel_groups' => $cursor['parallel_groups'],
                'executed_steps' => count($cursor['executed_agent_classes']) + 1,
                'total_steps' => $cursor['total_steps'],
                'execution_mode' => $state->executionMode->value,
            ]);
    }

    /**
     * @param  array<string, mixed>  $run
     */
    public function durableCursorComplete(SwarmExecutionState $state, array $run): bool
    {
        $cursor = $run['route_cursor'] ?? null;

        return is_array($cursor)
            && ($cursor['current_node_id'] ?? null) === null
            && isset($cursor['entries'], $cursor['offset'])
            && (int) $cursor['offset'] >= count($cursor['entries']);
    }

    /**
     * @param  array<string, mixed>  $cursor
     */
    protected function isDurableCursorComplete(array $cursor): bool
    {
        return ($cursor['current_node_id'] ?? null) === null
            && isset($cursor['entries'], $cursor['offset'])
            && (int) $cursor['offset'] >= count($cursor['entries']);
    }

    /**
     * @param  array<int, array<string, mixed>>  $branches
     */
    protected function branchesAreTerminal(array $branches): bool
    {
        foreach ($branches as $branch) {
            if (! in_array($branch['status'] ?? null, ['completed', 'failed', 'cancelled'], true)) {
                return false;
            }
        }

        return $branches !== [];
    }

    protected function mergeDurableUsage(SwarmExecutionState $state, SwarmStep $step): void
    {
        $state->context->mergeMetadata([
            'usage' => $this->mergeUsageReport(
                is_array($state->context->metadata['usage'] ?? null) ? $state->context->metadata['usage'] : [],
                is_array($step->metadata['usage'] ?? null) ? $step->metadata['usage'] : [],
            ),
        ]);
    }

    /**
     * @param  array<string, string>  $nodeOutputs
     */
    protected function resolveOutputFromNode(HierarchicalFinishNode $node, array $nodeOutputs): string
    {
        $sourceNodeId = $node->outputFrom;

        if ($sourceNodeId === null) {
            throw new SwarmException("Hierarchical finish node [{$node->id}] did not resolve a final output.");
        }

        if (! array_key_exists($sourceNodeId, $nodeOutputs)) {
            throw new SwarmException("Hierarchical finish node [{$node->id}] cannot resolve output from unexecuted node [{$sourceNodeId}].");
        }

        return $nodeOutputs[$sourceNodeId];
    }

    /**
     * Base metadata keys every parallel branch step carries. When the parallel
     * group is nested inside a bounded loop, the enclosing loop's current
     * iteration is threaded through so the branch step is attributable to its
     * pass (parity with the looping worker's own `loop_iteration`).
     *
     * @return array<string, mixed>
     */
    protected function parallelBranchMetadata(string $branchNodeId, string $parallelNodeId, ?int $loopIteration): array
    {
        $metadata = [
            'node_id' => $branchNodeId,
            'parent_parallel_node_id' => $parallelNodeId,
        ];

        if ($loopIteration !== null) {
            $metadata['loop_iteration'] = $loopIteration;
        }

        return $metadata;
    }

    /**
     * @param  array<string, string>  $withOutputs
     * @param  array<string, string>  $nodeOutputs
     */
    protected function composePrompt(string $prompt, array $withOutputs, array $nodeOutputs, string $nodeId): string
    {
        if ($withOutputs === []) {
            return $prompt;
        }

        $sections = [];

        foreach ($withOutputs as $alias => $sourceNodeId) {
            if (! array_key_exists($sourceNodeId, $nodeOutputs)) {
                throw new SwarmException("Hierarchical worker node [{$nodeId}] cannot resolve named output [{$alias}] from unexecuted node [{$sourceNodeId}].");
            }

            $sections[] = "[{$alias}]\n".$nodeOutputs[$sourceNodeId];
        }

        return rtrim($prompt)."\n\nNamed outputs:\n".implode("\n\n", $sections);
    }

    /**
     * @param  array<int, Agent>  $workers
     * @return array<class-string, Agent>
     */
    protected function workerMap(array $workers): array
    {
        $map = [];

        foreach ($workers as $worker) {
            $map[$worker::class] = $worker;
        }

        return $map;
    }

    public function ensureUniqueWorkerClassesForSwarm(Swarm $swarm): void
    {
        $agents = $swarm->agents();

        if ($agents === []) {
            return;
        }

        array_shift($agents);
        $this->ensureUniqueWorkerClasses($swarm::class, $agents);
    }

    /**
     * @param  array<int, Agent>  $workers
     */
    protected function ensureUniqueWorkerClasses(string $swarmClass, array $workers): void
    {
        $seen = [];

        foreach ($workers as $worker) {
            if (isset($seen[$worker::class])) {
                throw new SwarmException($swarmClass.': agents() contains duplicate agent class '.$worker::class.'. Hierarchical worker classes must be unique.');
            }

            $seen[$worker::class] = true;
        }
    }

    /**
     * @param  class-string<Agent>  $agentClass
     */
    protected function resolveParallelWorker(string $swarmClass, string $agentClass): Agent
    {
        try {
            $worker = Container::getInstance()->make($agentClass);
        } catch (BindingResolutionException $exception) {
            throw new SwarmException(
                "{$swarmClass}: hierarchical parallel worker [{$agentClass}] must be container-resolvable because Laravel Concurrency serializes worker callbacks.",
                previous: $exception,
            );
        }

        if (! $worker instanceof Agent) {
            throw new SwarmException("{$swarmClass}: hierarchical parallel worker [{$agentClass}] must resolve to a Laravel AI agent.");
        }

        return $worker;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    protected function executeAgent(SwarmExecutionState $state, Agent $agent, string $input, int $index, array $metadata = [], bool $storeContext = true, bool $storeArtifacts = true): SwarmStep
    {
        if (hrtime(true) >= $state->deadlineMonotonic) {
            throw new SwarmTimeoutException('The swarm exceeded its configured timeout while running hierarchically.');
        }

        $this->stepsRecorder->started($state, $index, $agent::class, $input);
        $view = $this->view->present($state->swarm, $state->context, $agent);

        // Application code has run since the last check, and the snapshot of the earlier
        // attempt is replaced here (#756).
        if ($state->beforeInvocation !== null) {
            ($state->beforeInvocation)();
        }

        $snapshot = $this->snapshots->snapshot($state->context->runId, $index, $view);

        $startedAt = MonotonicTime::now();
        ActiveRunContext::enter($state->context->runId, $state->swarm::class, $state->context);

        try {
            $recipient = ($metadata['node_role'] ?? null) === 'coordinator'
                ? 'generated:coordinator'
                : ($state->topology === Topology::StaticHierarchical ? 'static:' : 'generated:').(string) ($metadata['node_id'] ?? $index);
            $invocation = $state->context->nativeInvocation($recipient, $input, $state->nativeSettingsAttempt);
            $response = NativeAgentInvoker::prompt($agent, $invocation, $state->context->runId, $state->beforeInvocation);
            $this->outcomes->validateResponse($response);
        } finally {
            ActiveRunContext::exit($state->context->runId);
        }
        $output = AgentResponseOutput::text($response);
        $usage = $this->usageFromResponse($response);

        foreach (SnapshotToolCallNormalizer::fromResponse($response) as $toolCall) {
            $snapshot = $this->snapshots->appendToolCall($snapshot, $toolCall);
        }

        $this->guardrails->validateStep(
            $state->swarm,
            GuardrailStepContext::fromState($state, $index, $agent::class, $input, $output, $metadata),
            $state->context,
        );

        return $this->stepsRecorder->completed(
            state: $state,
            index: $index,
            agentClass: $agent::class,
            input: $input,
            output: $output,
            usage: $usage,
            durationMs: MonotonicTime::elapsedMilliseconds($startedAt),
            metadata: $metadata,
            storeContext: $storeContext,
            storeArtifacts: $storeArtifacts,
            citationEvidence: $this->citations->response($response, $state->context->runId, $index, $agent::class, is_string($metadata['node_id'] ?? null) ? $metadata['node_id'] : null),
            nativeResult: $this->stepsRecorder->nativeResult($response),
        );
    }

    /**
     * Run a durable hierarchical worker node, streaming per-node when the run opted
     * in (#311). This is the hierarchical twin of
     * {@see DurableSequentialStepAdvancer::advance()}: integrity (void-on-resume)
     * and emission are split exactly as in the sequential precedent (#310 KS1).
     *
     * Whenever the opt-in is on, the crashed prior attempt is retracted first —
     * under the step lease the caller already holds — regardless of the operator
     * kill-switch. Only then does the kill-switch decide whether this attempt emits
     * via the sink (a bracketed token stream) or falls back to the blocking
     * {@see executeAgent()} prompt(). Either way the seal still fires at checkpoint,
     * so a node's window is always fenced. The returned {@see SwarmStep} is shaped
     * identically to the blocking path's, so the rest of durable execution is
     * unchanged.
     *
     * @param  array<string, mixed>  $metadata
     */
    protected function executeDurableWorkerAgent(SwarmExecutionState $state, Agent $agent, string $input, int $index, string $nodeId, ?string $parentNodeId, array $metadata, bool $durableStreaming, int $attemptEpoch): SwarmStep
    {
        // Integrity first: retract a crashed prior attempt for this node even when
        // the kill-switch has paused emission, so the clean fold never shows an
        // orphaned partial. A no-op off the opt-in or on a first attempt.
        $this->nodeStream->voidPriorAttempt($state->context->runId, $nodeId, $attemptEpoch, $durableStreaming);

        $sink = $this->durableNodeSink($state, $nodeId, $durableStreaming, $attemptEpoch);

        // Kill-switch paused emission (or never opted in): run blocking. The node is
        // still sealed at checkpoint (integrity-gated), fencing its empty window.
        if ($sink === null) {
            return $this->executeAgent(
                state: $state,
                agent: $agent,
                input: $input,
                index: $index,
                metadata: $metadata,
                storeContext: false,
                storeArtifacts: false,
            );
        }

        if (hrtime(true) >= $state->deadlineMonotonic) {
            throw new SwarmTimeoutException('The swarm exceeded its configured timeout while running hierarchically.');
        }

        // A structured-output worker cannot be streamed (#321) — fail loud before
        // recording a started step or opening the node bracket below. (The blocking
        // prompt() worker path is unaffected: structured output is valid there.)
        StructuredOutputStreamingException::guard($agent, "step:{$index}");

        $this->stepsRecorder->started($state, $index, $agent::class, $input);

        // Open the node bracket before any event tagged with its id (#284 causal
        // completeness), then fold every provider event through the shared mapper
        // and stamp it via the sink — never a forked vendor→swarm fold (#310). The
        // event uuid is a fresh per-attempt id (never the node id) so a void-edge
        // can address exactly this attempt's open event on resume; the sink stamps
        // the `node_id` tag the fold groups by.
        $sink(new SwarmNodeOpened(
            id: SwarmStreamEvent::newId(),
            runId: $state->context->runId,
            parentNodeId: $parentNodeId,
            role: $this->nodeRoleFor($metadata),
            rationale: null,
            timestamp: SwarmStreamEvent::timestamp(),
        ));

        $accumulator = new StreamStepAccumulator($this->snapshots->snapshot(
            $state->context->runId,
            $index,
            $this->view->present($state->swarm, $state->context, $agent),
        ));

        $startedAt = MonotonicTime::now();
        ActiveRunContext::enter($state->context->runId, $state->swarm::class, $state->context);

        $nativeStreamFailure = null;
        try {
            $prefix = $state->topology === Topology::StaticHierarchical ? 'static:' : 'generated:';
            $invocation = $state->context->nativeInvocation($prefix.$nodeId, $input, $state->nativeSettingsAttempt);
            $stream = NativeAgentInvoker::stream($agent, $invocation, $state->context->runId);
            foreach ($stream as $event) {
                $swarmEvent = $this->mapper->map($event, $state, $index, $agent, $accumulator);

                if ($swarmEvent !== null) {
                    $sink($swarmEvent);
                }
            }
            $stream->then(fn ($response) => $this->mapper->complete($response, $state, $index, $agent, $accumulator));
        } catch (Throwable $exception) {
            $nativeStreamFailure = $exception;
            throw $exception;
        } finally {
            try {
                // Attempt to append tool calls left without a result on normal
                // completion or exception unwinding. Hard process termination can
                // bypass finally, and snapshot persistence can fail.
                foreach ($accumulator->pendingToolCalls as $unpairedCall) {
                    $accumulator->snapshot = $this->snapshots->appendToolCall(
                        $accumulator->snapshot,
                        SnapshotToolCallNormalizer::entry($unpairedCall),
                    );
                }
            } finally {
                ActiveRunContext::exit($state->context->runId);
                NativeOutcomeValidator::rethrowIfUnsupported($nativeStreamFailure);
            }
        }

        $this->guardrails->validateStep(
            $state->swarm,
            GuardrailStepContext::fromState($state, $index, $agent::class, $input, $accumulator->output, $metadata),
            $state->context,
        );

        $step = $this->stepsRecorder->completed(
            state: $state,
            index: $index,
            agentClass: $agent::class,
            input: $input,
            output: $accumulator->output,
            citationEvidence: is_string($metadata['node_id'] ?? null) ? $accumulator->citationEvidence->withNodeId($metadata['node_id']) : $accumulator->citationEvidence,
            usage: $accumulator->stepUsage,
            durationMs: MonotonicTime::elapsedMilliseconds($startedAt),
            metadata: $metadata,
            storeContext: false,
            storeArtifacts: false,
            nativeResult: $accumulator->nativeResult,
        );

        // Close the node bracket once the step has fully completed — every event
        // tagged with this node id precedes it (#284). Durable bracket events use
        // newId() for per-emission event_uuid uniqueness across re-execution
        // attempts; structural identity is the separately-stamped node_id +
        // attempt_epoch. Reusing $nodeId as the id would collide across attempts —
        // the void-edge addresses one event_uuid and the fold indexes annotations
        // by it, so a duplicate would corrupt both retraction and supersession.
        $stepOutput = (string) ($step->artifacts[0]->content ?? $accumulator->output);
        $sink(new SwarmNodeClosed(
            id: SwarmStreamEvent::newId(),
            runId: $state->context->runId,
            result: $this->capture->applyOutput($stepOutput, $state->context),
            timestamp: SwarmStreamEvent::timestamp(),
        ));
        // NodeClosed is never held, so this finds nothing to write today; it keeps
        // the write-before-seal order if that ever changes.
        $sink->flush();

        return $step;
    }

    /**
     * Build the per-attempt durable causal-log sink for a node, or null when the
     * run did not opt in OR the operator kill-switch has paused emission. The
     * returned sink stamps each event with the node id + attempt epoch and
     * appends it (#298 F4 — per-attempt identity lives on the sink, never on a
     * runner field, so two concurrent runs in one Octane worker never share a
     * stamp). The caller flushes it once the node's step has succeeded.
     */
    protected function durableNodeSink(SwarmExecutionState $state, string $nodeId, bool $durableStreaming, int $attemptEpoch): ?DurableNodeStreamSink
    {
        if (! $this->nodeStream->streamingActive($durableStreaming)) {
            return null;
        }

        return $this->nodeStream->sinkFor($state->context->runId, $nodeId, $attemptEpoch);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    protected function nodeRoleFor(array $metadata): string
    {
        return is_string($metadata['node_role'] ?? null) ? $metadata['node_role'] : 'worker';
    }

    /**
     * The structural parent a streamed durable worker node opens under (#284).
     * Dynamic hierarchical runs route every worker beneath the coordinator that
     * planned them, so the parent is the reserved __coordinator__ id;
     * {@see StaticHierarchicalRunner} overrides this to null because a static plan
     * has no coordinator step.
     */
    protected function durableWorkerParentNodeId(): ?string
    {
        return self::COORDINATOR_NODE_ID;
    }
}
