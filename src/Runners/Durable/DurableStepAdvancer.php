<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Runners\Durable;

use BuiltByBerry\LaravelSwarm\Contracts\DurableOutbox;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Enums\Topology;
use BuiltByBerry\LaravelSwarm\Exceptions\LostDurableLeaseException;
use BuiltByBerry\LaravelSwarm\Exceptions\LostSwarmLeaseException;
use BuiltByBerry\LaravelSwarm\Exceptions\RequiredChildSwarmFailedException;
use BuiltByBerry\LaravelSwarm\Exceptions\RequiredChildSwarmOpenException;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use BuiltByBerry\LaravelSwarm\Runners\DurableHierarchicalStepResult;
use BuiltByBerry\LaravelSwarm\Runners\DurableRunRecorder;
use BuiltByBerry\LaravelSwarm\Runners\NativeOutcomeValidator;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Support\SafeReporting;
use BuiltByBerry\LaravelSwarm\Support\SwarmExecutionState;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * @internal
 */
class DurableStepAdvancer
{
    use SafeReporting;

    public function __construct(
        protected DurableRunContext $runs,
        protected DurableRunStore $durableRuns,
        protected DurableRetryHandler $retryHandler,
        protected DurableHierarchicalCoordinator $hierarchical,
        protected DurableStaticHierarchicalCoordinator $staticHierarchical,
        protected DurableRunTerminalHandler $terminal,
        protected DurableTopLevelParallelAdvancer $parallel,
        protected DurableStepExecutionBuilder $executionBuilder,
        protected DurableSequentialStepAdvancer $sequential,
        protected DurableStepCheckpointCoordinator $checkpoints,
        protected DurableOutbox $outbox,
        protected LoggerInterface $logger,
        protected DurableEagerDispatcher $eager,
        protected DurableRunRecorder $recorder,
    ) {}

    /**
     * Settle the entry an ignored advance job was pushed for and say so. A settle that
     * throws is reported, never thrown: the job did nothing to the run, and failing it
     * would only deliver it again to be ignored again.
     *
     * @param  array<string, mixed>  $run
     */
    protected function ignoreQueueHierarchicalAdvance(array $run, int $expectedStepIndex, ?int $outboxEntryId): void
    {
        // Whether the entry is gone is not known here: the bundled outbox reports a
        // failed delete itself and returns; the relay reclaims a row left behind, and
        // its delivery is ignored again.
        if ($outboxEntryId !== null) {
            try {
                $this->outbox->settle($outboxEntryId, (string) $run['run_id']);
            } catch (Throwable $exception) {
                $this->safeReport($exception);
            }
        }

        $this->safeLog($this->logger, 'warning', 'laravel-swarm: ignored an ordinary advance job delivered for a queued-hierarchical run; its own resume continues it.', [
            'run_id' => $run['run_id'],
            'swarm_class' => $run['swarm_class'] ?? null,
            'status' => $run['status'] ?? null,
            'current_node_id' => $run['current_node_id'] ?? null,
            'step_index' => $expectedStepIndex,
            'outbox_entry_id' => $outboxEntryId,
            'outbox_entry_settle_attempted' => $outboxEntryId !== null,
        ]);
    }

    public function afterStepCheckpointForTesting(?callable $hook): void
    {
        $this->checkpoints->afterStepCheckpointForTesting($hook);
    }

    public function beforeStepCheckpointForTesting(?callable $hook): void
    {
        $this->checkpoints->beforeStepCheckpointForTesting($hook);
    }

    /**
     * A failure here is reported, never thrown: the relay still reclaims the entry.
     */
    protected function redeliverWhenRetryDue(string $runId, int $expectedStepIndex, int $outboxEntryId, CarbonInterface $attemptStartedAt, CarbonInterface $attemptEndedAt, int $retryDueRedeliveries): void
    {
        try {
            // The bundled store reads the gate on the write connection; see retryGateRow().
            $run = $this->durableRuns instanceof DatabaseDurableRunStore
                ? $this->durableRuns->retryGateRow($runId)
                : $this->durableRuns->find($runId);

            if (is_array($run)) {
                $this->eager->stepWhenRetryDue($outboxEntryId, $run, $expectedStepIndex, $attemptStartedAt, $attemptEndedAt, $retryDueRedeliveries);
            }
        } catch (Throwable $e) {
            $this->safeReport($e);
        }
    }

    public function advance(string $runId, int $expectedStepIndex, callable $enterDurableBoundary, ?int $outboxEntryId = null, int $retryDueRedeliveries = 0): void
    {
        $run = $this->runs->requireRun($runId);

        // A queued-hierarchical run is continued by its own resume job, never by an
        // ordinary advance job. One delivered anyway — pushed by a worker from before
        // the open-wait join rule (#600), or delayed since — is ignored before it takes
        // the lease: the durable lease is that run's coordination lease, and taking it
        // would run the continuation on the wrong path beside its own. The entry it was
        // pushed for directly is settled so the relay does not deliver it again; a relay
        // push carries no entry id and leaves cleanup to the relay.
        if ($this->runs->isQueueHierarchicalParallel($run)) {
            $this->ignoreQueueHierarchicalAdvance($run, $expectedStepIndex, $outboxEntryId);

            return;
        }

        $stepLeaseSeconds = $this->runs->validateStepTimeoutSeconds((int) $run['step_timeout_seconds']);
        $attemptStartedAt = Carbon::now('UTC');
        $token = $this->durableRuns->acquireLease($runId, $expectedStepIndex, $stepLeaseSeconds);

        // A required child has failed while the run still waits on something else.
        if ($token === null && $this->durableRuns instanceof DatabaseDurableRunStore) {
            $token = $this->durableRuns->acquireLeaseForFailedRequiredChild($runId, $expectedStepIndex, $stepLeaseSeconds);
        }

        if ($token === null) {
            // A job pushed directly on commit for a retry this worker's clock does not
            // yet see as due is pushed again for when it falls due (#677), instead of
            // leaving its entry to the relay's stale reclaim.
            if ($outboxEntryId !== null) {
                $this->redeliverWhenRetryDue($runId, $expectedStepIndex, $outboxEntryId, $attemptStartedAt, Carbon::now('UTC'), $retryDueRedeliveries);
            }

            return;
        }

        // A job pushed directly on commit settles its own outbox entry the moment it
        // holds the lease — before any work — so the relay never redispatches it.
        if ($outboxEntryId !== null) {
            $this->outbox->settle($outboxEntryId, $runId);
        }

        $run = $this->runs->requireRun($runId);
        $context = $this->runs->loadContext($runId);
        $stepLeaseSeconds = $this->runs->validateStepTimeoutSeconds((int) $run['step_timeout_seconds']);

        // Before the deadline: a child recovery had to fail is often told after it, and the
        // failure is to name that child. A requested cancellation still comes first.
        if (($run['cancel_requested_at'] ?? null) === null && $this->failForRequiredChild($run, $token, $context, $stepLeaseSeconds)) {
            return;
        }

        if ($this->runs->hasTimedOut($run)) {
            try {
                $this->terminal->failTimedOutRun($run, $token, $context, $stepLeaseSeconds);
            } catch (LostDurableLeaseException|LostSwarmLeaseException) {
                return;
            }

            return;
        }

        if (($run['cancel_requested_at'] ?? null) !== null) {
            try {
                $this->terminal->cancelRun($run, $token, $context);
            } catch (LostDurableLeaseException|LostSwarmLeaseException) {
                return;
            }

            return;
        }

        [$swarm, $state] = $this->executionBuilder->build($run, $token, $context, $expectedStepIndex, $stepLeaseSeconds);
        $hierarchicalResult = null;
        $step = null;

        // The last step is already checkpointed, and the run has only waited for a required
        // child since: this job completes it and runs no agent (#638). A hierarchical
        // plan's route cursor says the same for its run.
        $isFinishing = $run['topology'] === Topology::Sequential->value && $expectedStepIndex >= (int) $run['total_steps'];
        $holdForRequiredChild = fn (): bool => $this->recorder->holdForRequiredChild($runId, $context);

        try {
            if ($run['topology'] === Topology::Parallel->value) {
                try {
                    $this->parallel->advance($state, $run, $token, $stepLeaseSeconds, $expectedStepIndex);
                } catch (RequiredChildSwarmFailedException) {
                    $this->endForRequiredChild($run, $token, $context, $stepLeaseSeconds);
                } catch (RequiredChildSwarmOpenException) {
                    // The cursor stays at the join, which runs no agent when it runs again.
                    // Top-level parallel branch events stay unsealed, as documented.
                    $this->checkpoints->checkpointAndDispatch([...$run, 'durable_streaming' => false], $swarm, $token, $context, $stepLeaseSeconds, $expectedStepIndex, null, null, $holdForRequiredChild, $state->nativeSettingsAttempt);
                }

                return;
            }

            if ($run['topology'] === Topology::Hierarchical->value) {
                $hierarchicalResult = $this->advanceHierarchical($state, $run, $token, $context, $stepLeaseSeconds, $expectedStepIndex);

                if ($hierarchicalResult === null) {
                    return;
                }

                $step = $hierarchicalResult->step;
            } elseif ($run['topology'] === Topology::StaticHierarchical->value) {
                $hierarchicalResult = $this->advanceStaticHierarchical($state, $run, $token, $context, $stepLeaseSeconds, $expectedStepIndex);

                if ($hierarchicalResult === null) {
                    return;
                }

                $step = $hierarchicalResult->step;
            } elseif (! $isFinishing) {
                // The attempt epoch is the run's recovery count, bumped before any
                // recovery/retry re-dispatch — so a re-executed node streams under a
                // strictly higher epoch than its crashed attempt (#298 F2). The
                // durable-streaming opt-in is read from the value pinned on the run
                // row at run-start (#310), not live config, so resume is consistent.
                $step = $this->sequential->advance(
                    $state,
                    $expectedStepIndex,
                    (int) $run['recovery_count'],
                    (bool) ($run['durable_streaming'] ?? false),
                );
            }
        } catch (LostDurableLeaseException|LostSwarmLeaseException) {
            return;
        } catch (Throwable $exception) {
            try {
                // A run whose required child failed ends as it would have had this step not
                // thrown, and is not retried. The job still reports what the step threw.
                if ($this->endForRequiredChild($run, $token, $context, $stepLeaseSeconds)) {
                    throw $exception;
                }

                $retry = $this->retryHandler->scheduleRunRetryIfAllowed($run, $swarm, $context, $token, $stepLeaseSeconds, $expectedStepIndex, $exception);
                if ($retry['scheduled']) {
                    return;
                }

                try {
                    $this->terminal->failRun($run, $token, $exception, $context, $stepLeaseSeconds);
                } catch (LostDurableLeaseException|LostSwarmLeaseException) {
                    return;
                }

                throw $exception;
            } finally {
                NativeOutcomeValidator::rethrowIfUnsupported($exception);
            }
        }

        $run = $this->runs->requireRun($runId);

        if (($run['cancel_requested_at'] ?? null) !== null) {
            try {
                $this->terminal->cancelRun($run, $token, $context, $step);
            } catch (LostDurableLeaseException|LostSwarmLeaseException) {
                return;
            }

            return;
        }

        // A required child may have failed while this step ran: the step is not the last word.
        if ($this->failForRequiredChild($run, $token, $context, $stepLeaseSeconds)) {
            return;
        }

        if (($run['pause_requested_at'] ?? null) !== null) {
            try {
                $this->terminal->pauseRun($run, $token, $context);
            } catch (LostDurableLeaseException|LostSwarmLeaseException) {
                return;
            }

            return;
        }

        $nextStepIndex = $hierarchicalResult !== null && $hierarchicalResult->nextStepIndex !== null
            ? $hierarchicalResult->nextStepIndex
            : ($isFinishing ? $expectedStepIndex : $expectedStepIndex + 1);
        $isComplete = in_array($run['topology'], [Topology::Hierarchical->value, Topology::StaticHierarchical->value], true)
            ? $hierarchicalResult?->complete === true
            : $nextStepIndex >= (int) $run['total_steps'];

        if ($isComplete) {
            try {
                $this->terminal->completeRun($run, $token, $context, $stepLeaseSeconds, $step, $hierarchicalResult, nativeSettingsAttempt: $state->nativeSettingsAttempt, sealFinalNode: true);

                return;
            } catch (LostDurableLeaseException|LostSwarmLeaseException) {
                return;
            } catch (RequiredChildSwarmFailedException) {
                $this->endForRequiredChild($run, $token, $context, $stepLeaseSeconds);

                return;
            } catch (RequiredChildSwarmOpenException) {
                // Save the last step below and wait for the child. Declared waits and
                // children are still not entered after a last step.
                $enterDurableBoundary = $holdForRequiredChild;
            }
        }

        try {
            $this->checkpoints->checkpointAndDispatch(
                $run,
                $swarm,
                $token,
                $context,
                $stepLeaseSeconds,
                $nextStepIndex,
                $hierarchicalResult,
                $step,
                $enterDurableBoundary,
                $state->nativeSettingsAttempt,
            );
        } catch (LostDurableLeaseException|LostSwarmLeaseException) {
            return;
        }
    }

    /**
     * failForRequiredChild(), except that a cancellation requested meanwhile comes first.
     *
     * @param  array<string, mixed>  $run
     */
    protected function endForRequiredChild(array $run, string $token, RunContext $context, int $stepLeaseSeconds): bool
    {
        $runId = (string) $run['run_id'];

        if (($this->runs->requireRun($runId)['cancel_requested_at'] ?? null) === null) {
            return $this->failForRequiredChild($run, $token, $context, $stepLeaseSeconds);
        }

        if (! $this->durableRuns instanceof DatabaseDurableRunStore || $this->durableRuns->failedRequiredChild($runId) === null) {
            return false;
        }

        try {
            $this->terminal->cancelRun($run, $token, $context);
        } catch (LostDurableLeaseException|LostSwarmLeaseException) {
            // Another worker holds the run, or recovery will queue its step again.
        }

        return true;
    }

    /**
     * Fail the run if a required child of it failed or was cancelled. It is never retried:
     * the child has ended, and no agent of this run failed. Returns whether the job is done.
     *
     * @param  array<string, mixed>  $run
     */
    protected function failForRequiredChild(array $run, string $token, RunContext $context, int $stepLeaseSeconds): bool
    {
        $child = $this->durableRuns instanceof DatabaseDurableRunStore
            ? $this->durableRuns->failedRequiredChild((string) $run['run_id'])
            : null;

        if ($child === null) {
            return false;
        }

        try {
            $this->terminal->failRun($run, $token, new RequiredChildSwarmFailedException($child['child_run_id'], $child['child_swarm_class'], $child['status']), $context, $stepLeaseSeconds);
        } catch (LostDurableLeaseException|LostSwarmLeaseException) {
            // Another worker holds the run, or recovery will queue its step again.
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $run
     */
    public function failCurrentRunFromBranchFailures(array $run, string $token, RunContext $context, int $stepLeaseSeconds, ?string $parentNodeId): void
    {
        $this->terminal->failCurrentRunFromBranchFailures($run, $token, $context, $stepLeaseSeconds, $parentNodeId);
    }

    /**
     * @param  array<string, mixed>  $run
     */
    protected function advanceStaticHierarchical(
        SwarmExecutionState $state,
        array $run,
        string $token,
        RunContext $context,
        int $stepLeaseSeconds,
        int $expectedStepIndex,
    ): ?DurableHierarchicalStepResult {
        return $this->staticHierarchical->runStep(
            $state,
            $run,
            $token,
            $context,
            $stepLeaseSeconds,
            $expectedStepIndex,
            function (array $run, string $token, RunContext $context, int $stepLeaseSeconds, ?string $parentNodeId): void {
                $this->failCurrentRunFromBranchFailures($run, $token, $context, $stepLeaseSeconds, $parentNodeId);
            },
        );
    }

    /**
     * @param  array<string, mixed>  $run
     */
    protected function advanceHierarchical(
        SwarmExecutionState $state,
        array $run,
        string $token,
        RunContext $context,
        int $stepLeaseSeconds,
        int $expectedStepIndex,
    ): ?DurableHierarchicalStepResult {
        return $this->hierarchical->runStep(
            $state,
            $run,
            $token,
            $context,
            $stepLeaseSeconds,
            $expectedStepIndex,
            function (array $run, string $token, RunContext $context, int $stepLeaseSeconds, ?string $parentNodeId): void {
                $this->failCurrentRunFromBranchFailures($run, $token, $context, $stepLeaseSeconds, $parentNodeId);
            },
        );
    }
}
