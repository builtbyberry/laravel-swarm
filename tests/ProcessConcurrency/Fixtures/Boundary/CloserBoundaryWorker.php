<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\Boundary;

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmChildCompleted;
use BuiltByBerry\LaravelSwarm\Events\SwarmWaitTimedOut;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\ResumeOpenWait\LockBarrier;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\ResumeOpenWait\ResumeOpenWaitWorker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The worker side of DurableCloserApplicationBoundaryTest (#666). It runs in a child
 * process against bare testbench, so everything it needs is set up here, in this order:
 * the legacy connection (when asked for) and the recording logger before anything
 * resolves a Swarm store or the manager, since those keep the connection and logger they
 * were built with.
 *
 * The lock is real: a second connection of this process ('holder') holds the run's
 * context row, so the primary connection's recovery times out on it under a one-second
 * lock timeout, inside an application transaction. Reads after each attempt go through a
 * third connection ('observer') outside any transaction: what a fresh session sees as
 * committed.
 */
final class CloserBoundaryWorker
{
    /**
     * @return array<string, mixed>
     */
    public static function sweep(string $runId, string $otherRunId, string $closer, string $waitName, ?string $childRunId, bool $legacy): array
    {
        $logger = self::boot($legacy);
        $holder = DB::connection('holder');
        $delivered = 0;
        $event = $closer === 'timeout' ? SwarmWaitTimedOut::class : SwarmChildCompleted::class;
        Event::listen($event, static function (SwarmWaitTimedOut|SwarmChildCompleted $fired) use ($runId, &$delivered): void {
            $fired instanceof SwarmWaitTimedOut
                ? ($fired->runId === $runId && $delivered++)
                : ($fired->parentRunId === $runId && $delivered++);
        });

        self::setLockTimeout();
        $manager = app(DurableSwarmManager::class);

        $holder->beginTransaction();
        $holder->table('swarm_contexts')->where('run_id', $runId)->lockForUpdate()->first();

        $failure = null;
        $usable = null;

        try {
            DB::beginTransaction();
            $manager->updateDetails($otherRunId, ['written' => 'by-the-application']);

            try {
                $manager->recover(runId: $runId);
                $first = 'returned';
            } catch (Throwable $e) {
                $first = 'escaped';
                $failure = self::describe($e);
            }

            $usable = (int) DB::selectOne('select 1 as one')->one === 1;
            DB::commit();
        } finally {
            $holder->rollBack();
        }

        $afterFirst = self::observe($runId, $otherRunId, $closer, $waitName, $childRunId) + ['delivered' => $delivered];

        $manager->recover(runId: $runId);
        $afterSecond = self::observe($runId, $otherRunId, $closer, $waitName, $childRunId) + ['delivered' => $delivered];

        $manager->recover(runId: $runId);
        $afterThird = self::observe($runId, $otherRunId, $closer, $waitName, $childRunId) + ['delivered' => $delivered];

        $skipped = array_map(
            static fn (array $entry): array => ['run_id' => $entry['context']['run_id'] ?? null, 'wait_name' => $entry['context']['wait_name'] ?? null, 'exception' => $entry['context']['exception'] ?? null, 'message' => (string) ($entry['context']['message'] ?? '')],
            $logger->containing('skipping a timed-out durable wait during recovery'),
        );

        return [
            'driver' => DB::connection()->getDriverName(),
            'first' => $first,
            'failure' => $failure,
            'skipped' => $skipped,
            'rollback_failures' => count($logger->containing('back to its savepoint')),
            'usable' => $usable,
            'legacy_levels' => LegacyNestedRollbackMySqlConnection::$handledAtLevel,
            'after_first' => $afterFirst,
            'after_second' => $afterSecond,
            'after_third' => $afterThird,
        ];
    }

    /**
     * The fixture control: an unwrapped nested transaction that writes a sentinel and then
     * times out on the held context row, inside an application transaction that catches
     * the failure and commits. Whether the sentinel survived says how this connection
     * handles a nested lock timeout.
     *
     * @return array<string, mixed>
     */
    public static function sentinel(string $runId, bool $legacy): array
    {
        self::boot($legacy);
        $holder = DB::connection('holder');
        self::setLockTimeout();

        $holder->beginTransaction();
        $holder->table('swarm_contexts')->where('run_id', $runId)->lockForUpdate()->first();
        $failure = null;

        try {
            DB::beginTransaction();

            try {
                DB::transaction(static function () use ($runId): void {
                    DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['queue_name' => 'sentinel-written']);
                    DB::table('swarm_contexts')->where('run_id', $runId)->lockForUpdate()->first();
                });
            } catch (Throwable $e) {
                $failure = self::describe($e);
            }

            $usable = (int) DB::selectOne('select 1 as one')->one === 1;
            DB::commit();
        } finally {
            $holder->rollBack();
        }

        return [
            'driver' => DB::connection()->getDriverName(),
            'failure' => $failure,
            'usable' => $usable,
            'legacy_levels' => LegacyNestedRollbackMySqlConnection::$handledAtLevel,
            'sentinel' => DB::connection('observer')->table('swarm_durable_runs')->where('run_id', $runId)->value('queue_name'),
        ];
    }

    /**
     * #670, the sweeper: the application's DB::transaction(..., attempts: 2) writes its own
     * row and runs recovery for a run with two timed-out waits, 'approval' first. The holder
     * process deadlocks the first close; MySQL rolls the sweeper's whole transaction back.
     * What each attempt did is recorded inside the transaction callback, before Laravel's
     * retry consumes it, and the second attempt first reads what a fresh session sees.
     *
     * @return array<string, mixed>
     */
    public static function deadlockSweep(string $runId, string $otherRunId, string $dir, bool $legacy): array
    {
        $logger = self::boot($legacy);
        $announced = [];
        Event::listen(SwarmWaitTimedOut::class, static function (SwarmWaitTimedOut $fired) use ($runId, &$announced): void {
            if ($fired->runId === $runId) {
                $announced[] = $fired->waitName;
            }
        });

        // Longer than the barrier's polling budget: only the deadlock may end a wait.
        DB::statement('set session innodb_lock_wait_timeout = 30');
        $manager = app(DurableSwarmManager::class);
        LockBarrier::signal($dir, 'sweeper-id', (string) LockBarrier::connectionId());
        LockBarrier::await($dir, 'holder-locked');

        $attempts = 0;
        $results = [];
        $beforeRetry = null;
        $outer = null;

        try {
            DB::transaction(static function () use ($manager, $runId, $otherRunId, $dir, &$attempts, &$results, &$beforeRetry): void {
                $attempts++;

                if ($attempts === 2) {
                    LockBarrier::await($dir, 'holder-done');
                    $beforeRetry = self::observeDeadlock($runId, $otherRunId);
                }

                $manager->updateDetails($otherRunId, ['written' => 'attempt-'.$attempts]);

                try {
                    $manager->recover(runId: $runId);
                    $results[] = 'returned';
                } catch (Throwable $e) {
                    $results[] = self::describe($e);

                    throw $e;
                }
            }, 2);
        } catch (Throwable $e) {
            $outer = self::describe($e);
        }

        LockBarrier::await($dir, 'holder-done');
        $announcedAtCommit = $announced;
        $afterCommit = self::observeDeadlock($runId, $otherRunId);

        $manager->recover(runId: $runId);

        return [
            'driver' => DB::connection()->getDriverName(),
            'attempts' => $attempts,
            'results' => $results,
            'outer' => $outer,
            'rollback_failures' => array_map(
                static fn (array $entry): array => ['run_id' => $entry['context']['run_id'] ?? null, 'wait_name' => $entry['context']['wait_name'] ?? null],
                $logger->containing('could not roll a failed durable wait timeout back to its savepoint'),
            ),
            'skipped' => count($logger->containing('skipping a timed-out durable wait during recovery')),
            'legacy_levels' => LegacyNestedRollbackMySqlConnection::$handledAtLevel,
            'before_retry' => $beforeRetry,
            'announced_at_commit' => $announcedAtCommit,
            'after_commit' => $afterCommit,
            'after_next_recovery' => self::observeDeadlock($runId, $otherRunId) + ['announced' => $announced],
        ];
    }

    /**
     * #670, the holder: takes the run's context row, then makes itself the heavier InnoDB
     * transaction (so InnoDB rolls the sweeper back, not it), waits until the engine shows
     * the sweeper's close blocked on that row, and then asks for the run row the close
     * already holds: a deadlock.
     *
     * @return array<string, mixed>
     */
    public static function deadlockHolder(string $runId, string $weightTable, string $dir): array
    {
        self::boot(false);
        DB::statement('set session innodb_lock_wait_timeout = 30');
        $self = LockBarrier::connectionId();
        $blocked = false;
        $waitingOn = null;
        $snapshot = [];
        $updated = null;
        $failure = null;

        try {
            DB::beginTransaction();
            DB::table('swarm_contexts')->where('run_id', $runId)->lockForUpdate()->first();
            DB::table($weightTable)->insert(array_map(static fn (int $n): array => ['n' => $n], range(1, 50)));
            LockBarrier::signal($dir, 'holder-locked', (string) $self);

            $sweeper = (int) LockBarrier::await($dir, 'sweeper-id');
            $blocked = LockBarrier::awaitBlockedBy($sweeper, $self);

            if ($blocked) {
                $waitingOn = LockBarrier::waitingOn($sweeper);

                try {
                    DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['updated_at' => now('UTC')]);
                    $updated = true;
                } catch (Throwable $e) {
                    $updated = false;
                    $failure = LockBarrier::failure($e);
                }
            } else {
                $snapshot = LockBarrier::lockWaitSnapshot();
            }
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            LockBarrier::signal($dir, 'holder-done');
        }

        return [
            'blocked' => $blocked,
            'waiting_on' => $waitingOn,
            'snapshot' => $snapshot,
            'updated' => $updated,
            'failure' => $failure,
        ];
    }

    /**
     * What a fresh session sees of the #670 run and the application's own row.
     *
     * @return array<string, mixed>
     */
    private static function observeDeadlock(string $runId, string $otherRunId): array
    {
        $observer = DB::connection('observer');
        $metadata = self::json($observer->table('swarm_contexts')->where('run_id', $runId)->value('metadata'));
        $history = $observer->table('swarm_run_histories')->where('run_id', $runId)->first(['status', 'metadata']);
        $historyMetadata = self::json($history?->metadata);
        $run = $observer->table('swarm_durable_runs')->where('run_id', $runId)->first(['status', 'open_wait_count']);
        $waits = $observer->table('swarm_durable_waits')->where('run_id', $runId)->pluck('status', 'name')->all();
        ksort($waits);
        $outcomes = static function (array $metadata): array {
            $outcomes = is_array($metadata['durable_wait_outcomes'] ?? null) ? $metadata['durable_wait_outcomes'] : [];
            ksort($outcomes);

            return $outcomes;
        };

        return [
            'other_details' => self::json($observer->table('swarm_durable_details')->where('run_id', $otherRunId)->value('details')),
            'waits' => $waits,
            'run' => $run?->status,
            'open_wait_count' => $run?->open_wait_count === null ? null : (int) $run->open_wait_count,
            'history' => $history?->status,
            'context_outcomes' => $outcomes($metadata),
            'history_outcomes' => $outcomes($historyMetadata),
        ];
    }

    private static function boot(bool $legacy): RecordingLogger
    {
        if ($legacy) {
            LegacyNestedRollbackMySqlConnection::install();
        }

        DB::purge();
        $logger = new RecordingLogger;
        app()->instance(LoggerInterface::class, $logger);

        ResumeOpenWaitWorker::boot();
        config()->set('queue.default', 'null');

        foreach ([ContextStore::class, ArtifactRepository::class, RunHistoryStore::class, DurableRunStore::class, SwarmRunner::class, DurableSwarmManager::class] as $abstract) {
            app()->forgetInstance($abstract);
        }

        $default = (string) config('database.default');
        config()->set('database.connections.holder', config('database.connections.'.$default));
        config()->set('database.connections.observer', config('database.connections.'.$default));

        return $logger;
    }

    private static function setLockTimeout(): void
    {
        DB::statement(DB::connection()->getDriverName() === 'pgsql'
            ? "set lock_timeout = '1s'"
            : 'set session innodb_lock_wait_timeout = 1');
    }

    /**
     * Every exception in the chain, with its driver error where it has one.
     *
     * @return list<array{class: string, sqlstate: ?string, driver_code: mixed, message: string}>
     */
    private static function describe(Throwable $e): array
    {
        $chain = [];

        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            $info = $current instanceof \PDOException ? $current->errorInfo : null;
            $chain[] = [
                'class' => $current::class,
                'sqlstate' => is_array($info) ? (string) ($info[0] ?? '') : null,
                'driver_code' => is_array($info) ? ($info[1] ?? null) : null,
                'message' => $current->getMessage(),
            ];
        }

        return $chain;
    }

    /**
     * @return array<string, mixed>
     */
    private static function observe(string $runId, string $otherRunId, string $closer, string $waitName, ?string $childRunId): array
    {
        $observer = DB::connection('observer');
        $metadata = self::json($observer->table('swarm_contexts')->where('run_id', $runId)->value('metadata'));
        $history = $observer->table('swarm_run_histories')->where('run_id', $runId)->first(['status', 'metadata']);
        $historyMetadata = self::json($history?->metadata);
        $run = $observer->table('swarm_durable_runs')->where('run_id', $runId)->first(['status', 'open_wait_count']);
        $key = $closer === 'timeout' ? 'durable_wait_outcomes' : 'durable_child_runs';
        $entry = $closer === 'timeout' ? $waitName : (string) $childRunId;

        return [
            'other_details' => self::json($observer->table('swarm_durable_details')->where('run_id', $otherRunId)->value('details')),
            'wait' => $observer->table('swarm_durable_waits')->where('run_id', $runId)->where('name', $waitName)->value('status'),
            'run' => $run?->status,
            'open_wait_count' => $run?->open_wait_count === null ? null : (int) $run->open_wait_count,
            'history' => $history?->status,
            'context_outcome' => $metadata[$key][$entry] ?? null,
            'history_outcome' => $historyMetadata[$key][$entry] ?? null,
            'child_delivered_at' => $childRunId === null ? null : $observer->table('swarm_durable_child_runs')->where('child_run_id', $childRunId)->value('terminal_event_dispatched_at'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(mixed $value): array
    {
        if (! is_string($value) || $value === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }
}
