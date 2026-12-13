<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Runners\Durable;

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableOutbox;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\SnapshotsMemory;
use BuiltByBerry\LaravelSwarm\Contracts\StoresDurableCitationEvidence;
use BuiltByBerry\LaravelSwarm\Contracts\StoresDurableNativeStepResults;
use BuiltByBerry\LaravelSwarm\Contracts\Swarm;
use BuiltByBerry\LaravelSwarm\Enums\DurableParallelFailurePolicy;
use BuiltByBerry\LaravelSwarm\Enums\ExecutionMode;
use BuiltByBerry\LaravelSwarm\Enums\Topology;
use BuiltByBerry\LaravelSwarm\Exceptions\LostDurableLeaseException;
use BuiltByBerry\LaravelSwarm\Exceptions\LostSwarmLeaseException;
use BuiltByBerry\LaravelSwarm\Exceptions\StructuredOutputStreamingException;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Exceptions\UnsupportedNativeApprovalException;
use BuiltByBerry\LaravelSwarm\Memory\AgentVisibleMemoryView;
use BuiltByBerry\LaravelSwarm\Memory\MemoryReplayCoordinator;
use BuiltByBerry\LaravelSwarm\Memory\MemorySnapshot;
use BuiltByBerry\LaravelSwarm\Memory\ReplaySwarmMemory;
use BuiltByBerry\LaravelSwarm\Memory\SnapshotToolCallNormalizer;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Responses\CitationEvidence;
use BuiltByBerry\LaravelSwarm\Responses\NativeStepResult;
use BuiltByBerry\LaravelSwarm\Responses\SwarmStep;
use BuiltByBerry\LaravelSwarm\Runners\Concerns\RecordsUnknownStreamEvents;
use BuiltByBerry\LaravelSwarm\Runners\NativeCitationEvidence;
use BuiltByBerry\LaravelSwarm\Runners\NativeOutcomeValidator;
use BuiltByBerry\LaravelSwarm\Runners\SwarmGuardrailRunner;
use BuiltByBerry\LaravelSwarm\Runners\SwarmStepRecorder;
use BuiltByBerry\LaravelSwarm\Streaming\Events\SwarmStreamEvent;
use BuiltByBerry\LaravelSwarm\Streaming\StreamEventMapper;
use BuiltByBerry\LaravelSwarm\Streaming\StreamStepAccumulator;
use BuiltByBerry\LaravelSwarm\Support\ActiveRunContext;
use BuiltByBerry\LaravelSwarm\Support\AgentResponseOutput;
use BuiltByBerry\LaravelSwarm\Support\GuardrailStepContext;
use BuiltByBerry\LaravelSwarm\Support\MonotonicTime;
use BuiltByBerry\LaravelSwarm\Support\NativeAgentInvoker;
use BuiltByBerry\LaravelSwarm\Support\NativeInputManager;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Support\SafeReporting;
use BuiltByBerry\LaravelSwarm\Support\SwarmCapture;
use BuiltByBerry\LaravelSwarm\Support\SwarmExecutionState;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Exceptions\ApprovalNotResumableException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * @internal
 */
class DurableBranchAdvancer
{
    use RecordsUnknownStreamEvents;
    use SafeReporting;

    public function __construct(
        protected DurableRunStore $durableRuns,
        protected DatabaseRunHistoryStore $historyStore,
        protected ContextStore $contextStore,
        protected ArtifactRepository $artifactRepository,
        protected Dispatcher $events,
        protected SwarmStepRecorder $stepsRecorder,
        protected Connection $connection,
        protected SwarmCapture $capture,
        protected Application $application,
        protected DurableRunContext $runs,
        protected DurableBranchCoordinator $branches,
        protected DurableHierarchicalCoordinator $hierarchical,
        protected DurableRetryHandler $retryHandler,
        protected SwarmGuardrailRunner $guardrails,
        protected DurableOutbox $outbox,
        protected DurableRunTerminalHandler $terminal,
        protected LoggerInterface $logger,
        protected SnapshotsMemory $snapshots,
        protected MemoryReplayCoordinator $coordinator,
        protected AgentVisibleMemoryView $view,
        protected DurableNodeStreamRecorder $nodeStream,
        protected StreamEventMapper $mapper,
        protected NativeOutcomeValidator $outcomes,
        protected NativeCitationEvidence $citations,
        protected NativeInputManager $nativeInputs,
        protected DurableBranchAdmission $admission,
        protected DurableEagerDispatcher $eager,
    ) {}

    public function advanceBranch(string $runId, string $branchId, ?int $outboxEntryId = null, int $retryDueRedeliveries = 0): void
    {
        $run = $this->runs->requireRun($runId);
        $branch = $this->durableRuns->findBranch($runId, $branchId);

        if ($branch === null || in_array($branch['status'], ['completed', 'failed', 'cancelled'], true)) {
            return;
        }

        if (($run['cancel_requested_at'] ?? null) !== null || $run['status'] === 'cancelled') {
            $this->durableRuns->cancelBranches($runId, $branch['parent_node_id']);

            return;
        }

        if (($run['pause_requested_at'] ?? null) !== null || $run['status'] === 'paused') {
            return;
        }

        // The run is about to fail for a required child: its step job fails it and cancels
        // its branches. That job is queued again here, because the one queued when the child
        // ended is stale if the child ended while these branches were being fanned out.
        if ($this->durableRuns instanceof DatabaseDurableRunStore && $this->durableRuns->failedRequiredChild($runId) !== null) {
            if ($run['status'] === 'waiting') {
                $this->connection->transaction(fn (): int => $this->eager->enqueueStep($runId, (int) $run['next_step_index'], $run['queue_connection'], $run['queue_name']));
            }

            return;
        }

        $stepLeaseSeconds = $this->runs->validateStepTimeoutSeconds((int) $run['step_timeout_seconds']);
        $attemptStartedAt = Carbon::now('UTC');
        $token = $this->acquireAdmittedBranchLease($runId, $branchId, $stepLeaseSeconds, $held);

        if ($token === null) {
            // A directly pushed retry this worker's clock does not yet see as due is
            // pushed again for when it falls due (#677). A branch the fan-out cap held
            // was leased and rolled back, so its retry was due: nothing to re-push.
            if ($outboxEntryId !== null && ! $held) {
                $this->redeliverWhenRetryDue($run, $branchId, $outboxEntryId, $attemptStartedAt, Carbon::now('UTC'), $retryDueRedeliveries);
            }

            return;
        }

        // Settle the directly pushed job's outbox entry as soon as the lease is held,
        // before any work, so the relay never redispatches it.
        if ($outboxEntryId !== null) {
            $this->outbox->settle($outboxEntryId, $runId);
        }

        // Per-swarm durable-streaming opt-in, pinned on the run row at start (#310);
        // a relayed/recovered branch reads the run's original decision, never live config.
        $durableStreaming = (bool) ($run['durable_streaming'] ?? false);

        // Re-read the branch AFTER the lease so `attempts` is the post-acquire value:
        // acquireBranchLease() does raw('attempts + 1') on every successful acquire
        // (DatabaseDurableRunStore::acquireBranchLease), so any re-execution bumps the
        // counter first — making it strictly monotonic per branch and the authoritative
        // rollback discriminator (gate H1). The pre-lease `$branch` still holds the old value.
        $branch = $this->durableRuns->findBranch($runId, $branchId) ?? $branch;
        $branchEpoch = (int) ($branch['attempts'] ?? 0);

        // Branch node id falls back to the stable, unique, resume-stable branch_id when the
        // row's node_id is null — top-level parallel branches persist node_id = null, which
        // would otherwise collapse every branch into one void/fold bucket (gate H3).
        $branchNodeId = is_string($branch['node_id'] ?? null) ? $branch['node_id'] : $branchId;

        // Integrity first (#298 F2/F3): retract this branch's crashed prior attempt before any
        // fresh event is emitted, under the lease just acquired (F5). Keyed on (branch node id,
        // branch epoch) so a concurrent sibling's events are never touched. No-op unless the
        // opt-in is pinned. The seal is on-join, never per-branch-commit (gate H2): a per-branch
        // seal would prematurely seal a concurrent sibling's in-flight window.
        $this->nodeStream->voidPriorAttempt($runId, $branchNodeId, $branchEpoch, $durableStreaming);

        $context = $this->runs->loadContext($runId);
        $swarm = $this->application->make($run['swarm_class']);

        if (! $swarm instanceof Swarm) {
            throw new SwarmException("Unable to resolve durable swarm [{$run['swarm_class']}] from the container.");
        }

        // The coordinator handles snapshot detection, SwarmMemory binding swap,
        // and restore in a single boundary — the callback runs under the frozen
        // memory view on a crash-resume retry, or under live memory on a first
        // attempt. The callback returns `true` when boundary dispatch should
        // follow and `false` on all early-return paths.
        $unsupportedOutcome = null;

        try {
            /** @var bool $shouldDispatch */
            $shouldDispatch = $this->coordinator->during(
                $run['swarm_class'],
                $runId,
                (int) $branch['step_index'],
                function (?MemorySnapshot $existing, ?ReplaySwarmMemory $replay) use ($run, $branch, $runId, $branchId, $token, $context, $swarm, $stepLeaseSeconds, $durableStreaming, $branchEpoch, $branchNodeId, &$unsupportedOutcome): bool {
                    $agent = $this->application->make($branch['agent_class']);

                    if (! $agent instanceof Agent) {
                        throw new SwarmException("Durable branch agent [{$branch['agent_class']}] must resolve to a Laravel AI agent.");
                    }

                    $this->durableRuns->markBranchRunning($runId, $branchId, $token);

                    $timeoutSeconds = max((int) ceil((Carbon::parse($run['timeout_at'], 'UTC')->diffInSeconds(now('UTC'), false)) * -1), 1);
                    $state = new SwarmExecutionState(
                        swarm: $swarm,
                        topology: Topology::from($run['topology']),
                        executionMode: ExecutionMode::Durable,
                        deadlineMonotonic: hrtime(true) + ($timeoutSeconds * 1_000_000_000),
                        maxAgentExecutions: (int) $run['total_steps'],
                        ttlSeconds: $this->runs->ttlSeconds(),
                        leaseSeconds: null,
                        executionToken: null,
                        verifyOwnership: fn (): null => $this->durableRuns->assertBranchOwned($runId, $branchId, $token),
                        context: $context,
                        contextStore: $this->contextStore,
                        artifactRepository: $this->artifactRepository,
                        historyStore: $this->historyStore,
                        events: $this->events,
                        queueHierarchicalParallelCoordination: null,
                    );

                    $startedAt = MonotonicTime::now();
                    $step = null;
                    $sink = null;

                    try {
                        $this->stepsRecorder->started($state, (int) $branch['step_index'], $branch['agent_class'], $branch['input']);

                        // On the fresh-execution path we freeze a new snapshot from live
                        // memory. On the replay path the snapshot already exists; we keep
                        // its frozen entries (the determinism guarantee) but clear the
                        // partial tool-call record so this attempt can rebuild it. Both
                        // paths converge on an unfrozen MemorySnapshot we can append to.
                        /** @var MemorySnapshot $snapshot */
                        $snapshot = $existing !== null
                            ? $this->snapshots->resetToolCalls($existing)
                            : $this->snapshots->snapshot(
                                $runId,
                                (int) $branch['step_index'],
                                $this->view->present($swarm, $context, $agent),
                            );

                        ActiveRunContext::enter($runId, $swarm::class, $context);

                        try {
                            // The kill-switch is consulted per attempt (#310 KS1): when the opt-in is
                            // pinned AND streaming is active, the branch streams its events into the
                            // run-scoped causal log via the per-attempt sink, stamped with the branch
                            // node id + branch epoch; otherwise (unpinned, or operator paused emission)
                            // it runs the unchanged blocking prompt(). The void above already ran for
                            // any pinned run regardless of the kill-switch, so a retraction is never
                            // dropped. Both shapes return [output, usage, snapshot].
                            if ($this->nodeStream->streamingActive($durableStreaming)) {
                                $sink = $this->nodeStream->sinkFor($runId, $branchNodeId, $branchEpoch);
                                [$output, $usage, $snapshot, $citationEvidence, $nativeResult] = $this->streamBranchAgent($state, $agent, $branch, $snapshot, $sink, $runId);
                            } else {
                                [$output, $usage, $snapshot, $citationEvidence, $nativeResult] = $this->promptBranchAgent($state, $agent, $branch, $snapshot, $runId);
                            }
                        } finally {
                            ActiveRunContext::exit($runId);
                        }
                        $durationMs = MonotonicTime::elapsedMilliseconds($startedAt);

                        $this->guardrails->validateStep(
                            $swarm,
                            GuardrailStepContext::fromState(
                                $state,
                                (int) $branch['step_index'],
                                $branch['agent_class'],
                                $branch['input'],
                                $output,
                                is_array($branch['metadata'] ?? null) ? $branch['metadata'] : [],
                            ),
                            $state->context,
                        );
                        $step = $this->stepsRecorder->completed(
                            state: $state,
                            index: (int) $branch['step_index'],
                            agentClass: $branch['agent_class'],
                            input: $branch['input'],
                            output: $output,
                            usage: $usage,
                            durationMs: $durationMs,
                            metadata: is_array($branch['metadata'] ?? null) ? $branch['metadata'] : [],
                            updateContext: false,
                            storeContext: false,
                            storeArtifacts: false,
                            citationEvidence: $citationEvidence,
                            nativeResult: $nativeResult,
                        );
                        $this->coordinator->commitMemory($replay, $runId);
                        // Write any batched deltas before the branch is marked completed
                        // below: completion makes the join eligible, and the join's
                        // checkpoint seals this branch's rows.
                        $sink?->flush();

                        $this->connection->transaction(function () use ($runId, $branch, $branchId, $token, $output, $usage, $durationMs, $step, $context, $state): void {
                            $evidence = $this->capture->citationEvidence($step->citationEvidence, $context);
                            $nativeResult = $this->capture->nativeResult($step->nativeResult, $context);
                            if (is_string($branch['node_id'] ?? null)) {
                                if ($this->durableRuns instanceof StoresDurableNativeStepResults && $nativeResult !== null) {
                                    $this->durableRuns->storeHierarchicalNodeOutputWithNativeResult($runId, $branch['node_id'], $output, $this->runs->ttlSeconds(), $evidence, $nativeResult);
                                } elseif ($this->durableRuns instanceof StoresDurableCitationEvidence) {
                                    $this->durableRuns->storeHierarchicalNodeOutputWithCitations($runId, $branch['node_id'], $output, $this->runs->ttlSeconds(), $evidence);
                                } else {
                                    $this->durableRuns->storeHierarchicalNodeOutput($runId, $branch['node_id'], $output, $this->runs->ttlSeconds());
                                }
                            }

                            $this->persistBranchStepArtifacts($runId, $step);
                            if ($this->durableRuns instanceof StoresDurableNativeStepResults && $nativeResult !== null) {
                                $this->durableRuns->markBranchCompletedWithNativeResult($runId, $branchId, $token, $output, $usage, $durationMs, $evidence, $nativeResult);
                            } elseif ($this->durableRuns instanceof StoresDurableCitationEvidence) {
                                $this->durableRuns->markBranchCompletedWithCitations($runId, $branchId, $token, $output, $usage, $durationMs, $evidence);
                            } else {
                                $this->durableRuns->markBranchCompleted($runId, $branchId, $token, $output, $usage, $durationMs);
                            }
                            $this->nativeInputs->commitConsumedMessages($context, $state->nativeSettingsAttempt);
                        });
                    } catch (LostDurableLeaseException|LostSwarmLeaseException) {
                        return false;
                    } catch (Throwable $exception) {
                        if ($exception instanceof UnsupportedNativeApprovalException || $exception instanceof ApprovalNotResumableException) {
                            $unsupportedOutcome = $exception;
                        }

                        $retry = $this->retryHandler->scheduleBranchRetryIfAllowed($run, $branch, $swarm, $context, $token, $exception);
                        if ($retry['scheduled']) {
                            return false;
                        }

                        try {
                            $this->durableRuns->markBranchFailed($runId, $branchId, $token, $this->capture->failureArray($exception));
                        } catch (LostDurableLeaseException|LostSwarmLeaseException) {
                            return false;
                        }

                        // Persist the fenced failure before fallible logging, so a logging
                        // outage cannot leave this rejected branch eligible for recovery.
                        $this->logger->error('Durable swarm branch failed — retries exhausted or non-retryable.', [
                            'run_id' => $runId,
                            'branch_id' => $branchId,
                            'agent_class' => (string) $branch['agent_class'],
                            'retry_attempt' => (int) ($branch['retry_attempt'] ?? 0),
                            'exception' => $exception::class,
                            'message' => $exception->getMessage(),
                        ]);

                        if ($this->branches->parallelFailurePolicy($context) === DurableParallelFailurePolicy::FailRun) {
                            $this->hierarchical->failWaitingParentFromBranches(
                                $run,
                                $context,
                                $stepLeaseSeconds,
                                function (array $freshRun, string $freshToken, RunContext $context, int $stepLeaseSeconds, ?string $parentNodeId): void {
                                    $this->terminal->failCurrentRunFromBranchFailures($freshRun, $freshToken, $context, $stepLeaseSeconds, $parentNodeId);
                                },
                            );
                        }
                    }

                    return true;
                },
                $context,
            );

            if ($shouldDispatch) {
                // The branch's terminal write has been made: free its slot under the
                // fan-out cap. Runs after the swarm connection's outermost commit, in its
                // own transaction, and never throws — a lost reconcile is repaired by the
                // next one or by swarm:recover.
                $this->admission->reconcileAfterCommit($runId);
                $run = $this->runs->requireRun($runId);
                $this->hierarchical->dispatchWaitingBoundary($run, false);
            }

        } finally {
            // Never let a failure in fenced persistence or parent/join dispatch restore retries.
            NativeOutcomeValidator::rethrowIfUnsupported($unsupportedOutcome);
        }
    }

    /**
     * @param  array<string, mixed>  $run
     */
    protected function redeliverWhenRetryDue(array $run, string $branchId, int $outboxEntryId, CarbonInterface $attemptStartedAt, CarbonInterface $attemptEndedAt, int $retryDueRedeliveries): void
    {
        try {
            // The bundled store reads the gate on the write connection; see retryGateRow().
            $branch = $this->durableRuns instanceof DatabaseDurableRunStore
                ? $this->durableRuns->branchRetryGateRow((string) $run['run_id'], $branchId)
                : $this->durableRuns->findBranch((string) $run['run_id'], $branchId);

            if (is_array($branch)) {
                $this->eager->branchWhenRetryDue($outboxEntryId, $run, $branch, $attemptStartedAt, $attemptEndedAt, $retryDueRedeliveries);
            }
        } catch (Throwable $e) {
            $this->safeReport($e);
        }
    }

    /**
     * Lease the branch unless the fan-out cap is holding it. The held check is made
     * after the lease UPDATE, in the same transaction, and reads committed state even
     * when this runs inside a caller's older snapshot (see isHeld()); a held
     * branch rolls the lease back (fields and attempt count) before anything else
     * happens — no settle, no agent. Covers stale and duplicate deliveries, including
     * a job from an earlier loop pass that reuses the branch id.
     */
    protected function acquireAdmittedBranchLease(string $runId, string $branchId, int $stepLeaseSeconds, ?bool &$held = null): ?string
    {
        $held = false;

        if (! $this->admission->leaseNeedsHeldCheck($runId)) {
            return $this->durableRuns->acquireBranchLease($runId, $branchId, $stepLeaseSeconds);
        }

        try {
            return $this->connection->transaction(function () use ($runId, $branchId, $stepLeaseSeconds): ?string {
                $token = $this->durableRuns->acquireBranchLease($runId, $branchId, $stepLeaseSeconds);

                if ($token !== null && $this->admission->isHeld($runId, $branchId)) {
                    throw new DurableBranchHeldException;
                }

                return $token;
            });
        } catch (DurableBranchHeldException) {
            $held = true;

            return null;
        }
    }

    /**
     * Run the branch's agent with the unchanged blocking `prompt()` and fold its
     * response tool calls into the snapshot — the original branch behavior, kept for
     * unpinned runs and for the operator kill-switch (pinned but emission paused).
     *
     * @param  array<string, mixed>  $branch
     * @return array{0: string, 1: array<string, mixed>, 2: MemorySnapshot, 3: CitationEvidence, 4: NativeStepResult}
     */
    protected function promptBranchAgent(SwarmExecutionState $state, Agent $agent, array $branch, MemorySnapshot $snapshot, string $branchFrameRunId): array
    {
        $recipient = is_string($branch['node_id'] ?? null)
            ? ($state->topology === Topology::StaticHierarchical ? 'static:' : 'generated:').$branch['node_id']
            : 'parallel:'.(int) $branch['step_index'];
        $invocation = $state->context->nativeInvocation($recipient, (string) $branch['input'], $state->nativeSettingsAttempt);
        $response = NativeAgentInvoker::prompt($agent, $invocation, $branchFrameRunId);
        $this->outcomes->validateResponse($response);

        foreach (SnapshotToolCallNormalizer::fromResponse($response) as $toolCall) {
            $snapshot = $this->snapshots->appendToolCall($snapshot, $toolCall);
        }

        return [AgentResponseOutput::text($response), $response->usage->toArray(), $snapshot,
            $this->citations->response($response, $state->context->runId, (int) $branch['step_index'], $agent::class,
                is_string($branch['node_id'] ?? null) ? $branch['node_id'] : (string) $branch['branch_id']),
            $this->stepsRecorder->nativeResult($response)];
    }

    /**
     * Stream the branch's agent into the causal log (#312): fold every provider event
     * through the shared {@see StreamEventMapper} — the identity-agnostic fold reused
     * by every topology — and hand the resulting swarm event to `$sink`, which stamps
     * it with the branch node id + branch epoch and appends it. Output text, usage, and
     * paired tool calls accumulate exactly as the live stream and the durable sequential
     * node do, so the returned triple is shaped identically to {@see promptBranchAgent()}
     * and the rest of branch commit is unchanged. The `finally` block attempts to
     * append unpaired tool calls on normal completion or exception unwinding;
     * hard process termination can bypass it, and snapshot persistence can fail.
     *
     * @param  array<string, mixed>  $branch
     * @param  callable(SwarmStreamEvent): void  $sink
     * @return array{0: string, 1: array<string, mixed>, 2: MemorySnapshot, 3: CitationEvidence, 4: NativeStepResult}
     */
    protected function streamBranchAgent(SwarmExecutionState $state, Agent $agent, array $branch, MemorySnapshot $snapshot, callable $sink, string $branchFrameRunId): array
    {
        // A structured-output branch worker cannot be streamed (#321) — fail loud
        // before consuming the stream. Mirrors the node_id ?? branch_id labelling
        // used for this branch's causal-log stamping.
        $branchLabel = is_string($branch['node_id'] ?? null)
            ? $branch['node_id']
            : (is_string($branch['branch_id'] ?? null) ? $branch['branch_id'] : null);
        StructuredOutputStreamingException::guard($agent, $branchLabel);

        $accumulator = new StreamStepAccumulator($snapshot);

        $nativeStreamFailure = null;
        try {
            $recipient = is_string($branch['node_id'] ?? null)
                ? ($state->topology === Topology::StaticHierarchical ? 'static:' : 'generated:').$branch['node_id']
                : 'parallel:'.(int) $branch['step_index'];
            $invocation = $state->context->nativeInvocation($recipient, (string) $branch['input'], $state->nativeSettingsAttempt);
            $stream = NativeAgentInvoker::stream($agent, $invocation, $branchFrameRunId);
            foreach ($stream as $event) {
                $swarmEvent = $this->mapper->map($event, $state, (int) $branch['step_index'], $agent, $accumulator);

                if ($swarmEvent !== null) {
                    $sink($swarmEvent);
                }
            }
            $stream->then(fn ($response) => $this->mapper->complete($response, $state, (int) $branch['step_index'], $agent, $accumulator));
        } catch (Throwable $exception) {
            $nativeStreamFailure = $exception;
            throw $exception;
        } finally {
            try {
                foreach ($accumulator->pendingToolCalls as $unpairedCall) {
                    $accumulator->snapshot = $this->snapshots->appendToolCall(
                        $accumulator->snapshot,
                        SnapshotToolCallNormalizer::entry($unpairedCall),
                    );
                }

                // Breadcrumb any provider event the mapper's instanceof chain did not
                // recognize, mirroring the sequential path (SequentialRunner::streamStep).
                // Without this a branch silently drops unknown event classes — its frozen
                // snapshot is the durable replay source, so the drop must stay observable.
                // Degrade-safe (logs, never throws); fires on the happy path and on a
                // mid-stream crash alike, so a branch that abandons mid-stream still
                // records that its snapshot is incomplete.
                $this->breadcrumbUnknownStreamEvents(
                    $accumulator->unknownEventClasses,
                    $state->context->runId,
                    (int) $branch['step_index'],
                );
            } finally {
                NativeOutcomeValidator::rethrowIfUnsupported($nativeStreamFailure);
            }
        }

        return [$accumulator->output, $accumulator->stepUsage, $accumulator->snapshot, $accumulator->citationEvidence->withNodeId((string) $branchLabel), $accumulator->nativeResult ?? NativeStepResult::unavailable(['malformed'])];
    }

    protected function persistBranchStepArtifacts(string $runId, ?SwarmStep $step): void
    {
        if ($step === null || ! $this->capture->capturesArtifacts()) {
            return;
        }

        $this->artifactRepository->storeMany($runId, $step->artifacts, $this->runs->ttlSeconds());
    }
}
