<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmChildFailed;
use BuiltByBerry\LaravelSwarm\Events\SwarmChildStarted;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableChildSwarmCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\SwarmServiceProvider;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Illuminate\Concurrency\ConcurrencyManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Ai\AiServiceProvider;

/**
 * Recovery sweeps racing for one child its parent never started (#455), on a real engine:
 * the kept input survives the round trip sealed, and one sweep alone starts or fails it.
 * Every query and sweep is scoped to its own run: the database is shared and not refreshed.
 */
pest()->group('process-concurrency', 'skip-locked-real-db');

beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('#455 real-engine cases require a shared mysql/pgsql connection; current driver: '.DB::connection()->getDriverName().'.');
    }

    config()->set('swarm.persistence.driver', 'database');
    config()->set('swarm.persistence.encrypt_at_rest', true);
    config()->set('swarm.capture.inputs', false);
    config()->set('swarm.durable.queue.connection', 'durable-test');
});

// These runs are sealed with this test's key: an unscoped sweep in another test would stop
// at the first one left unfinished.
afterEach(function (): void {
    foreach ($this->childRecoveryRunIds ?? [] as $runId) {
        if (app(DurableRunStore::class)->find($runId) !== null) {
            app(DurableSwarmManager::class)->cancel($runId);
        }
    }
});

/**
 * One sweep of one parent in its own process, started together with the others.
 *
 * @return Closure(): array{started: int, failed: int}
 */
function childRecoveryInputSweep(string $parentRunId, string $key, float $startAt, int $graceSeconds = 0, bool $repeatableRead = false): Closure
{
    return static function () use ($parentRunId, $key, $startAt, $graceSeconds, $repeatableRead): array {
        // Before any other query, so that every transaction of the sweep runs at this level.
        if ($repeatableRead && DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('set session characteristics as transaction isolation level repeatable read');
        }

        config()->set('app.key', $key);
        config()->set('swarm.persistence.driver', 'database');
        config()->set('swarm.persistence.encrypt_at_rest', true);
        config()->set('swarm.capture.inputs', false);
        config()->set('swarm.capture.active_context', true);
        config()->set('swarm.durable.recovery.grace_seconds', $graceSeconds);
        config()->set('queue.connections.durable-test', ['driver' => 'null']);
        config()->set('swarm.durable.queue.connection', 'durable-test');

        foreach ([AiServiceProvider::class, SwarmServiceProvider::class] as $provider) {
            if (! app()->providerIsLoaded($provider)) {
                app()->register($provider);
            }
        }

        $seen = (object) ['started' => 0, 'failed' => 0];
        Event::listen(SwarmChildStarted::class, function () use ($seen): void {
            $seen->started++;
        });
        Event::listen(SwarmChildFailed::class, function () use ($seen): void {
            $seen->failed++;
        });
        // Hold every sweep after it selected the child, so that they all go for it at once.
        $held = false;
        DB::listen(function ($query) use (&$held): void {
            if (! $held && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'recovery_input')) {
                $held = true;
                usleep(800_000);
            }
        });
        $manager = app(DurableSwarmManager::class);
        DB::select('select 1');
        usleep((int) max(0, ($startAt - microtime(true)) * 1_000_000));
        $manager->recover(runId: $parentRunId);

        return ['started' => $seen->started, 'failed' => $seen->failed];
    };
}

/**
 * A child whose parent committed its intent and died before starting it.
 *
 * @return array{0: string, 1: string}
 */
function childRecoveryInputStrand(bool $retain): array
{
    config()->set('swarm.durable.child_swarms.retain_input', $retain);
    $parentRunId = FakeSequentialSwarm::make()->dispatchDurable('parent')->runId;
    $childRunId = RunContext::newRunId();
    $manager = app(DurableSwarmManager::class);
    $manager->afterChildIntentForTesting(fn () => throw new RuntimeException('worker died'));
    expect(fn () => $manager->dispatchChildSwarm($parentRunId, FakeSequentialSwarm::class, new RunContext($childRunId, 'operational-secret', ['ratio' => 1.0])))
        ->toThrow(RuntimeException::class, 'worker died');

    $row = DB::table('swarm_durable_child_runs')->where('child_run_id', $childRunId)->first();
    expect($row->recovery_input)->toStartWith($retain ? 'v1:retained:sw0:' : 'v1:withheld')->not->toContain('secret');

    test()->childRecoveryRunIds = [$childRunId, $parentRunId];

    return [$parentRunId, $childRunId];
}

/**
 * @return array{0: string, 1: string, 2: array{started: int, failed: int}}
 */
function childRecoveryInputRace(bool $retain): array
{
    [$parentRunId, $childRunId] = childRecoveryInputStrand($retain);
    $startAt = microtime(true) + 3;
    // Without its input the child is failed once idle for the grace period. With it, the child
    // is started at once, and the grace period keeps the other sweeps off that claim.
    $sweeps = array_fill(0, 4, childRecoveryInputSweep($parentRunId, (string) config('app.key'), $startAt, $retain ? 300 : 0));
    $results = app(ConcurrencyManager::class)->driver('process')->run($sweeps);

    return [$parentRunId, $childRunId, [
        'started' => array_sum(array_column($results, 'started')),
        'failed' => array_sum(array_column($results, 'failed')),
    ]];
}

test('racing sweeps start a stranded child once, with its real input (#455)', function (): void {
    [, $childRunId, $events] = childRecoveryInputRace(retain: true);

    expect($events)->toBe(['started' => 1, 'failed' => 0])
        ->and(app(ContextStore::class)->find($childRunId)['input'])->toBe('operational-secret')
        ->and(app(ContextStore::class)->find($childRunId)['data'])->toHaveKey('ratio');

    app(DurableChildSwarmCoordinator::class)->markChildTerminalIfNeeded($childRunId, 'completed', 'done', null);
    expect(DB::table('swarm_durable_child_runs')->where('child_run_id', $childRunId)->value('recovery_input'))->toBeNull();
});

test('racing sweeps fail a child without its input once, and continue its parent once (#455)', function (): void {
    [$parentRunId, $childRunId, $events] = childRecoveryInputRace(retain: false);
    $store = app(DurableRunStore::class);

    expect($events)->toBe(['started' => 0, 'failed' => 1])
        ->and($store->find($childRunId))->toBeNull()
        ->and($store->childRunForChild($childRunId)['status'])->toBe('failed')
        ->and($store->childRunForChild($childRunId)['dispatched_at'])->toBeNull()
        ->and($store->waits($parentRunId)[0]['status'])->toBe('child_failed')
        ->and($store->find($parentRunId)['status'])->toBe('pending');
});

test('racing sweeps fail a child whose worker died holding its claim once', function (): void {
    [$parentRunId, $childRunId] = childRecoveryInputStrand(retain: true);
    expect(app(DurableRunStore::class)->markChildRunDispatched($childRunId))->toBeTrue();

    $startAt = microtime(true) + 3;
    $results = app(ConcurrencyManager::class)->driver('process')
        ->run(array_fill(0, 4, childRecoveryInputSweep($parentRunId, (string) config('app.key'), $startAt)));

    expect(array_sum(array_column($results, 'failed')))->toBe(1)
        ->and(array_sum(array_column($results, 'started')))->toBe(0)
        ->and(app(DurableRunStore::class)->find($childRunId))->toBeNull()
        ->and(app(DurableRunStore::class)->childRunLineageForChild($childRunId)['status'])->toBe('failed')
        ->and(app(DurableRunStore::class)->find($parentRunId)['status'])->toBe('pending');
});

/**
 * Dispatch a child in its own process and hold still for a while: after claiming it, or with
 * its run written and not committed. Declared here, not in the test, so that the process does
 * not need the test's class.
 *
 * @return Closure(): array{held: bool, failed: int}
 */
function childRecoveryInputStarter(string $parentRunId, string $childRunId, string $key, float $startAt, bool $runWritten): Closure
{
    return static function () use ($parentRunId, $childRunId, $key, $startAt, $runWritten): array {
        config()->set('app.key', $key);
        config()->set('swarm.persistence.driver', 'database');
        config()->set('swarm.persistence.encrypt_at_rest', true);
        config()->set('swarm.capture.inputs', false);
        config()->set('swarm.capture.active_context', true);
        config()->set('queue.connections.durable-test', ['driver' => 'null']);
        config()->set('swarm.durable.queue.connection', 'durable-test');

        foreach ([AiServiceProvider::class, SwarmServiceProvider::class] as $provider) {
            if (! app()->providerIsLoaded($provider)) {
                app()->register($provider);
            }
        }

        $claimed = $held = false;
        DB::listen(function ($query) use (&$claimed, &$held, $runWritten): void {
            $sql = str_replace(['`', '"'], '', $query->sql);
            $isClaim = str_starts_with($sql, 'update swarm_durable_child_runs set dispatched_at');
            $isAdmission = $claimed && str_starts_with($sql, 'update swarm_durable_child_runs set updated_at');
            $claimed = $claimed || $isClaim;

            if (! $held && ($runWritten ? $isAdmission : $isClaim)) {
                $held = true;
                usleep(4_000_000);
            }
        });
        $manager = app(DurableSwarmManager::class);
        DB::select('select 1');
        usleep((int) max(0, ($startAt - microtime(true)) * 1_000_000));
        $manager->dispatchChildSwarm($parentRunId, FakeSequentialSwarm::class, new RunContext($childRunId, 'operational-secret'));

        return ['held' => $held, 'failed' => 0];
    };
}

test('a child is started by its worker or failed by a sweep, never both', function (bool $runWritten): void {
    $parentRunId = FakeSequentialSwarm::make()->dispatchDurable('parent')->runId;
    $childRunId = RunContext::newRunId();
    $this->childRecoveryRunIds = [$childRunId, $parentRunId];
    $key = (string) config('app.key');
    $startAt = microtime(true) + 3;

    $starter = childRecoveryInputStarter($parentRunId, $childRunId, $key, $startAt, $runWritten);
    $sweep = childRecoveryInputSweep($parentRunId, $key, $startAt + 1.5, repeatableRead: true);

    $results = app(ConcurrencyManager::class)->driver('process')->run([$starter, $sweep]);
    $store = app(DurableRunStore::class);

    expect($results[0]['held'])->toBeTrue()
        ->and(array_sum(array_column($results, 'failed')))->toBe($runWritten ? 0 : 1)
        ->and($store->find($childRunId) !== null)->toBe($runWritten)
        ->and($store->childRunLineageForChild($childRunId)['status'])->toBe($runWritten ? 'pending' : 'failed')
        ->and(DB::table('swarm_contexts')->where('run_id', $childRunId)->exists())->toBe($runWritten);
})->with(['the sweep decides first' => false, 'the run is written first' => true]);
