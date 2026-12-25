<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\CheckpointCloser;

use ArrayObject;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\ResumeOpenWait\LockBarrier;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\ResumeOpenWait\ResumeOpenWaitWorker;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Child-process entry points for DurableCheckpointCloserLockOrderTest (#655): a durable
 * step's checkpoint and a wait closer (a signal, a wait timeout, a child's outcome) on the
 * same run, each on its own connection. Each entry point is a static method because the
 * child runs bare testbench, without the Pest file.
 *
 * Both workers count their outermost transactions (begun, committed, rolled back) and keep
 * every warning they log, so a deadlock victim is seen even where the checkpoint's
 * transaction retry, the step advancer or the recovery sweep consumes the exception.
 */
final class CheckpointCloserWorker
{
    public const WAIT = 'approval';

    public const PAYLOAD = ['approved' => true];

    public static function bootHooked(): HookedCheckpointDurableRunStore
    {
        ResumeOpenWaitWorker::boot();
        config()->set('queue.default', 'null');
        config()->set('swarm.durable.queue.name', 'swarm-durable');
        $store = app(HookedCheckpointDurableRunStore::class);
        app()->instance(DurableRunStore::class, $store);
        app()->forgetInstance(DurableSwarmManager::class);

        return $store;
    }

    /**
     * Run step $step of the run through the real step job. Once the step has run and
     * before its checkpoint transaction begins, a wait is opened on the run. The
     * checkpoint then pauses at the entry of its cursor write, inside its transaction,
     * until the closer is observed blocked on a lock it holds.
     *
     * @return array<string, mixed>
     */
    public static function checkpoint(string $runId, int $step, string $closer, ?string $childRunId, string $dir): array
    {
        $store = self::bootHooked();
        self::fakeAgents();
        $transactions = self::watchTransactions();
        $manager = app(DurableSwarmManager::class);
        $me = LockBarrier::connectionId();
        $contended = null;
        $waitingOn = null;
        $locks = null;

        $manager->beforeStepCheckpointForTesting(static function () use ($runId, $closer, $childRunId, $transactions): void {
            self::openWait($runId, $closer, $childRunId);
            $transactions['armed'] = true;
        });
        $manager->afterStepCheckpointForTesting(static function () use ($transactions): void {
            $transactions['armed'] = false;
        });
        $store->beforeCheckpointWrite = static function () use ($dir, $me, &$contended, &$waitingOn, &$locks): void {
            LockBarrier::signal($dir, 'checkpoint-holds', (string) $me);
            $closerId = (int) LockBarrier::await($dir, 'closer-started', 30.0);
            $contended = LockBarrier::awaitBlockedBy($closerId, $me);
            $waitingOn = $contended ? LockBarrier::waitingOn($closerId) : null;
            $locks = $contended ? null : LockBarrier::lockWaitSnapshot();
        };

        try {
            (new AdvanceDurableSwarm($runId, $step))->handle($manager);
            $outcome = 'returned';
            $failure = null;
        } catch (Throwable $e) {
            $outcome = 'aborted';
            $failure = LockBarrier::failure($e);
        }

        return [
            'outcome' => $outcome,
            'failure' => $failure,
            'contended' => $contended,
            'waiting_on' => $waitingOn,
            'locks' => $locks,
            'transactions' => $transactions->getArrayCopy(),
            'write_failures' => $store->failures,
        ];
    }

    /**
     * The closer: once the checkpoint holds its locks, report this connection and close
     * the wait — by signal, or through the recovery sweep (a timed-out wait, a finished
     * child) — on this process's own connection.
     *
     * @return array<string, mixed>
     */
    public static function close(string $runId, string $closer, ?string $childRunId, string $dir): array
    {
        self::bootHooked();
        $transactions = self::watchTransactions();
        LockBarrier::await($dir, 'checkpoint-holds', 30.0);
        $transactions['armed'] = true;
        LockBarrier::signal($dir, 'closer-started', (string) LockBarrier::connectionId());

        try {
            $manager = app(DurableSwarmManager::class);
            if ($closer === 'signal') {
                $result = $manager->signal($runId, self::WAIT, self::PAYLOAD)->accepted;
            } else {
                // The sweep isolates each wait and logs a failure, so its return proves
                // nothing on its own: the closed wait's status, read back on this
                // connection, and the logged warnings and transactions are returned.
                $manager->recover($runId);
                $result = DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', self::waitName($closer, $childRunId))->value('status');
            }
            $outcome = 'returned';
            $failure = null;
        } catch (Throwable $e) {
            $result = null;
            $outcome = 'aborted';
            $failure = LockBarrier::failure($e);
        } finally {
            $transactions['armed'] = false;
            LockBarrier::signal($dir, 'closer-done');
        }

        return ['outcome' => $outcome, 'failure' => $failure, 'result' => $result, 'transactions' => $transactions->getArrayCopy()];
    }

    /**
     * Run step $step of the run through the real step job: its wait is open before
     * signalInOlderSnapshot() takes its snapshot, and its checkpoint commits after (#658).
     *
     * @return array<string, mixed>
     */
    public static function checkpointAfterSnapshot(string $runId, int $step, string $dir): array
    {
        self::bootHooked();
        self::fakeAgents();
        $manager = app(DurableSwarmManager::class);
        $manager->beforeStepCheckpointForTesting(static function () use ($runId, $dir): void {
            self::openWait($runId, 'signal', null);
            LockBarrier::signal($dir, 'wait-open');
            LockBarrier::await($dir, 'snapshot-taken', 30.0);
        });

        (new AdvanceDurableSwarm($runId, $step))->handle($manager);
        LockBarrier::signal($dir, 'checkpointed');

        return (array) DB::table('swarm_durable_runs')->where('run_id', $runId)->first(['status', 'next_step_index']);
    }

    /**
     * Signal the wait inside an application transaction that read the run before its
     * checkpoint committed. Reports the cursor it sees after that commit: the old one under
     * MySQL's REPEATABLE READ, the new one under Postgres' READ COMMITTED.
     *
     * @return array<string, mixed>
     */
    public static function signalInOlderSnapshot(string $runId, string $dir): array
    {
        self::bootHooked();
        LockBarrier::await($dir, 'wait-open', 30.0);
        $mysql = DB::connection()->getDriverName() === 'mysql';

        if ($mysql) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }

        return DB::transaction(static function () use ($runId, $dir, $mysql): array {
            if (! $mysql) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            }

            $cursor = static fn (): int => (int) DB::table('swarm_durable_runs')->where('run_id', $runId)->value('next_step_index');
            $before = $cursor();
            LockBarrier::signal($dir, 'snapshot-taken');
            LockBarrier::await($dir, 'checkpointed', 30.0);
            $after = $cursor();

            return ['before' => $before, 'after' => $after, 'accepted' => app(DurableSwarmManager::class)->signal($runId, self::WAIT, self::PAYLOAD)->accepted];
        });
    }

    /**
     * Run step $step of the run through the real step job while openDuringCheckpoint() has
     * created its wait and not yet published it (#638). If the checkpoint gets as far as
     * reading the history, it lets the opener publish there, before its own history write.
     *
     * @return array<string, mixed>
     */
    public static function checkpointDuringOpen(string $runId, int $step, string $dir): array
    {
        self::bootHooked();
        self::fakeAgents();
        $manager = app(DurableSwarmManager::class);
        $armed = false;
        $manager->beforeStepCheckpointForTesting(static function () use ($dir, &$armed): void {
            LockBarrier::signal($dir, 'checkpoint-starts', (string) LockBarrier::connectionId());
            LockBarrier::await($dir, 'wait-created', 30.0);
            $armed = true;
        });
        DB::listen(static function (QueryExecuted $query) use ($dir, &$armed): void {
            if ($armed && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'swarm_run_histories')) {
                $armed = false;
                LockBarrier::signal($dir, 'history-read');
                LockBarrier::await($dir, 'published', 30.0);
            }
        });

        (new AdvanceDurableSwarm($runId, $step))->handle($manager);

        return (array) DB::table('swarm_durable_runs')->where('run_id', $runId)->first(['status', 'next_step_index']);
    }

    /**
     * wait() from another process, paused after it has created the wait and before it
     * publishes it, until the checkpoint is blocked on this connection or has read the
     * history without blocking.
     */
    public static function openDuringCheckpoint(string $runId, string $dir): bool
    {
        self::bootHooked();
        $checkpointId = (int) LockBarrier::await($dir, 'checkpoint-starts', 30.0);
        $me = LockBarrier::connectionId();
        $created = false;
        $blocked = null;
        DB::listen(static function (QueryExecuted $query) use ($dir, $checkpointId, $me, &$created, &$blocked): void {
            if (str_starts_with($query->sql, 'insert') && str_contains($query->sql, 'swarm_durable_waits')) {
                $created = true;
            } elseif ($created && $blocked === null && str_contains($query->sql, 'swarm_contexts')) {
                $blocked = false;
                LockBarrier::signal($dir, 'wait-created');
                $deadline = microtime(true) + 15.0;
                while (! $blocked && ! is_file($dir.'/history-read') && microtime(true) < $deadline) {
                    $blocked = LockBarrier::isBlockedBy($checkpointId, $me);
                    usleep(10_000);
                }
            }
        });

        app(DurableSwarmManager::class)->wait($runId, self::WAIT);
        LockBarrier::signal($dir, 'published');

        return (bool) $blocked;
    }

    /**
     * Open the closer's wait on the running step's run, as application code does: the step
     * keeps its history lease and its checkpoint commits (#638).
     */
    public static function openWait(string $runId, string $closer, ?string $childRunId): void
    {
        $manager = app(DurableSwarmManager::class);

        if ($closer === 'signal') {
            $manager->wait($runId, self::WAIT);

            return;
        }

        if ($closer === 'timeout') {
            $manager->wait($runId, self::WAIT, timeoutSeconds: 60);
            $past = now('UTC')->subMinute();
            DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', self::WAIT)->update(['timeout_at' => $past]);
            DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['wait_timeout_at' => $past]);

            return;
        }

        $manager->dispatchChildSwarm($runId, FakeSequentialSwarm::class, RunContext::from('child-task', (string) $childRunId));
        app(DurableRunStore::class)->updateChildRun((string) $childRunId, 'completed', 'child-out');
    }

    /** The wait the closer closes: a child closes its own `child:` wait. */
    public static function waitName(string $closer, ?string $childRunId): string
    {
        return $closer === 'child' ? 'child:'.$childRunId : self::WAIT;
    }

    /**
     * @return ArrayObject<string, mixed>
     */
    private static function watchTransactions(): ArrayObject
    {
        $seen = new ArrayObject(['armed' => false, 'began' => 0, 'committed' => 0, 'rolled_back' => 0, 'warnings' => []]);
        $events = app('events');
        $events->listen(TransactionBeginning::class, static function (TransactionBeginning $event) use ($seen): void {
            if ($seen['armed'] && $event->connection->transactionLevel() === 1) {
                $seen['began']++;
            }
        });
        $events->listen(TransactionCommitted::class, static function (TransactionCommitted $event) use ($seen): void {
            if ($seen['armed'] && $event->connection->transactionLevel() === 0) {
                $seen['committed']++;
            }
        });
        $events->listen(TransactionRolledBack::class, static function (TransactionRolledBack $event) use ($seen): void {
            if ($seen['armed'] && $event->connection->transactionLevel() === 0) {
                $seen['rolled_back']++;
            }
        });
        $events->listen(MessageLogged::class, static function (MessageLogged $event) use ($seen): void {
            if ($seen['armed'] && in_array($event->level, ['warning', 'error', 'critical', 'alert', 'emergency'], true)) {
                $warnings = $seen['warnings'];
                $warnings[] = $event->message.' '.json_encode(array_intersect_key($event->context, array_flip(['exception', 'message'])));
                $seen['warnings'] = $warnings;
            }
        });

        return $seen;
    }

    private static function fakeAgents(): void
    {
        FakeResearcher::fake(static fn (): string => 'research-out');
        FakeWriter::fake(static fn (): string => 'writer-out');
        FakeEditor::fake(static fn (): string => 'editor-out');
        FakeHierarchicalCoordinator::fake(static fn (): array => [
            'start_at' => 'writer_node',
            'nodes' => [
                'writer_node' => ['type' => 'worker', 'agent' => FakeWriter::class, 'prompt' => 'writer-task', 'next' => 'editor_node'],
                'editor_node' => ['type' => 'worker', 'agent' => FakeEditor::class, 'prompt' => 'editor-task', 'next' => 'finish_node'],
                'finish_node' => ['type' => 'finish', 'output_from' => 'editor_node'],
            ],
        ]);
    }
}
