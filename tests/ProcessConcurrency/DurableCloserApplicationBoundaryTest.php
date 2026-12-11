<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\Boundary\CloserBoundaryWorker;
use Illuminate\Concurrency\ConcurrencyManager;
use Illuminate\Support\Facades\DB;

/**
 * #666: a wait timeout or a child outcome that recovery delivers inside an application's
 * own transaction is undone whole when publishing it fails — here on a genuine lock-wait
 * timeout on the run's context row, which the application catches before committing its
 * own unrelated write. A fresh session then sees the application's write, the wait still
 * open, the run still waiting and no outcome; once the row is free the next recovery
 * delivers the outcome exactly once. The same scenario as DurableSignalAcceptanceAbortTest
 * (#611) for a signal.
 *
 * Laravel 13.40+ (this package's floor is 13.46.0) rolls a nested transaction back to its savepoint
 * on a MySQL lock-wait timeout itself, so on a stock connection these tests pass with or
 * without the closers' own savepoint. The "Laravel before 13.40" cases run the worker on
 * a MySQL connection that handles that timeout as Laravel 13.35 did — rethrown without a
 * rollback — which is what makes removing the closers' ApplicationTransactionBoundary
 * fail. On Postgres a lock timeout (55P03) is not a concurrency error to Laravel and
 * always took the ordinary rollback; those cases prove the application's transaction
 * stays usable. The fixture control below proves the emulation is live on each engine.
 *
 * Worker closures are built by free functions and only reference autoloaded classes, so
 * they run in a child process against bare testbench.
 */
// Tagged `skip-locked-real-db`: it requires a shared MySQL/Postgres connection.
pest()->group('process-concurrency', 'skip-locked-real-db');

beforeEach(function (): void {
    if (in_array(DB::connection()->getDriverName(), ['sqlite', 'sqlsrv'], true)) {
        $this->markTestSkipped(
            'The closer application-boundary test requires a shared database engine reachable from '
            .'child processes (mysql/pgsql). Current driver: '.DB::connection()->getDriverName().'.'
        );
    }

    config()->set('swarm.persistence.driver', 'database');
    config()->set('queue.connections.durable-test', ['driver' => 'null']);
    config()->set('swarm.durable.queue.connection', 'durable-test');
    config()->set('swarm.durable.queue.name', 'swarm-durable');
    config()->set('queue.default', 'null');

    foreach ([ContextStore::class, ArtifactRepository::class, RunHistoryStore::class, DurableRunStore::class, SwarmRunner::class, DurableSwarmManager::class] as $abstract) {
        app()->forgetInstance($abstract);
    }
});

function closerBoundarySweeper(string $runId, string $otherRunId, string $closer, string $waitName, ?string $childRunId, bool $legacy): Closure
{
    return static fn (): array => CloserBoundaryWorker::sweep($runId, $otherRunId, $closer, $waitName, $childRunId, $legacy);
}

function closerBoundarySentinel(string $runId, bool $legacy): Closure
{
    return static fn (): array => CloserBoundaryWorker::sentinel($runId, $legacy);
}

/**
 * A waiting run whose wait the closer will close, and an unrelated run for the
 * application's own write.
 *
 * @return array{runId: string, otherRunId: string, waitName: string, childRunId: ?string}
 */
function closerBoundaryRuns(string $closer): array
{
    $manager = app(DurableSwarmManager::class);
    $runId = FakeSequentialSwarm::make()->dispatchDurable('closer-boundary-task')->runId;
    $otherRunId = FakeSequentialSwarm::make()->dispatchDurable('closer-boundary-unrelated-task')->runId;

    if ($closer === 'timeout') {
        $manager->wait($runId, 'approval', 'Waiting for #666', 3600);
        $past = now('UTC')->subMinute();
        DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'approval')->update(['timeout_at' => $past]);
        DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['wait_timeout_at' => $past]);

        return ['runId' => $runId, 'otherRunId' => $otherRunId, 'waitName' => 'approval', 'childRunId' => null];
    }

    // A parent-reconciliation fixture: a child that finished but whose outcome never
    // reached its parent, as a worker that died in between leaves it.
    $childRunId = $manager->dispatchChildSwarm($runId, FakeSequentialSwarm::class, 'closer-boundary-child-task')->childRunId;

    expect(app(DurableRunStore::class)->updateChildRun($childRunId, 'completed', 'child-output'))->toBeTrue()
        ->and(array_column(app(DurableRunStore::class)->parentsWaitingOnTerminalChildren(runId: $runId), 'run_id'))->toBe([$runId]);

    return ['runId' => $runId, 'otherRunId' => $otherRunId, 'waitName' => 'child:'.$childRunId, 'childRunId' => $childRunId];
}

/**
 * The engine's lock timeout on the run's context row: MySQL 1205 (SQLSTATE HY000),
 * Postgres 55P03.
 */
function closerBoundaryIsContextLockTimeout(string $driver, ?string $sqlstate, mixed $driverCode, string $message): bool
{
    if (! str_contains($message, 'swarm_contexts')) {
        return false;
    }

    return $driver === 'pgsql'
        ? $sqlstate === '55P03' || str_contains($message, 'SQLSTATE[55P03]')
        : ($sqlstate === 'HY000' && (int) $driverCode === 1205) || (str_contains($message, 'SQLSTATE[HY000]') && str_contains($message, ' 1205 '));
}

test('real engine: a closer whose publication times out inside an application transaction is undone whole, and the next recovery delivers it once (#666)', function (string $closer, bool $legacy): void {
    $runs = closerBoundaryRuns($closer);

    [$sweep] = $this->app->make(ConcurrencyManager::class)->driver('process')->run([
        closerBoundarySweeper($runs['runId'], $runs['otherRunId'], $closer, $runs['waitName'], $runs['childRunId'], $legacy),
    ]);

    $dump = json_encode($sweep);
    $driver = $sweep['driver'];

    // The emulation, where it applies, handled the context timeout inside the closer's
    // own transaction (level 2: the application's is level 1).
    expect($sweep['legacy_levels'])->toBe($legacy && $driver === 'mysql' ? [2] : [], $dump);

    // The first attempt failed on the engine's lock timeout on the context row: recovery
    // catches a failed timeout and logs it; a failed child delivery escapes recover().
    if ($closer === 'timeout') {
        expect($sweep['first'])->toBe('returned', $dump)
            ->and($sweep['skipped'])->toHaveCount(1, $dump)
            ->and($sweep['skipped'][0]['run_id'])->toBe($runs['runId'])
            ->and($sweep['skipped'][0]['wait_name'])->toBe('approval')
            ->and(closerBoundaryIsContextLockTimeout($driver, null, null, $sweep['skipped'][0]['message']))->toBeTrue($dump);
    } else {
        expect($sweep['first'])->toBe('escaped', $dump)
            ->and(collect($sweep['failure'])->contains(fn (array $link): bool => closerBoundaryIsContextLockTimeout($driver, $link['sqlstate'], $link['driver_code'], $link['message'])))->toBeTrue($dump);
    }

    // The savepoint rolled back cleanly, so the application's transaction stayed usable
    // and committed its own write.
    expect($sweep['rollback_failures'])->toBe(0, $dump)
        ->and($sweep['usable'])->toBeTrue($dump);

    $closedStatus = $closer === 'timeout' ? 'timed_out' : 'child_completed';
    $outcome = $closer === 'timeout'
        ? ['status' => 'timed_out', 'payload' => null, 'timed_out' => true]
        : ['status' => 'completed', 'child_swarm_class' => FakeSequentialSwarm::class];

    // A fresh session after the application committed: its write is there, the closure
    // is not — the wait is open, the run waiting, and no outcome anywhere.
    expect($sweep['after_first'])->toBe([
        'other_details' => ['written' => 'by-the-application'],
        'wait' => 'waiting',
        'run' => 'waiting',
        'open_wait_count' => 1,
        'history' => 'waiting',
        'context_outcome' => null,
        'history_outcome' => null,
        'child_delivered_at' => null,
        'delivered' => 0,
    ], $dump);

    // The next recovery, with the row free, delivers it.
    $afterSecond = $sweep['after_second'];
    $delivered = $closer === 'child' ? $afterSecond['child_delivered_at'] : null;

    expect($afterSecond)->toBe([
        'other_details' => ['written' => 'by-the-application'],
        'wait' => $closedStatus,
        'run' => 'pending',
        'open_wait_count' => 0,
        'history' => 'pending',
        'context_outcome' => $outcome,
        'history_outcome' => $outcome,
        'child_delivered_at' => $delivered,
        'delivered' => 1,
    ], $dump);

    if ($closer === 'child') {
        expect($delivered)->not->toBeNull($dump);
    }

    // And only once: a third recovery changes nothing and delivers nothing.
    expect($sweep['after_third'])->toBe($afterSecond, $dump);
})->with([
    'wait timeout' => 'timeout',
    'child outcome' => 'child',
])->with([
    'stock Laravel' => false,
    'Laravel before 13.40 (emulated)' => true,
]);

test('fixture control: the emulated connection leaves a nested write behind on a MySQL lock timeout; stock Laravel and Postgres roll it back (#666)', function (bool $legacy): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable('closer-boundary-sentinel-task')->runId;
    $before = DB::table('swarm_durable_runs')->where('run_id', $runId)->value('queue_name');

    [$control] = $this->app->make(ConcurrencyManager::class)->driver('process')->run([
        closerBoundarySentinel($runId, $legacy),
    ]);

    $dump = json_encode($control);
    $driver = $control['driver'];
    $emulated = $legacy && $driver === 'mysql';

    expect($before)->not->toBe('sentinel-written')
        ->and(collect($control['failure'])->contains(fn (array $link): bool => closerBoundaryIsContextLockTimeout($driver, $link['sqlstate'], $link['driver_code'], $link['message'])))->toBeTrue($dump)
        ->and($control['usable'])->toBeTrue($dump)
        ->and($control['legacy_levels'])->toBe($emulated ? [2] : [], $dump)
        // Only Laravel-before-13.40 handling on MySQL commits the nested write with the
        // application's transaction: that is the behaviour the closers' own savepoint
        // guards against.
        ->and($control['sentinel'])->toBe($emulated ? 'sentinel-written' : $before, $dump);
})->with([
    'stock Laravel' => false,
    'Laravel before 13.40 (emulated)' => true,
]);
