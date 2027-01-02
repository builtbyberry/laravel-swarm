<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Runners;

use BuiltByBerry\LaravelSwarm\Concerns\MergesAgentUsage;
use BuiltByBerry\LaravelSwarm\Contracts\CitationAwareStreamStepCheckpointStore;
use BuiltByBerry\LaravelSwarm\Contracts\NativeResultAwareStreamStepCheckpointStore;
use BuiltByBerry\LaravelSwarm\Contracts\SnapshotsMemory;
use BuiltByBerry\LaravelSwarm\Contracts\StreamStepCheckpointStore;
use BuiltByBerry\LaravelSwarm\Exceptions\StructuredOutputStreamingException;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmTimeoutException;
use BuiltByBerry\LaravelSwarm\Memory\AgentVisibleMemoryView;
use BuiltByBerry\LaravelSwarm\Memory\MemoryReplayCoordinator;
use BuiltByBerry\LaravelSwarm\Memory\MemorySnapshot;
use BuiltByBerry\LaravelSwarm\Memory\SnapshotToolCallNormalizer;
use BuiltByBerry\LaravelSwarm\Responses\CitationEvidence;
use BuiltByBerry\LaravelSwarm\Responses\NativeStepResult;
use BuiltByBerry\LaravelSwarm\Responses\SwarmResponse;
use BuiltByBerry\LaravelSwarm\Responses\SwarmStep;
use BuiltByBerry\LaravelSwarm\Runners\Concerns\RecordsUnknownStreamEvents;
use BuiltByBerry\LaravelSwarm\Streaming\Events\SwarmStepEnd;
use BuiltByBerry\LaravelSwarm\Streaming\Events\SwarmStepStart;
use BuiltByBerry\LaravelSwarm\Streaming\Events\SwarmStreamEvent;
use BuiltByBerry\LaravelSwarm\Streaming\StreamEventMapper;
use BuiltByBerry\LaravelSwarm\Streaming\StreamStepAccumulator;
use BuiltByBerry\LaravelSwarm\Support\ActiveRunContext;
use BuiltByBerry\LaravelSwarm\Support\AgentResponseOutput;
use BuiltByBerry\LaravelSwarm\Support\GuardrailStepContext;
use BuiltByBerry\LaravelSwarm\Support\MonotonicTime;
use BuiltByBerry\LaravelSwarm\Support\NativeAgentInvoker;
use BuiltByBerry\LaravelSwarm\Support\SwarmCapture;
use BuiltByBerry\LaravelSwarm\Support\SwarmExecutionState;
use BuiltByBerry\LaravelSwarm\Support\SwarmPayloadLimits;
use Generator;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Laravel\Ai\Contracts\Agent;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * @internal
 */
class SequentialRunner
{
    use MergesAgentUsage;
    use RecordsUnknownStreamEvents;

    public function __construct(
        protected SwarmStepRecorder $steps,
        protected SwarmCapture $capture,
        protected SwarmPayloadLimits $limits,
        protected SwarmGuardrailRunner $guardrails,
        protected SnapshotsMemory $snapshots,
        protected AgentVisibleMemoryView $view,
        protected MemoryReplayCoordinator $coordinator,
        protected StreamStepCheckpointStore $checkpoints,
        protected StreamEventMapper $mapper,
        protected LoggerInterface $logger,
        protected NativeOutcomeValidator $outcomes,
        protected NativeCitationEvidence $citations,
        protected ?ConfigRepository $config = null,
    ) {}

    /**
     * Whether a FinalAgent native projection may stream a live run's final step:
     * native protocols on and swarm.streaming.native_protocols.final_agent_live enabled (opt-in).
     */
    protected function finalAgentMayStreamLive(): bool
    {
        return $this->config !== null
            && (bool) $this->config->get('swarm.streaming.native_protocols.enabled', false)
            && (bool) $this->config->get('swarm.streaming.native_protocols.final_agent_live', false);
    }

    public function run(SwarmExecutionState $state): SwarmResponse
    {
        $agents = DispatchValidator::agentsWithinStepLimit($state->swarm, $state->swarm->agents(), $state->maxAgentExecutions);
        $steps = [];
        $mergedUsage = [];

        foreach ($agents as $index => $agent) {
            if (hrtime(true) >= $state->deadlineMonotonic) {
                throw new SwarmTimeoutException('The swarm exceeded its configured timeout while running sequentially.');
            }

            $step = $this->runSingleStep($state, $index);

            $steps[] = $step;
            $mergedUsage = $this->mergeUsageReport($mergedUsage, is_array($step->metadata['usage'] ?? null) ? $step->metadata['usage'] : []);
        }

        return new SwarmResponse(
            output: (string) ($state->context->data['last_output'] ?? $state->context->input),
            steps: $steps,
            citationEvidence: $steps === [] ? CitationEvidence::available() : $steps[array_key_last($steps)]->citationEvidence,
            usage: $mergedUsage,
            context: $state->context,
            artifacts: $state->context->artifacts,
            metadata: [
                'run_id' => $state->context->runId,
                'topology' => $state->topology->value,
            ],
        );
    }

    /**
     * @return Generator<int, SwarmStreamEvent, mixed, array<int, SwarmStep>>
     */
    public function stream(SwarmExecutionState $state): Generator
    {
        $agents = DispatchValidator::agentsWithinStepLimit($state->swarm, $state->swarm->agents(), $state->maxAgentExecutions);
        $lastIndex = count($agents) - 1;
        $mergedUsage = [];

        // Resolve the frozen-view replay mode once: it is invariant for the
        // swarm class across the whole run (attribute-over-config), so gating
        // the per-step checkpoint probe/record on it avoids a ReflectionClass
        // allocation per step in this hot loop.
        $replayEnabled = $this->coordinator->replayEnabled($state->swarm::class);

        // Accumulate best-effort checkpoint-write failures and report ONE
        // warning at stream end (in the finally), not one per step — a systemic
        // DB outage would otherwise flood logs with a line per non-final step.
        /** @var array<int, int> $checkpointWriteFailures */
        $checkpointWriteFailures = [];
        $completedSteps = [];
        $firstCheckpointFailureClass = null;

        // Publish the active run so an agent's RemembersRunContext trait can
        // read the propagation-policy view during messages(). Set once for the
        // generator's lifetime (run id, swarm, and context are constant across
        // steps); cleared in finally so it never leaks past the stream.
        ActiveRunContext::enter($state->context->runId, $state->swarm::class, $state->context);

        try {
            foreach ($agents as $index => $agent) {
                if (hrtime(true) >= $state->deadlineMonotonic) {
                    throw new SwarmTimeoutException('The swarm exceeded its configured timeout while streaming sequentially.');
                }

                $input = $state->context->prompt();
                $agentName = class_basename($agent::class);

                $this->steps->started($state, $index, $agent::class, $input);

                $isFinal = $index === $lastIndex;

                // Reuse a non-final step only when replay is enabled and its
                // checkpoint can be read. Probe before opening a new snapshot;
                // a completed invocation alone does not guarantee a checkpoint.
                // The final streamed step is never checkpoint-skipped.
                $resumeCheckpoint = (! $isFinal && $replayEnabled)
                    ? ($this->checkpoints instanceof NativeResultAwareStreamStepCheckpointStore
                        ? $this->checkpoints->findWithNativeResult($state->context->runId, $index)
                        : $this->checkpoints->find($state->context->runId, $index))
                    : null;

                yield new SwarmStepStart(
                    id: SwarmStreamEvent::newId(),
                    runId: $state->context->runId,
                    stepIndex: $index,
                    agentClass: $agent::class,
                    agent: $agentName,
                    input: $this->capture->applyInput($input, $state->context),
                    timestamp: SwarmStreamEvent::timestamp(),
                    // A native chat projection may release the final step's content
                    // live only when no step or output guardrail can still reject it.
                    // Decided as that step starts, after its SwarmStepStarted listeners
                    // ran, and only when a live projection is possible at all.
                    liveFinalStep: $isFinal
                        && $this->finalAgentMayStreamLive()
                        && ! $this->guardrails->canRejectStreamedOutput($state->swarm, $state->context),
                );

                $startedAt = MonotonicTime::now();
                $durationMs = null;
                $stepUsage = [];

                if ($resumeCheckpoint !== null) {
                    // Reuse recorded output and usage without invoking this agent,
                    // revalidate guardrails, and avoid another artifact write.
                    // Completion bookkeeping is owned by
                    // [SwarmStepRecorder](SwarmStepRecorder.php).
                    $output = (string) $resumeCheckpoint->output;
                    $stepUsage = $resumeCheckpoint->usage;
                    $citationEvidence = $resumeCheckpoint->citationEvidence;

                    $this->guardrails->validateStep(
                        $state->swarm,
                        GuardrailStepContext::fromState($state, $index, $agent::class, $input, $output, []),
                        $state->context,
                    );

                    $step = $this->steps->completed(
                        state: $state,
                        index: $index,
                        agentClass: $agent::class,
                        input: $input,
                        output: $output,
                        usage: $stepUsage,
                        durationMs: $durationMs = MonotonicTime::elapsedMilliseconds($startedAt),
                        storeArtifacts: false,
                        citationEvidence: $citationEvidence,
                        nativeResult: $resumeCheckpoint->nativeResult ?? NativeStepResult::unavailable(['custom_store']),
                    );
                } elseif ($isFinal) {
                    // Fail loud before begin() swaps the memory binding: a
                    // structured-output agent cannot be streamed (#321). Guarding
                    // here — not just before stream() below — keeps a doomed step
                    // from opening a replay boundary or leaking the frozen-view swap
                    // (its restore lives in the streamed step's finally).
                    StructuredOutputStreamingException::guard($agent, "step:{$index}");

                    // Open the final invocation's memory boundary; snapshot selection
                    // belongs to [MemoryReplayCoordinator](../Memory/MemoryReplayCoordinator.php).
                    // The agent is invoked again below. Frozen memory does not make
                    // its output byte-identical or prevent repeated external effects.
                    $boundary = $this->coordinator->begin($state->swarm::class, $state->context->runId, $index);

                    $snapshot = $boundary->isReplay()
                        ? $this->snapshots->resetToolCalls($boundary->snapshot)
                        : $this->snapshots->snapshot(
                            $state->context->runId,
                            $index,
                            $this->view->present($state->swarm, $state->context, $agent),
                        );

                    $invocation = $state->context->nativeInvocation("sequential:{$index}", $input, $state->nativeSettingsAttempt);
                    $stream = NativeAgentInvoker::stream($agent, $invocation, $state->context->runId);
                    $accumulator = new StreamStepAccumulator($snapshot);

                    $nativeStreamFailure = null;
                    try {
                        foreach ($stream as $event) {
                            $swarmEvent = $this->mapper->map($event, $state, $index, $agent, $accumulator);

                            if ($swarmEvent !== null) {
                                yield $swarmEvent;
                            }
                        }
                        $stream->then(fn ($response) => $this->mapper->complete($response, $state, $index, $agent, $accumulator));
                    } catch (Throwable $exception) {
                        $nativeStreamFailure = $exception;
                        throw $exception;
                    } finally {
                        try {
                            // Attempt to flush observed calls without matching results
                            // when normal completion or generator unwinding reaches
                            // this finally block. Hard process termination may bypass
                            // it; this is not a crash-safe record of every tool effect.
                            $this->flushPendingToolCalls($accumulator);

                            // Restore the live SwarmMemory binding even if the stream
                            // was abandoned mid-flight. No-op on the fresh-execution
                            // path (begin() never swapped).

                            // One breadcrumb per step for any stream events this
                            // chain did not recognize (also fires if the generator
                            // was abandoned mid-stream). Logs the dropped event
                            // classes; never throws.
                            $this->breadcrumbUnknownStreamEvents(
                                $accumulator->unknownEventClasses,
                                $state->context->runId,
                                $index,
                            );
                        } finally {
                            $this->coordinator->end($boundary);
                            NativeOutcomeValidator::rethrowIfUnsupported($nativeStreamFailure);
                        }
                    }

                    $output = $accumulator->output;
                    $citationEvidence = $accumulator->citationEvidence;
                    $stepUsage = $accumulator->stepUsage;
                    $durationMs = MonotonicTime::elapsedMilliseconds($startedAt);
                    $this->guardrails->validateStep(
                        $state->swarm,
                        GuardrailStepContext::fromState($state, $index, $agent::class, $input, $output, []),
                        $state->context,
                    );
                    $step = $this->steps->completed(
                        state: $state,
                        index: $index,
                        agentClass: $agent::class,
                        input: $input,
                        output: $output,
                        usage: $stepUsage,
                        durationMs: $durationMs,
                        citationEvidence: $citationEvidence,
                        nativeResult: $accumulator->nativeResult,
                    );
                    $this->coordinator->commit($boundary);
                } else {
                    // Non-final, fresh execution: freeze the agent-visible view
                    // (always a new snapshot — only the final step ever replays a
                    // prior one) and run the agent.
                    $snapshot = $this->snapshots->snapshot(
                        $state->context->runId,
                        $index,
                        $this->view->present($state->swarm, $state->context, $agent),
                    );

                    $invocation = $state->context->nativeInvocation("sequential:{$index}", $input, $state->nativeSettingsAttempt);
                    $response = NativeAgentInvoker::prompt($agent, $invocation, $state->context->runId);
                    $this->outcomes->validateResponse($response);
                    $citationEvidence = $this->citations->response($response, $state->context->runId, $index, $agent::class);
                    $output = AgentResponseOutput::text($response);
                    $stepUsage = $this->usageFromResponse($response);
                    $this->appendResponseToolCalls($snapshot, $response);

                    $this->guardrails->validateStep(
                        $state->swarm,
                        GuardrailStepContext::fromState($state, $index, $agent::class, $input, $output, []),
                        $state->context,
                    );

                    $step = $this->steps->completed(
                        state: $state,
                        index: $index,
                        agentClass: $agent::class,
                        input: $input,
                        output: $output,
                        usage: $stepUsage,
                        durationMs: $durationMs = MonotonicTime::elapsedMilliseconds($startedAt),
                        citationEvidence: $citationEvidence,
                        nativeResult: $this->steps->nativeResult($response),
                    );

                    // Record the per-step checkpoint AFTER the step fully
                    // completed and guardrails passed — the post-completion write
                    // is the completion marker that lets a resume skip this step.
                    // Gated on replay so fresh_execution mode writes nothing. The
                    // write is best-effort: the step is already done and its side
                    // effects fired, so a checkpoint-store failure must not abort
                    // the stream — it only means this step won't be skippable on a
                    // future resume. Accumulate the failure and report it once at
                    // stream end (see the finally) rather than logging per step.
                    // We capture only the step index + first exception CLASS, never
                    // the exception message — a driver QueryException can echo bound
                    // params (the raw output, plaintext when encryption is off).
                    if ($replayEnabled) {
                        try {
                            if ($this->checkpoints instanceof NativeResultAwareStreamStepCheckpointStore && $step->nativeResult !== null) {
                                $this->checkpoints->recordWithNativeResult($state->context->runId, $index, $output, $stepUsage,
                                    $this->capture->citationEvidence($step->citationEvidence, $state->context),
                                    $this->capture->nativeResult($step->nativeResult, $state->context) ?? NativeStepResult::unavailable());
                            } elseif ($this->checkpoints instanceof CitationAwareStreamStepCheckpointStore) {
                                $this->checkpoints->recordWithCitations($state->context->runId, $index, $output, $stepUsage,
                                    $this->capture->citationEvidence($step->citationEvidence, $state->context));
                            } else {
                                $this->checkpoints->record($state->context->runId, $index, $output, $stepUsage);
                            }
                        } catch (Throwable $exception) {
                            $checkpointWriteFailures[] = $index;
                            $firstCheckpointFailureClass ??= $exception::class;
                        }
                    }
                }

                $mergedUsage = $this->mergeUsageReport($mergedUsage, $stepUsage);
                $stepOutput = $this->capture->applyOutput((string) ($step->artifacts[0]->content ?? $output), $state->context);

                $completedSteps[] = $step;
                yield new SwarmStepEnd(
                    citationEvidence: $this->capture->citationEvidence($step->citationEvidence, $state->context),
                    id: SwarmStreamEvent::newId(),
                    runId: $state->context->runId,
                    stepIndex: $index,
                    agentClass: $agent::class,
                    agent: $agentName,
                    output: $stepOutput,
                    durationMs: $durationMs,
                    metadata: [
                        'usage' => $stepUsage,
                    ],
                    timestamp: SwarmStreamEvent::timestamp(),
                    nativeResult: $this->capture->nativeResultForStreamEvent($step->nativeResult, $state->context),
                );
            }

            $state->context->mergeMetadata([
                'usage' => $mergedUsage,
            ]);

            return $completedSteps;
        } finally {
            // One warning per run for any best-effort checkpoint-write failures
            // (also fires if the generator was abandoned mid-stream). Those steps
            // simply re-execute on resume; the run itself succeeded.
            if ($checkpointWriteFailures !== []) {
                $this->logger->warning(
                    sprintf(
                        'laravel-swarm: %d stream step checkpoint(s) failed to persist; those steps will re-execute on resume.',
                        count($checkpointWriteFailures),
                    ),
                    [
                        'run_id' => $state->context->runId,
                        'failed_steps' => $checkpointWriteFailures,
                        'exception_class' => $firstCheckpointFailureClass,
                    ],
                );
            }

            ActiveRunContext::exit($state->context->runId);
        }
    }

    public function runSingleStep(SwarmExecutionState $state, int $index): SwarmStep
    {
        $agents = array_slice($state->swarm->agents(), 0, $state->maxAgentExecutions);
        $agent = $agents[$index] ?? null;

        if ($agent === null) {
            throw new SwarmTimeoutException("No sequential swarm agent exists at step index [{$index}].");
        }

        if (hrtime(true) >= $state->deadlineMonotonic) {
            throw new SwarmTimeoutException('The swarm exceeded its configured timeout while running sequentially.');
        }

        $input = $state->context->prompt();
        $this->steps->started($state, $index, $agent::class, $input);
        $snapshot = $this->snapshots->snapshot(
            $state->context->runId,
            $index,
            $this->view->present($state->swarm, $state->context, $agent),
        );

        $startedAt = MonotonicTime::now();
        ActiveRunContext::enter($state->context->runId, $state->swarm::class, $state->context);

        try {
            $invocation = $state->context->nativeInvocation("sequential:{$index}", $input, $state->nativeSettingsAttempt);
            $response = NativeAgentInvoker::prompt($agent, $invocation, $state->context->runId);
            $this->outcomes->validateResponse($response);
            $citationEvidence = $this->citations->response($response, $state->context->runId, $index, $agent::class);
        } finally {
            ActiveRunContext::exit($state->context->runId);
        }
        $output = AgentResponseOutput::text($response);
        $usage = $this->usageFromResponse($response);
        $this->appendResponseToolCalls($snapshot, $response);
        $mergedUsage = $this->mergeUsageReport(
            is_array($state->context->metadata['usage'] ?? null) ? $state->context->metadata['usage'] : [],
            $usage,
        );

        $this->guardrails->validateStep(
            $state->swarm,
            GuardrailStepContext::fromState($state, $index, $agent::class, $input, $output, []),
            $state->context,
        );

        return $this->steps->completed(
            state: $state,
            index: $index,
            agentClass: $agent::class,
            input: $input,
            output: $output,
            usage: $usage,
            durationMs: MonotonicTime::elapsedMilliseconds($startedAt),
            contextUsage: $mergedUsage,
            citationEvidence: $citationEvidence,
            nativeResult: $this->steps->nativeResult($response),
        );
    }

    /**
     * Run a single sequential step in streaming mode, folding each provider event
     * through the shared {@see StreamEventMapper::map()} and handing the resulting
     * swarm event to `$sink` instead of yielding it.
     *
     * This is the per-node durable counterpart to {@see runSingleStep()}'s blocking
     * `prompt()` (#298): the durable advancer passes a sink that stamps each event
     * with its node + attempt epoch and appends it to the causal log, so a durable
     * run emits a live, retractable signal. The returned {@see SwarmStep} is shaped
     * exactly like the blocking path's — same snapshot, guardrails, completion — so
     * the rest of durable execution is unchanged.
     *
     * The sink is invoked synchronously per event; a throwing sink aborts the step
     * (whose events are still retractable on resume). When execution reaches
     * `finally`, it calls {@see flushPendingToolCalls()} for observed unpaired
     * calls. Hard process termination may bypass that cleanup.
     *
     * @param  callable(SwarmStreamEvent): void  $sink
     */
    public function streamSingleStep(SwarmExecutionState $state, int $index, callable $sink): SwarmStep
    {
        $agents = array_slice($state->swarm->agents(), 0, $state->maxAgentExecutions);
        $agent = $agents[$index] ?? null;

        if ($agent === null) {
            throw new SwarmTimeoutException("No sequential swarm agent exists at step index [{$index}].");
        }

        if (hrtime(true) >= $state->deadlineMonotonic) {
            throw new SwarmTimeoutException('The swarm exceeded its configured timeout while streaming sequentially.');
        }

        // A structured-output agent cannot be streamed (#321) — fail loud before
        // recording a started step or entering the run frame.
        StructuredOutputStreamingException::guard($agent, "step:{$index}");

        $input = $state->context->prompt();
        $this->steps->started($state, $index, $agent::class, $input);
        $accumulator = new StreamStepAccumulator($this->snapshots->snapshot(
            $state->context->runId,
            $index,
            $this->view->present($state->swarm, $state->context, $agent),
        ));

        $startedAt = MonotonicTime::now();
        ActiveRunContext::enter($state->context->runId, $state->swarm::class, $state->context);

        $nativeStreamFailure = null;
        try {
            $invocation = $state->context->nativeInvocation("sequential:{$index}", $input, $state->nativeSettingsAttempt);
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
                $this->flushPendingToolCalls($accumulator);
                $this->breadcrumbUnknownStreamEvents($accumulator->unknownEventClasses, $state->context->runId, $index);
            } finally {
                ActiveRunContext::exit($state->context->runId);
                NativeOutcomeValidator::rethrowIfUnsupported($nativeStreamFailure);
            }
        }

        $this->guardrails->validateStep(
            $state->swarm,
            GuardrailStepContext::fromState($state, $index, $agent::class, $input, $accumulator->output, []),
            $state->context,
        );

        $mergedUsage = $this->mergeUsageReport(
            is_array($state->context->metadata['usage'] ?? null) ? $state->context->metadata['usage'] : [],
            $accumulator->stepUsage,
        );

        return $this->steps->completed(
            state: $state,
            index: $index,
            agentClass: $agent::class,
            input: $input,
            output: $accumulator->output,
            usage: $accumulator->stepUsage,
            durationMs: MonotonicTime::elapsedMilliseconds($startedAt),
            contextUsage: $mergedUsage,
            citationEvidence: $accumulator->citationEvidence,
            nativeResult: $accumulator->nativeResult,
        );
    }

    /**
     * Append the observed unpaired calls to the snapshot. Both streaming paths
     * call this during cleanup; it cannot account for unobserved calls or cleanup
     * bypassed by hard process termination. Entry shape is owned by
     * {@see SnapshotToolCallNormalizer::entry()}.
     */
    private function flushPendingToolCalls(StreamStepAccumulator $accumulator): void
    {
        foreach ($accumulator->pendingToolCalls as $unpairedCall) {
            $accumulator->snapshot = $this->snapshots->appendToolCall(
                $accumulator->snapshot,
                SnapshotToolCallNormalizer::entry($unpairedCall),
            );
        }
    }

    protected function appendResponseToolCalls(MemorySnapshot $snapshot, mixed $response): MemorySnapshot
    {
        foreach (SnapshotToolCallNormalizer::fromResponse($response) as $toolCall) {
            $snapshot = $this->snapshots->appendToolCall($snapshot, $toolCall);
        }

        return $snapshot;
    }
}
