<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\LastStep\LastStepWorker;
use BuiltByBerry\LaravelSwarm\Tests\Support\InStepWaitRetryScenarios;
use BuiltByBerry\LaravelSwarm\Tests\Support\LastStepRequiredChildScenarios;
use Illuminate\Concurrency\ConcurrencyManager;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;

/**
 * #638 on MySQL and Postgres: the Feature scenarios (LastStepRequiredChildScenarios), and
 * the run lock that keeps a required child from being opened while its parent completes.
 *
 * The database is shared and not refreshed: every case is scoped to the run it creates.
 */
pest()->group('process-concurrency', 'skip-locked-real-db');

// Built by free functions, so each serializes to the worker process without this file.
function lastStepCompleter(string $runId, int $step, string $dir): Closure
{
    return static fn (): array => LastStepWorker::complete($runId, $step, $dir);
}

function lastStepOpener(string $runId, string $dir): Closure
{
    return static fn (): string => LastStepWorker::open($runId, $dir);
}

beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('#638 real-engine cases require a shared mysql/pgsql connection; current driver: '.DB::connection()->getDriverName().'.');
    }

    LastStepRequiredChildScenarios::setUp();
});

test('real engine: a last step that starts a required child waits for it and ends as the child did (#638)', function (string $topology, string $ending): void {
    LastStepRequiredChildScenarios::waitsForRequiredChild($topology, $ending);
})->with(array_keys(InStepWaitRetryScenarios::topologies()))->with(['completed', 'failed', 'cancelled']);

test('real engine: a last step that opens an ordinary child or wait completes at once, and its close changes nothing (#638)', function (string $opens): void {
    LastStepRequiredChildScenarios::completesAtOnce('sequential', $opens);
})->with(['child', 'wait']);

test('real engine: a run whose waits are not counted still waits for the required child of its last step (#638)', function (): void {
    LastStepRequiredChildScenarios::waitsWhenWaitsAreNotCounted('sequential');
});

test('real engine: a required child cannot be opened between a completion\'s check and its write (#638)', function (): void {
    FakeResearcher::fake(['research-out']);
    FakeWriter::fake(['writer-out']);
    $runId = FakeSequentialSwarm::make()->dispatchDurable('last-step-race-638')->runId;
    InStepWaitRetryScenarios::advance($runId, 0);
    InStepWaitRetryScenarios::advance($runId, 1);
    $dir = sys_get_temp_dir().'/laravel-swarm-last-step-'.bin2hex(random_bytes(6));
    mkdir($dir, 0777, true);

    try {
        [$completer] = app(ConcurrencyManager::class)->driver('process')->run([
            lastStepCompleter($runId, 2, $dir),
            lastStepOpener($runId, $dir),
        ]);
    } finally {
        (new Filesystem)->deleteDirectory($dir);
    }

    expect($completer)->toBe(['blocked' => true, 'status' => 'completed']);
});
