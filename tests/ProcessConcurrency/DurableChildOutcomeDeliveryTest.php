<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmChildCompleted;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\SwarmServiceProvider;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Illuminate\Concurrency\ConcurrencyManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Ai\AiServiceProvider;

/**
 * Delivering the outcome of a child whose worker died before telling its parent (#717), on a
 * real engine: racing sweeps tell the parent once, and swarm:prune leaves the run until then
 * (MySQL refuses a delete that reads its own table, which SQLite allows).
 * Everything is scoped to its own runs: the database is shared and not refreshed.
 */
pest()->group('process-concurrency', 'skip-locked-real-db');

beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('#717 real-engine cases require a shared mysql/pgsql connection; current driver: '.DB::connection()->getDriverName().'.');
    }

    config()->set('swarm.persistence.driver', 'database');
    config()->set('swarm.durable.queue.connection', 'durable-test');
    config()->set('swarm.durable.recovery.grace_seconds', 0);

    $this->parentRunId = FakeSequentialSwarm::make()->dispatchDurable('parent')->runId;
    $this->childRunId = RunContext::newRunId();
    app(DurableSwarmManager::class)->dispatchChildSwarm($this->parentRunId, FakeSequentialSwarm::class, new RunContext($this->childRunId, 'child task'));
    $store = app(DurableRunStore::class);
    $store->markCompleted($this->childRunId, $store->acquireLease($this->childRunId, 0, 60));
    DB::table('swarm_run_histories')->where('run_id', $this->childRunId)
        ->update(['status' => 'completed', 'output' => 'the answer', 'expires_at' => now()->subDay()]);
});

afterEach(function (): void {
    if (isset($this->parentRunId) && app(DurableRunStore::class)->find($this->parentRunId) !== null) {
        app(DurableSwarmManager::class)->cancel($this->parentRunId);
    }
});

/** @return Closure(): int The number of times this process announced the child. */
function childOutcomeSweep(string $parentRunId, float $startAt): Closure
{
    return static function () use ($parentRunId, $startAt): int {
        config()->set('swarm.persistence.driver', 'database');
        config()->set('swarm.durable.recovery.grace_seconds', 0);
        config()->set('queue.connections.durable-test', ['driver' => 'null']);
        config()->set('swarm.durable.queue.connection', 'durable-test');

        foreach ([AiServiceProvider::class, SwarmServiceProvider::class] as $provider) {
            if (! app()->providerIsLoaded($provider)) {
                app()->register($provider);
            }
        }

        $seen = (object) ['announced' => 0, 'held' => false];
        Event::listen(SwarmChildCompleted::class, function () use ($seen): void {
            $seen->announced++;
        });
        // Hold every sweep after it selected the child, so that they all go for it at once.
        DB::listen(function ($query) use ($seen): void {
            if (! $seen->held && preg_match('/^select.*[`"]child_runs[`"]\.[`"]finished_at/', $query->sql) === 1) {
                $seen->held = true;
                usleep(800_000);
            }
        });
        $manager = app(DurableSwarmManager::class);
        DB::select('select 1');
        usleep((int) max(0, ($startAt - microtime(true)) * 1_000_000));
        $manager->recover(runId: $parentRunId);

        return $seen->held ? $seen->announced : -100;
    };
}

test('racing sweeps tell the parent of an ended child once (#717)', function (): void {
    $startAt = microtime(true) + 3;
    $announced = app(ConcurrencyManager::class)->driver('process')
        ->run(array_fill(0, 4, childOutcomeSweep($this->parentRunId, $startAt)));
    $store = app(DurableRunStore::class);

    expect(array_sum($announced))->toBe(1)
        ->and($store->childRunForChild($this->childRunId))->toMatchArray(['status' => 'completed', 'output' => 'the answer'])
        ->and($store->waits($this->parentRunId)[0]['status'])->toBe('child_completed')
        ->and($store->find($this->parentRunId)['status'])->toBe('pending');
});

test('prune keeps the run of an untold child until its parent is told (#717)', function (): void {
    $store = app(DurableRunStore::class);

    $this->artisan('swarm:prune')->assertSuccessful();
    expect($store->find($this->childRunId)['status'])->toBe('completed');

    app(DurableSwarmManager::class)->recover(runId: $this->parentRunId);
    expect($store->find($this->parentRunId)['status'])->toBe('pending');

    $this->artisan('swarm:prune')->assertSuccessful();
    expect($store->find($this->childRunId))->toBeNull();
});
