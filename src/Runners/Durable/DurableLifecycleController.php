<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Runners\Durable;

use BuiltByBerry\LaravelSwarm\Audit\SwarmAuditDispatcher;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Enums\DurableLifecycleStatus;
use BuiltByBerry\LaravelSwarm\Events\SwarmCancelled;
use BuiltByBerry\LaravelSwarm\Events\SwarmPaused;
use BuiltByBerry\LaravelSwarm\Events\SwarmResumed;
use BuiltByBerry\LaravelSwarm\Exceptions\DurableWaitSetChangedException;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Responses\DurableCancelResult;
use BuiltByBerry\LaravelSwarm\Responses\DurablePauseResult;
use BuiltByBerry\LaravelSwarm\Responses\DurableResumeResult;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Support\SafeReporting;
use BuiltByBerry\LaravelSwarm\Support\SwarmCapture;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\DetectsConcurrencyErrors;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * @internal
 */
class DurableLifecycleController
{
    use DetectsConcurrencyErrors;
    use SafeReporting;

    private const RESUME_ATTEMPTS = 3;

    public function __construct(
        protected DurableRunStore $durableRuns,
        protected DatabaseRunHistoryStore $historyStore,
        protected ContextStore $contextStore,
        protected Dispatcher $events,
        protected Connection $connection,
        protected SwarmCapture $capture,
        protected DurableRunContext $runs,
        protected DurablePayloadCapture $payloads,
        protected DurableChildSwarmCoordinator $children,
        protected SwarmAuditDispatcher $audit,
        protected DurableEagerDispatcher $eager,
        protected LoggerInterface $logger,
    ) {}

    public function pause(string $runId): DurablePauseResult
    {
        $run = $this->runs->requireRun($runId);
        $context = null;
        $updated = null;

        $paused = $this->connection->transaction(function () use ($runId, &$context, &$updated): bool {
            if (! $this->durableRuns->pause($runId)) {
                return false;
            }

            $updated = $this->runs->requireRun($runId);

            if ($updated['status'] === 'paused') {
                // The paused history is published from this context. The run row is
                // written above, so a locking read here returns the latest committed
                // context, not an application transaction's older snapshot that
                // predates a fan-out.
                $context = $this->runs->loadContextForUpdate($runId);
                $this->historyStore->syncDurableState($runId, 'paused', $this->capture->context($context), $context->metadata, $this->runs->ttlSeconds(), false);
            }

            return true;
        });

        if (! $paused) {
            throw new SwarmException("Durable run [{$runId}] cannot be paused from status [{$run['status']}].");
        }

        if (is_array($updated) && $updated['status'] === 'paused' && $context !== null) {
            $this->events->dispatch(new SwarmPaused(
                runId: $runId,
                swarmClass: $updated['swarm_class'],
                topology: $updated['topology'],
                metadata: $this->payloads->eventMetadata($context),
                executionMode: $this->runs->publicLifecycleExecutionMode($updated),
            ));
        }
        $immediatelyPaused = is_array($updated) && $updated['status'] === 'paused';
        $this->audit->emit('durable.pause_requested', [
            'run_id' => $runId,
            'swarm_class' => $run['swarm_class'],
            'topology' => $run['topology'],
            'execution_mode' => $this->runs->publicLifecycleExecutionMode($run),
            'status' => $immediatelyPaused ? 'paused' : 'pause_scheduled',
            'immediately_paused' => $immediatelyPaused,
        ]);

        return new DurablePauseResult(
            runId: $runId,
            swarmClass: (string) $run['swarm_class'],
            topology: (string) $run['topology'],
            status: $immediatelyPaused ? DurableLifecycleStatus::Paused : DurableLifecycleStatus::PauseScheduled,
        );
    }

    /**
     * Resume a paused run. When the run resumes back into a waiting boundary —
     * branch work, an open signal wait, or a child swarm's wait — the returned
     * run row is handed to $dispatchWaiting so the boundary is re-armed; the
     * closure reports whether it re-armed one. Branch work is re-dispatched; a
     * signal or child wait is re-armed by the run being `waiting` again, which
     * is what lets a signal, the child's outcome or swarm:recover's timeout
     * release it.
     *
     * @param  callable(array<string, mixed>): bool  $dispatchWaiting
     */
    public function resume(string $runId, callable $dispatchWaiting): DurableResumeResult
    {
        $canRetry = $this->connection->transactionLevel() === 0;
        $run = $this->runs->requireRun($runId);

        if ($run['status'] !== 'paused') {
            throw new SwarmException("Durable run [{$runId}] cannot be resumed from status [{$run['status']}].");
        }

        $resumed = false;
        $context = null;
        $updated = null;

        // One budget for generation changes and database concurrency victims. Only
        // an outermost rollback gives MySQL a fresh snapshot for the next attempt.
        for ($attempt = 1; $attempt <= self::RESUME_ATTEMPTS; $attempt++) {
            $context = null;
            $updated = null;

            try {
                $resumed = $this->connection->transaction(function () use ($runId, $run, &$context, &$updated): bool {
                    if (! $this->durableRuns->resume($runId)) {
                        return false;
                    }

                    $updated = $this->runs->requireRun($runId);
                    $context = $this->runs->loadContextForUpdate($runId);
                    $this->historyStore->syncDurableState($runId, $updated['status'], $this->capture->context($context), $context->metadata, $this->runs->ttlSeconds(), false);

                    if ($updated['status'] === 'waiting') {
                        // Still waiting on something else, but a required child failed while it
                        // was paused: its step job fails it.
                        if ($this->durableRuns instanceof DatabaseDurableRunStore && $this->durableRuns->failedRequiredChild($runId) !== null) {
                            $this->eager->enqueueStep($runId, (int) $updated['next_step_index'], $updated['queue_connection'], $updated['queue_name']);
                        }

                        return true;
                    }

                    if (! $this->runs->isQueueHierarchicalParallel($updated)) {
                        $nextStepIndex = (int) ($updated['next_step_index'] ?? $run['next_step_index']);
                        $this->eager->enqueueStep($runId, $nextStepIndex, $updated['queue_connection'], $updated['queue_name']);
                    }

                    return true;
                }, attempts: 1);
                break;
            } catch (Throwable $exception) {
                // The store's resume transaction is nested in ours, so Laravel rethrows a
                // concurrency error from it as DeadlockException. That wrapper keeps an
                // integer code only, so a Postgres serialization failure ('40001')
                // arrives with code 0 and a message the detector does not match.
                if (! $exception instanceof DurableWaitSetChangedException
                    && ! $exception instanceof DeadlockException
                    && ! $this->causedByConcurrencyError($exception)) {
                    throw $exception;
                }

                if (! $canRetry) {
                    if ($exception instanceof DurableWaitSetChangedException) {
                        throw new SwarmException("Durable run [{$runId}] could not be resumed: a wait was opened on it concurrently; retry the resume outside this transaction.", previous: $exception);
                    }

                    throw $exception;
                }

                if ($attempt === self::RESUME_ATTEMPTS) {
                    $reason = $exception instanceof DurableWaitSetChangedException
                        ? 'waits on it kept changing'
                        : 'the database kept reporting concurrency conflicts';
                    throw new SwarmException("Durable run [{$runId}] could not be resumed: {$reason}; retry the resume.", previous: $exception);
                }

                if (! $exception instanceof DurableWaitSetChangedException) {
                    $this->backoffResumeConcurrencyRetry($attempt);
                }
            }
        }

        if (! $resumed || $context === null || ! is_array($updated)) {
            // The store's locked read found the run no longer paused. Outside an
            // application transaction this ordinary read is current and names the
            // status that won; inside one it can come from an older snapshot (MySQL
            // REPEATABLE READ) and still say paused, so name no status there.
            if (! $canRetry) {
                throw new SwarmException("Durable run [{$runId}] could not be resumed: it is no longer paused.");
            }

            $latest = $this->durableRuns->find($runId);
            if ($latest !== null) {
                throw new SwarmException("Durable run [{$runId}] cannot be resumed from status [{$latest['status']}].");
            }

            throw new SwarmException("Durable run [{$runId}] could not be resumed.");
        }

        $this->events->dispatch(new SwarmResumed(
            runId: $runId,
            swarmClass: $run['swarm_class'],
            topology: $run['topology'],
            metadata: $this->payloads->eventMetadata($context),
            executionMode: $this->runs->publicLifecycleExecutionMode($updated),
        ));
        $this->audit->emit('durable.resumed', [
            'run_id' => $runId,
            'swarm_class' => $run['swarm_class'],
            'topology' => $run['topology'],
            'execution_mode' => $this->runs->publicLifecycleExecutionMode($updated),
            'status' => 'resumed',
        ]);

        $waiting = $updated['status'] === 'waiting';
        $waitingBoundaryDispatched = $waiting ? $dispatchWaiting($updated) : false;

        return new DurableResumeResult(
            runId: $runId,
            swarmClass: (string) $run['swarm_class'],
            topology: (string) $run['topology'],
            status: $waiting ? DurableLifecycleStatus::Waiting : DurableLifecycleStatus::Resumed,
            waitingBoundaryDispatched: $waitingBoundaryDispatched,
        );
    }

    protected function backoffResumeConcurrencyRetry(int $attempt): void
    {
        usleep(random_int(5_000, 50_000) * $attempt);
    }

    public function cancel(string $runId, callable $cancelChild): DurableCancelResult
    {
        $run = $this->runs->requireRun($runId);

        if (in_array($run['status'], ['completed', 'failed', 'cancelled'], true)) {
            throw new SwarmException("Durable run [{$runId}] cannot be cancelled from status [{$run['status']}].");
        }

        $context = null;
        $updated = null;

        $cancelled = $this->connection->transaction(function () use ($runId, &$context, &$updated): bool {
            if (! $this->durableRuns->cancel($runId)) {
                return false;
            }

            $updated = $this->runs->requireRun($runId);

            if ($updated['status'] === 'cancelled') {
                // This context is written back whole and published as terminal
                // history. The run row is written above, so a locking read here
                // returns the latest committed context; an older snapshot would erase
                // what a fan-out committed since. Written conditionally (#733): a child's
                // outcome can still be delivered inside this transaction, as no status
                // gates it, and is kept.
                $context = $this->runs->loadContextForUpdate($runId);
                $this->runs->mergeAndPutContext($context, $this->contextStore, fn (RunContext $context): RunContext => $this->capture->terminalContext($context));
                $open = $this->historyStore->isOpen($runId);
                $this->historyStore->syncDurableState($runId, 'cancelled', $this->capture->context($context), $context->metadata, $this->runs->ttlSeconds(), true);

                if ($open) {
                    $this->historyStore->keepNestedCloses($runId, endedAs: 'cancelled');
                }
            }

            return true;
        });

        if (! $cancelled) {
            throw new SwarmException("Durable run [{$runId}] could not be cancelled.");
        }

        $immediatelyCancelled = is_array($updated) && $updated['status'] === 'cancelled';

        if ($immediatelyCancelled && $context !== null) {
            $this->children->cancelActiveChildren($runId, $cancelChild);

            $this->events->dispatch(new SwarmCancelled(
                runId: $runId,
                swarmClass: $updated['swarm_class'],
                topology: $updated['topology'],
                metadata: $this->payloads->eventMetadata($context),
                executionMode: $this->runs->publicLifecycleExecutionMode($updated),
            ));
        }
        $this->audit->emit('durable.cancel_requested', [
            'run_id' => $runId,
            'swarm_class' => $run['swarm_class'],
            'topology' => $run['topology'],
            'execution_mode' => $this->runs->publicLifecycleExecutionMode($run),
            'status' => $immediatelyCancelled ? 'cancelled' : 'cancel_scheduled',
            'immediately_cancelled' => $immediatelyCancelled,
        ]);

        if ($immediatelyCancelled) {
            // Last: a listener that throws here must not cost this run's own children their
            // cancellation. A run still executing tells its parent when its worker ends it.
            $this->tellParentOfCancelledRun($runId, $run['parent_run_id'] ?? null);
        }

        return new DurableCancelResult(
            runId: $runId,
            swarmClass: (string) $run['swarm_class'],
            topology: (string) $run['topology'],
            status: $immediatelyCancelled ? DurableLifecycleStatus::Cancelled : DurableLifecycleStatus::CancelScheduled,
        );
    }

    /**
     * The run is cancelled whether or not its parent can be told, so a failure to tell it is
     * logged and left to swarm:recover. Inside an application transaction it reaches the
     * caller instead: the database may already have ended that transaction.
     */
    protected function tellParentOfCancelledRun(string $runId, ?string $parentRunId): void
    {
        try {
            $this->children->markChildTerminalIfNeeded($runId, 'cancelled', null, null, logListenerFailures: true);
        } catch (Throwable $exception) {
            if ($this->connection->transactionLevel() > 0) {
                throw $exception;
            }

            // Never the raw message: a database error carries the bound prompt or output.
            $this->safeLog($this->logger, 'warning', 'laravel-swarm: a cancelled durable child could not be reported to its parent; swarm:recover retries it.', [
                'parent_run_id' => $parentRunId,
                'child_run_id' => $runId,
                'exception_class' => $exception::class,
            ]);
        }
    }

    public function updateQueueRouting(string $runId, ?string $connection, ?string $queue): void
    {
        $this->durableRuns->updateQueueRouting($runId, $connection, $queue);
    }
}
