<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Tests\Support\QueuedFanOutWaitScenarios as FanOuts;
use BuiltByBerry\LaravelSwarm\Tests\Support\QueuedFirstFanOutRecoveryScenarios as Scenarios;
use Illuminate\Concurrency\ConcurrencyManager;
use Illuminate\Support\Facades\DB;

/**
 * #756 on the real engines: a worker killed inside the transaction that saves the first
 * fan-out, an ordinary rollback of it, and a continuation read from an older snapshot. The
 * other cases run on sqlite in Feature/QueuedFirstFanOutRecoveryTest.
 *
 * The database is shared and not refreshed: every query is scoped to the run a case
 * creates.
 */
pest()->group('process-concurrency', 'skip-locked-real-db');

beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('#756 real-engine cases require a shared mysql/pgsql connection; current driver: '.DB::connection()->getDriverName().'.');
    }

    Scenarios::setUp();
});

afterEach(function (): void {
    Scenarios::tearDown();
});

function firstFanOutKilledWorker(string $runId, string $log): Closure
{
    return static fn (): string => Scenarios::invokeAndDie($runId, $log);
}

test('real db: a run whose worker was killed inside its first fan-out is recovered (#756)', function (): void {
    if (! function_exists('posix_kill') || ! defined('SIGKILL')) {
        $this->markTestSkipped('Requires POSIX SIGKILL.');
    }

    $runId = Scenarios::plan();
    $died = FanOuts::thrownBy(fn () => $this->app->make(ConcurrencyManager::class)->driver('process')->run([firstFanOutKilledWorker($runId, Scenarios::log())]));
    $written = Scenarios::log().'.branches';
    $branches = is_file($written) ? file_get_contents($written) : null;
    @unlink($written);

    // macOS reports the SIGKILL as signal 9, Linux as exit code 137.
    expect((string) $died?->getMessage())->toMatch('/signal "9"|exit code \\[137\\]/')
        ->and($branches)->toBe('2', 'killed after the branches were written');

    Scenarios::assertStranded($runId);
    Scenarios::assertRecovered($runId);
});

test('real db: a run whose first fan-out rolled back is recovered (#756)', function (bool $prefix): void {
    $runId = Scenarios::plan($prefix);
    Scenarios::strand($runId);
    Scenarios::assertRecovered($runId, $prefix);
})->with(['a worker before the group' => true, 'a plan that starts at the group' => false]);

test('real db: an ordinary error in a recovered first fan-out fails the run (#756)', function (): void {
    $runId = Scenarios::plan();
    Scenarios::strand($runId);
    Scenarios::recover($runId);
    FanOuts::insideFanOut($runId, static fn () => DB::statement('select * from no_such_table_756'));

    expect(FanOuts::thrownBy(static fn () => FanOuts::resume($runId))?->getMessage())->toContain('no_such_table_756')
        ->and(FanOuts::row('swarm_run_histories', $runId)->status)->toBe('failed')
        ->and(FanOuts::row('swarm_run_histories', $runId)->error)->toContain('no_such_table_756')
        ->and(FanOuts::row('swarm_durable_runs', $runId)->status)->toBe('failed')
        ->and(DB::table('swarm_durable_branches')->where('run_id', $runId)->count())->toBe(0);
});

test('real db: a run whose worker may still be saving its first fan-out is left alone (#756)', function (): void {
    Scenarios::assertLeftAloneUnderLiveLease();
});

test('real db: a continuation that reads the run from an older snapshot replays nothing (#756)', function (): void {
    Scenarios::assertOldSnapshotReplaysNothing();
});
