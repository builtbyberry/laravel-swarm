<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Runners\Durable;

use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\StoresDurableCitationEvidence;
use BuiltByBerry\LaravelSwarm\Enums\ExecutionMode;
use BuiltByBerry\LaravelSwarm\Events\SwarmCancelled;
use BuiltByBerry\LaravelSwarm\Events\SwarmCompleted;
use BuiltByBerry\LaravelSwarm\Events\SwarmFailed;
use BuiltByBerry\LaravelSwarm\Events\SwarmPaused;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Responses\CitationEvidence;
use BuiltByBerry\LaravelSwarm\Responses\SwarmResponse;
use BuiltByBerry\LaravelSwarm\Responses\SwarmStep;
use BuiltByBerry\LaravelSwarm\Runners\DurableHierarchicalStepResult;
use BuiltByBerry\LaravelSwarm\Runners\DurableRunRecorder;
use BuiltByBerry\LaravelSwarm\Support\DurableCloserOutcomes;
use BuiltByBerry\LaravelSwarm\Support\NativeAgentSettingsAttempt;
use BuiltByBerry\LaravelSwarm\Support\NativeInputManager;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Support\SwarmCapture;
use BuiltByBerry\LaravelSwarm\Support\SwarmPayloadLimits;
use Illuminate\Contracts\Events\Dispatcher;
use Throwable;

/**
 * @internal
 */
class DurableRunTerminalHandler
{
    public function __construct(
        protected DurableRunStore $durableRuns,
        protected Dispatcher $events,
        protected DurableRunRecorder $recorder,
        protected SwarmCapture $capture,
        protected SwarmPayloadLimits $limits,
        protected DurableRunContext $runs,
        protected DurablePayloadCapture $payloads,
        protected DurableBranchCoordinator $branches,
        protected DurableChildSwarmCoordinator $children,
        protected NativeInputManager $nativeInputs,
    ) {}

    /**
     * @param  array<string, mixed>  $run
     */
    public function failTimedOutRun(array $run, string $token, RunContext $context, int $stepLeaseSeconds): void
    {
        $runId = (string) $run['run_id'];
        $exception = new SwarmException("Durable swarm run [{$runId}] exceeded its configured timeout.");

        $this->recorder->fail($runId, $token, $exception, $context, $stepLeaseSeconds);
        $this->children->markChildTerminalIfNeeded($runId, 'failed', null, $this->capture->failureArray($exception, ['timed_out' => true], $context));
        $this->dispatchFailed($run, $context, $exception, ExecutionMode::Durable->value);
    }

    /**
     * @param  array<string, mixed>  $run
     */
    public function cancelRun(array $run, string $token, RunContext $context, ?SwarmStep $step = null): void
    {
        $runId = (string) $run['run_id'];

        $this->recorder->cancel($runId, $token, $context, $step);
        $this->children->markChildTerminalIfNeeded($runId, 'cancelled', null, null);
        $this->events->dispatch(new SwarmCancelled(
            runId: $runId,
            swarmClass: $run['swarm_class'],
            topology: $run['topology'],
            metadata: $this->payloads->eventMetadata($context),
            executionMode: ExecutionMode::Durable->value,
        ));
    }

    /**
     * @param  array<string, mixed>  $run
     */
    public function pauseRun(array $run, string $token, RunContext $context): void
    {
        $runId = (string) $run['run_id'];

        $this->recorder->pauseAtBoundary($runId, $token, $context);
        $this->events->dispatch(new SwarmPaused(
            runId: $runId,
            swarmClass: $run['swarm_class'],
            topology: $run['topology'],
            metadata: $this->payloads->eventMetadata($context),
            executionMode: ExecutionMode::Durable->value,
        ));
    }

    /**
     * @param  array<string, mixed>  $run
     */
    public function failRun(array $run, string $token, Throwable $exception, RunContext $context, int $stepLeaseSeconds): void
    {
        $runId = (string) $run['run_id'];

        $this->recorder->fail($runId, $token, $exception, $context, $stepLeaseSeconds);
        $this->children->markChildTerminalIfNeeded($runId, 'failed', null, $this->capture->failureArray($exception, [], $context));
        $this->dispatchFailed($run, $context, $exception, ExecutionMode::Durable->value);
    }

    /**
     * @param  array<string, mixed>  $run
     */
    public function completeRun(array $run, string $token, RunContext $context, int $stepLeaseSeconds, ?SwarmStep $step, ?DurableHierarchicalStepResult $hierarchicalResult = null, ?CitationEvidence $citationEvidence = null, ?NativeAgentSettingsAttempt $nativeSettingsAttempt = null, bool $sealFinalNode = false): void
    {
        $runId = (string) $run['run_id'];
        if ($hierarchicalResult !== null) {
            $cursor = $hierarchicalResult->routeCursor;
            $nodeId = $cursor['citation_output_node'] ?? null;
            if (array_key_exists('citation_output_node', $cursor) && $nodeId === null) {
                $citationEvidence = CitationEvidence::available();
            } elseif (is_string($nodeId)) {
                // The completing step has not checkpointed: prefer its exact result.
                $citationEvidence = ($hierarchicalResult->nodeOutput['node_id'] ?? null) === $nodeId
                    ? $hierarchicalResult->step?->citationEvidence
                    : ($this->durableRuns instanceof StoresDurableCitationEvidence
                        ? $this->durableRuns->hierarchicalNodeCitations($runId, $nodeId) : new CitationEvidence);
            }
        }
        $response = new SwarmResponse(
            // With neither, the last step was checkpointed and the run waited for a required
            // child before completing (#638): its citations are on its recorded step.
            citationEvidence: $citationEvidence ?? $step->citationEvidence ?? $this->runs->lastStepCitations($runId),
            output: (string) ($context->data['last_output'] ?? $context->input),
            steps: $step !== null ? [$step] : [],
            usage: is_array($context->metadata['usage'] ?? null) ? $context->metadata['usage'] : [],
            context: $context,
            artifacts: $context->artifacts,
            metadata: array_merge($context->metadata, [
                'run_id' => $runId,
                'topology' => $run['topology'],
            ]),
        );

        $capturedResponse = $this->limits->response($this->capture->response($response));
        $this->recorder->complete(
            $runId,
            $token,
            $context,
            $capturedResponse,
            $stepLeaseSeconds,
            $step,
            $nativeSettingsAttempt === null ? null : function () use ($context, $nativeSettingsAttempt): void {
                $this->nativeInputs->commitConsumedMessages($context, $nativeSettingsAttempt);
            },
            // The pinned opt-in from the loaded run row (#310), as the checkpoints use.
            $sealFinalNode && (bool) ($run['durable_streaming'] ?? false),
        );
        // complete() merged what wait closers committed into the context; the event says the same.
        $capturedResponse = DurableCloserOutcomes::inResponse($capturedResponse, $context);
        $this->children->markChildTerminalIfNeeded($runId, 'completed', $capturedResponse->output, null);

        $this->events->dispatch(new SwarmCompleted(
            runId: $runId,
            swarmClass: $run['swarm_class'],
            topology: $run['topology'],
            output: $capturedResponse->output,
            durationMs: $this->runs->durationMillisecondsFor($runId),
            metadata: $capturedResponse->metadata,
            artifacts: $capturedResponse->artifacts,
            executionMode: ExecutionMode::Durable->value,
        ));
    }

    /**
     * @param  array<string, mixed>  $run
     */
    public function failCurrentRunFromBranchFailures(array $run, string $token, RunContext $context, int $stepLeaseSeconds, ?string $parentNodeId): void
    {
        $runId = (string) $run['run_id'];
        $branches = $this->durableRuns->branchesFor($runId, $parentNodeId);
        $failed = array_values(array_filter($branches, static fn (array $branch): bool => ($branch['status'] ?? null) === 'failed'));
        $message = 'Durable parallel branches failed: '.implode(', ', array_map(static fn (array $branch): string => (string) $branch['branch_id'], $failed));
        $exception = new SwarmException($message);
        $context->mergeMetadata([
            'durable_parallel_branches' => $this->branches->branchSummaries($branches),
        ]);

        $this->recorder->fail($runId, $token, $exception, $context, $stepLeaseSeconds);
        $this->children->markChildTerminalIfNeeded($runId, 'failed', null, $this->capture->failureArray($exception, [], $context));
        $this->dispatchFailed($run, $context, $exception, $this->runs->publicLifecycleExecutionMode($run));
    }

    /**
     * @param  array<string, mixed>  $run
     */
    protected function dispatchFailed(array $run, RunContext $context, Throwable $exception, string $executionMode): void
    {
        $runId = (string) $run['run_id'];

        $this->events->dispatch(new SwarmFailed(
            runId: $runId,
            swarmClass: $run['swarm_class'],
            topology: $run['topology'],
            exception: $this->capture->failureException($exception),
            durationMs: $this->runs->durationMillisecondsFor($runId),
            metadata: $this->payloads->eventMetadata($context),
            executionMode: $executionMode,
            exceptionClass: $exception::class,
        ));
    }
}
