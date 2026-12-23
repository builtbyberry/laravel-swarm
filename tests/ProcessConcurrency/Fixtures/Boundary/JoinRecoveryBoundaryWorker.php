<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\Boundary;

use BuiltByBerry\LaravelSwarm\Events\SwarmFailed;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\ResumeOpenWait\LockBarrier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Throwable;

/**
 * The two processes of the #739 deadlock. The sweeper is an application transaction that
 * writes its own row and then runs recovery. The holder has locked the row the recovery
 * step needs, and once the engine shows the sweeper blocked on it, asks for the
 * application's row: a deadlock, with the sweeper as the lighter transaction.
 */
final class JoinRecoveryBoundaryWorker
{
    /**
     * @return array<string, mixed>
     */
    public static function sweep(string $runId, string $appTable, int $outboxFrom, string $dir): array
    {
        $logger = CloserBoundaryWorker::boot(false);
        config()->set('swarm.durable.parallel.failure_policy', 'fail_run');
        $failed = 0;
        Event::listen(SwarmFailed::class, static function (SwarmFailed $event) use ($runId, &$failed): void {
            $failed += $event->runId === $runId ? 1 : 0;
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
            DB::transaction(static function () use ($manager, $runId, $appTable, $outboxFrom, $dir, &$attempts, &$results, &$beforeRetry): void {
                $attempts++;

                if ($attempts === 2) {
                    LockBarrier::await($dir, 'holder-done');
                    $beforeRetry = self::observe($runId, $appTable, $outboxFrom);
                }

                DB::table($appTable)->where('id', 1)->update(['n' => 1000 + $attempts]);

                try {
                    $manager->recover(runId: $runId);
                    $results[] = 'returned';
                } catch (Throwable $e) {
                    $results[] = CloserBoundaryWorker::describe($e);

                    throw $e;
                }
            }, 2);
        } catch (Throwable $e) {
            $outer = CloserBoundaryWorker::describe($e);
        }

        LockBarrier::await($dir, 'holder-done');
        $afterCommit = self::observe($runId, $appTable, $outboxFrom);
        $failedAtCommit = $failed;
        $manager->recover(runId: $runId);

        return [
            'attempts' => $attempts,
            'results' => $results,
            'outer' => $outer,
            'stops' => array_column(array_column($logger->containing('do not commit that transaction'), 'context'), 'run_id'),
            'skipped' => count($logger->containing('retried on the next sweep')),
            'before_retry' => $beforeRetry,
            'after_commit' => $afterCommit,
            'after_next_recovery' => self::observe($runId, $appTable, $outboxFrom),
            'failed_events_at_commit' => $failedAtCommit,
            'failed_events' => $failed,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function hold(string $runId, string $lockTable, string $appTable, string $dir): array
    {
        CloserBoundaryWorker::boot(false);
        DB::statement('set session innodb_lock_wait_timeout = 30');
        $self = LockBarrier::connectionId();
        $blocked = false;
        $waitingOn = null;
        $snapshot = [];
        $updated = null;
        $failure = null;

        try {
            DB::beginTransaction();
            DB::table($lockTable)->where('run_id', $runId)->lockForUpdate()->first();
            // The heavier InnoDB transaction, so InnoDB rolls the sweeper back, not it.
            DB::table($appTable)->insert(array_map(static fn (int $n): array => ['n' => $n], range(1, 50)));
            LockBarrier::signal($dir, 'holder-locked', (string) $self);

            $sweeper = (int) LockBarrier::await($dir, 'sweeper-id');
            $blocked = LockBarrier::awaitBlockedBy($sweeper, $self);

            if ($blocked) {
                $waitingOn = LockBarrier::waitingOn($sweeper);

                try {
                    DB::table($appTable)->where('id', 1)->update(['n' => -1]);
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

        return ['blocked' => $blocked, 'waiting_on' => $waitingOn, 'snapshot' => $snapshot, 'updated' => $updated, 'failure' => $failure];
    }

    /**
     * What a fresh session sees as committed.
     *
     * @return array{app: int, run: ?string, history: ?string, dispatches: list<string>}
     */
    private static function observe(string $runId, string $appTable, int $outboxFrom): array
    {
        $observer = DB::connection('observer');

        return [
            'app' => (int) $observer->table($appTable)->where('id', 1)->value('n'),
            'run' => $observer->table('swarm_durable_runs')->where('run_id', $runId)->value('status'),
            'history' => $observer->table('swarm_run_histories')->where('run_id', $runId)->value('status'),
            'dispatches' => $observer->table('swarm_durable_outbox')->where('run_id', $runId)->where('id', '>', $outboxFrom)->orderBy('id')->pluck('dispatch_type')->all(),
        ];
    }
}
