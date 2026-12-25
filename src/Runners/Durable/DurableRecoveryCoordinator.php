<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Runners\Durable;

use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmWaitTimedOut;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Runners\Durable\Concerns\RunsAfterOutermostCommit;
use BuiltByBerry\LaravelSwarm\Support\ApplicationTransactionBoundary;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Support\SafeReporting;
use BuiltByBerry\LaravelSwarm\Support\SwarmCapture;
use Closure;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * @internal
 */
class DurableRecoveryCoordinator
{
    use RunsAfterOutermostCommit;
    use SafeReporting;

    public function __construct(
        protected ConfigRepository $config,
        protected DurableRunStore $durableRuns,
        protected DatabaseRunHistoryStore $historyStore,
        protected ContextStore $contextStore,
        protected Dispatcher $events,
        protected SwarmCapture $capture,
        protected DurableRunContext $runs,
        protected DurableJobDispatcher $jobs,
        protected DurableChildSwarmCoordinator $children,
        protected LoggerInterface $logger,
        protected DurableBranchAdmission $admission,
        protected Connection $connection,
        protected DurableJoinRelease $joinRelease,
        protected Container $container,
    ) {}

    /**
     * $failParentFromBranches fails a run waiting at its join whose `fail_run` branch
     * failure was never settled (its branch worker stopped before failing the parent):
     * such a run is failed, never released to its join.
     *
     * A stranded run, waiting join or timed-out wait whose step fails is logged and left
     * for the next sweep, except inside an application transaction. There the failure is
     * rethrown and the sweep stops when the database reports, after a join step, that the
     * transaction has ended, as a MySQL deadlock ends it (#739), or when a wait-timeout
     * close cannot be rolled back to its own savepoint (#670): nothing after it is then
     * written outside a transaction.
     *
     * @param  callable(array<string, mixed>, RunContext, int): void  $failParentFromBranches
     * @return array<int, string>
     *
     * @throws Throwable when a join step has lost the application's transaction, or a wait-timeout
     *                   close inside it fails and its savepoint cannot be rolled back
     */
    public function recover(?string $runId, ?string $swarmClass, int $limit, callable $dispatchStep, callable $dispatchBranch, callable $failParentFromBranches): array
    {
        $runs = $this->durableRuns->recoverable(
            runId: $runId,
            swarmClass: $swarmClass,
            limit: $limit,
            graceSeconds: (int) $this->config->get('swarm.durable.recovery.grace_seconds', 300),
        );

        foreach ($runs as $run) {
            $dispatch = $dispatchStep($run['run_id'], (int) $run['next_step_index'], $run['queue_connection'], $run['queue_name']);
            unset($dispatch);

            $this->durableRuns->markRecoveryDispatched($run['run_id']);
        }

        $graceSeconds = (int) $this->config->get('swarm.durable.recovery.grace_seconds', 300);

        // With the bundled persistence, branches the fan-out cap is holding look
        // pending and unleased; exclude them before the limit applies. Any other
        // persistence recovers exactly as before.
        $branches = $this->admission->supported() && $this->durableRuns instanceof DatabaseDurableRunStore
            ? $this->durableRuns->recoverableBranchesExcluding(
                fn (array $runIds): array => $this->admission->heldBranchIdsFor($runIds),
                runId: $runId,
                swarmClass: $swarmClass,
                limit: $limit,
                graceSeconds: $graceSeconds,
            )
            : $this->durableRuns->recoverableBranches(
                runId: $runId,
                swarmClass: $swarmClass,
                limit: $limit,
                graceSeconds: $graceSeconds,
            );

        foreach ($branches as $branch) {
            $dispatch = $dispatchBranch($branch['run_id'], $branch['branch_id'], $branch['queue_connection'], $branch['queue_name']);
            unset($dispatch);
            $this->durableRuns->markBranchRecoveryDispatched($branch['run_id'], $branch['branch_id']);
        }

        $dueRetryRuns = $this->durableRuns->dueRetries(
            runId: $runId,
            swarmClass: $swarmClass,
            limit: $limit,
        );

        foreach ($dueRetryRuns as $run) {
            $dispatch = $dispatchStep($run['run_id'], (int) $run['next_step_index'], $run['queue_connection'], $run['queue_name']);
            unset($dispatch);
            $this->durableRuns->markRetryRecoveryDispatched($run['run_id']);
        }

        $dueRetryBranches = $this->durableRuns->dueRetryBranches(
            runId: $runId,
            swarmClass: $swarmClass,
            limit: $limit,
        );

        foreach ($dueRetryBranches as $branch) {
            $dispatch = $dispatchBranch($branch['run_id'], $branch['branch_id'], $branch['queue_connection'], $branch['queue_name']);
            unset($dispatch);
            $this->durableRuns->markBranchRetryRecoveryDispatched($branch['run_id'], $branch['branch_id']);
        }

        // Queued-hierarchical runs a pre-upgrade wait closer left `pending` at their
        // parallel boundary (#615) are put back at it first, then handled exactly as the
        // waiting joins below: released, failed for a `fail_run` branch, or left for
        // their last branch.
        // A repaired run is not selected again below in this sweep: the repair stamps its
        // updated_at, inside the waiting-join grace window. With no grace it can be, and
        // settling it twice is harmless — a second release finds nothing to release, and
        // run ids are de-duplicated on return.
        //
        // Inside an application transaction, every step of the two join phases is followed
        // by a check that it is still open (#739). One that is already gone here was lost
        // before these phases, and is left for the application to find, as before.
        $inTransaction = $this->connection->transactionLevel() > 0
            && ApplicationTransactionBoundary::isOpen($this->connection) === true;
        $strandedJoins = $this->repairStrandedQueuedHierarchicalJoins($runId, $swarmClass, $limit, $graceSeconds, $inTransaction);
        $this->stopIfTransactionEnded($inTransaction, 'selecting or repairing stranded joins');

        $waitingJoins = $this->durableRuns->recoverableWaitingJoins(
            runId: $runId,
            swarmClass: $swarmClass,
            limit: $limit,
            graceSeconds: (int) $this->config->get('swarm.durable.recovery.grace_seconds', 300),
        );
        $this->stopIfTransactionEnded($inTransaction, 'selecting waiting joins');

        // Runs this pass failed, tried to fail, or skipped — never released to a join:
        // kept out of the redispatched set.
        $failedJoinRunIds = [];

        foreach ([...$strandedJoins, ...$waitingJoins] as $run) {
            if (! $this->settleWaitingJoin($run, $failParentFromBranches, $inTransaction)) {
                $failedJoinRunIds[] = (string) $run['run_id'];
            }

            $this->stopIfTransactionEnded($inTransaction, 'settling a waiting join', (string) $run['run_id']);
        }

        $queuedResumes = $this->durableRuns->recoverableQueuedResumes(
            runId: $runId,
            swarmClass: $swarmClass,
            limit: $limit,
            graceSeconds: (int) $this->config->get('swarm.durable.recovery.grace_seconds', 300),
        );

        foreach ($queuedResumes as $run) {
            $this->jobs->dispatchQueuedHierarchicalResume($run);
            $this->durableRuns->markRecoveryDispatched($run['run_id']);
        }

        $timedOutWaits = $this->durableRuns->recoverableTimedOutWaits(
            runId: $runId,
            swarmClass: $swarmClass,
            limit: $limit,
        );

        foreach ($timedOutWaits as $wait) {
            $waitName = (string) $wait['wait_name'];

            // Closing the wait and publishing its outcome commit together: a join released
            // in between could start a continuation whose history lease this run's history
            // write would then clobber. A run fanning out at that moment takes the run row
            // first, so this waits for it rather than deadlocking with it. If the
            // close logs a failure and returns null, skip this candidate. A wait that
            // remains open and overdue can be selected on a later sweep. If rollback
            // to the closer's own savepoint fails, closeTimedOutWait() rethrows the
            // close failure and this sweep stops here (#670).
            $updated = $this->closeTimedOutWait($wait, $waitName);

            if ($updated === null) {
                continue;
            }

            $this->events->dispatch(new SwarmWaitTimedOut(
                runId: $wait['run_id'],
                swarmClass: $wait['swarm_class'],
                topology: $wait['topology'],
                waitName: $waitName,
                executionMode: $this->runs->publicLifecycleExecutionMode($wait),
            ));

            if ($this->runs->closerDispatchesStep($updated)) {
                $dispatch = $dispatchStep($wait['run_id'], (int) $updated['next_step_index'], $updated['queue_connection'], $updated['queue_name']);
                unset($dispatch);
                $this->durableRuns->markRecoveryDispatched($wait['run_id']);
            } elseif ($updated['status'] === 'waiting') {
                // Still at its branch boundary (or another wait is open): release the join
                // if it is ready, now that the closure has committed.
                $this->joinRelease->releaseAfterCommit($wait['run_id']);
            }
        }

        // First the children nothing recorded as ended, then those recorded and not delivered.
        $toldParentIds = [
            ...($this->durableRuns instanceof DatabaseDurableRunStore
                ? $this->deliverEndedChildren($this->durableRuns, $runId, $swarmClass, $limit, $graceSeconds)
                : []),
            ...$this->deliverTerminalChildren($runId, $swarmClass, $limit),
        ];

        // Past the grace period, so not the step a delivery above has just queued.
        $requiredChildRuns = $this->durableRuns instanceof DatabaseDurableRunStore
            ? $this->durableRuns->waitingOnFailedRequiredChild($runId, $swarmClass, $limit, $graceSeconds)
            : [];

        foreach ($requiredChildRuns as $run) {
            $dispatch = $dispatchStep($run['run_id'], (int) $run['next_step_index'], $run['queue_connection'], $run['queue_name']);
            unset($dispatch);
            $this->durableRuns->markWaitingRecoveryDispatched($run['run_id']);
        }

        $childParentIds = $this->durableRuns instanceof DatabaseDurableRunStore
            ? $this->recoverChildIntents($this->durableRuns, $runId, $swarmClass, $limit, $graceSeconds)
            : $this->recoverChildIntentsFromEvidence($runId, $swarmClass, $limit);

        // Fan-out cap liveness net: release held branches into free slots of every
        // run holding some, e.g. after a worker died between a branch's commit and
        // its reconcile. Never releases past a run's cap.
        $admitted = $this->admission->reconcileHeldRuns($runId, $swarmClass);

        return array_values(array_unique(array_merge(
            $admitted,
            array_map(static fn (array $run): string => $run['run_id'], $runs),
            array_map(static fn (array $branch): string => $branch['run_id'], $branches),
            array_map(static fn (array $run): string => $run['run_id'], $dueRetryRuns),
            array_map(static fn (array $branch): string => $branch['run_id'], $dueRetryBranches),
            array_values(array_diff(array_map(static fn (array $run): string => $run['run_id'], [...$strandedJoins, ...$waitingJoins]), $failedJoinRunIds)),
            array_map(static fn (array $run): string => $run['run_id'], $queuedResumes),
            array_map(static fn (array $run): string => $run['run_id'], $timedOutWaits),
            $toldParentIds,
            array_map(static fn (array $run): string => $run['run_id'], $requiredChildRuns),
            $childParentIds,
        )));
    }

    /**
     * Tell the parents of children whose own run ended without it being recorded on the
     * child (#717). One that fails does not count against the limit, so children that can
     * never be delivered do not keep the others waiting.
     *
     * @return array<int, string> The parents told.
     */
    protected function deliverEndedChildren(DatabaseDurableRunStore $store, ?string $runId, ?string $swarmClass, int $limit, int $graceSeconds): array
    {
        $parentRunIds = [];
        $lastId = 0;

        while (count($parentRunIds) < $limit) {
            $children = $store->endedChildRunCandidates($graceSeconds, $runId, $swarmClass, $limit - count($parentRunIds), $lastId);

            if ($children === []) {
                break;
            }

            foreach ($children as $child) {
                $lastId = $child['id'];

                if ($this->deliverChildOutcome(
                    fn () => $this->children->deliverEndedChild($store, $child['child_run_id']),
                    ['parent_run_id' => $child['parent_run_id'], 'child_run_id' => $child['child_run_id']],
                )) {
                    $parentRunIds[] = $child['parent_run_id'];
                }
            }
        }

        return $parentRunIds;
    }

    /**
     * Tell the parents still waiting on a child recorded as ended. As above, the bundled
     * store's sweep goes past a parent that cannot be told.
     *
     * @return array<int, string> The parents told.
     */
    protected function deliverTerminalChildren(?string $runId, ?string $swarmClass, int $limit): array
    {
        $store = $this->durableRuns;
        $told = [];
        $tried = [];

        do {
            $remaining = $limit - count($told);
            $parents = $store instanceof DatabaseDurableRunStore
                ? $store->parentsWaitingOnTerminalChildrenExcept($tried, $runId, $swarmClass, $remaining)
                : $store->parentsWaitingOnTerminalChildren(runId: $runId, swarmClass: $swarmClass, limit: $remaining);
            $failed = false;

            foreach ($parents as $parent) {
                $tried[] = (string) $parent['run_id'];

                if ($this->deliverChildOutcome(
                    fn () => $this->children->reconcileTerminalChildrenForParent($parent, logListenerFailures: true),
                    ['parent_run_id' => $parent['run_id']],
                )) {
                    $told[] = (string) $parent['run_id'];
                } else {
                    $failed = true;
                }
            }
        } while ($failed && count($told) < $limit && $store instanceof DatabaseDurableRunStore);

        return $told;
    }

    /**
     * Inside an application transaction the failure reaches the caller, as it always has:
     * the database may already have ended that transaction, and going on would hide it.
     *
     * @param  Closure(): void  $deliver
     * @param  array<string, mixed>  $logContext
     */
    protected function deliverChildOutcome(Closure $deliver, array $logContext): bool
    {
        try {
            $deliver();

            return true;
        } catch (Throwable $exception) {
            if ($this->connection->transactionLevel() > 0) {
                throw $exception;
            }

            // Never the raw message: a database error carries the bound prompt or output.
            $this->safeLog($this->logger, 'warning', 'laravel-swarm: could not deliver a durable child outcome to its parent; the next sweep retries it.', [
                ...$logContext,
                'exception_class' => $exception::class,
            ]);

            return false;
        }
    }

    /**
     * Start, or fail, the children their parents never started, and return those parents'
     * run ids. The candidates carry no payload, so one undecryptable row cannot abort the
     * cross-run batch. Each child's input is opened strictly on its own: a wrong/rotated
     * APP_KEY skips that child (it stays pending, is swept again next pass, and can be
     * started once the key is corrected).
     *
     * @return array<int, string>
     */
    protected function recoverChildIntents(DatabaseDurableRunStore $store, ?string $runId, ?string $swarmClass, int $limit, int $graceSeconds): array
    {
        $parentRunIds = [];

        foreach ($store->undispatchedChildRunCandidates($graceSeconds, $runId, $swarmClass, $limit) as $child) {
            if ($this->children->recoverChildIntent($store, $child, $graceSeconds)) {
                $parentRunIds[] = $child['parent_run_id'];
            }
        }

        // Children whose worker claimed them and died are failed, never started. Not inside
        // an application's transaction: its older snapshot could hide a run that exists.
        $this->runAfterOutermostCommit(function () use ($store, $runId, $swarmClass, $limit, $graceSeconds, &$parentRunIds): void {
            try {
                foreach ($store->strandedChildRunCandidates($graceSeconds, $runId, $swarmClass, $limit) as $child) {
                    if ($this->children->failStrandedChild($store, $child, $graceSeconds)) {
                        $parentRunIds[] = $child['parent_run_id'];
                    }
                }
            } catch (Throwable $exception) {
                $this->safeLog($this->logger, 'warning', 'laravel-swarm: could not settle durable children whose worker died while starting them; the next sweep retries.', [
                    'exception' => $exception::class,
                    'message' => $exception->getMessage(),
                ]);
            }
        });

        return $parentRunIds;
    }

    /**
     * The same for a store that keeps only the evidence view.
     *
     * @return array<int, string>
     */
    protected function recoverChildIntentsFromEvidence(?string $runId, ?string $swarmClass, int $limit): array
    {
        $undispatchedChildren = $this->durableRuns->undispatchedChildRuns(runId: $runId, swarmClass: $swarmClass, limit: $limit);

        foreach ($undispatchedChildren as $child) {
            try {
                $strictChild = $this->durableRuns->childRunForChild((string) $child['child_run_id']);
            } catch (SwarmException $exception) {
                $this->logger->warning('laravel-swarm: skipping undecryptable durable child during recovery; it will retry after APP_KEY is corrected.', [
                    'child_run_id' => $child['child_run_id'] ?? null,
                    'parent_run_id' => $child['parent_run_id'] ?? null,
                ]);

                continue;
            }

            if ($strictChild !== null) {
                $this->children->dispatchChildIntent($strictChild);
            }
        }

        return array_map(static fn (array $child): string => $child['parent_run_id'], $undispatchedChildren);
    }

    /**
     * Put back at their parallel boundary the queued-hierarchical runs a pre-upgrade
     * wait closer stranded `pending` there (#615), and return them as they now are.
     * Only the bundled persistence can: it alone can select and lock that shape. One
     * run that cannot be repaired is reported and skipped; the sweep goes on, unless the
     * application's transaction has ended ($inTransaction: one was open when they began).
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws Throwable when the application's transaction has ended
     */
    protected function repairStrandedQueuedHierarchicalJoins(?string $runId, ?string $swarmClass, int $limit, int $graceSeconds, bool $inTransaction = false): array
    {
        $store = $this->durableRuns;

        if (! $store instanceof DatabaseDurableRunStore) {
            return [];
        }

        // A selector that fails (a lock timeout, an engine error) loses only this phase
        // for this sweep; every other phase still recovers.
        try {
            $candidates = $store->strandedQueuedHierarchicalJoins($runId, $swarmClass, $limit, $graceSeconds);
        } catch (Throwable $exception) {
            $this->stopIfTransactionEnded($inTransaction, 'selecting stranded joins', cause: $exception);
            $this->safeLog($this->logger, 'warning', 'laravel-swarm: could not select queued-hierarchical runs stranded at their parallel boundary during recovery; they are retried on the next sweep.', [
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            return [];
        }

        $repaired = [];

        foreach ($candidates as $candidate) {
            $candidateId = $candidate['run_id'];

            // Checked before each run, so it covers however the one before it ended.
            $this->stopIfTransactionEnded($inTransaction, 'repairing stranded joins');

            try {
                $restored = $store->restoreStrandedQueuedHierarchicalJoin(
                    $candidateId,
                    $graceSeconds,
                    fn (): bool => $this->historyStore->restoreQueuedHierarchicalBoundaryWait($candidateId),
                );
                $run = $restored ? $store->find($candidateId) : null;
            } catch (Throwable $exception) {
                $this->stopIfTransactionEnded($inTransaction, 'repairing a stranded join', $candidateId, $exception);
                $this->safeLog($this->logger, 'warning', 'laravel-swarm: skipping a queued-hierarchical run stranded at its parallel boundary during recovery; it is retried on the next sweep.', [
                    'run_id' => $candidateId,
                    'swarm_class' => $candidate['swarm_class'],
                    'current_node_id' => $candidate['current_node_id'],
                    'exception' => $exception::class,
                    'message' => $exception->getMessage(),
                ]);

                continue;
            }

            if ($run === null) {
                continue;
            }

            $this->safeLog($this->logger, 'warning', 'laravel-swarm: recovery put a queued-hierarchical run stranded by a pre-upgrade wait closer back at its parallel boundary.', [
                'run_id' => $candidateId,
                'swarm_class' => $run['swarm_class'] ?? null,
                'current_node_id' => $run['current_node_id'] ?? null,
            ]);
            $repaired[] = $run;
        }

        return $repaired;
    }

    /**
     * Release a run waiting at its join, or fail it for an unsettled `fail_run` branch
     * failure. Returns false when the run was failed, was tried to be failed, or was
     * skipped — never released to its join — so it is kept out of the redispatched set.
     *
     * @param  array<string, mixed>  $run
     * @param  callable(array<string, mixed>, RunContext, int): void  $failParentFromBranches
     *
     * @throws Throwable when $inTransaction and the failure has ended the application's transaction
     */
    protected function settleWaitingJoin(array $run, callable $failParentFromBranches, bool $inTransaction = false): bool
    {
        $released = false;

        // One run whose context cannot be read (missing, or undecryptable after an
        // APP_KEY rotation), whose failure write throws, or whose release rolls back
        // must not stop the sweep: it is reported and skipped, and every other run
        // and phase still recovers.
        try {
            $owesFailure = $this->joinRelease->owesFailure($run);

            if ($owesFailure) {
                $failParentFromBranches(
                    $run,
                    $this->runs->loadContext($run['run_id']),
                    $this->runs->validateStepTimeoutSeconds((int) $run['step_timeout_seconds']),
                );
                $this->durableRuns->markRecoveryDispatched($run['run_id']);
                // Never released to its join, whether or not this pass failed it (the
                // fail path returns without failing a run another worker moved first).
                if (($this->durableRuns->find($run['run_id'])['status'] ?? null) === 'failed') {
                    $this->safeLog($this->logger, 'warning', 'laravel-swarm: recovery failed a durable parent whose fail_run branch failure was never settled; it was not released to its join.', [
                        'run_id' => $run['run_id'],
                        'swarm_class' => $run['swarm_class'] ?? null,
                        'current_node_id' => $run['current_node_id'] ?? null,
                    ]);
                }

                return false;
            }

            // Release and continuation intent commit together. Read this boundary's
            // branches again through the shared release, not the earlier branch sweep.
            $released = $this->joinRelease->releaseIfReady($run);

            if ($released) {
                $this->durableRuns->markRecoveryDispatched($run['run_id']);
            }
        } catch (Throwable $exception) {
            // A release made inside a transaction that has since ended is gone with it, so
            // this comes before the released case below.
            $this->stopIfTransactionEnded($inTransaction, 'settling a waiting join', (string) $run['run_id'], $exception);

            if ($released) {
                // The release and its continuation's outbox row already committed, so
                // the run was recovered: swarm:relay (or an eager push) delivers it.
                // Only its recovery bookkeeping was lost.
                $this->safeLog($this->logger, 'warning', 'laravel-swarm: recovery released a durable waiting join but could not record the recovery; swarm:relay delivers its continuation.', [
                    'run_id' => $run['run_id'],
                    'swarm_class' => $run['swarm_class'] ?? null,
                    'current_node_id' => $run['current_node_id'] ?? null,
                    'exception' => $exception::class,
                    'message' => $exception->getMessage(),
                ]);

                return true;
            }

            // Nothing was released (a failed release rolls back), so the run is still
            // waiting at its join and the next sweep selects it again.
            $this->safeLog($this->logger, 'warning', 'laravel-swarm: skipping a durable waiting join during recovery; it is retried on the next sweep.', [
                'run_id' => $run['run_id'],
                'swarm_class' => $run['swarm_class'] ?? null,
                'current_node_id' => $run['current_node_id'] ?? null,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            return false;
        }

        return true;
    }

    /**
     * Stop the sweep when the application's transaction was open as the join phases began
     * ($inTransaction) and the database now reports it ended: every later write would commit
     * on its own. Rethrows $cause, the failure as the step raised it, so the application's own
     * transaction handling sees it. Without a cause the loss was hidden from recovery (a
     * listener or a logger on the same connection caught it), and a SwarmException says so.
     *
     * @throws Throwable
     */
    private function stopIfTransactionEnded(bool $inTransaction, string $step, ?string $runId = null, ?Throwable $cause = null): void
    {
        if (! $inTransaction || ApplicationTransactionBoundary::isOpen($this->connection) !== false) {
            return;
        }

        $failure = $cause ?? new SwarmException('The application transaction ended while durable recovery was running inside it, and the failure that ended it did not reach recovery. Recovery stopped. Roll that transaction back and run it again.');

        $this->safeLog($this->logger, 'warning', 'laravel-swarm: the application transaction ended while recovery was running inside it; recovery stops and rethrows the failure: do not commit that transaction.', [
            'step' => $step,
            'run_id' => $runId,
            'exception' => $failure::class,
            'message' => $failure->getMessage(),
        ]);

        throw $failure;
    }

    /**
     * Close a timed-out wait and publish its outcome to the context and history in one
     * transaction. Returns the updated run, or null if no due wait was closed or
     * this method logged and skipped a failure.
     *
     * Inside an application transaction, ApplicationTransactionBoundary gives
     * the close its own savepoint. If the work fails and rollback to that
     * savepoint succeeds, the close's database changes are undone. A later
     * sweep can select a wait that remains open and overdue.
     *
     * If the boundary's onRollbackFailure callback fires, report both errors
     * and rethrow the exception received from the work (#670). The sweep stops
     * before the next wait. For all other caught failures, log and return null.
     * The same log-and-skip behavior applies outside an application transaction,
     * where the close is first tried up to three times on a database concurrency
     * error, such as the MySQL deadlock with a step checkpoint inserting its
     * declared wait (#662).
     *
     * Overrides must preserve these return, logging and exception semantics.
     * The join phases before it have no savepoint per step: stopIfTransactionEnded()
     * asks the database whether the transaction is still open instead (#739).
     *
     * @param  array<string, mixed>  $wait
     * @return array<string, mixed>|null
     *
     * @throws Throwable when the closure failed and its savepoint could not be rolled back
     */
    protected function closeTimedOutWait(array $wait, string $waitName): ?array
    {
        $rollbackFailure = null;

        try {
            return ApplicationTransactionBoundary::run(
                $this->connection,
                fn (): ?array => $this->connection->transaction(function () use ($wait, $waitName): ?array {
                    if (! $this->durableRuns->releaseTimedOutWait($wait['run_id'], $waitName)) {
                        return null;
                    }

                    // Only the context's metadata is written, over the row as it is when the write
                    // lands: another close of the run nested in this transaction is kept (#733).
                    $context = $this->runs->writeContextMetadata($wait['run_id'], $this->contextStore, static function (RunContext $context) use ($waitName): void {
                        $outcomes = is_array($context->metadata['durable_wait_outcomes'] ?? null) ? $context->metadata['durable_wait_outcomes'] : [];
                        $outcomes[$waitName] = ['status' => 'timed_out', 'payload' => null, 'timed_out' => true];
                        $context->mergeMetadata(['durable_wait_outcomes' => $outcomes]);
                    }, fn (RunContext $context) => $this->contextStore->put($this->capture->activeContext($context), $this->runs->ttlSeconds()));
                    // The run as it is after the publish: a close nested in it may have released
                    // the run, and the history and the caller follow that.
                    $updated = $this->runs->requireRun($wait['run_id']);
                    $this->historyStore->syncDurableState($wait['run_id'], $updated['status'], $this->capture->context($context), $context->metadata, $this->runs->ttlSeconds(), false, leaseSeconds: $this->runs->waitPublishLease($updated));

                    return $updated;
                }, 3),
                static function (Throwable $failure) use (&$rollbackFailure): void {
                    $rollbackFailure = $failure;
                },
            );
        } catch (Throwable $exception) {
            // The closure's savepoint could not be restored (after a MySQL deadlock it went with
            // the application's transaction): report both errors, then stop the sweep and let
            // the application's own transaction handling see the failure as it was raised.
            if ($rollbackFailure !== null) {
                $this->reportTimeoutRollbackFailure((string) $wait['run_id'], $waitName)($rollbackFailure, $exception);

                throw $exception;
            }

            $this->safeLog($this->logger, 'warning', 'laravel-swarm: skipping a timed-out durable wait during recovery; it is retried on the next sweep.', [
                'run_id' => $wait['run_id'],
                'wait_name' => $waitName,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Reports a savepoint that could not be rolled back after a failed wait timeout inside
     * an application transaction (after a real deadlock MySQL has already rolled the whole
     * transaction back): the application must not commit it. closeTimedOutWait() then
     * rethrows the close's failure, so this report is the one log line for it: it keeps the
     * savepoint's own error and, as the cause, the error the close failed with.
     *
     * @return Closure(Throwable, ?Throwable=): void
     */
    protected function reportTimeoutRollbackFailure(string $runId, string $waitName): Closure
    {
        return function (Throwable $rollbackFailure, ?Throwable $cause = null) use ($runId, $waitName): void {
            $this->safeLog($this->logger, 'warning', 'laravel-swarm: could not roll a failed durable wait timeout back to its savepoint inside the application transaction; recovery stops and rethrows the failure: do not commit that transaction.', [
                'run_id' => $runId,
                'wait_name' => $waitName,
                'exception' => $rollbackFailure::class,
                'message' => $rollbackFailure->getMessage(),
                'cause_exception' => $cause === null ? null : $cause::class,
                'cause_message' => $cause?->getMessage(),
            ]);
        };
    }
}
