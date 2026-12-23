<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Contracts;

use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableChildSwarmCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableSignalHandler;
use BuiltByBerry\LaravelSwarm\Support\BranchWaitPayload;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use DateTimeInterface;

interface DurableRunStore
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function create(array $payload): void;

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $runId): ?array;

    public function assertReady(): void;

    public function acquireLease(string $runId, int $expectedStepIndex, int $stepTimeoutSeconds): ?string;

    public function assertOwned(string $runId, string $executionToken): void;

    public function markRunning(string $runId, string $executionToken, int $currentStepIndex): void;

    public function releaseForNextStep(string $runId, string $executionToken, int $nextStepIndex): void;

    /**
     * Move a leased run to `waiting` at a branch boundary: write its context and branch
     * rows and release its lease. Lock the run row before writing anything else — the
     * order the wait releases take (wait row, then run row, then the context and history
     * they publish) — so a wait closing while the run fans out waits for the fan-out
     * instead of deadlocking with it. A caller must not write the run's context or history
     * row earlier in the same transaction.
     *
     * Before it writes the context, it merges what wait closers committed since the step
     * loaded its context (DurableCloserOutcomes::KEYS: signal payloads, wait outcomes,
     * child statuses and dispatched children) from a locking read of the context row into
     * `$payload->context`, in place: the row's entry wins for the same wait or child.
     * Callers read the merged keys back from `$payload->context` for the history and the
     * boundary decision that follow (#652). An implementation that writes the older
     * context instead erases them.
     *
     * A close of the run can also run inside this call, in the same transaction, between
     * that read and the write (a query listener or a hook). The write must keep it (#733);
     * see DatabaseDurableRunStore::writeStepContext().
     */
    public function waitForBranches(string $runId, BranchWaitPayload $payload): void;

    /**
     * Move a run waiting at its branch boundary to `pending` so its join can run.
     * Refuse (return false) while the run has an open wait — a signal wait, or a child
     * swarm's `child:<id>` wait: the join must not run past it. Decide from a locked read
     * of the run's open waits taken before the run row is written (the order the wait
     * releases use). Also returns false when the run is not waiting at `$nextStepIndex`.
     * See docs/durable-execution.md#durable-hierarchical-parallel-flow for how runs at a
     * join are released.
     */
    public function releaseWaitingRunForJoin(string $runId, int $nextStepIndex): bool;

    /**
     * @param  array<int, string>  $nodeIds
     * @return array<string, string>
     */
    public function hierarchicalNodeOutputsFor(string $runId, array $nodeIds): array;

    public function storeHierarchicalNodeOutput(string $runId, string $nodeId, string $output, int $ttlSeconds): void;

    /**
     * Before it writes `$context`, it merges what wait closers wrote to the context row
     * into it, in place, as waitForBranches() does, and keeps a close of the run that runs
     * inside this call in the same transaction (#733). The caller reads the merged keys
     * back from `$context`.
     *
     * @param  array<string, mixed>  $routeCursor
     * @param  array<string, mixed>|null  $routePlan
     * @param  array{node_id: string, output: string}|null  $nodeOutput
     * @param  array<int, string>  $clearBranchParentNodeIds  Parallel node ids whose persisted
     *                                                        branch rows are deleted atomically
     *                                                        with this checkpoint (loop back-edge).
     */
    public function checkpointHierarchicalStep(
        string $runId,
        string $executionToken,
        int $nextStepIndex,
        RunContext $context,
        int $ttlSeconds,
        array $routeCursor,
        ?array $routePlan = null,
        ?array $nodeOutput = null,
        ?int $totalSteps = null,
        array $clearBranchParentNodeIds = [],
    ): void;

    /**
     * @param  array<int, array<string, mixed>>  $branches
     */
    public function createBranches(string $runId, array $branches, int $ttlSeconds): void;

    /**
     * @return array<string, mixed>|null
     */
    public function findBranch(string $runId, string $branchId): ?array;

    /**
     * Operational branch read: decrypts branch input/output strictly (decrypt-or-throw,
     * independent of swarm.persistence.decrypt_failure_policy) so a wrong/rotated APP_KEY
     * fails a durable resume loudly rather than feeding null/ciphertext into it.
     *
     * @return array<int, array<string, mixed>>
     */
    public function branchesFor(string $runId, ?string $parentNodeId = null): array;

    public function acquireBranchLease(string $runId, string $branchId, int $stepTimeoutSeconds): ?string;

    public function assertBranchOwned(string $runId, string $branchId, string $executionToken): void;

    public function markBranchRunning(string $runId, string $branchId, string $executionToken): void;

    /**
     * @param  array<string, int|null>  $usage
     */
    public function markBranchCompleted(string $runId, string $branchId, string $executionToken, string $output, array $usage, int $durationMs): void;

    /**
     * @param  array{message?: string, class: class-string<\Throwable>}  $failure  `message` is omitted when the capture policy Skips failures.
     */
    public function markBranchFailed(string $runId, string $branchId, string $executionToken, array $failure): void;

    /**
     * @param  array<string, mixed>  $policy
     */
    public function scheduleBranchRetry(string $runId, string $branchId, string $executionToken, array $policy, int $attempt, ?DateTimeInterface $nextRetryAt): void;

    public function cancelBranches(string $runId, ?string $parentNodeId = null): void;

    /**
     * Include stale pending or running branches whose retry deadline has passed and whose lease has expired (#657).
     *
     * @return array<int, array<string, mixed>>
     */
    public function recoverableBranches(?string $runId = null, ?string $swarmClass = null, int $limit = 50, int $graceSeconds = 300): array;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function dueRetryBranches(?string $runId = null, ?string $swarmClass = null, int $limit = 50): array;

    public function markCompleted(string $runId, string $executionToken): void;

    /**
     * @param  array{message?: string, class: class-string<\Throwable>, timed_out?: bool, child_run_id?: string, child_swarm_class?: string}|null  $failure  `message` is omitted when the capture policy Skips failures.
     */
    public function markFailed(string $runId, string $executionToken, ?array $failure = null): void;

    /**
     * Record a retry of the run's current step and release the step's lease. The run
     * becomes `pending`, or stays `waiting` while it has an open wait (a held retry,
     * #653); a store that holds must, when the last wait closes, make the run `pending`
     * and clear a `next_retry_at` that has passed. See UPGRADING.md, "A step that fails
     * over its own open wait holds its retry".
     *
     * @param  array<string, mixed>  $policy
     */
    public function scheduleRetry(string $runId, string $executionToken, array $policy, int $attempt, ?DateTimeInterface $nextRetryAt): void;

    public function markPaused(string $runId, string $executionToken): void;

    public function markCancelled(string $runId, string $executionToken): void;

    public function pause(string $runId): bool;

    /**
     * Move a paused run back to `waiting` when it still has something to wait on —
     * an open wait row (a signal wait, or a child swarm's `child:<id>` wait) or
     * branch work under its current node — and to `pending` otherwise. Decide from
     * a locked read of the run's open waits taken before the run row is written
     * (the order the wait releases use), so a wait released concurrently cannot
     * leave the run waiting on nothing. Observe wait_generation before that locking
     * scan, then lock the run; take no wait lock after the run lock. If the scan
     * found no open wait and the locked generation differs, throw
     * \BuiltByBerry\LaravelSwarm\Exceptions\DurableWaitSetChangedException without
     * writing anything, so the caller retries from a fresh transaction.
     * Returns false when the run is not paused.
     */
    public function resume(string $runId): bool;

    public function cancel(string $runId): bool;

    /**
     * Include stale pending or running runs whose retry deadline has passed and whose lease has expired (#657).
     *
     * @return array<int, array<string, mixed>>
     */
    public function recoverable(?string $runId = null, ?string $swarmClass = null, int $limit = 50, int $graceSeconds = 300): array;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function dueRetries(?string $runId = null, ?string $swarmClass = null, int $limit = 50): array;

    /**
     * Runs waiting at a branch boundary whose branches are all terminal, idle past the
     * grace window. A run with an open wait is held at its join, so it is excluded —
     * before `$limit` applies, so held runs neither fill the sweep nor are reselected
     * every pass.
     *
     * @return array<int, array<string, mixed>>
     */
    public function recoverableWaitingJoins(?string $runId = null, ?string $swarmClass = null, int $limit = 50, int $graceSeconds = 300): array;

    /**
     * Queued-hierarchical resumes stranded after a worker died while holding the
     * continuation lease. That lease lives on the run-history row (status flips to
     * 'running' with a stamped leased_until) while the durable run stays 'pending',
     * so this joins the unfinished QueueHierarchicalParallel durable run to its
     * history row that is 'running' with a lease expired past the grace window. A run
     * still at step index 0 is returned only once its own durable leased_until is null or
     * past (#756): its worker may still be saving its first parallel group.
     *
     * @return array<int, array<string, mixed>>
     */
    public function recoverableQueuedResumes(?string $runId = null, ?string $swarmClass = null, int $limit = 50, int $graceSeconds = 300): array;

    public function markRecoveryDispatched(string $runId): void;

    public function markRetryRecoveryDispatched(string $runId): void;

    public function markBranchRecoveryDispatched(string $runId, string $branchId): void;

    public function markBranchRetryRecoveryDispatched(string $runId, string $branchId): void;

    public function updateQueueRouting(string $runId, ?string $connection, ?string $queue): void;

    /**
     * @param  array<string, bool|int|float|string|null>  $labels
     */
    public function updateLabels(string $runId, array $labels): void;

    /**
     * @return array<string, bool|int|float|string|null>
     */
    public function labels(string $runId): array;

    /**
     * @param  array<string, bool|int|float|string|null>  $labels
     * @return array<int, string>
     */
    public function runIdsForLabels(array $labels, int $limit = 50): array;

    /**
     * @param  array<string, mixed>  $details
     */
    public function updateDetails(string $runId, array $details): void;

    /**
     * @return array<string, mixed>
     */
    public function details(string $runId): array;

    /**
     * @return array<string, mixed>
     */
    public function recordSignal(string $runId, string $name, mixed $payload = null, ?string $idempotencyKey = null): array;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function signals(string $runId): array;

    /**
     * Open a named wait on the run. A store that refuses a wait close it cannot prove
     * complete (see releaseWaitWithSignal()) must record, with each wait it creates,
     * what it needs to tell later whether a transaction sees every wait created on the
     * run. A store should refuse, before it writes anything, a wait on a queued
     * hierarchical run whose first parallel group has not been saved (#740): such a run
     * has no boundary to wait at.
     *
     * @see DatabaseDurableRunStore::createWait()
     *
     * @param  array<string, mixed>  $metadata
     */
    public function createWait(string $runId, string $name, ?string $reason = null, ?int $timeoutSeconds = null, array $metadata = []): void;

    /**
     * Close the named open wait with a signal: every open wait of the name closes,
     * consumes the signal and is linked to it. Returns true when at least one wait was
     * closed (#664: several are one close, decided as a single one). When it was the
     * run's last open wait,
     * a run waiting at a branch boundary (branch rows under its current node) stays
     * `waiting` — its join is released through releaseWaitingRunForJoin() — and any
     * other waiting run moves to `pending`. The same holds for
     * releaseWaitWithOutcome() and releaseTimedOutWait().
     *
     * When the run's last visible wait closes but this transaction cannot prove it sees
     * every wait created on the run, throw
     * \BuiltByBerry\LaravelSwarm\Exceptions\DurableWaitSetChangedException instead;
     * nothing written by the call persists, and the caller retries from a fresh
     * transaction.
     *
     * @see DurableSignalHandler for a signal
     * @see DurableChildSwarmCoordinator::reconcileTerminalChildrenForParent() for a child outcome
     */
    public function releaseWaitWithSignal(string $runId, string $name, int $signalId): bool;

    /**
     * Close the named open wait with an outcome (a child swarm finishing), with the
     * same last-wait rule as releaseWaitWithSignal(). Returns true when its update reports at
     * least one affected row among the open waits of the name. Only a status that moves the row
     * out of `waiting` (every `child_*` status the package writes) closes it; another
     * status can leave it open.
     *
     * @param  array<string, mixed>  $outcome
     */
    public function releaseWaitWithOutcome(string $runId, string $name, string $status, array $outcome): bool;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function waits(string $runId): array;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function recoverableWaitTimeouts(?string $runId = null, ?string $swarmClass = null, int $limit = 50): array;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function recoverableTimedOutWaits(?string $runId = null, ?string $swarmClass = null, int $limit = 50): array;

    /**
     * Close the named wait as timed out, with the same last-wait rule as
     * releaseWaitWithSignal(). Every open wait of the name whose deadline has passed
     * closes; one still within its deadline stays open. Returns true when at least one
     * was closed.
     */
    public function releaseTimedOutWait(string $runId, string $name): bool;

    /**
     * @param  array<string, mixed>  $progress
     */
    public function recordProgress(string $runId, ?string $branchId, array $progress): void;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function progress(string $runId): array;

    /**
     * `$contextPayload` is the capture/evidence view of the child's context, so it is
     * redacted when `swarm.capture.*` says so. It is not what recovery starts the child
     * with: the bundled database store keeps that separately.
     *
     * Repeating a run id replaces an intent nobody has started. It must leave a claimed or
     * completed child as it is: reset to pending with its claim kept, the child is never
     * started and its parent waits forever.
     *
     * @param  array<string, mixed>  $contextPayload
     */
    public function createChildRun(string $parentRunId, string $childRunId, string $childSwarmClass, string $waitName, array $contextPayload): void;

    /**
     * @return array<string, mixed>|null
     */
    public function childRunForChild(string $childRunId): ?array;

    /**
     * Claim a child run for dispatch, conditionally on it not already being claimed.
     *
     * This is a LEASE, not a brand: the winner is the only worker that may dispatch,
     * and it hands the claim back via {@see self::releaseChildRunDispatch()} on every
     * exit that does not leave a run actually dispatched. Returns true only for the
     * worker that took it.
     *
     * The claim does NOT expire. A worker killed uncatchably between claiming and
     * committing the child's run — SIGKILL on deploy, `queue:work --timeout`, OOM,
     * eviction — therefore leaves a claim nobody hands back, and that child is not
     * re-dispatched. That is a known, documented limitation. See UPGRADING.md.
     */
    public function markChildRunDispatched(string $childRunId, ?DateTimeInterface $dispatchedAt = null): bool;

    /**
     * Hand back a dispatch claim, matching the timestamp the caller stamped.
     *
     * Matching the stamped value — rather than merely "not null" — is what stops a
     * worker releasing a claim it does not own. Note the column is `timestamp(0)`, so
     * the match is second-granular: it distinguishes claims taken in different
     * seconds, not concurrent claims within one. That is sufficient here because only
     * the claim's winner ever calls this, and it calls it once; the guarantee rests on
     * the conditional claim above, and this match is the second line of defence.
     */
    public function releaseChildRunDispatch(string $childRunId, DateTimeInterface $dispatchedAt): bool;

    /**
     * Write a child run's status, optionally only from an expected set of statuses.
     *
     * Pass `$fromStatuses` to make the write conditional; it returns false when the
     * child has moved on, which means another worker owns its terminal state.
     *
     * @param  array<string, mixed>|null  $failure
     * @param  array<int, string>  $fromStatuses
     */
    public function updateChildRun(string $childRunId, string $status, ?string $output = null, ?array $failure = null, array $fromStatuses = []): bool;

    public function markChildTerminalEventDispatched(string $childRunId): bool;

    /**
     * Child intents awaiting dispatch: pending or running, and unclaimed.
     *
     * @return array<int, array<string, mixed>>
     */
    public function undispatchedChildRuns(?string $runId = null, ?string $swarmClass = null, int $limit = 50): array;

    /**
     * Waiting parents with a terminal child whose outcome is still owed: one row per
     * such child, selected only while the parent's wait for that child (the child's
     * `wait_name`) is still open. A child whose wait was already released — its outcome
     * delivered, or the wait timed out — is not selected, so a parent still at its
     * branch boundary is not returned again on every sweep. Apply this before the limit.
     *
     * @return array<int, array<string, mixed>>
     */
    public function parentsWaitingOnTerminalChildren(?string $runId = null, ?string $swarmClass = null, int $limit = 50): array;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function childRuns(string $runId): array;

    /**
     * @return array{reserved: bool, duplicate: bool, conflict: bool, in_flight: bool, record: array<string, mixed>|null}
     */
    public function reserveWebhookIdempotency(string $scope, string $idempotencyKey, string $requestHash): array;

    /**
     * @param  array<string, mixed>  $responsePayload
     */
    public function completeWebhookIdempotency(string $scope, string $idempotencyKey, string $runId, array $responsePayload): void;

    public function failWebhookIdempotency(string $scope, string $idempotencyKey): void;
}
