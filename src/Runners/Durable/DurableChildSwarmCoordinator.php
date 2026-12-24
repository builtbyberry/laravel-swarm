<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Runners\Durable;

use BuiltByBerry\LaravelSwarm\Audit\SwarmAuditDispatcher;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\Swarm;
use BuiltByBerry\LaravelSwarm\Events\SwarmChildCompleted;
use BuiltByBerry\LaravelSwarm\Events\SwarmChildFailed;
use BuiltByBerry\LaravelSwarm\Events\SwarmChildStarted;
use BuiltByBerry\LaravelSwarm\Events\SwarmWaiting;
use BuiltByBerry\LaravelSwarm\Exceptions\DurableWaitSetChangedException;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Exceptions\UnrecoverableChildIntentException;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Responses\DurableChildRun;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\ApplicationTransactionBoundary;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Support\SafeReporting;
use BuiltByBerry\LaravelSwarm\Support\SwarmCapture;
use BuiltByBerry\LaravelSwarm\Support\SwarmPayloadLimits;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * @phpstan-import-type SwarmTaskInput from \BuiltByBerry\LaravelSwarm\Support\PhpStanTypeAliases
 *
 * @internal
 */
class DurableChildSwarmCoordinator
{
    use SafeReporting;

    protected mixed $afterChildIntentHook = null;

    public function __construct(
        protected DurableRunStore $durableRuns,
        protected DatabaseRunHistoryStore $historyStore,
        protected ContextStore $contextStore,
        protected Dispatcher $events,
        protected Connection $connection,
        protected SwarmCapture $capture,
        protected Application $application,
        protected DurableRunContext $runs,
        protected DurablePayloadCapture $payloads,
        protected DurableEagerDispatcher $eager,
        protected ConfigRepository $config,
        protected LoggerInterface $logger,
        protected SwarmAuditDispatcher $audit,
        protected DurableJoinRelease $joinRelease,
        protected SwarmPayloadLimits $limits,
    ) {}

    public function afterChildIntentForTesting(?callable $hook): void
    {
        $this->afterChildIntentHook = $hook;
    }

    /**
     * @param  string|array<string, mixed>|RunContext  $task
     * @param  (Closure(Closure(): void): void)|null  $deferEffects  Collect effects for later execution; null invokes them here.
     */
    public function dispatchChildSwarm(string $parentRunId, string $childSwarmClass, string|array|RunContext $task, ?string $dedupeKey = null, ?Closure $deferEffects = null, bool $required = false): DurableChildRun
    {
        $parent = $this->runs->requireRun($parentRunId);

        if ($required) {
            $this->ensureCanRequireChild($parent);
        }

        $swarm = $this->application->make($childSwarmClass);

        if (! $swarm instanceof Swarm) {
            throw new SwarmException("Unable to resolve child swarm [{$childSwarmClass}] from the container.");
        }

        $context = RunContext::fromTask($task);
        $context->mergeMetadata(['parent_run_id' => $parentRunId]);
        $waitName = $this->childWaitName($context->runId);

        $this->persistChildIntent($parent, $context, $childSwarmClass, $waitName, $dedupeKey, $deferEffects, $required);

        $dispatch = function () use ($parentRunId, $context, $childSwarmClass, $waitName): void {
            if (is_callable($this->afterChildIntentHook)) {
                ($this->afterChildIntentHook)($parentRunId, $context->runId);
            }

            $this->dispatchChildIntent([
                'parent_run_id' => $parentRunId,
                'child_run_id' => $context->runId,
                'child_swarm_class' => $childSwarmClass,
                'wait_name' => $waitName,
                'context_payload' => $context->toArray(),
                'status' => 'pending',
            ]);
        };

        if ($deferEffects !== null) {
            $deferEffects($dispatch);
        } else {
            $dispatch();
        }

        // Lineage only where the store offers it: a repeated dispatch can meet a child whose
        // stored input cannot be decrypted, and only its status is needed here.
        $child = $this->durableRuns instanceof DatabaseDurableRunStore
            ? $this->durableRuns->childRunLineageForChild($context->runId)
            : $this->durableRuns->childRunForChild($context->runId);

        return new DurableChildRun($parentRunId, $context->runId, $childSwarmClass, (string) ($child['status'] ?? 'pending'));
    }

    /**
     * Refuse a required child where its failure could not fail the parent, before anything is
     * written for it.
     *
     * @param  array<string, mixed>  $parent
     */
    protected function ensureCanRequireChild(array $parent): void
    {
        if (! $this->durableRuns instanceof DatabaseDurableRunStore) {
            throw new SwarmException("Cannot dispatch a required child swarm for durable run [{$parent['run_id']}]: required child swarms need the bundled database durable run store.");
        }

        if ($this->runs->isQueueHierarchicalParallel($parent)) {
            throw new SwarmException("Cannot dispatch a required child swarm for run [{$parent['run_id']}]: a queued hierarchical run cannot require a child swarm. Dispatch the parent with dispatchDurable().");
        }
    }

    /**
     * @param  array<string, mixed>  $parent
     * @param  (Closure(Closure(): void): void)|null  $deferEffects  Collect effects for later execution; null invokes them here.
     */
    protected function persistChildIntent(array $parent, RunContext $childContext, string $childSwarmClass, string $waitName, ?string $dedupeKey = null, ?Closure $deferEffects = null, bool $required = false): void
    {
        $parentRunId = (string) $parent['run_id'];
        $reason = "Waiting for child swarm [{$childContext->runId}].";
        $metadata = $this->payloads->payload([
            'child_run_id' => $childContext->runId,
            'child_swarm_class' => $childSwarmClass,
        ]);

        // After the capture policy, which may redact what it is given.
        if ($required) {
            $metadata[DatabaseDurableRunStore::CHILD_REQUIRED] = true;
        }

        // Prepared before the transaction: a context that cannot be encoded or sealed must
        // not cost the parent its checkpoint. Such a child is still dispatched below, or
        // refused there, exactly as it would be without the copy.
        $store = $this->durableRuns;
        $recoveryInput = $store instanceof DatabaseDurableRunStore ? $this->prepareRecoveryInput($store, $childContext) : null;

        $this->connection->transaction(function () use ($parent, $parentRunId, $childContext, $childSwarmClass, $waitName, $reason, $metadata, $dedupeKey, $store, $recoveryInput): void {
            $this->durableRuns->createWait($parentRunId, $waitName, $reason, null, $metadata);
            $this->durableRuns->createChildRun($parentRunId, $childContext->runId, $childSwarmClass, $waitName, $this->capture->context($childContext)->toArray());

            if ($store instanceof DatabaseDurableRunStore && $recoveryInput !== null) {
                $store->storeChildRecoveryInput($childContext->runId, $recoveryInput);
            }

            // The parent context is read only now, with a locking read, once createWait()
            // holds the parent run: a signal, child outcome or fan-out committed before that
            // lock is in the row this writes (#650). Read earlier, or from an application
            // transaction's older snapshot, the write would erase it. Only the metadata is
            // written, over the row as it is when the write lands, so a close of the parent
            // nested in this transaction is kept too (#733).
            $parentContext = $this->runs->writeContextMetadata($parentRunId, $this->contextStore, static function (RunContext $context) use ($dedupeKey, $childContext): void {
                $dispatched = is_array($context->metadata['durable_dispatched_child_swarms'] ?? null) ? $context->metadata['durable_dispatched_child_swarms'] : [];
                $dispatched[$dedupeKey ?? $childContext->runId] = true;
                $context->mergeMetadata(['durable_dispatched_child_swarms' => $dispatched]);
            }, fn (RunContext $context) => $this->contextStore->put($this->capture->activeContext($context), $this->runs->ttlSeconds()));
            $this->historyStore->syncDurableState($parentRunId, 'waiting', $this->capture->context($parentContext), $parentContext->metadata, $this->runs->ttlSeconds(), false, leaseSeconds: $this->runs->waitPublishLease($parent));
        }, 3);

        $notify = function () use ($parentRunId, $parent, $waitName, $reason, $metadata): void {
            $this->events->dispatch(new SwarmWaiting(
                runId: $parentRunId,
                swarmClass: $parent['swarm_class'],
                topology: $parent['topology'],
                waitName: $waitName,
                reason: $reason,
                metadata: $metadata,
                executionMode: $this->runs->publicLifecycleExecutionMode($parent),
            ));
        };

        if ($deferEffects !== null) {
            $deferEffects($notify);
        } else {
            $notify();
        }
    }

    /**
     * The stored value that tells recovery what it may start this child with: the sealed
     * context, or a marker that retention was refused or the context could not be kept.
     * Every intent gets one, so an intent whose input was withheld is never mistaken for
     * one written before the column existed.
     */
    protected function prepareRecoveryInput(DatabaseDurableRunStore $store, RunContext $childContext): string
    {
        try {
            if (! (bool) $this->config->get('swarm.durable.child_swarms.retain_input', true)
                || ! $this->capture->retainsActiveContextFor($childContext)) {
                return DatabaseDurableRunStore::CHILD_INPUT_WITHHELD;
            }

            // The checks the child's own durable dispatch makes: what it would refuse is
            // not worth keeping, and an oversized copy would fail this write instead.
            $this->limits->checkContextInput($childContext);
            $this->limits->checkMetadata($childContext->metadata);

            return $store->sealChildRecoveryInput(json_encode(
                $childContext->toArray(),
                // Unescaped: escaping stores most text outside ASCII at about twice its size.
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ));
        } catch (Throwable $exception) {
            $this->safeLog($this->logger, 'warning', 'laravel-swarm: could not keep the input of a durable child swarm for recovery; if its parent dies before starting it, the child is failed instead of recovered.', [
                'child_run_id' => $childContext->runId,
                'exception' => $exception::class,
            ]);

            return DatabaseDurableRunStore::CHILD_INPUT_UNAVAILABLE;
        }
    }

    /**
     * Start, or fail, a child whose parent committed its intent and never started it.
     *
     * The decision is read and acted on under the child's row lock, so it is the decision
     * stored with that same intent: a repeated dispatch under the same run id cannot swap
     * the row between the read and the claim, and a worker that dies before the commit
     * leaves no claim behind. The child is never started on the evidence view of an intent
     * that records its own decision, nor on a redacted one.
     *
     * Returns false when the child was left for a later sweep: its input is not available,
     * but its parent may still be starting it inline with the live input.
     *
     * @param  array{child_run_id: string, parent_run_id: string}  $candidate
     */
    public function recoverChildIntent(DatabaseDurableRunStore $store, array $candidate, int $graceSeconds): bool
    {
        $childRunId = $candidate['child_run_id'];
        $dispatchedAt = CarbonImmutable::now('UTC');

        try {
            /** @var array{child: array<string, mixed>|null, context: array<string, mixed>|null, reason: string|null, waiting: bool} $outcome */
            $outcome = $this->connection->transaction(function () use ($store, $childRunId, $dispatchedAt, $graceSeconds): array {
                $none = ['child' => null, 'context' => null, 'reason' => null, 'waiting' => false];
                $child = $store->lockUndispatchedChildRun($childRunId);

                if ($child === null) {
                    return $none;
                }

                // Started already, with its claim handed back: keep it claimed, as
                // dispatchChildIntent() does, and leave the run to its own recovery.
                if ($store->find($childRunId) !== null) {
                    $store->markChildRunDispatched($childRunId, $dispatchedAt);

                    return $none;
                }

                $input = $store->childRecoveryInput($childRunId);

                if ($input->context !== null) {
                    return $store->markChildRunDispatched($childRunId, $dispatchedAt)
                        ? ['child' => $child, 'context' => $input->context, 'reason' => null, 'waiting' => false]
                        : $none;
                }

                if (CarbonImmutable::parse((string) $child['updated_at'], 'UTC')->addSeconds($graceSeconds)->isAfter($dispatchedAt)) {
                    return [...$none, 'waiting' => true];
                }

                $reason = (string) $input->reason;

                return $store->updateChildRun($childRunId, 'failed', null, $this->failurePayload($this->unrecoverable($childRunId, $reason)), ['pending', 'running'])
                    ? ['child' => $child, 'context' => null, 'reason' => $reason, 'waiting' => false]
                    : $none;
            }, 3);
        } catch (SwarmException) {
            $this->logger->warning('laravel-swarm: skipping undecryptable durable child during recovery; it will retry after APP_KEY is corrected.', [
                'child_run_id' => $childRunId,
                'parent_run_id' => $candidate['parent_run_id'],
            ]);

            return true;
        }

        $child = $outcome['child'];

        if ($child === null) {
            return ! $outcome['waiting'];
        }

        if ($outcome['context'] !== null) {
            // The parent comes from the lineage: the start checks the child only when its
            // context names one, and kept evidence may not.
            $context = $outcome['context'];
            $context['metadata'] = [...(is_array($context['metadata'] ?? null) ? $context['metadata'] : []), 'parent_run_id' => (string) $child['parent_run_id']];

            $this->dispatchClaimedChild([...$child, 'context_payload' => $context], $dispatchedAt);

            return true;
        }

        $this->safeLog($this->logger, 'error', 'laravel-swarm: failed a durable child swarm that recovery cannot start, because the input its parent gave it is not available. Dispatch the work again if it is still needed.', [
            'parent_run_id' => $child['parent_run_id'],
            'child_run_id' => $childRunId,
            'child_swarm_class' => $child['child_swarm_class'],
            'reason' => $outcome['reason'],
        ]);

        $parent = $store->find((string) $child['parent_run_id']);

        if ($parent !== null) {
            $this->reconcileTerminalChildrenForParent($parent);
        }

        return true;
    }

    /**
     * Fail a child whose worker claimed it and died before its run existed, and continue
     * its parent. It is never started here: that worker may be slow rather than dead, so
     * the child's start and this failure are decided under the same row lock.
     *
     * The claim is kept, so a repeated dispatch under the same run id cannot reopen the
     * child to that worker. Returns whether the child was failed.
     *
     * @param  array{child_run_id: string, parent_run_id: string}  $candidate
     */
    public function failStrandedChild(DatabaseDurableRunStore $store, array $candidate, int $graceSeconds): bool
    {
        $childRunId = $candidate['child_run_id'];

        // A finished run can have been pruned before its outcome reached the child, so this
        // does not say that the child never ran.
        $exception = new UnrecoverableChildIntentException("The worker starting durable child swarm run [{$childRunId}] did not report back, and no run exists for it.");

        $child = $this->connection->transaction(function () use ($store, $childRunId, $graceSeconds, $exception): ?array {
            $child = $store->lockStrandedChildRun($childRunId, $graceSeconds);

            if ($child === null || $store->find($childRunId) !== null) {
                return null;
            }

            return $store->updateChildRun($childRunId, 'failed', null, $this->failurePayload($exception), ['pending', 'running']) ? $child : null;
        }, 3);

        if ($child === null) {
            return false;
        }

        $this->safeLog($this->logger, 'error', 'laravel-swarm: failed a durable child swarm whose worker claimed it and left no run. Dispatch the work again under a new run id if it is still needed.', [
            'parent_run_id' => $child['parent_run_id'],
            'child_run_id' => $childRunId,
            'child_swarm_class' => $child['child_swarm_class'],
        ]);

        $parent = $store->find((string) $child['parent_run_id']);

        if ($parent !== null) {
            $this->reconcileTerminalChildrenForParent($parent);
        }

        return true;
    }

    protected function unrecoverable(string $childRunId, string $reason): UnrecoverableChildIntentException
    {
        return new UnrecoverableChildIntentException("Durable child swarm run [{$childRunId}] was never started and cannot be recovered: {$reason}.");
    }

    /**
     * @param  array<string, mixed>  $child
     */
    public function dispatchChildIntent(array $child): void
    {
        $childRunId = (string) $child['child_run_id'];

        // The CLAIM is authoritative, not the error classifier. More than one worker can
        // arrive here for the same child: `swarm:recover` sweeps children the parent may be
        // inline-dispatching this instant, and the withoutOverlapping() the installer
        // scaffolds never serialises a sweep against that inline dispatch — it only
        // serialises sweep against sweep, and only when the schedule mutex's cache store is
        // shared and lock-capable. A manual `php artisan swarm:recover` is outside it
        // entirely. Winning this conditional update is what grants the right to dispatch —
        // exactly one worker wins however many arrive — so a duplicate start() is
        // unreachable rather than something we must recognise from a driver-specific
        // SQLSTATE after the fact. Everything below runs for the winner.
        $dispatchedAt = CarbonImmutable::now('UTC');

        if (! $this->durableRuns->markChildRunDispatched($childRunId, $dispatchedAt)) {
            return;
        }

        // A run row already exists for a child we just claimed: an earlier attempt
        // committed start() and then had its claim handed back without the run being
        // reaped. Do not dispatch it a second time; its execution is recoverable()'s
        // problem. SwarmChildStarted deliberately does NOT fire here —
        // start() commits the row inside a transaction but enqueues the job later, at
        // PendingDispatch destruct, so a row alone is not evidence anything is executing.
        // The claim is deliberately KEPT here rather than handed back: the run exists, so
        // the child genuinely is dispatched, and the claim is what stops the sweep
        // re-selecting it on every pass.
        if ($this->durableRuns->find($childRunId) !== null) {
            return;
        }

        $this->dispatchClaimedChild($child, $dispatchedAt);
    }

    /**
     * Start a child this worker holds the claim for.
     *
     * @param  array<string, mixed>  $child
     */
    protected function dispatchClaimedChild(array $child, CarbonImmutable $dispatchedAt): void
    {
        $childRunId = (string) $child['child_run_id'];
        $childSwarmClass = (string) $child['child_swarm_class'];
        // Use the caller-provided payload. First dispatch passes the live in-memory
        // RunContext (the real, unsealed input); recovery passes the context
        // recoverChildIntent() read strictly (decrypt-or-throw). Do NOT re-read the stored
        // context_payload for the operational input — that column is the capture/evidence
        // view and is `[redacted]` under swarm.capture.inputs=false.
        $contextPayload = is_array($child['context_payload'] ?? null) ? $child['context_payload'] : [];

        try {
            $swarm = $this->application->make($childSwarmClass);

            if (! $swarm instanceof Swarm) {
                throw new SwarmException("Unable to resolve child swarm [{$childSwarmClass}] from the container.");
            }

            $response = $this->application->make(SwarmRunner::class)->dispatchDurable($swarm, RunContext::fromPayload($contextPayload));
            unset($response);
        } catch (Throwable $exception) {
            $this->failDispatch($childRunId, $dispatchedAt, $child, $exception);

            return;
        }

        // Gated on the claim, so delivery is attempted at most once per child.
        // The child is already durable at this point; an application listener must
        // not turn its own notification failure into a parent retry or duplicate run.
        try {
            $this->events->dispatch(new SwarmChildStarted(
                parentRunId: (string) $child['parent_run_id'],
                childRunId: $childRunId,
                childSwarmClass: $childSwarmClass,
            ));
        } catch (Throwable $exception) {
            $failure = $this->capture->failureArray($exception);

            $this->logger->warning('laravel-swarm: a SwarmChildStarted listener failed after the child was dispatched; the event will not be retried.', [
                'parent_run_id' => $child['parent_run_id'] ?? null,
                'child_run_id' => $childRunId,
                'child_swarm_class' => $childSwarmClass,
                'exception_class' => $failure['class'],
                'exception_message' => $failure['message'] ?? null,
            ]);

            try {
                $this->audit->emit('child.started_delivery_failed', [
                    'parent_run_id' => $child['parent_run_id'] ?? null,
                    'child_run_id' => $childRunId,
                    'child_swarm_class' => $childSwarmClass,
                    'exception_class' => $failure['class'],
                    'exception_message' => $failure['message'] ?? null,
                ]);
            } catch (Throwable $auditException) {
                // The child is already durable. Evidence-delivery failure cannot
                // safely turn notification failure into a replayable parent error.
                $auditFailure = $this->capture->failureArray($auditException);
                $this->logger->error('laravel-swarm: child-start listener failure evidence could not be delivered; the dispatched child remains authoritative.', [
                    'parent_run_id' => $child['parent_run_id'] ?? null,
                    'child_run_id' => $childRunId,
                    'exception_class' => $auditFailure['class'],
                    'exception_message' => $auditFailure['message'] ?? null,
                ]);
            }
        }
    }

    /**
     * Resolve the failure of a dispatch this worker holds the claim for.
     *
     * @param  array<string, mixed>  $child
     */
    protected function failDispatch(string $childRunId, CarbonImmutable $dispatchedAt, array $child, Throwable $exception): void
    {
        // start() commits the run row inside a transaction and enqueues the job later, at
        // PendingDispatch destruct — so an exception raised on the way out lands here with
        // the row already persisted. Marking that child failed would bury a run that is
        // genuinely recoverable, which is the same reasoning the run-row gate above
        // applies. Hand the claim back and let recoverable() own it.
        if ($this->durableRuns->find($childRunId) !== null) {
            // Keep the claim: the run exists, so the child is dispatched and recovery owns
            // driving it. Handing the claim back here would put it straight back into the
            // sweep, which would re-claim, re-see the run, and release again on every pass.
            $this->logger->warning('laravel-swarm: durable child dispatch failed after its run was created; leaving it to recovery rather than failing it.', [
                'child_run_id' => $childRunId,
                'parent_run_id' => $child['parent_run_id'] ?? null,
                'exception' => $exception::class,
            ]);

            return;
        }

        // A dispatch failure is terminal: the child is failed and its parent told, rather
        // than retried by a later sweep.
        //
        // The write is conditional: the child may have completed under another worker while
        // this dispatch was failing, and a no-op means that worker owns its terminal state
        // and is already reconciling the parent.
        $failed = $this->durableRuns->updateChildRun($childRunId, 'failed', null, $this->failurePayload($exception), ['pending']);

        if (! $failed) {
            $this->logger->info('laravel-swarm: durable child dispatch failed but the child had already reached a terminal status; leaving reconciliation to its owner.', [
                'child_run_id' => $childRunId,
                'parent_run_id' => $child['parent_run_id'] ?? null,
                'exception' => $exception::class,
            ]);
        }

        // Recovery failed the child while this worker was starting it: its claim stays, so
        // that a repeated dispatch cannot undo a failure the parent may have been told.
        if (! $failed && $this->durableRuns instanceof DatabaseDurableRunStore) {
            $store = $this->durableRuns;

            $this->connection->transaction(function () use ($store, $childRunId, $dispatchedAt, $child): void {
                if ($store->lockChildRunStatus($childRunId) !== 'failed') {
                    $this->releaseClaim($childRunId, $dispatchedAt, $child);
                }
            });

            return;
        }

        $this->releaseClaim($childRunId, $dispatchedAt, $child);

        if (! $failed) {
            return;
        }

        $parent = $this->durableRuns->find((string) $child['parent_run_id']);

        if ($parent !== null) {
            $this->reconcileTerminalChildrenForParent($parent);
        }
    }

    /**
     * Hand this worker's dispatch claim back.
     *
     * A claim that cannot be handed back keeps the child from being dispatched again under
     * its run id, and no sweep clears it, so a failed release needs an actionable operator
     * signal.
     *
     * @param  array<string, mixed>  $child
     */
    protected function releaseClaim(string $childRunId, CarbonImmutable $dispatchedAt, array $child): void
    {
        if ($this->durableRuns->releaseChildRunDispatch($childRunId, $dispatchedAt)) {
            return;
        }

        $this->logger->warning('laravel-swarm: could not hand back a durable child dispatch claim; it will not be reclaimed automatically. Inspect and cancel the parent run. A replacement requires application-owned dispatch code and the original operational input.', [
            'child_run_id' => $childRunId,
            'parent_run_id' => $child['parent_run_id'] ?? null,
            'claimed_at' => $dispatchedAt->toIso8601String(),
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $failure
     * @param  bool  $logListenerFailures  See reconcileTerminalChildrenForParent().
     */
    public function markChildTerminalIfNeeded(string $childRunId, string $status, ?string $output, ?array $failure, bool $logListenerFailures = false): void
    {
        // Lineage only where the store offers it: a child started from its kept input must be
        // able to finish although its evidence cannot be decrypted.
        $child = $this->durableRuns instanceof DatabaseDurableRunStore
            ? $this->durableRuns->childRunLineageForChild($childRunId)
            : $this->durableRuns->childRunForChild($childRunId);

        if ($child === null || in_array($child['status'], ['completed', 'failed', 'cancelled'], true)) {
            return;
        }

        // The first outcome recorded stands: recovery may have failed the child since the
        // read above.
        $from = $this->durableRuns instanceof DatabaseDurableRunStore ? ['pending', 'running'] : [];

        if (! $this->durableRuns->updateChildRun($childRunId, $status, $output, $failure, $from) && $from !== []) {
            return;
        }

        $parent = $this->durableRuns->find((string) $child['parent_run_id']);

        if ($parent !== null) {
            $this->reconcileTerminalChildrenForParent($parent, $logListenerFailures);
        }
    }

    /**
     * Tell the parent about a child whose own run has ended without anything recording it
     * on the child (#717): its worker died in between, or a version before v0.30.0
     * cancelled it while it was idle.
     */
    public function deliverEndedChild(DatabaseDurableRunStore $store, string $childRunId): void
    {
        $outcome = $this->endedChildOutcome($store, $childRunId);

        if ($outcome !== null) {
            $this->markChildTerminalIfNeeded($childRunId, $outcome['status'], $outcome['output'], $outcome['failure'], logListenerFailures: true);
        }
    }

    /**
     * The outcome a child's worker would have recorded on it, read back from its ended run.
     *
     * @param  bool  $latest  Lock the child's rows to read what is committed now. Only where the
     *                        parent is held already: delivering takes the child before the parent.
     * @return array{status: string, output: string|null, failure: array<string, mixed>|null}|null
     */
    protected function endedChildOutcome(DatabaseDurableRunStore $store, string $childRunId, bool $latest = false): ?array
    {
        $ended = $store->endedRunOutcome($childRunId, $latest);

        if ($ended === null) {
            return null;
        }

        // The outcome is owed to the parent whether or not the output can be decrypted.
        [$output, $readable] = $ended['status'] === 'completed'
            ? $this->historyStore->outputForDisplay($childRunId, $latest)
            : [null, true];

        if (! $readable) {
            $this->safeLog($this->logger, 'warning', 'laravel-swarm: recording the outcome of a completed durable child without its output, which could not be decrypted.', [
                'child_run_id' => $childRunId,
            ]);
        }

        return ['status' => $ended['status'], 'output' => $output, 'failure' => $ended['failure']];
    }

    /**
     * A listener of the events below runs after the outcome is committed. Its error reaches
     * the caller, or with $logListenerFailures is logged, so that a sweep and a cancel count
     * the parent as told. Inside an application transaction it always reaches the caller.
     *
     * A child that cannot be delivered does not keep the parent's other children from being
     * delivered: the first such error is thrown after them, or at once inside an application
     * transaction, which the database may already have ended.
     *
     * @param  array<string, mixed>  $parent
     */
    public function reconcileTerminalChildrenForParent(array $parent, bool $logListenerFailures = false): void
    {
        // Lineage only where the store offers it: delivering an outcome never needs a
        // child's input or output, and one that cannot be decrypted must not stop it.
        $children = $this->durableRuns instanceof DatabaseDurableRunStore
            ? $this->durableRuns->childRunLineage($parent['run_id'])
            : $this->durableRuns->childRuns($parent['run_id']);
        $failed = null;

        foreach ($children as $child) {
            if (! in_array($child['status'], ['completed', 'failed', 'cancelled'], true)) {
                continue;
            }

            $waitName = (string) ($child['wait_name'] ?? $this->childWaitName((string) $child['child_run_id']));

            if (! $this->waitIsOpen($parent['run_id'], $waitName)) {
                continue;
            }

            try {
                $released = $this->reconcileTerminalChild($parent, $child, $waitName);
            } catch (DurableWaitSetChangedException $changed) {
                // The store refused to close the child's wait, writing nothing: this
                // transaction could not see every wait created on the parent. The wait stays
                // open and swarm:recover delivers the outcome on a later sweep; the parent's
                // other children, and the rest of the sweep, go on.
                $this->logger->warning('laravel-swarm: a durable child outcome was not delivered because the parent\'s waits changed; swarm:recover retries it on the next sweep.', [
                    'parent_run_id' => $parent['run_id'],
                    'child_run_id' => $child['child_run_id'],
                    'wait_name' => $waitName,
                    'message' => $changed->getMessage(),
                ]);

                continue;
            } catch (Throwable $exception) {
                if ($this->connection->transactionLevel() > 0) {
                    throw $exception;
                }

                $failed ??= $exception;

                continue;
            }

            // The event is announced once per child, on its first delivery. A wait of the
            // child opened again later still closes and continues the parent (#664), but
            // the child did not finish again.
            if (! $released) {
                continue;
            }

            try {
                if ($child['status'] === 'completed') {
                    $this->events->dispatch(new SwarmChildCompleted($parent['run_id'], (string) $child['child_run_id'], (string) $child['child_swarm_class']));
                } else {
                    $this->events->dispatch(new SwarmChildFailed($parent['run_id'], (string) $child['child_run_id'], (string) $child['child_swarm_class'], is_array($child['failure'] ?? null) ? $child['failure'] : null));
                }
            } catch (Throwable $exception) {
                if (! $logListenerFailures || $this->connection->transactionLevel() > 0) {
                    throw $exception;
                }

                // Never the raw message: it can carry a prompt or output.
                $this->safeLog($this->logger, 'warning', 'laravel-swarm: a SwarmChildCompleted or SwarmChildFailed listener failed after the outcome was delivered to the parent; the event will not be sent again.', [
                    'parent_run_id' => $parent['run_id'],
                    'child_run_id' => $child['child_run_id'],
                    'exception_class' => $exception::class,
                ]);
            }
        }

        if ($failed !== null) {
            throw $failed;
        }
    }

    /**
     * Deliver one terminal child's outcome to its parent in one transaction: close the
     * child's wait, publish the outcome to the context and history, and continue the
     * parent. Returns whether the child's outcome is to be announced as an event: false
     * when the wait was no longer open, or when the outcome was already delivered once.
     * Every close continues the parent, the second delivery to a child wait opened
     * again included (#664); only the event is announced once.
     *
     * Inside an application's own transaction — a recover() call the application makes
     * there, or a child run finishing there (a sync queue reaches this through
     * markChildTerminalIfNeeded()) — the delivery takes its own savepoint, as a signal's
     * acceptance does: a failure part-way (say a lock-wait timeout on the context write)
     * undoes the closed wait, the parent's move and the history together, without relying
     * on Laravel to roll the nested transaction back. The failure still reaches the caller,
     * so an application that catches it and commits commits none of the delivery; the wait
     * stays open and a later recovery delivers the outcome once.
     *
     * Outside an application transaction the delivery is tried up to three times on a
     * database concurrency error, such as the MySQL deadlock with a step checkpoint of the
     * parent inserting its declared wait (#662).
     *
     * @param  array<string, mixed>  $parent
     * @param  array<string, mixed>  $child
     */
    protected function reconcileTerminalChild(array $parent, array $child, string $waitName): bool
    {
        return ApplicationTransactionBoundary::run(
            $this->connection,
            fn (): bool => $this->connection->transaction(function () use ($parent, $child, $waitName): bool {
                if (! $this->durableRuns->releaseWaitWithOutcome($parent['run_id'], $waitName, 'child_'.$child['status'], [
                    'status' => $child['status'],
                    'child_run_id' => $child['child_run_id'],
                    'timed_out' => false,
                ])) {
                    return false;
                }

                $failsParent = $child['status'] !== 'completed'
                    && $this->durableRuns instanceof DatabaseDurableRunStore
                    && $this->durableRuns->failedRequiredChild((string) $parent['run_id'], $waitName) !== null;

                // Only the context's metadata is written, over the row as it is when the write
                // lands: another close of the parent nested in this transaction is kept (#733).
                $context = $this->runs->writeContextMetadata($parent['run_id'], $this->contextStore, static function (RunContext $context) use ($child): void {
                    $children = is_array($context->metadata['durable_child_runs'] ?? null) ? $context->metadata['durable_child_runs'] : [];
                    $children[$child['child_run_id']] = [
                        'status' => $child['status'],
                        'child_swarm_class' => $child['child_swarm_class'],
                    ];
                    $context->mergeMetadata(['durable_child_runs' => $children]);
                }, fn (RunContext $context) => $this->contextStore->put($this->capture->activeContext($context), $this->runs->ttlSeconds()));

                // History follows the parent: it stays waiting while another wait is open or
                // the parent is still at its branch boundary, and is written before any join
                // is released. While the parent is failing or being cancelled, this writes the
                // child's outcome only and leaves the history's ending to that writer (#737).
                $updated = $this->runs->requireRun($parent['run_id']);
                $this->historyStore->syncDurableState($parent['run_id'], $updated['status'], $this->capture->context($context), $context->metadata, $this->runs->ttlSeconds(), false, leaseSeconds: $this->runs->waitPublishLease($updated));

                // The marker decides only the event: the continuation below runs for every
                // close (#664).
                $firstDelivery = $this->durableRuns->markChildTerminalEventDispatched((string) $child['child_run_id']);

                // A required child that failed fails the parent at its next step job, which is
                // queued even while the parent waits on something else.
                if ($this->runs->closerDispatchesStep($updated) || ($failsParent && $updated['status'] === 'waiting')) {
                    $this->eager->enqueueStep($parent['run_id'], (int) $updated['next_step_index'], $updated['queue_connection'], $updated['queue_name']);
                } elseif ($updated['status'] === 'waiting') {
                    // Never inside this transaction: the join release locks the parent's other
                    // open waits, and this transaction already holds the parent row.
                    $this->joinRelease->releaseAfterCommit($parent['run_id']);
                }

                return $firstDelivery;
            }, 3),
            $this->reportChildRollbackFailure((string) $parent['run_id'], (string) $child['child_run_id'], $waitName),
        );
    }

    /**
     * Reports a savepoint that could not be rolled back after a failed child outcome
     * delivery inside an application transaction (after a real deadlock MySQL has already
     * rolled the whole transaction back): the application must not commit it.
     *
     * @return Closure(Throwable): void
     */
    protected function reportChildRollbackFailure(string $parentRunId, string $childRunId, string $waitName): Closure
    {
        return function (Throwable $rollbackFailure) use ($parentRunId, $childRunId, $waitName): void {
            $this->safeLog($this->logger, 'warning', 'laravel-swarm: could not roll a failed durable child outcome delivery back to its savepoint inside the application transaction; do not commit that transaction.', [
                'parent_run_id' => $parentRunId,
                'child_run_id' => $childRunId,
                'wait_name' => $waitName,
                'exception' => $rollbackFailure::class,
                'message' => $rollbackFailure->getMessage(),
            ]);
        };
    }

    public function cancelActiveChildren(string $parentRunId, callable $cancelChild): void
    {
        // Lineage only where the store offers it: a child that cannot be decrypted must not
        // keep the others from being cancelled.
        $store = $this->durableRuns;
        $children = $store instanceof DatabaseDurableRunStore
            ? $store->childRunLineage($parentRunId)
            : $store->childRuns($parentRunId);

        foreach ($children as $child) {
            if (in_array($child['status'], ['completed', 'failed', 'cancelled'], true)) {
                continue;
            }

            $childRunId = (string) $child['child_run_id'];

            try {
                $cancelChild($childRunId);
            } catch (SwarmException) {
                if (! $store instanceof DatabaseDurableRunStore) {
                    $store->updateChildRun($childRunId, 'cancelled');

                    continue;
                }

                // Its run is missing, or ended before it could be cancelled: that outcome
                // stands, and so does one recorded on the child meanwhile.
                $outcome = $this->endedChildOutcome($store, $childRunId, latest: true) ?? ['status' => 'cancelled', 'output' => null, 'failure' => null];
                $store->updateChildRun($childRunId, $outcome['status'], $outcome['output'], $outcome['failure'], ['pending', 'running']);
            }
        }
    }

    public function childWaitName(string $childRunId): string
    {
        return 'child:'.$childRunId;
    }

    protected function waitIsOpen(string $runId, string $name): bool
    {
        foreach ($this->durableRuns->waits($runId) as $wait) {
            if (($wait['name'] ?? null) === $name && ($wait['status'] ?? null) === 'waiting') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{message?: string, class: class-string<Throwable>}
     */
    protected function failurePayload(Throwable $exception): array
    {
        /** @var array{message?: string, class: class-string<Throwable>} $payload */
        $payload = $this->capture->failureArray($exception);

        return $payload;
    }
}
