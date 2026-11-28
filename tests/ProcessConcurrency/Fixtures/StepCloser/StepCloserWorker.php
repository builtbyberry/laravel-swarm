<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\StepCloser;

use ArrayObject;
use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Runners\DurableRunRecorder;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\ActiveRunContext;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence\ArmedFindContextStore;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\ResumeOpenWait\LockBarrier;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\ResumeOpenWait\ResumeOpenWaitWorker;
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
    public const PAYLOAD = ['approved_by' => 'reviewer-652'];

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

            $accepted = $manager->signal($runId, $name, self::PAYLOAD)->accepted;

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
        return ($metadata['durable_wait_outcomes']['in-step'] ?? null) !== null;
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
        /** @var ArrayObject<string, mixed> $observations */
        $observations = new ArrayObject;
        $observe = static function (string $agent, string $output) use ($runId, $observations): string {
            $active = ActiveRunContext::current();

            if ($active !== null && $active->runId === $runId) {
                $observations[$agent] = [
                    'metadata' => $active->context->metadata,
                    'history_metadata' => app(RunHistoryStore::class)->find($runId)['metadata'] ?? [],
                ];
            }

            return $output;
        };

        FakeResearcher::fake(static fn (): string => $observe(FakeResearcher::class, 'researcher-out'));
        FakeWriter::fake(static fn (): string => $observe(FakeWriter::class, 'writer-out'));
        FakeEditor::fake(static fn (): string => $observe(FakeEditor::class, 'editor-out'));

        return $observations;
    }
}
