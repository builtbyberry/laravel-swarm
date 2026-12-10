<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Runners\Durable;

use BuiltByBerry\LaravelSwarm\Contracts\DurableOutbox;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableBranch;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Support\SafeReporting;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Support\Carbon;
use RuntimeException;
use Throwable;

use function Illuminate\Support\enum_value;

/**
 * Pushes a durable advance job the moment the swarm transaction that wrote its
 * outbox entry commits, instead of waiting for swarm:relay (swarm.durable.eager_dispatch).
 *
 * Transaction boundary (DB then queue). A queue push cannot join a database
 * transaction, so this is deliberately eventually consistent, in this order:
 *
 *   1. The outbox entry is written inside the caller's swarm transaction with
 *      directDispatch, so the entry is born reserved and the relay leaves it alone.
 *   2. The push runs only after the swarm connection's outermost transaction
 *      commits, and is discarded if that transaction (or the savepoint that wrote
 *      the entry) rolls back — a worker can never see a job before its entry and
 *      state change are durable.
 *   3. The pushed job deletes the entry once it holds its lease.
 *
 * A failed, lost or skipped push is not an error to surface to the step: the
 * entry stays reserved, its reservation goes stale and the relay's ordinary
 * stale-reclaim dispatches it. A second push for the same step or branch is a
 * no-op because lease acquisition is a conditional update.
 *
 * enqueueStep() and enqueueBranch() decide once (directFor()) and use that decision
 * for both the write and the push, so a born-reserved entry is always pushed and a
 * relay-only entry never is. The checkpoint coordinator alone writes and pushes
 * separately (it must hold its pushes until the durable boundary is entered); it
 * records directFor() per entry at write time and calls step() / branch(), which
 * never re-decide.
 *
 * @internal
 */
class DurableEagerDispatcher
{
    use SafeReporting;

    public function __construct(
        protected Connection $connection,
        protected ConfigRepository $config,
        protected DurableJobDispatcher $jobs,
        protected Dispatcher $bus,
        protected DurableOutbox $outbox,
        protected Container $container,
    ) {}

    public function enabled(): bool
    {
        return (bool) $this->config->get('swarm.durable.eager_dispatch', false);
    }

    /**
     * Whether an entry bound for this queue connection is written for direct
     * dispatch. Never on a connection that can run the job inline (runsInProcess()):
     * a push there would run every step nested inside the previous one and inside
     * whatever request committed it. Those entries stay plain relay entries, exactly
     * as with the flag off. The deferred and background drivers are pushed as on any
     * other connection.
     */
    public function directFor(?string $queueConnection): bool
    {
        return $this->enabled() && ! $this->runsInProcess($queueConnection);
    }

    /**
     * Whether a job pushed on this queue connection (null: queue.default) can run
     * inline and the relay would deliver its row instead: the connection's driver is
     * sync, or it is a failover connection whose push can fall through to a sync
     * connection. A failover push tries its connections in order and moves on only
     * when one throws, so the walk stops at a member whose push does not throw: one
     * on the deferred, background or null driver (or a nested failover that reaches
     * one first) ends the chain there, and a sync member after it is never reached.
     * A member that cannot be resolved (missing or malformed config) throws in
     * Laravel too, so the walk moves past it.
     *
     * A connection name the relay would refuse (DatabaseDurableOutbox compares the
     * stored name strictly against the queue.connections keys, so `'1'` never
     * matches, nor `''` unless a literal `''` key is configured) is answered false: a relay row for it would be discarded. Every
     * other name is read as QueueManager reads it: an enum by its value, anything
     * falsy as queue.default, then by its string form, and `null` always as the null
     * driver. Decided from configuration alone, without resolving a queue, walking
     * iteratively and looking each connection up once. A driver registered with
     * Queue::extend() is not recognised here, whatever queue it builds, and neither is
     * a Queue::route() or Queue::forward() that sends a job without its own
     * connection elsewhere.
     */
    public function runsInProcess(?string $queueConnection): bool
    {
        // A config read that throws (a malformed queue config) leaves the push eager, as
        // before this check: classification never fails the checkpoint.
        try {
            if ($queueConnection !== null
                && ! in_array($queueConnection, array_keys((array) $this->config->get('queue.connections', [])), true)) {
                return false;
            }

            $visited = [];
            [$root, $members] = $this->classifyConnection($queueConnection, $visited);

            if ($root !== self::FAILOVER) {
                return $root === self::INLINE;
            }

            // Each frame: a failover connection's members and the next one to try.
            /** @var list<array{0: list<mixed>, 1: int}> $frames */
            $frames = [[$members, 0]];

            while ($frames !== []) {
                $top = count($frames) - 1;
                $chain = $frames[$top][0];
                $next = $frames[$top][1];

                if ($next >= count($chain)) {
                    // Every member can throw: this failover push throws, and the chain
                    // above it moves on to its next member.
                    array_pop($frames);

                    continue;
                }

                $frames[$top][1] = $next + 1;
                [$member, $members] = $this->classifyConnection($chain[$next], $visited);

                if ($member === self::INLINE) {
                    return true;
                }

                if ($member === self::TERMINAL) {
                    // This push does not throw, so neither does any failover above it.
                    return false;
                }

                if ($member === self::FAILOVER) {
                    $frames[] = [$members, 0];
                }
            }

            return false;
        } catch (Throwable) {
            return false;
        }
    }

    /** runsInProcess(): a sync connection, whose push runs the job inline. */
    private const INLINE = 'inline';

    /** runsInProcess(): a push that does not throw (deferred, background, null), ending a failover chain. */
    private const TERMINAL = 'terminal';

    /** runsInProcess(): a failover connection, whose members are walked in order. */
    private const FAILOVER = 'failover';

    /** runsInProcess(): any other connection, whose push may throw and fall through. */
    private const MAY_THROW = 'may-throw';

    /**
     * Classify one connection name as runsInProcess() reads it. A connection already
     * looked up in this walk (a shared member, or a cycle) adds nothing new, so it is
     * treated as one that may throw; a missing or malformed connection throws in
     * Laravel too.
     *
     * @param  array<string, true>  $visited
     * @return array{0: string, 1: list<mixed>} the class, and a failover's members
     */
    private function classifyConnection(mixed $name, array &$visited): array
    {
        // As QueueManager::connection(): an enum by its value, anything falsy as the
        // default connection; then looked up by its name as a string, as
        // QueueManager::getConfig() interpolates it into the config key.
        $name = enum_value($name) ?: $this->config->get('queue.default');

        // No name, or the name `null`, is the null driver whatever is configured.
        if ($name === null || $name === 'null') {
            return [self::TERMINAL, []];
        }

        // A name that is not a scalar cannot name a connection.
        if (! is_scalar($name)) {
            return [self::MAY_THROW, []];
        }

        $name = (string) $name;

        if (isset($visited[$name])) {
            return [self::MAY_THROW, []];
        }

        $visited[$name] = true;

        try {
            $connection = $this->config->get("queue.connections.{$name}");
        } catch (Throwable) {
            return [self::MAY_THROW, []];
        }

        if (! is_array($connection)) {
            return [self::MAY_THROW, []];
        }

        $driver = $connection['driver'] ?? null;

        if ($driver === 'sync') {
            return [self::INLINE, []];
        }

        if (in_array($driver, ['deferred', 'background', 'null'], true)) {
            return [self::TERMINAL, []];
        }

        if ($driver === 'failover' && is_array($connection['connections'] ?? null)) {
            return [self::FAILOVER, array_values($connection['connections'])];
        }

        return [self::MAY_THROW, []];
    }

    /**
     * Write a step entry and, with eager dispatch on, push its job after commit.
     * Call inside the transaction that makes the step runnable.
     */
    public function enqueueStep(string $runId, int $stepIndex, ?string $connection, ?string $queue): int
    {
        $direct = $this->directFor($connection);
        $entryId = $this->outbox->enqueueStep($runId, $stepIndex, $connection, $queue, $direct);

        if ($direct) {
            $this->step($entryId, $runId, $stepIndex, $connection, $queue);
        }

        return $entryId;
    }

    /**
     * Write a branch entry and, with eager dispatch on, push its job after commit.
     * Call inside the transaction that makes the branch runnable.
     */
    public function enqueueBranch(string $runId, string $branchId, ?string $connection, ?string $queue): int
    {
        $direct = $this->directFor($connection);
        $entryId = $this->outbox->enqueueBranch($runId, $branchId, $connection, $queue, $direct);

        if ($direct) {
            $this->branch($entryId, $runId, $branchId, $connection, $queue);
        }

        return $entryId;
    }

    /**
     * Push the job for a step entry already written for direct dispatch.
     */
    public function step(int $entryId, string $runId, int $stepIndex, ?string $connection, ?string $queue): void
    {
        $this->afterSwarmCommit(
            fn () => $this->jobs->makeStepJob($runId, $stepIndex, $connection, $queue, $entryId),
            "entry [{$entryId}] for run [{$runId}] step [{$stepIndex}] on queue connection [".($connection ?? 'default').'], queue ['.($queue ?? 'default').']',
        );
    }

    /**
     * Push the job for a branch entry already written for direct dispatch.
     */
    public function branch(int $entryId, string $runId, string $branchId, ?string $connection, ?string $queue): void
    {
        $this->afterSwarmCommit(
            fn () => $this->jobs->makeBranchJob($runId, $branchId, $connection, $queue, $entryId),
            "entry [{$entryId}] for run [{$runId}] branch [{$branchId}] on queue connection [".($connection ?? 'default').'], queue ['.($queue ?? 'default').']',
        );
    }

    /**
     * The most times one job is pushed again for a retry not yet due (#677). One is
     * enough when the queue honours the delay; the bound stops a queue that delivers
     * delayed jobs early (a failover onto the sync driver, an SQS FIFO queue) from
     * chaining pushes. Past it the relay's stale reclaim delivers the entry.
     */
    public const MAX_RETRY_DUE_REDELIVERIES = 3;

    /**
     * Re-push a directly pushed step job whose lease was refused because the retry it
     * carries is not yet due by this worker's clock (#677).
     *
     * A zero-delay retry stamps next_retry_at with the clock of the worker that failed,
     * and its job is pushed the moment that commits. A worker whose clock is behind is
     * refused the lease (next_retry_at <= now), and without this the born-reserved
     * entry waits for the relay's stale reclaim — a full reservation timeout. The job
     * is pushed again, delayed until the retry falls due by this worker's clock, so it
     * never runs a retry early. A retry due further off than the reservation timeout
     * is left to the relay, which reclaims the entry by then anyway.
     *
     * Whether the retry gate refused the lease is judged from this worker's clock
     * around the attempt, never from the time of this re-read: the bundled store binds
     * its clock to whole seconds, so a retry due after the second the attempt ended was
     * not due during it, and a lease that had ended before the second the attempt began
     * did not refuse it. The bundled store re-reads on the write connection. A custom
     * store with another clock or precision, or whose find() reads a lagging replica,
     * can only miss a push (the relay delivers the entry) or make one needlessly (a
     * no-op delivery, bounded by MAX_RETRY_DUE_REDELIVERIES). When the attempt
     * straddled the second the retry fell due, which one refused it is unknown and
     * the job is pushed again one second later; a second delivery is a no-op, because
     * lease acquisition is a conditional update.
     *
     * Only with eager dispatch on now and off a connection that can run jobs inline
     * (directFor()): with the flag off, a refused job behaves exactly as before.
     *
     * @param  array<string, mixed>  $run  the run row read after the refused lease
     */
    public function stepWhenRetryDue(int $entryId, array $run, int $stepIndex, CarbonInterface $attemptStartedAt, CarbonInterface $attemptEndedAt, int $redeliveries = 0): bool
    {
        if (! in_array($run['status'] ?? null, ['pending', 'running'], true)
            || (int) ($run['next_step_index'] ?? -1) !== $stepIndex) {
            return false;
        }

        $connection = $run['queue_connection'] ?? null;
        $queue = $run['queue_name'] ?? null;
        $runId = (string) $run['run_id'];

        return $this->pushWhenRetryDue(
            $run,
            $attemptStartedAt,
            $attemptEndedAt,
            $connection,
            $redeliveries,
            function (int $delay) use ($runId, $stepIndex, $connection, $queue, $entryId, $redeliveries): AdvanceDurableSwarm {
                $job = $this->jobs->makeStepJob($runId, $stepIndex, $connection, $queue, $entryId);
                $job->retryDueRedeliveries = $redeliveries + 1;

                return $job->delay($delay);
            },
            "entry [{$entryId}] for run [{$runId}] step [{$stepIndex}]",
        );
    }

    /**
     * The branch counterpart of stepWhenRetryDue().
     *
     * @param  array<string, mixed>  $run
     * @param  array<string, mixed>  $branch  the branch row read after the refused lease
     */
    public function branchWhenRetryDue(int $entryId, array $run, array $branch, CarbonInterface $attemptStartedAt, CarbonInterface $attemptEndedAt, int $redeliveries = 0): bool
    {
        if (! in_array($branch['status'] ?? null, ['pending', 'running'], true)) {
            return false;
        }

        $connection = $branch['queue_connection'] ?? $run['queue_connection'] ?? null;
        $queue = $branch['queue_name'] ?? $run['queue_name'] ?? null;
        $runId = (string) $run['run_id'];
        $branchId = (string) $branch['branch_id'];

        return $this->pushWhenRetryDue(
            $branch,
            $attemptStartedAt,
            $attemptEndedAt,
            $connection,
            $redeliveries,
            function (int $delay) use ($runId, $branchId, $connection, $queue, $entryId, $redeliveries): AdvanceDurableBranch {
                $job = $this->jobs->makeBranchJob($runId, $branchId, $connection, $queue, $entryId);
                $job->retryDueRedeliveries = $redeliveries + 1;

                return $job->delay($delay);
            },
            "entry [{$entryId}] for run [{$runId}] branch [{$branchId}]",
        );
    }

    /**
     * @param  array<string, mixed>  $row  the run or branch row: leased_until, next_retry_at
     * @param  callable(int): (AdvanceDurableSwarm|AdvanceDurableBranch)  $makeDelayedJob
     */
    protected function pushWhenRetryDue(array $row, CarbonInterface $attemptStartedAt, CarbonInterface $attemptEndedAt, ?string $queueConnection, int $redeliveries, callable $makeDelayedJob, string $describe): bool
    {
        // directFor() is false with the flag off and on a connection that can run the
        // job inline (sync), where a delayed push would run at once, again and again.
        if ($redeliveries >= self::MAX_RETRY_DUE_REDELIVERIES || ! $this->directFor($queueConnection)) {
            return false;
        }

        $delay = $this->retryDueDelay($row, $attemptStartedAt, $attemptEndedAt);

        if ($delay === null) {
            return false;
        }

        $this->afterSwarmCommit(fn () => $makeDelayedJob($delay), $describe." re-pushed for when its retry falls due, in {$delay}s");

        return true;
    }

    /**
     * Seconds to delay the re-push, or null when the refusal was not (or may not have
     * been) the retry's due time alone. The store binds its clock to whole seconds.
     *
     * @param  array<string, mixed>  $row
     */
    protected function retryDueDelay(array $row, CarbonInterface $attemptStartedAt, CarbonInterface $attemptEndedAt): ?int
    {
        $due = $this->utc($row['next_retry_at'] ?? null);

        if ($due === null) {
            return null;
        }

        $startedSecond = Carbon::instance($attemptStartedAt)->utc()->startOfSecond();
        $endedSecond = Carbon::instance($attemptEndedAt)->utc()->startOfSecond();
        $leasedUntil = $this->utc($row['leased_until'] ?? null);

        // A lease that had not ended before the attempt began may be what refused it,
        // and one taken since means another delivery holds the step.
        if ($leasedUntil !== null && $leasedUntil->greaterThanOrEqualTo($startedSecond)) {
            return null;
        }

        $limit = max(0, (int) $this->config->get('swarm.durable.relay.reservation_timeout_seconds', 60));

        if ($due->greaterThan($endedSecond)) {
            $micros = $due->getPreciseTimestamp() - Carbon::now('UTC')->getPreciseTimestamp();
            $seconds = max(1, (int) ceil($micros / 1_000_000));
        } elseif ($due->greaterThan($startedSecond)) {
            // The attempt straddled the second the retry fell due.
            $seconds = 1;
        } else {
            return null;
        }

        return $seconds <= $limit ? $seconds : null;
    }

    protected function utc(mixed $value): ?Carbon
    {
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->utc();
        }

        if (! is_string($value) || $value === '') {
            return null;
        }

        return Carbon::parse($value, 'UTC');
    }

    /**
     * Connection::afterCommit() is not used: it hands the callback to the shared
     * transactions manager, which attaches it to the last pending transaction on
     * ANY connection — an application transaction opened on another connection
     * inside the swarm one would fire the push before the swarm commit. Attach to
     * the innermost pending transaction of the swarm connection instead.
     *
     * @param  callable(): (AdvanceDurableSwarm|AdvanceDurableBranch)  $makeJob
     */
    protected function afterSwarmCommit(callable $makeJob, string $describe): void
    {
        $push = function () use ($makeJob, $describe): void {
            try {
                // The swarm commit has already happened. beforeCommit() stops the
                // queue from deferring the push again onto some other connection's
                // open transaction — native jobs set afterCommit(), and a queue
                // connection may set after_commit — where a rollback would drop it
                // and a push failure would escape this handler.
                $this->bus->dispatch($makeJob()->beforeCommit());
            } catch (Throwable $e) {
                $this->safeReport(new RuntimeException(
                    "Eager durable dispatch failed for {$describe}; swarm:relay will dispatch it once its reservation goes stale.",
                    previous: $e,
                ));
            }
        };

        // Resolved per push, not captured: the testing traits rebind db.transactions
        // (and each connection's manager) after the durable graph is built.
        $transactions = $this->container->bound('db.transactions') ? $this->container->make('db.transactions') : null;
        $name = $this->connection->getName();

        if ($transactions instanceof DatabaseTransactionsManager) {
            $record = $transactions->callbackApplicableTransactions()
                ->filter(fn (DatabaseTransactionRecord $transaction): bool => $transaction->connection === $name)
                ->last();

            if ($record instanceof DatabaseTransactionRecord) {
                $record->addCallback($push);

                return;
            }

            // No applicable record: either nothing is open, or only transactions the
            // manager deliberately excludes (a test wrapper) — the work is committed
            // as far as the application is concerned. If the manager cannot see every
            // open transaction on this connection, it is not the one tracking it.
            $tracked = $transactions->getPendingTransactions()
                ->filter(fn (DatabaseTransactionRecord $transaction): bool => $transaction->connection === $name)
                ->count();

            if ($tracked >= $this->connection->transactionLevel()) {
                $push();
            }

            return;
        }

        // Without a manager there is no way to wait for the commit: push only when
        // nothing is open, otherwise leave the reserved entry to the relay.
        if ($this->connection->transactionLevel() === 0) {
            $push();
        }
    }
}
