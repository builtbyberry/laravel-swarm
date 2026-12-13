<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmChildFailed;
use BuiltByBerry\LaravelSwarm\Events\SwarmChildStarted;
use BuiltByBerry\LaravelSwarm\Exceptions\UnrecoverableChildIntentException;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableChildSwarmCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/**
 * A child whose worker was killed after claiming it and before its run existed: recovery
 * fails it once the claim is past the grace period, continues its parent, and never starts it.
 */
beforeEach(function (): void {
    config()->set('swarm.persistence.driver', 'database');
    config()->set('swarm.durable.queue.connection', 'durable-test');
    config()->set('swarm.capture.inputs', false);
    Queue::fake();
    $this->artisan('migrate:fresh', ['--database' => 'testing'])->run();
    // Before the first run: the services keep the dispatcher they were built with.
    Event::fake([SwarmChildStarted::class, SwarmChildFailed::class]);
    $this->parentId = FakeSequentialSwarm::make()->dispatchDurable('parent')->runId;
});

function strandedDispatch(string $parentRunId): void
{
    app(DurableSwarmManager::class)->dispatchChildSwarm($parentRunId, FakeSequentialSwarm::class, new RunContext('child-a', 'operational-secret'));
}

/** Commit the child's intent, claim it, and die. */
function strandedClaim(string $parentRunId): void
{
    $manager = app(DurableSwarmManager::class);
    $manager->afterChildIntentForTesting(fn () => throw new RuntimeException('worker died'));
    expect(fn () => strandedDispatch($parentRunId))->toThrow(RuntimeException::class, 'worker died');
    $manager->afterChildIntentForTesting(null);
    expect(app(DurableRunStore::class)->markChildRunDispatched('child-a'))->toBeTrue();
}

function strandedRow(): object
{
    return DB::table('swarm_durable_child_runs')->where('child_run_id', 'child-a')->first();
}

/** Sweep after the claim's grace period. */
function strandedSweep(): void
{
    test()->travel((int) config('swarm.durable.recovery.grace_seconds') + 1)->seconds();
    app(DurableSwarmManager::class)->recover();
}

/** Run $then once, while a worker that claimed the child is building its swarm. */
function strandedWhileStarting(Closure $then): void
{
    $done = false;
    app()->bind(FakeSequentialSwarm::class, function () use (&$done, $then): FakeSequentialSwarm {
        if (! $done && DB::table('swarm_durable_child_runs')->where('child_run_id', 'child-a')->whereNotNull('dispatched_at')->exists()) {
            $done = true;
            $then();
        }

        return new FakeSequentialSwarm;
    });
}

test('a child whose worker died holding its claim is failed after the grace period and its parent continues', function (): void {
    strandedClaim($this->parentId);

    // Still inside the grace period: the worker may be about to start it.
    app(DurableSwarmManager::class)->recover();
    expect(strandedRow()->status)->toBe('pending');

    strandedSweep();
    strandedSweep();

    expect(strandedRow()->status)->toBe('failed')
        ->and(json_decode(strandedRow()->failure, true)['class'])->toBe(UnrecoverableChildIntentException::class)
        ->and(strandedRow()->recovery_input)->toBeNull()
        ->and(app(DurableRunStore::class)->find('child-a'))->toBeNull()
        ->and(app(DurableRunStore::class)->find($this->parentId)['status'])->toBe('pending');
    Event::assertNotDispatched(SwarmChildStarted::class);
    Event::assertDispatchedTimes(SwarmChildFailed::class, 1);
});

test('a slow worker cannot start a child recovery has failed, nor reopen it', function (): void {
    strandedWhileStarting(fn () => strandedSweep());
    strandedDispatch($this->parentId);

    expect(strandedRow()->status)->toBe('failed')
        ->and(app(DurableRunStore::class)->find('child-a'))->toBeNull()
        ->and(DB::table('swarm_run_histories')->where('run_id', 'child-a')->exists())->toBeFalse()
        ->and(DB::table('swarm_contexts')->where('run_id', 'child-a')->exists())->toBeFalse();

    strandedDispatch($this->parentId);

    expect(strandedRow()->status)->toBe('failed')
        ->and(app(DurableRunStore::class)->find('child-a'))->toBeNull();
    Event::assertNotDispatched(SwarmChildStarted::class);
});

test('a child that started is left alone by a sweep that selected it before', function (): void {
    strandedDispatch($this->parentId);
    $this->travel(1)->hours();

    $failed = app()->makeWith(DurableChildSwarmCoordinator::class, ['durableRuns' => app(DurableRunStore::class)])
        ->failStrandedChild(app(DatabaseDurableRunStore::class), ['child_run_id' => 'child-a', 'parent_run_id' => $this->parentId], 300);
    strandedSweep();

    expect($failed)->toBeFalse()
        ->and(strandedRow()->status)->toBe('pending')
        ->and(app(DurableRunStore::class)->find($this->parentId)['status'])->toBe('waiting');
    Event::assertNotDispatched(SwarmChildFailed::class);
});

test('starting a child writes its record, so a waiting sweep does not decide on an old snapshot', function (): void {
    strandedWhileStarting(fn () => test()->travel(10)->seconds());
    strandedDispatch($this->parentId);

    expect(strandedRow()->updated_at)->toBeGreaterThan(strandedRow()->dispatched_at);
});

test('a child recovery is starting is refused when its kept context names no parent', function (): void {
    $manager = app(DurableSwarmManager::class);
    $manager->afterChildIntentForTesting(fn () => throw new RuntimeException('worker died'));
    expect(fn () => strandedDispatch($this->parentId))->toThrow(RuntimeException::class);
    $manager->afterChildIntentForTesting(null);
    $payload = (new RunContext('child-a', 'kept'))->toArray();
    $payload['metadata'] = [];
    DB::table('swarm_durable_child_runs')->where('child_run_id', 'child-a')->update(['recovery_input' => null, 'context_payload' => json_encode($payload)]);
    $stalled = false;
    strandedWhileStarting(function () use (&$stalled): void {
        $stalled = true;
        strandedSweep();
    });

    $manager->recover();

    expect($stalled)->toBeTrue()
        ->and(strandedRow()->status)->toBe('failed')
        ->and(app(DurableRunStore::class)->find('child-a'))->toBeNull();
});

test('an outcome that arrives after recovery failed the child does not replace the failure', function (): void {
    strandedClaim($this->parentId);
    $swept = false;
    DB::listen(function ($query) use (&$swept): void {
        if (! $swept && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'from "swarm_durable_child_runs" where "child_run_id" = ?')) {
            $swept = true;
            strandedSweep();
        }
    });

    app()->makeWith(DurableChildSwarmCoordinator::class, ['durableRuns' => app(DurableRunStore::class)])
        ->markChildTerminalIfNeeded('child-a', 'completed', 'late', null);

    expect($swept)->toBeTrue()
        ->and(strandedRow()->status)->toBe('failed')
        ->and(strandedRow()->failure)->not->toBeNull();
});

test('a sweep inside an application transaction fails the child only once that commits', function (): void {
    strandedClaim($this->parentId);

    DB::transaction(function (): void {
        strandedSweep();
        expect(strandedRow()->status)->toBe('pending');
    });

    expect(strandedRow()->status)->toBe('failed');
});
