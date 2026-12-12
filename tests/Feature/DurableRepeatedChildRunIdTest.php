<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmChildStarted;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeParallelSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/**
 * Dispatching a child again under a run id that already exists (#713).
 */
beforeEach(function (): void {
    config()->set('swarm.persistence.driver', 'database');
    config()->set('swarm.durable.queue.connection', 'durable-test');
    Queue::fake();
    $this->artisan('migrate:fresh', ['--database' => 'testing'])->run();
    Event::fake([SwarmChildStarted::class]);
    $this->parentId = FakeSequentialSwarm::make()->dispatchDurable('parent')->runId;
});

/** @return array<string, mixed> */
function repeatedChildRow(): array
{
    return (array) DB::table('swarm_durable_child_runs')->where('child_run_id', 'child-a')->sole();
}

function repeatedChildDispatch(string $parentId, string $swarm, string $input): string
{
    return app(DurableSwarmManager::class)->dispatchChildSwarm($parentId, $swarm, new RunContext('child-a', $input))->status;
}

test('a repeated dispatch leaves a claimed child as it is', function (): void {
    repeatedChildDispatch($this->parentId, FakeSequentialSwarm::class, 'first');
    $before = repeatedChildRow();
    $this->travel(5)->seconds();

    expect(repeatedChildDispatch($this->parentId, FakeParallelSwarm::class, 'second'))->toBe('pending')
        ->and($before['dispatched_at'])->not->toBeNull()
        ->and($before['recovery_input'])->not->toBeNull()
        ->and(repeatedChildRow())->toBe($before);

    Event::assertDispatchedTimes(SwarmChildStarted::class, 1);
});

test('a repeated dispatch does not fail on a claimed child whose stored input cannot be decrypted', function (): void {
    repeatedChildDispatch($this->parentId, FakeSequentialSwarm::class, 'first');
    DB::table('swarm_durable_child_runs')->where('child_run_id', 'child-a')->update(['context_payload' => '{"run_id":"child-a","input":"sw0:bm90LXJlYWw="}']);

    expect(repeatedChildDispatch($this->parentId, FakeSequentialSwarm::class, 'second'))->toBe('pending');
});

test('a repeated dispatch whose input mentions a locked database is not taken for a deadlock', function (): void {
    config()->set('swarm.persistence.encrypt_at_rest', false);
    repeatedChildDispatch($this->parentId, FakeSequentialSwarm::class, 'first');

    expect(repeatedChildDispatch($this->parentId, FakeSequentialSwarm::class, 'why is the database is locked error shown?'))->toBe('pending');
});

test('recovery continues a parent that dispatched a completed child again', function (): void {
    $store = app(DurableRunStore::class);
    $manager = app(DurableSwarmManager::class);

    repeatedChildDispatch($this->parentId, FakeSequentialSwarm::class, 'first');
    $store->updateChildRun('child-a', 'completed', 'child output');
    $manager->recover(runId: $this->parentId);
    $before = repeatedChildRow();
    expect($store->find($this->parentId)['status'])->toBe('pending');

    expect(repeatedChildDispatch($this->parentId, FakeSequentialSwarm::class, 'second'))->toBe('completed')
        ->and(repeatedChildRow())->toBe($before)
        ->and($store->find($this->parentId)['status'])->toBe('waiting');

    $manager->recover(runId: $this->parentId);

    expect($store->find($this->parentId)['status'])->toBe('pending')
        ->and(collect($store->waits($this->parentId))->where('status', 'waiting'))->toBeEmpty();

    Event::assertDispatchedTimes(SwarmChildStarted::class, 1);
});

test('a completed child without a claim is left as it is', function (): void {
    repeatedChildDispatch($this->parentId, FakeSequentialSwarm::class, 'first');
    app(DurableRunStore::class)->updateChildRun('child-a', 'completed', 'child output');
    DB::table('swarm_durable_child_runs')->where('child_run_id', 'child-a')->update(['dispatched_at' => null]);
    $before = repeatedChildRow();

    expect(repeatedChildDispatch($this->parentId, FakeParallelSwarm::class, 'second'))->toBe('completed')
        ->and(repeatedChildRow())->toBe($before);
});

test('a child whose dispatch failed before it started is dispatched again', function (): void {
    expect(repeatedChildDispatch($this->parentId, FakeSequentialSwarm::class, 'first'))->toBe('pending');
    DB::table('swarm_durable_runs')->where('run_id', 'child-a')->delete();
    DB::table('swarm_durable_child_runs')->where('child_run_id', 'child-a')->update(['status' => 'failed', 'dispatched_at' => null, 'recovery_input' => null]);

    expect(repeatedChildDispatch($this->parentId, FakeParallelSwarm::class, 'second'))->toBe('pending')
        ->and(repeatedChildRow())->child_swarm_class->toBe(FakeParallelSwarm::class)
        ->dispatched_at->not->toBeNull()
        ->recovery_input->not->toBeNull()
        ->and(app(DurableRunStore::class)->find('child-a')['swarm_class'])->toBe(FakeParallelSwarm::class);

    Event::assertDispatchedTimes(SwarmChildStarted::class, 2);
});
