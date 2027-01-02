<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Runners;

use BuiltByBerry\LaravelSwarm\Audit\RunAuditEmitter;
use BuiltByBerry\LaravelSwarm\Contracts\ActorResolver;
use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ClaimsQueuedRunExecution;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\HaltsSwarmExecution;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Contracts\StreamEventStore;
use BuiltByBerry\LaravelSwarm\Contracts\Swarm;
use BuiltByBerry\LaravelSwarm\Contracts\SwarmMemory;
use BuiltByBerry\LaravelSwarm\Enums\CoordinationProfile;
use BuiltByBerry\LaravelSwarm\Enums\ExecutionMode;
use BuiltByBerry\LaravelSwarm\Enums\Topology;
use BuiltByBerry\LaravelSwarm\Events\SwarmCompleted;
use BuiltByBerry\LaravelSwarm\Events\SwarmFailed;
use BuiltByBerry\LaravelSwarm\Events\SwarmStarted;
use BuiltByBerry\LaravelSwarm\Exceptions\DurableRunIdInUseException;
use BuiltByBerry\LaravelSwarm\Exceptions\GuardrailViolation;
use BuiltByBerry\LaravelSwarm\Exceptions\LostDurableLeaseException;
use BuiltByBerry\LaravelSwarm\Exceptions\LostSwarmLeaseException;
use BuiltByBerry\LaravelSwarm\Exceptions\MissingActorException;
use BuiltByBerry\LaravelSwarm\Exceptions\MissingQueueLeaseSchemaException;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceNativeAgentSettingsDurableSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceNativeInputDurableSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\BroadcastNativeAgentSettingsSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\BroadcastNativeInputSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\BroadcastSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\InvokeNativeAgentSettingsSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\InvokeNativeInputSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\InvokeSwarm;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Responses\DurableSwarmResponse;
use BuiltByBerry\LaravelSwarm\Responses\QueuedSwarmResponse;
use BuiltByBerry\LaravelSwarm\Responses\StreamableSwarmResponse;
use BuiltByBerry\LaravelSwarm\Responses\SwarmResponse;
use BuiltByBerry\LaravelSwarm\Streaming\Events\SwarmStreamEvent;
use BuiltByBerry\LaravelSwarm\Support\AdHocHierarchicalSwarm;
use BuiltByBerry\LaravelSwarm\Support\AdHocParallelSwarm;
use BuiltByBerry\LaravelSwarm\Support\AdHocSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Support\AdHocSwarm;
use BuiltByBerry\LaravelSwarm\Support\MonotonicTime;
use BuiltByBerry\LaravelSwarm\Support\NativeAgentInvoker;
use BuiltByBerry\LaravelSwarm\Support\NativeInputManager;
use BuiltByBerry\LaravelSwarm\Support\NativeInputManifest;
use BuiltByBerry\LaravelSwarm\Support\PendingAgentRun;
use BuiltByBerry\LaravelSwarm\Support\PendingSwarmRun;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Support\SafeReporting;
use BuiltByBerry\LaravelSwarm\Support\SwarmCapture;
use BuiltByBerry\LaravelSwarm\Support\SwarmExecutionState;
use BuiltByBerry\LaravelSwarm\Support\SwarmPayloadLimits;
use Illuminate\Broadcasting\Channel;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Bus\PendingDispatch;
use Laravel\Ai\Attributes\WithoutBroadcasting;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\AgentInput;
use Laravel\Ai\Messages\UserMessage;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Orchestrates a swarm run from public entry point through topology dispatch to terminal persistence.
 *
 * SwarmRunner is intentionally a flow-control class. Dispatch-time validation,
 * lease lifecycle, and run-level audit emission are delegated to focused
 * collaborators (DispatchValidator, LeaseManager, RunAuditEmitter) so the
 * orchestrator can stay readable.
 *
 * @phpstan-import-type SwarmTaskInput from \BuiltByBerry\LaravelSwarm\Support\PhpStanTypeAliases
 * @phpstan-import-type SwarmBroadcastChannels from \BuiltByBerry\LaravelSwarm\Support\PhpStanTypeAliases
 *
 * @internal
 */
class SwarmRunner
{
    use SafeReporting;

    public function __construct(
        protected ConfigRepository $config,
        protected ContextStore $contextStore,
        protected ArtifactRepository $artifactRepository,
        protected RunHistoryStore $historyStore,
        protected StreamEventStore $streamEvents,
        protected DurableRunStore $durableRuns,
        protected Dispatcher $events,
        protected SequentialRunner $sequential,
        protected SequentialStreamRunner $sequentialStream,
        protected ParallelRunner $parallel,
        protected ParallelStreamRunner $parallelStream,
        protected HierarchicalRunner $hierarchical,
        protected StaticHierarchicalRunner $staticHierarchical,
        protected StaticHierarchicalStreamRunner $staticHierarchicalStream,
        protected HierarchicalStreamRunner $hierarchicalStream,
        protected DurableSwarmManager $durable,
        protected SwarmCapture $capture,
        protected SwarmPayloadLimits $limits,
        protected SwarmAttributeResolver $resolver,
        protected QueuedHierarchicalCoordinator $queuedHierarchicalCoordinator,
        protected SwarmGuardrailRunner $guardrails,
        protected ActorResolver $actorResolver,
        protected RunAuditEmitter $auditEmitter,
        protected DispatchValidator $validator,
        protected LeaseManager $leases,
        protected NativeInputManager $nativeInputs,
        protected LoggerInterface $logger,
    ) {}

    /**
     * Resolve the shared Swarm memory facade.
     *
     * Equivalent to `app(SwarmMemory::class)`; exposed here so the existing
     * `Swarm::memory()` helper (via the facade `@mixin`) works consistently
     * with the rest of the runtime accessor surface.
     */
    public function memory(): SwarmMemory
    {
        return Container::getInstance()->make(SwarmMemory::class);
    }

    /**
     * Begin a governed run for a single agent without authoring a Swarm class.
     *
     * Returns a fluent {@see PendingAgentRun}: `Swarm::agent($agent)->prompt($task)`
     * wraps the lone agent in a one-element {@see AdHocSwarm}
     * and dispatches it through this same runner, so it inherits audit,
     * guardrails, capture, telemetry and encrypt-at-rest identically to a
     * multi-agent swarm — across the in-process execution modes
     * (prompt/stream/broadcast). A swarm of one is still a swarm; there is no
     * second, ungoverned path. For queued or durable execution, author a
     * one-agent Swarm class.
     */
    public function agent(Agent $agent): PendingAgentRun
    {
        return new PendingAgentRun($agent);
    }

    /**
     * Begin a governed sequential run for the given agents without authoring a
     * Swarm class. Each agent's output feeds the next.
     *
     * @param  array<int, Agent>  $agents
     */
    public function sequential(array $agents): PendingSwarmRun
    {
        return new PendingSwarmRun(AdHocSequentialSwarm::class, array_values($agents));
    }

    /**
     * Begin a governed parallel run for the given agents without authoring a
     * Swarm class. Every agent runs against the same task.
     *
     * @param  array<int, Agent>  $agents
     */
    public function parallel(array $agents): PendingSwarmRun
    {
        return new PendingSwarmRun(AdHocParallelSwarm::class, array_values($agents));
    }

    /**
     * Begin a governed hierarchical run without authoring a Swarm class: the
     * coordinator decides the route plan over the given worker agents.
     *
     * @param  array<int, Agent>  $workers
     */
    public function hierarchical(Agent $coordinator, array $workers = []): PendingSwarmRun
    {
        return new PendingSwarmRun(AdHocHierarchicalSwarm::class, [$coordinator, ...array_values($workers)]);
    }

    /**
     * @param  SwarmTaskInput  $task
     */
    public function run(Swarm $swarm, string|array|RunContext|AgentInput|UserMessage $task): SwarmResponse
    {
        return $this->runWithExecutionMode($swarm, $task, ExecutionMode::Run);
    }

    /**
     * @param  SwarmTaskInput  $task
     */
    public function runQueued(Swarm $swarm, string|array|RunContext|AgentInput|UserMessage $task): ?SwarmResponse
    {
        return $this->runWithExecutionMode($swarm, $task, ExecutionMode::Queue);
    }

    /**
     * @param  SwarmTaskInput  $task
     */
    protected function runWithExecutionMode(Swarm $swarm, string|array|RunContext|AgentInput|UserMessage $task, ExecutionMode $executionMode): ?SwarmResponse
    {
        $this->refuseDurableRunId($task);
        $this->guardrails->ensureGuardrailsDeclared($swarm);
        $startedAt = MonotonicTime::now();
        $topology = $this->resolver->resolveTopology($swarm);
        $this->validator->ensureSwarmHasAgents($swarm);
        $timeoutSeconds = $this->resolver->resolveTimeoutSeconds($swarm);
        $maxAgentExecutions = $this->resolver->resolveMaxAgentExecutions($swarm);
        $contextTtl = (int) $this->config->get('swarm.context.ttl', 3600);
        $queueLeaseSeconds = $executionMode === ExecutionMode::Queue
            ? $this->leases->resolveQueueLeaseSeconds($timeoutSeconds)
            : null;
        $context = RunContext::fromTask($task);
        $this->validator->checkInputPayload($task, $context, $executionMode);
        $this->validator->ensureActiveContextCompatible($executionMode);
        $context->mergeMetadata([
            'swarm_class' => $swarm::class,
            'topology' => $topology->value,
        ]);
        $this->resolveActor($context);

        $queueHierarchicalCoord = null;

        if ($executionMode === ExecutionMode::Queue && $topology === Topology::Hierarchical) {
            $queueHierarchicalCoord = $this->resolver->resolveQueueHierarchicalParallelCoordination($swarm);

            if ($queueHierarchicalCoord === 'multi_worker') {
                $this->validator->ensureDatabaseDurableInfrastructure($swarm);
                $context->mergeMetadata([
                    'durable_parallel_failure_policy' => $this->resolver->resolveDurableParallelFailurePolicy($swarm)->value,
                ]);
            }
        }

        $state = new SwarmExecutionState(
            swarm: $swarm,
            topology: $topology,
            executionMode: $executionMode,
            deadlineMonotonic: hrtime(true) + ($timeoutSeconds * 1_000_000_000),
            maxAgentExecutions: $maxAgentExecutions,
            ttlSeconds: $contextTtl,
            leaseSeconds: $queueLeaseSeconds,
            executionToken: null,
            verifyOwnership: null,
            context: $context,
            contextStore: $this->contextStore,
            artifactRepository: $this->artifactRepository,
            historyStore: $this->historyStore,
            events: $this->events,
            queueHierarchicalParallelCoordination: $queueHierarchicalCoord,
        );

        $historyStarted = false;

        try {
            $this->nativeInputs->admit($context, $topology, $executionMode);
            $this->assertNativeRecipientsExist($swarm, $topology, $context);
            $this->guardrails->validateInput($swarm, $context);

            if ($executionMode === ExecutionMode::Queue && $this->historyStore instanceof ClaimsQueuedRunExecution) {
                $acquisition = $this->historyStore->acquireQueuedRun(
                    $context->runId,
                    $swarm::class,
                    $topology->value,
                    $this->capture->context($context),
                    $context->metadata,
                    $contextTtl,
                    $queueLeaseSeconds ?? $timeoutSeconds,
                );

                if (! $acquisition->acquired()) {
                    return null;
                }

                $historyStarted = true;

                $state = new SwarmExecutionState(
                    swarm: $swarm,
                    topology: $topology,
                    executionMode: $executionMode,
                    deadlineMonotonic: hrtime(true) + ($timeoutSeconds * 1_000_000_000),
                    maxAgentExecutions: $maxAgentExecutions,
                    ttlSeconds: $contextTtl,
                    leaseSeconds: $queueLeaseSeconds,
                    executionToken: $acquisition->executionToken,
                    verifyOwnership: null,
                    context: $context,
                    contextStore: $this->contextStore,
                    artifactRepository: $this->artifactRepository,
                    historyStore: $this->historyStore,
                    events: $this->events,
                    queueHierarchicalParallelCoordination: $queueHierarchicalCoord,
                );
            } else {
                $this->historyStore->start($context->runId, $swarm::class, $topology->value, $this->capture->context($context), $context->metadata, $contextTtl);
                $historyStarted = true;
            }

            $this->contextStore->put($this->capture->activeContext($context), $contextTtl);
            $this->events->dispatch(new SwarmStarted(
                runId: $context->runId,
                swarmClass: $swarm::class,
                topology: $topology->value,
                input: $this->capture->applyInput($context->input, $context),
                metadata: $context->metadata,
                executionMode: $executionMode->value,
            ));
            $this->auditEmitter->emitRunStarted($context, $swarm::class, $topology, $executionMode);

            $this->validator->ensureAgentsWithinStepLimit($swarm);

            $response = match ($topology) {
                Topology::Sequential => $this->sequential->run($state),
                Topology::Parallel => $this->parallel->run($state),
                Topology::Hierarchical => ($executionMode === ExecutionMode::Queue && $queueHierarchicalCoord === 'multi_worker')
                    ? $this->queuedHierarchicalCoordinator->runInvokeSegment($state)
                    : $this->hierarchical->run($state),
                Topology::StaticHierarchical => $this->staticHierarchical->run($state),
            };

            if ($response === null) {
                return null;
            }

            return $this->finalizeSuccessfulSwarmExecution($state, $swarm, $topology, $executionMode, $response, $startedAt, $contextTtl);
        } catch (MissingQueueLeaseSchemaException $e) {
            if (! $historyStarted) {
                $this->nativeInputs->abandon($context);
            }
            throw $e;
        } catch (LostSwarmLeaseException $lost) {
            $this->logLostLease($context->runId, $swarm::class, $lost);

            return null;
        } catch (Throwable $exception) {
            if (! $historyStarted) {
                $this->nativeInputs->abandon($context);
            }
            try {
                if ($exception instanceof GuardrailViolation) {
                    $context->mergeMetadata($exception->safeContextMetadata());
                }

                try {
                    if ($historyStarted) {
                        $this->historyStore->fail($context->runId, $exception, $contextTtl, $state->executionToken, $state->leaseSeconds);
                    } else {
                        $this->historyStore->recordPreflightFailure(
                            $context->runId,
                            $swarm::class,
                            $topology->value,
                            $context,
                            $context->metadata,
                            $exception,
                            $contextTtl,
                        );
                    }
                } catch (LostSwarmLeaseException $lost) {
                    $this->logLostLease($context->runId, $swarm::class, $lost, $exception);

                    return null;
                }

                $this->contextStore->put($this->capture->terminalContext($context), $contextTtl);

                $this->events->dispatch(new SwarmFailed(
                    runId: $context->runId,
                    swarmClass: $swarm::class,
                    topology: $topology->value,
                    exception: $this->capture->failureException($exception),
                    durationMs: MonotonicTime::elapsedMilliseconds($startedAt),
                    metadata: $context->metadata,
                    executionMode: $executionMode->value,
                    exceptionClass: $exception::class,
                ));

                // Skip the run.failed audit emit when the cause was an audit halt —
                // re-emitting through the same dispatcher would just halt again and
                // mask the original sink failure with a duplicate halt exception.
                if (! $exception instanceof HaltsSwarmExecution) {
                    $this->auditEmitter->emitRunFailed(
                        $context,
                        $swarm::class,
                        $topology,
                        $executionMode,
                        $exception,
                        MonotonicTime::elapsedMilliseconds($startedAt),
                    );
                }

                throw $exception;
            } finally {
                NativeOutcomeValidator::rethrowIfUnsupported($exception);
            }
        }
    }

    /**
     * @param  SwarmTaskInput  $task
     */
    public function stream(Swarm $swarm, string|array|RunContext|AgentInput|UserMessage $task): StreamableSwarmResponse
    {
        $this->refuseDurableRunId($task);
        $this->guardrails->ensureGuardrailsDeclared($swarm);
        $this->validator->ensureStreamableTopology($swarm);
        $topology = $this->resolver->resolveTopology($swarm);
        $context = RunContext::fromTask($task);
        $this->resolveActor($context);
        try {
            $this->nativeInputs->admit($context, $topology, ExecutionMode::Stream);
            $this->assertNativeRecipientsExist($swarm, $topology, $context);

            return match ($topology) {
                Topology::StaticHierarchical => $this->staticHierarchicalStream->stream($swarm, $context),
                Topology::Hierarchical => $this->hierarchicalStream->stream($swarm, $context),
                Topology::Parallel => $this->parallelStream->stream($swarm, $context),
                default => $this->sequentialStream->stream($swarm, $context),
            };
        } catch (Throwable $exception) {
            $this->nativeInputs->abandon($context);

            throw $exception;
        }
    }

    /**
     * @param  SwarmTaskInput  $task
     * @param  SwarmBroadcastChannels  $channels
     */
    public function broadcast(Swarm $swarm, string|array|RunContext|AgentInput|UserMessage $task, Channel|array $channels, bool $now = false): StreamableSwarmResponse
    {
        // Honor a swarm's #[WithoutBroadcasting(...)] declaration: excluded
        // stream-event types still flow through the returned stream (so replay
        // and terminal persistence are unaffected) but are never broadcast.
        $this->refuseDurableRunId($task);
        $this->guardrails->ensureGuardrailsDeclared($swarm);
        $withoutBroadcasting = WithoutBroadcasting::eventsFor($swarm);

        return $this->stream($swarm, $task)
            ->each(function (SwarmStreamEvent $event) use ($channels, $now, $withoutBroadcasting): void {
                if (WithoutBroadcasting::excludes($withoutBroadcasting, $event)) {
                    return;
                }

                $event->{$now ? 'broadcastNow' : 'broadcast'}($channels);
            });
    }

    /**
     * @param  SwarmTaskInput  $task
     */
    public function queue(Swarm $swarm, string|array|RunContext|AgentInput|UserMessage $task): QueuedSwarmResponse
    {
        $this->refuseDurableRunId($task);
        $this->guardrails->ensureGuardrailsDeclared($swarm);
        $this->validator->validateForDispatch($swarm);
        $this->validator->ensureQueueable($swarm);
        $this->validator->ensureContainerResolvable($swarm);
        $this->validator->ensureQueuePayloadEncryptable($swarm);

        $context = RunContext::fromTask($task);
        $topology = $this->resolver->resolveTopology($swarm);
        $this->validator->checkInputPayload($task, $context, ExecutionMode::Queue);
        $this->validator->ensureActiveContextCompatible(ExecutionMode::Queue);
        $this->resolveActor($context);
        try {
            $this->nativeInputs->admit($context, $topology, ExecutionMode::Queue);
            $this->assertNativeRecipientsExist($swarm, $topology, $context);
            $this->guardrails->validateInput($swarm, $context);
            $job = match ($context->nativeInput()?->formatVersion()) {
                NativeInputManifest::SETTINGS_VERSION => new InvokeNativeAgentSettingsSwarm($swarm::class, $context->toQueuePayload()),
                NativeInputManifest::VERSION => new InvokeNativeInputSwarm($swarm::class, $context->toQueuePayload()),
                default => new InvokeSwarm($swarm::class, $context->toQueuePayload()),
            };
        } catch (Throwable $exception) {
            if ($exception instanceof GuardrailViolation) {
                $this->recordDispatchPreflightFailure($swarm, $context, ExecutionMode::Queue, $exception);
            }
            $this->nativeInputs->abandon($context);

            throw $exception;
        }
        $pendingDispatch = new PendingDispatch($job);

        if ($job instanceof InvokeNativeInputSwarm || $job instanceof InvokeNativeAgentSettingsSwarm) {
            $pendingDispatch->afterCommit();
        }

        if ($connection = $this->config->get('swarm.queue.connection')) {
            $pendingDispatch->onConnection($connection);
        }

        if ($name = $this->config->get('swarm.queue.name')) {
            $pendingDispatch->onQueue($name);
        }

        return new QueuedSwarmResponse($pendingDispatch, $context->runId);
    }

    /**
     * @param  SwarmTaskInput  $task
     * @param  SwarmBroadcastChannels  $channels
     */
    public function broadcastOnQueue(Swarm $swarm, string|array|RunContext|AgentInput|UserMessage $task, Channel|array $channels): QueuedSwarmResponse
    {
        $this->refuseDurableRunId($task);
        $this->guardrails->ensureGuardrailsDeclared($swarm);
        $this->validator->ensureStreamableTopology($swarm);
        $this->validator->validateForDispatch($swarm);
        $this->validator->ensureQueueable($swarm);
        $this->validator->ensureContainerResolvable($swarm);
        $this->validator->ensureQueuePayloadEncryptable($swarm);

        $context = RunContext::fromTask($task);
        $topology = $this->resolver->resolveTopology($swarm);
        $this->validator->checkInputPayload($task, $context, ExecutionMode::Queue);
        $this->validator->ensureActiveContextCompatible(ExecutionMode::Queue);
        $this->resolveActor($context);
        try {
            $this->nativeInputs->admit($context, $topology, ExecutionMode::Queue);
            $this->assertNativeRecipientsExist($swarm, $topology, $context);
            $this->guardrails->validateInput($swarm, $context);
            $job = match ($context->nativeInput()?->formatVersion()) {
                NativeInputManifest::SETTINGS_VERSION => new BroadcastNativeAgentSettingsSwarm($swarm::class, $context->toQueuePayload(), $channels),
                NativeInputManifest::VERSION => new BroadcastNativeInputSwarm($swarm::class, $context->toQueuePayload(), $channels),
                default => new BroadcastSwarm($swarm::class, $context->toQueuePayload(), $channels),
            };
        } catch (Throwable $exception) {
            if ($exception instanceof GuardrailViolation) {
                $this->recordDispatchPreflightFailure($swarm, $context, ExecutionMode::Queue, $exception);
            }
            $this->nativeInputs->abandon($context);

            throw $exception;
        }
        $pendingDispatch = new PendingDispatch($job);

        if ($job instanceof BroadcastNativeInputSwarm || $job instanceof BroadcastNativeAgentSettingsSwarm) {
            $pendingDispatch->afterCommit();
        }

        if ($connection = $this->config->get('swarm.queue.connection')) {
            $pendingDispatch->onConnection($connection);
        }

        if ($name = $this->config->get('swarm.queue.name')) {
            $pendingDispatch->onQueue($name);
        }

        return new QueuedSwarmResponse($pendingDispatch, $context->runId);
    }

    /**
     * @param  SwarmTaskInput  $task
     */
    public function dispatchDurable(Swarm $swarm, string|array|RunContext|AgentInput|UserMessage $task): DurableSwarmResponse
    {
        $this->guardrails->ensureGuardrailsDeclared($swarm);
        $this->validator->ensureSwarmHasAgents($swarm);
        $this->validator->ensureAgentsWithinStepLimit($swarm);
        $this->validator->ensureQueueable($swarm);
        $this->validator->ensureContainerResolvable($swarm);

        $topology = $this->resolver->resolveTopology($swarm);

        $this->validator->ensureDatabaseDurableInfrastructure($swarm);

        if ($topology === Topology::Parallel) {
            $this->parallel->ensureAgentsAreContainerResolvable($swarm);
        }

        if ($topology === Topology::Hierarchical) {
            $this->hierarchical->ensureUniqueWorkerClassesForSwarm($swarm);
        }

        if ($topology === Topology::StaticHierarchical) {
            $this->staticHierarchical->buildPlanForSwarm($swarm);
        }

        $timeoutSeconds = $this->resolver->resolveTimeoutSeconds($swarm);
        $maxAgentExecutions = $this->resolver->resolveMaxAgentExecutions($swarm);
        $totalSteps = in_array($topology, [Topology::Hierarchical, Topology::StaticHierarchical], true)
            ? $maxAgentExecutions
            : count(DispatchValidator::agentsWithinStepLimit($swarm, $swarm->agents(), $maxAgentExecutions));
        $context = RunContext::fromTask($task);
        $this->validator->checkInputPayload($task, $context, ExecutionMode::Durable);
        $this->validator->ensureActiveContextCompatible(ExecutionMode::Durable);
        $this->resolveActor($context);
        try {
            $this->nativeInputs->admit($context, $topology, ExecutionMode::Durable);
            $this->assertNativeRecipientsExist($swarm, $topology, $context);
            $this->guardrails->validateInput($swarm, $context);
            $start = $this->durable->start($swarm, $context, $topology, $timeoutSeconds, $totalSteps, $this->resolver->resolveDurableParallelFailurePolicy($swarm));
        } catch (Throwable $exception) {
            if ($exception instanceof GuardrailViolation) {
                $this->recordDispatchPreflightFailure($swarm, $context, ExecutionMode::Durable, $exception);
            }
            $this->nativeInputs->abandon($context);

            throw $exception;
        }

        $pendingDispatch = new PendingDispatch($start->job);
        if ($start->job instanceof AdvanceNativeInputDurableSwarm || $start->job instanceof AdvanceNativeAgentSettingsDurableSwarm) {
            $pendingDispatch->afterCommit();
        }

        return new DurableSwarmResponse($pendingDispatch, $this->durable, $start->runId);
    }

    /**
     * Refuse to start a non-durable run under the run ID of an existing durable run,
     * before anything runs or is written. Only a caller-supplied RunContext can carry
     * an existing run ID: every other task form starts under a fresh one.
     *
     * @param  SwarmTaskInput  $task
     */
    public function refuseDurableRunId(string|array|RunContext|AgentInput|UserMessage $task): void
    {
        if ($task instanceof RunContext && $this->ownedByDurableRun($task->runId)) {
            throw DurableRunIdInUseException::forRunId($task->runId);
        }
    }

    /**
     * Whether a durable run owns this run ID. Asked only when this process keeps a
     * database record a run could overwrite: history, context, or callbacks (which
     * follow the global persistence driver). A process that keeps everything in the
     * cache writes nothing a durable run owns, and makes no query.
     */
    protected function ownedByDurableRun(string $runId): bool
    {
        if (! $this->durableRuns instanceof DatabaseDurableRunStore || ! $this->writesDatabaseRunRecords()) {
            return false;
        }

        return $this->durableRuns->isDurableRun($runId);
    }

    protected function writesDatabaseRunRecords(): bool
    {
        $global = $this->config->get('swarm.persistence.driver', 'cache');

        if ($global === 'database') {
            return true;
        }

        foreach (['history', 'context'] as $store) {
            $driver = $this->config->get("swarm.{$store}.driver");

            if ((blank($driver) ? $global : $driver) === 'database') {
                return true;
            }
        }

        return false;
    }

    protected function assertNativeRecipientsExist(Swarm $swarm, Topology $topology, RunContext $context): void
    {
        if ($topology === Topology::Hierarchical) {
            $coordinator = $swarm->agents()[0] ?? null;
            $recipient = $context->nativeRecipient('generated:coordinator');
            if ($coordinator instanceof Agent && $recipient !== null) {
                NativeAgentInvoker::assertCompatible($coordinator, $recipient);
            }

            return;
        }

        if ($topology === Topology::StaticHierarchical) {
            $this->staticHierarchical->assertNativeSettingsCompatible($swarm, $context);

            return;
        }

        if (! in_array($topology, [Topology::Sequential, Topology::Parallel], true)) {
            return;
        }

        $slotCount = count($swarm->agents());
        $context->assertNativeSlotRecipients($topology->value.':', $slotCount);

        foreach (array_slice($swarm->agents(), 0, $slotCount) as $index => $agent) {
            $recipient = $context->nativeRecipient($topology->value.":{$index}");
            if ($recipient !== null) {
                NativeAgentInvoker::assertCompatible($agent, $recipient);
            }
        }
    }

    /**
     * Persist a preflight failure row, dispatch SwarmFailed, and emit audit for dispatch-time guardrail blocks
     * (queue, broadcastOnQueue, dispatchDurable). These paths never reach runWithExecutionMode, so the
     * normal failure handler in that method cannot run.
     */
    protected function recordDispatchPreflightFailure(Swarm $swarm, RunContext $context, ExecutionMode $executionMode, GuardrailViolation $violation): void
    {
        $topology = $this->resolver->resolveTopology($swarm);
        $contextTtl = (int) $this->config->get('swarm.context.ttl', 3600);
        $context->mergeMetadata($violation->safeContextMetadata());

        // A durable dispatch rejected under a durable run's own ID leaves that run's
        // history alone; the event and the audit still report the rejected attempt.
        if (! ($executionMode === ExecutionMode::Durable && $this->ownedByDurableRun($context->runId))) {
            $this->historyStore->recordPreflightFailure(
                $context->runId,
                $swarm::class,
                $topology->value,
                $context,
                $context->metadata,
                $violation,
                $contextTtl,
            );
        }

        $this->events->dispatch(new SwarmFailed(
            runId: $context->runId,
            swarmClass: $swarm::class,
            topology: $topology->value,
            exception: $this->capture->failureException($violation),
            durationMs: 0,
            metadata: $context->metadata,
            executionMode: $executionMode->value,
            exceptionClass: $violation::class,
        ));

        $this->auditEmitter->emitRunFailed($context, $swarm::class, $topology, $executionMode, $violation, 0);
    }

    protected function normalizeCompletionResponse(SwarmResponse $response, RunContext $context, string $topology): SwarmResponse
    {
        return new SwarmResponse(
            output: $response->output,
            steps: $response->steps,
            citationEvidence: $response->citationEvidence,
            usage: $response->usage,
            context: $context,
            artifacts: $response->artifacts,
            metadata: array_merge(
                $context->metadata,
                $response->metadata,
                [
                    'run_id' => $context->runId,
                    'topology' => $topology,
                ],
            ),
        );
    }

    /**
     * Resolve the actor for this run when none is bound via RunContext::withActor.
     *
     * Honors a pre-bound actor untouched. Otherwise calls ActorResolver::resolve()
     * and stores the result under metadata.actor. When swarm.audit.actor.required
     * is true and resolution yields no actor, throws MissingActorException.
     */
    protected function resolveActor(RunContext $context): void
    {
        $existing = $context->metadata['actor'] ?? null;

        if (is_array($existing) && $existing !== []) {
            return;
        }

        $resolved = $this->actorResolver->resolve();

        if ($resolved !== null) {
            $context->mergeMetadata(['actor' => $resolved->toArray()]);

            return;
        }

        if ((bool) $this->config->get('swarm.audit.actor.required', false)) {
            throw new MissingActorException(
                'No actor could be resolved for this swarm run. Bind one via $context->withActor(...) before dispatch, set Context::add(\'swarm:actor\', ...) inside a request boundary, or set swarm.audit.actor.required=false to allow anonymous runs.'
            );
        }
    }

    public function resumeQueuedHierarchicalAfterJoin(string $runId): ?SwarmResponse
    {
        $startedAt = MonotonicTime::now();
        $durableRun = $this->durableRuns->find($runId);

        if ($durableRun === null || (($durableRun['coordination_profile'] ?? '') !== CoordinationProfile::QueueHierarchicalParallel->value)) {
            return null;
        }

        if (! $this->historyStore instanceof ClaimsQueuedRunExecution) {
            return null;
        }

        $swarm = Container::getInstance()->make($durableRun['swarm_class']);

        if (! $swarm instanceof Swarm) {
            throw new SwarmException("Unable to resolve queued hierarchical swarm [{$durableRun['swarm_class']}] from the container.");
        }

        if ($this->contextStore->find($runId) === null) {
            throw new SwarmException("Swarm run [{$runId}] is missing persisted context.");
        }

        $topology = Topology::Hierarchical;
        $timeoutSeconds = $this->resolver->resolveTimeoutSeconds($swarm);
        $maxAgentExecutions = $this->resolver->resolveMaxAgentExecutions($swarm);
        $contextTtl = (int) $this->config->get('swarm.context.ttl', 3600);
        $queueLeaseSeconds = $this->leases->resolveQueueLeaseSeconds($timeoutSeconds);

        // The lease is taken only while the run is released to its join, or while its first
        // fan-out was never saved and the durable lease taken for it is past; a stray or
        // duplicate delivery is acknowledged here as a no-op.
        $acquisition = $this->historyStore->acquireQueuedRunContinuationLease($runId, $contextTtl, $queueLeaseSeconds);

        if (! $acquisition->acquired()) {
            return null;
        }

        [$durableRun, $context] = $this->readQueuedHierarchicalContinuation($runId);

        // At index 0 the first fan-out was never saved, and the workers before it are run
        // again (#756). The claim decided that from the row it locked. This read is an
        // ordinary one, and inside an application's older MySQL snapshot it can still show
        // index 0 after the group was saved and joined: then no worker is called.
        $replaysFirstFanOut = (int) $durableRun['next_step_index'] === 0;

        if ($replaysFirstFanOut !== $acquisition->replaysFirstFanOut) {
            throw new SwarmException("Swarm run [{$runId}] was read at step index [{$durableRun['next_step_index']}], which is not the state its continuation lease was taken in.");
        }

        // The replay writes under the lease only: its context is published by the fan-out, and
        // ownership is checked again before each worker call, since a cancel can land there.
        $assertOwned = null;

        if ($replaysFirstFanOut) {
            $history = $this->historyStore;

            if (! $history instanceof DatabaseRunHistoryStore) {
                throw new SwarmException("Swarm run [{$runId}] can only replay its first parallel group on the bundled database run history store.");
            }

            $token = (string) $acquisition->executionToken;
            $assertOwned = static fn () => $history->assertQueuedLeaseHeld($runId, $token, $queueLeaseSeconds);
        }

        // The join applies the durable parallel failure policy before anything runs past
        // it, as the step-durable join does. A join that must fail is failed through the
        // durable terminal path, and the job returns normally: a policy failure is final,
        // not something a retry could change.
        try {
            if ($this->durable->failQueueHierarchicalJoinIfPolicyFails($runId, $context)) {
                return null;
            }
        } catch (LostSwarmLeaseException|LostDurableLeaseException $lost) {
            $this->logLostLease($runId, $swarm::class, $lost);

            return null;
        }

        $state = new SwarmExecutionState(
            swarm: $swarm,
            topology: $topology,
            executionMode: ExecutionMode::Queue,
            deadlineMonotonic: hrtime(true) + ($timeoutSeconds * 1_000_000_000),
            maxAgentExecutions: $maxAgentExecutions,
            ttlSeconds: $contextTtl,
            leaseSeconds: $queueLeaseSeconds,
            executionToken: $acquisition->executionToken,
            verifyOwnership: $assertOwned,
            context: $context,
            contextStore: $this->contextStore,
            artifactRepository: $this->artifactRepository,
            historyStore: $this->historyStore,
            events: $this->events,
            queueHierarchicalParallelCoordination: 'multi_worker',
            persistContext: $replaysFirstFanOut ? static fn (RunContext $context): null => null : null,
            beforeInvocation: $assertOwned,
        );

        try {
            $outcome = $this->hierarchical->continueQueuedAfterParallelJoin($state, $durableRun);
        } catch (LostSwarmLeaseException $lost) {
            $this->logLostLease($runId, $swarm::class, $lost);

            return null;
        } catch (Throwable $exception) {
            try {
                $this->handleResumeFailure($state, $swarm, $topology, $context, $exception, $startedAt, $contextTtl, $runId);
            } finally {
                NativeOutcomeValidator::rethrowIfUnsupported($exception);
            }
            throw $exception;
        }

        if ($outcome instanceof QueueHierarchicalParallelBoundary) {
            // The boundary's branch fan-out is enqueued inside enter()'s DB transaction,
            // ordered after a token-guarded syncDurableState write. If this worker's
            // continuation lease was reclaimed (its token rotated), that guarded write
            // fails, the whole transaction rolls back — no branches dispatched — and we
            // bail here, mirroring the LostSwarmLeaseException handling above. This is the
            // F-D1 guarantee for the deferral path: a reclaim never double-dispatches.
            try {
                $this->durable->enterQueueHierarchicalParallelCoordination($state, $outcome);
            } catch (LostSwarmLeaseException $lost) {
                $this->logLostLease($runId, $swarm::class, $lost);
            } catch (Throwable $exception) {
                // An ordinary error in a first fan-out fails the run, as on its first attempt.
                // Left to recovery, one that always happens would call the workers before the
                // group again on every sweep. A fan-out that was saved let the lease go, so an
                // error after that records nothing here.
                if ($replaysFirstFanOut) {
                    $this->handleResumeFailure($state, $swarm, $topology, $context, $exception, $startedAt, $contextTtl, $runId);
                }

                throw $exception;
            }

            return null;
        }

        $this->durable->completeQueueHierarchicalCoordination($runId);

        try {
            return $this->finalizeSuccessfulSwarmExecution($state, $swarm, $topology, ExecutionMode::Queue, $outcome, $startedAt, $contextTtl);
        } catch (Throwable $exception) {
            if ($exception instanceof GuardrailViolation) {
                $context->mergeMetadata($exception->safeContextMetadata());
            }

            $this->handleResumeFailure($state, $swarm, $topology, $context, $exception, $startedAt, $contextTtl, $runId);
            throw $exception;
        }
    }

    /**
     * Read what a queued-hierarchical continuation runs from, once its lease is held.
     * What resumeQueuedHierarchicalAfterJoin() read before taking the lease may predate
     * the release the lease was taken for — an earlier boundary's cursor, a context from
     * before a signal published its outcome. A read that fails here is thrown, not
     * recorded as a run failure: the job's own retries find the lease still held and
     * do nothing, and once the lease and `swarm.durable.recovery.grace_seconds` have
     * passed a scheduled swarm:recover reclaims the continuation, as after a worker
     * that died holding it. That delay is the accepted cost of never failing a run on
     * a transient read. Recovery finds the run through its durable row, so a run
     * whose durable row is gone is not reclaimed and is left for an operator.
     *
     * @return array{0: array<string, mixed>, 1: RunContext}
     */
    protected function readQueuedHierarchicalContinuation(string $runId): array
    {
        $durableRun = $this->durableRuns->find($runId);
        $payload = $this->contextStore->find($runId);

        if ($durableRun === null || $payload === null) {
            throw new SwarmException("Swarm run [{$runId}] lost its durable record or persisted context after its continuation lease was taken.");
        }

        return [$durableRun, RunContext::fromPayload($payload)];
    }

    /**
     * Shared failure path for resumeQueuedHierarchicalAfterJoin — persist history failure,
     * write terminal context, fail the coordination row, and emit SwarmFailed + audit.
     *
     * Re-raise is the caller's responsibility so the original exception still surfaces.
     * A lost lease is logged here, and nothing else is written.
     */
    protected function handleResumeFailure(
        SwarmExecutionState $state,
        Swarm $swarm,
        Topology $topology,
        RunContext $context,
        Throwable $exception,
        float $startedAt,
        int $contextTtl,
        string $runId,
    ): void {
        try {
            $this->historyStore->fail($context->runId, $exception, $contextTtl, $state->executionToken, $state->leaseSeconds);
        } catch (LostSwarmLeaseException $lost) {
            $this->logLostLease($runId, $swarm::class, $lost, $exception);

            return;
        }

        $this->contextStore->put($this->capture->terminalContext($context), $contextTtl);
        $this->leases->failCoordinationRunIfQueueHierarchicalParallel($runId, $exception);

        $this->events->dispatch(new SwarmFailed(
            runId: $context->runId,
            swarmClass: $swarm::class,
            topology: $topology->value,
            exception: $this->capture->failureException($exception),
            durationMs: MonotonicTime::elapsedMilliseconds($startedAt),
            metadata: $context->metadata,
            executionMode: ExecutionMode::Queue->value,
            exceptionClass: $exception::class,
        ));
        $this->auditEmitter->emitRunFailed(
            $context,
            $swarm::class,
            $topology,
            ExecutionMode::Queue,
            $exception,
            MonotonicTime::elapsedMilliseconds($startedAt),
        );
    }

    /**
     * A worker that no longer owns its run stops, and its job usually ends normally: this
     * is the only trace of it (#740). $failure is the error the worker was recording as the run's
     * failure when it found the lease gone.
     */
    protected function logLostLease(string $runId, string $swarmClass, Throwable $lost, ?Throwable $failure = null): void
    {
        $this->safeLog($this->logger, 'warning', 'laravel-swarm: a queued swarm worker lost the execution lease of its run and stopped; what it had not saved yet is not saved. If a wait was opened or a signal sent from inside this worker and the run does not show it, it was lost: open the wait again before sending the signal again.', array_filter([
            'run_id' => $runId,
            'swarm_class' => $swarmClass,
            'exception' => $lost::class,
            'failure' => $failure !== null ? $failure::class : null,
        ]));
    }

    /**
     * Normalize capture limits, persist terminal history, terminal context, and emit SwarmCompleted.
     *
     * @return SwarmResponse|null null when the queued execution lease was lost during completion.
     */
    protected function finalizeSuccessfulSwarmExecution(
        SwarmExecutionState $state,
        Swarm $swarm,
        Topology $topology,
        ExecutionMode $executionMode,
        SwarmResponse $response,
        float $startedAt,
        int $contextTtl,
    ): ?SwarmResponse {
        $context = $state->context;
        $this->guardrails->validateOutput($state->swarm, $context, $response->output);
        $response = $this->normalizeCompletionResponse($response, $context, $topology->value);
        $capturedResponse = $this->limits->response($this->capture->response($response));

        try {
            $this->nativeInputs->commitTerminal(
                $context,
                $state->nativeSettingsAttempt,
                function () use ($context, $capturedResponse, $contextTtl, $state): void {
                    $this->historyStore->complete($context->runId, $capturedResponse, $contextTtl, $state->executionToken, $state->leaseSeconds);
                },
            );
        } catch (LostSwarmLeaseException $lost) {
            $this->logLostLease($context->runId, $swarm::class, $lost);

            return null;
        }

        $this->contextStore->put($this->capture->terminalContext($context), $contextTtl);
        $this->events->dispatch(new SwarmCompleted(
            runId: $context->runId,
            swarmClass: $swarm::class,
            topology: $topology->value,
            output: $this->capture->applyOutput($capturedResponse->output, $context),
            durationMs: MonotonicTime::elapsedMilliseconds($startedAt),
            metadata: $capturedResponse->metadata,
            artifacts: $capturedResponse->artifacts,
            executionMode: $executionMode->value,
        ));
        $this->auditEmitter->emitRunCompleted(
            $context,
            $swarm::class,
            $topology,
            $executionMode,
            MonotonicTime::elapsedMilliseconds($startedAt),
            $capturedResponse->metadata,
        );

        return $response;
    }
}
