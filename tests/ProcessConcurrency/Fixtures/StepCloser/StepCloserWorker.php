<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\StepCloser;

use ArrayObject;
use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmStepCompleted;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Runners\DurableRunRecorder;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence\ArmedFindContextStore;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence\HookedStepRecordRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\ResumeOpenWait\LockBarrier;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\ResumeOpenWait\ResumeOpenWaitWorker;
use BuiltByBerry\LaravelSwarm\Tests\Support\StepCloserOutcomes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Child-process entry points for DurableStepKeepsCloserOutcomesTest (#652). A worker runs
 * a durable step (or settles a run) on its own connection and pauses at a barrier after
 * it has read the run's context; the closer, another process on its own connection, then
 * opens and closes a wait and verifies what it committed before it releases the worker.
 * Each entry point is a static method because the child runs bare testbench, without the
 * Pest file.
 */
final class StepCloserWorker
{
    public static function boot(): void
    {
        ResumeOpenWaitWorker::boot();
        config()->set('queue.default', 'null');
        config()->set('swarm.durable.queue.name', 'swarm-durable');
    }

    /**
     * The session's default transaction isolation level, as the engine names it.
     */
    public static function isolation(): string
    {
        return DB::connection()->getDriverName() === 'pgsql'
            ? (string) DB::selectOne('show transaction_isolation')->transaction_isolation
            : (string) DB::selectOne('select @@session.transaction_isolation as level')->level;
    }

    /**
     * R2: run the step through the real advance, with the context store paused right
     * after the advance's plain loadContext(): the worker reports that it holds the lease
     * and has read its context, then waits for the closer.
     *
     * @return array<string, mixed>
     */
    public static function advanceAfterContextLoaded(string $runId, int $step, string $dir): array
    {
        self::boot();
        $contexts = app(ArmedFindContextStore::class);
        self::bind(ContextStore::class, $contexts);
        $observations = self::fakeAgents($runId);
        $atLoad = null;

        $contexts->arm($runId, static function (string $runId) use ($dir, &$atLoad): void {
            $atLoad = ['lease' => self::lease($runId), 'transaction_level' => DB::transactionLevel()];
            LockBarrier::signal($dir, 'context-loaded');
            LockBarrier::await($dir, 'wait-closed', 30.0);
        });

        try {
            (new AdvanceDurableSwarm($runId, $step))->handle(app(DurableSwarmManager::class));
        } catch (Throwable $e) {
            return ['outcome' => 'aborted', 'failure' => LockBarrier::failure($e), 'at_load' => $atLoad];
        }

        return ['outcome' => 'advanced', 'armed' => $contexts->armed(), 'at_load' => $atLoad, 'observations' => $observations->getArrayCopy()];
    }

    /**
     * R4 builder: run the step through the real advance, with markRunning() first making
     * an ordinary read of the context row inside the builder's transaction (on MySQL that
     * read fixes the transaction's snapshot), then waiting for the closer.
     *
     * @return array<string, mixed>
     */
    public static function advanceWithSnapshotBeforeMarkRunning(string $runId, int $step, string $dir): array
    {
        self::boot();
        $store = app(HookedStepCloserDurableRunStore::class);
        self::bind(DurableRunStore::class, $store);
        $observations = self::fakeAgents($runId);
        $isolation = self::isolation();
        $snapshot = null;

        $store->beforeMarkRunning = static function (string $runId) use ($dir, &$snapshot): void {
            $snapshot = self::readThenAwaitClose($runId, $dir);
        };

        try {
            (new AdvanceDurableSwarm($runId, $step))->handle(app(DurableSwarmManager::class));
        } catch (Throwable $e) {
            return ['outcome' => 'aborted', 'failure' => LockBarrier::failure($e), 'isolation' => $isolation, 'snapshot' => $snapshot];
        }

        return ['outcome' => 'advanced', 'isolation' => $isolation, 'snapshot' => $snapshot, 'observations' => $observations->getArrayCopy()];
    }

    /**
     * R4 fail / cancel: settle the run through the real recorder from a context the
     * parent read before the wait closed, under the durable lease the parent holds, with
     * markFailed() / markCancelled() first making an ordinary read of the context row
     * inside the recorder's transaction, then waiting for the closer.
     *
     * @param  array<string, mixed>  $stalePayload
     * @return array<string, mixed>
     */
    public static function settleWithSnapshotBeforeTerminalWrite(string $runId, string $token, string $settle, array $stalePayload, string $dir): array
    {
        self::boot();
        $store = app(HookedStepCloserDurableRunStore::class);
        self::bind(DurableRunStore::class, $store);
        $isolation = self::isolation();
        $snapshot = null;
        $hook = static function (string $runId) use ($dir, &$snapshot): void {
            $snapshot = self::readThenAwaitClose($runId, $dir);
        };

        if ($settle === 'fail') {
            $store->beforeMarkFailed = $hook;
        } else {
            $store->beforeMarkCancelled = $hook;
        }

        $stale = RunContext::fromPayload($stalePayload, $runId);
        $recorder = app(DurableRunRecorder::class);

        try {
            if ($settle === 'fail') {
                $recorder->fail($runId, $token, new RuntimeException('step failed after the wait closed'), $stale, 300);
            } else {
                $recorder->cancel($runId, $token, $stale);
            }
        } catch (Throwable $e) {
            return ['outcome' => 'aborted', 'failure' => LockBarrier::failure($e), 'isolation' => $isolation, 'snapshot' => $snapshot];
        }

        return ['outcome' => 'settled', 'isolation' => $isolation, 'snapshot' => $snapshot];
    }

    /**
     * The lease fence on the step's context write: run the step through the real advance
     * with its context write paused inside its transaction, after the write's ownership
     * step and before its locking read of the context row. The step reports the
     * transaction's connection, then watches the taker (another process that expires the
     * lease, takes the run and writes the new owner's context): either the taker is
     * blocked on a lock this transaction holds, or it finishes first. The step's own
     * write then goes on. After it, the step either finds the run taken at its next
     * ownership check and stops, or passes it first and is held by a SwarmStepCompleted
     * listener until the taker has finished, so its checkpoint never races the takeover.
     *
     * @return array<string, mixed>
     */
    public static function advanceWithTakeoverBeforeContextWrite(string $runId, int $step, string $dir): array
    {
        self::boot();
        $contexts = app(HookedMetadataReadContextStore::class);
        $history = app(HookedStepRecordRunHistoryStore::class);
        app()->instance(ContextStore::class, $contexts);
        app()->instance(RunHistoryStore::class, $history);
        app()->instance(DatabaseRunHistoryStore::class, $history);

        foreach ([ArtifactRepository::class, DurableRunStore::class, SwarmRunner::class, DurableRunRecorder::class, DurableSwarmManager::class] as $dependent) {
            app()->forgetInstance($dependent);
        }

        self::fakeAgents($runId);
        $taker = null;
        $stepToken = null;

        // Armed once the step's history is recorded, so the builder's own merge read
        // (markRunning) is not the one paused.
        $history->afterRecordStep = static function (string $runId, ?string $token) use ($contexts, $dir, &$taker, &$stepToken): void {
            $stepToken = $token;
            $contexts->beforeMetadataForUpdate = static function (string $runId) use ($dir, &$taker): void {
                $mine = LockBarrier::connectionId();
                $takerPid = (int) LockBarrier::await($dir, 'taker-pid', 30.0);
                LockBarrier::signal($dir, 'write-started', (string) $mine);
                $deadline = microtime(true) + 15.0;
                $taker = 'timeout';

                while (microtime(true) < $deadline) {
                    if (is_file($dir.'/taken-over')) {
                        $taker = 'finished first';

                        break;
                    }

                    if (LockBarrier::isBlockedBy($takerPid, $mine)) {
                        $taker = 'blocked by the step';

                        break;
                    }

                    usleep(10_000);
                }

                if ($taker === 'timeout') {
                    $taker = ['timeout' => LockBarrier::lockWaitSnapshot()];
                }
            };
        };

        $completedAfterTakeover = null;
        app('events')->listen(SwarmStepCompleted::class, static function (SwarmStepCompleted $event) use ($runId, $step, $dir, &$completedAfterTakeover): void {
            if ($event->runId === $runId && $event->index === $step && $completedAfterTakeover === null) {
                LockBarrier::await($dir, 'taken-over', 30.0);
                $completedAfterTakeover = true;
            }
        });

        try {
            (new AdvanceDurableSwarm($runId, $step))->handle(app(DurableSwarmManager::class));
        } catch (Throwable $e) {
            return ['outcome' => 'aborted', 'failure' => LockBarrier::failure($e), 'taker' => $taker];
        }

        return ['outcome' => 'advanced', 'taker' => $taker, 'step_token' => $stepToken, 'completed_after_takeover' => $completedAfterTakeover];
    }

    /**
     * The taker: once the step's context write has started, expire the step's lease, take
     * the run under a new token and write the new owner's context, each on this process's
     * own connection; then release the step.
     *
     * @return array<string, mixed>
     */
    public static function takeOverDuringContextWrite(string $runId, int $step, string $dir): array
    {
        self::boot();
        LockBarrier::signal($dir, 'taker-pid', (string) LockBarrier::connectionId());

        try {
            LockBarrier::await($dir, 'write-started', 30.0);
            DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['leased_until' => now('UTC')->subSecond()]);
            $token = app(DurableRunStore::class)->acquireLease($runId, $step, 300);
            $contexts = app(ContextStore::class);
            $contexts->put(RunContext::fromPayload($contexts->find($runId), $runId)->mergeData(['owner' => 'new-owner-652']), 3600);

            return ['outcome' => 'taken over', 'token' => $token];
        } catch (Throwable $e) {
            return ['outcome' => 'aborted', 'failure' => LockBarrier::failure($e)];
        } finally {
            LockBarrier::signal($dir, 'taken-over');
        }
    }

    /**
     * The closer: once the worker has read its context, open the wait (unless it is open
     * already) and signal it on this process's own connection, verify what committed,
     * then release the worker.
     *
     * @return array<string, mixed>
     */
    public static function closeAfter(string $runId, string $name, bool $open, string $dir, string $after): array
    {
        self::boot();
        LockBarrier::await($dir, $after, 30.0);

        try {
            $manager = app(DurableSwarmManager::class);

            if ($open) {
                $manager->wait($runId, $name);
            }

            $accepted = $manager->signal($runId, $name, StepCloserOutcomes::PAYLOAD)->accepted;

            return [
                'outcome' => 'closed',
                'accepted' => $accepted,
                'waits' => DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', $name)->pluck('status')->all(),
                'metadata' => app(ContextStore::class)->find($runId)['metadata'] ?? [],
            ];
        } catch (Throwable $e) {
            return ['outcome' => 'aborted', 'failure' => LockBarrier::failure($e)];
        } finally {
            LockBarrier::signal($dir, 'wait-closed');
        }
    }

    /**
     * An ordinary (non-locking) read of the context row inside the caller's transaction,
     * the barrier, and the same read again once the closer committed: on MySQL's
     * REPEATABLE READ both reads come from the snapshot the first one took.
     *
     * @return array<string, mixed>
     */
    private static function readThenAwaitClose(string $runId, string $dir): array
    {
        $before = self::hasSignal(app(ContextStore::class)->find($runId)['metadata'] ?? []);
        LockBarrier::signal($dir, 'snapshot-taken');
        LockBarrier::await($dir, 'wait-closed', 30.0);
        $after = self::hasSignal(app(ContextStore::class)->find($runId)['metadata'] ?? []);

        return [
            'transaction_level' => DB::transactionLevel(),
            'lease' => self::lease($runId),
            'before_close' => $before,
            'after_close' => $after,
        ];
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private static function hasSignal(array $metadata): bool
    {
        return ($metadata['durable_wait_outcomes'][StepCloserOutcomes::WAIT] ?? null) !== null;
    }

    /**
     * @return array{token: bool, leased: bool}
     */
    private static function lease(string $runId): array
    {
        $run = DB::table('swarm_durable_runs')->where('run_id', $runId)->first(['execution_token', 'leased_until']);

        return [
            'token' => is_string($run?->execution_token) && $run->execution_token !== '',
            'leased' => $run?->leased_until !== null && Carbon::parse($run->leased_until, 'UTC')->isFuture(),
        ];
    }

    private static function bind(string $abstract, object $instance): void
    {
        app()->instance($abstract, $instance);

        foreach ([ArtifactRepository::class, RunHistoryStore::class, DatabaseRunHistoryStore::class, SwarmRunner::class, DurableRunRecorder::class, DurableSwarmManager::class] as $dependent) {
            app()->forgetInstance($dependent);
        }
    }

    /**
     * Fake agents that record, while they run for the run, their live context's metadata
     * (before the step recorder writes anything) and the run's history metadata.
     *
     * @return ArrayObject<string, mixed>
     */
    private static function fakeAgents(string $runId): ArrayObject
    {
        StepCloserOutcomes::observations()->exchangeArray([]);
        StepCloserOutcomes::track($runId);
        StepCloserOutcomes::fakeAgents();

        return StepCloserOutcomes::observations();
    }
}
