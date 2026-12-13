<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmChildCompleted;
use BuiltByBerry\LaravelSwarm\Events\SwarmChildFailed;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/**
 * A child's run ending and its parent being told are two writes (#717). Whatever ends the
 * child's run, and wherever a worker dies in between, the parent is told once.
 */
beforeEach(function (): void {
    config()->set('swarm.persistence.driver', 'database');
    config()->set('swarm.durable.queue.connection', 'durable-test');
    config()->set('swarm.capture.inputs', false);
    Queue::fake();
    $this->artisan('migrate:fresh', ['--database' => 'testing'])->run();
    Event::fake([SwarmChildCompleted::class, SwarmChildFailed::class]);
    $this->parentId = FakeSequentialSwarm::make()->dispatchDurable('parent')->runId;
});

function outcomeChild(string $parentRunId, string $childRunId = 'child-a'): string
{
    app(DurableSwarmManager::class)->dispatchChildSwarm($parentRunId, FakeSequentialSwarm::class, new RunContext($childRunId, 'child task'));

    return $childRunId;
}

/** End the child's own run, and die before its parent is told. */
function outcomeEndRunOnly(string $childRunId, string $status): void
{
    $store = app(DurableRunStore::class);

    // What cancelling an idle child did before #717: those parents are stuck already.
    if ($status === 'cancelled') {
        expect($store->cancel($childRunId))->toBeTrue();

        return;
    }

    $token = $store->acquireLease($childRunId, 0, 60);
    $status === 'completed'
        ? $store->markCompleted($childRunId, $token)
        : $store->markFailed($childRunId, $token, ['message' => 'it broke', 'class' => RuntimeException::class, 'timed_out' => false]);
}

function outcomeStatus(string $runId): ?string
{
    return app(DurableRunStore::class)->find($runId)['status'] ?? null;
}

function outcomeRow(string $childRunId = 'child-a'): object
{
    return DB::table('swarm_durable_child_runs')->where('child_run_id', $childRunId)->first();
}

function outcomeSweep(int $limit = 50): void
{
    test()->travel((int) config('swarm.durable.recovery.grace_seconds') + 1)->seconds();
    app(DurableSwarmManager::class)->recover(limit: $limit);
}

/** Make every delivery to this parent throw. */
function outcomeBreakParent(string $parentRunId): void
{
    config()->set('swarm.persistence.encrypt_at_rest', true);
    config()->set('swarm.persistence.decrypt_failure_policy', 'throw');
    DB::table('swarm_contexts')->where('run_id', $parentRunId)->update(['input' => 'sw0:not-a-payload']);
}

test('cancelling an idle child tells its parent at once', function (Closure $idle): void {
    $manager = app(DurableSwarmManager::class);
    $child = outcomeChild($this->parentId);
    $idle($manager, $child);

    $manager->cancel($child);

    expect(outcomeRow()->status)->toBe('cancelled')
        ->and(outcomeStatus($this->parentId))->toBe('pending');

    outcomeSweep();
    Event::assertDispatchedTimes(SwarmChildFailed::class, 1);
})->with([
    'pending' => [fn () => null],
    'waiting' => [fn (DurableSwarmManager $manager, string $child) => $manager->wait($child, 'approval')],
    'paused' => [fn (DurableSwarmManager $manager, string $child) => $manager->pause($child)],
]);

test('recovery delivers the outcome of a child whose run ended without its parent being told', function (string $status): void {
    $child = outcomeChild($this->parentId);
    outcomeEndRunOnly($child, $status);

    // Inside the grace period the child's own worker may be about to tell the parent.
    app(DurableSwarmManager::class)->recover();
    expect(outcomeRow()->status)->toBe('pending');

    outcomeSweep();
    outcomeSweep();

    expect(outcomeRow()->status)->toBe($status)
        ->and(outcomeStatus($this->parentId))->toBe('pending');
    Event::assertDispatchedTimes(SwarmChildCompleted::class, $status === 'completed' ? 1 : 0);
    Event::assertDispatchedTimes(SwarmChildFailed::class, $status === 'completed' ? 0 : 1);

    if ($status === 'failed') {
        // As the child's own worker records it, without the store's timed_out marker.
        expect(json_decode(outcomeRow()->failure, true))->toBe(['message' => 'it broke', 'class' => RuntimeException::class]);
    }
})->with(['completed', 'failed', 'cancelled']);

test('an outcome recovery delivers carries the child output, and is delivered without it when it cannot be read', function (string $stored, ?string $expected): void {
    config()->set('swarm.persistence.decrypt_failure_policy', 'throw');
    $child = outcomeChild($this->parentId);
    outcomeEndRunOnly($child, 'completed');
    DB::table('swarm_run_histories')->where('run_id', $child)->update(['output' => $stored]);

    outcomeSweep();

    expect(outcomeRow()->status)->toBe('completed')
        ->and(outcomeStatus($this->parentId))->toBe('pending')
        ->and(app(DurableRunStore::class)->childRunForChild($child)['output'])->toBe($expected);
})->with([
    'readable' => ['the answer', 'the answer'],
    'undecryptable' => ['sw0:not-a-payload', null],
]);

test('a parent that cannot be told does not stop the next one, even at a limit of one', function (bool $recorded): void {
    $other = FakeSequentialSwarm::make()->dispatchDurable('other parent')->runId;
    outcomeEndRunOnly(outcomeChild($this->parentId), 'completed');
    outcomeEndRunOnly(outcomeChild($other, 'child-b'), 'completed');

    if ($recorded) {
        // The worker died later: the child rows are terminal, the parents' waits still open.
        app(DurableRunStore::class)->updateChildRun('child-a', 'completed');
        app(DurableRunStore::class)->updateChildRun('child-b', 'completed');
    }

    outcomeBreakParent($this->parentId);
    outcomeSweep(limit: 1);

    expect(outcomeStatus($this->parentId))->toBe('waiting')
        ->and(outcomeStatus($other))->toBe('pending');
})->with(['child not recorded' => [false], 'child recorded, parent not told' => [true]]);

test('inside an application transaction a failed delivery still reaches the caller', function (): void {
    outcomeEndRunOnly(outcomeChild($this->parentId), 'completed');
    app(DurableRunStore::class)->updateChildRun('child-a', 'completed');
    outcomeBreakParent($this->parentId);

    expect(fn () => DB::transaction(fn () => app(DurableSwarmManager::class)->recover()))->toThrow(Exception::class);
});

test('cancelling a child succeeds when its parent cannot be told, and recovery tells it later', function (): void {
    $child = outcomeChild($this->parentId);
    $input = DB::table('swarm_contexts')->where('run_id', $this->parentId)->value('input');
    outcomeBreakParent($this->parentId);

    app(DurableSwarmManager::class)->cancel($child);
    expect(outcomeStatus($child))->toBe('cancelled');

    DB::table('swarm_contexts')->where('run_id', $this->parentId)->update(['input' => $input]);
    outcomeSweep();
    expect(outcomeStatus($this->parentId))->toBe('pending');
});

test('prune keeps the run of a child whose parent has not been told, and removes it afterwards', function (): void {
    $child = outcomeChild($this->parentId);
    // The outcome as a completed run records it, then a worker death before delivery.
    outcomeEndRunOnly($child, 'completed');
    DB::table('swarm_run_histories')->where('run_id', $child)->update(['status' => 'completed', 'output' => 'the answer', 'expires_at' => now()->subDay()]);
    // A null run_id must stay prunable while a run is protected.
    DB::table('swarm_durable_webhook_idempotency')->insert(['scope' => 's', 'idempotency_key' => 'k', 'request_hash' => 'h', 'status' => 'failed', 'run_id' => null, 'created_at' => now()->subYear(), 'updated_at' => now()->subYear()]);

    $this->artisan('swarm:prune')->assertSuccessful();

    expect(outcomeStatus($child))->toBe('completed')
        ->and(app(DatabaseRunHistoryStore::class)->find($child)['output'])->toBe('the answer')
        ->and(DB::table('swarm_durable_webhook_idempotency')->count())->toBe(0);

    outcomeSweep();
    expect(outcomeStatus($this->parentId))->toBe('pending');
    Event::assertDispatchedTimes(SwarmChildCompleted::class, 1);

    $this->artisan('swarm:prune')->assertSuccessful();
    expect(outcomeStatus($child))->toBeNull()
        ->and(app(DatabaseRunHistoryStore::class)->find($child))->toBeNull();
});

test('prune does not keep the run of an untold child once its parent has ended', function (): void {
    $child = outcomeChild($this->parentId);
    outcomeEndRunOnly($child, 'completed');
    DB::table('swarm_run_histories')->where('run_id', $child)->update(['status' => 'completed', 'expires_at' => now()->subDay()]);
    app(DurableRunStore::class)->cancel($this->parentId);

    $this->artisan('swarm:prune')->assertSuccessful();

    expect(outcomeStatus($child))->toBeNull();
});

test('cancelling a parent keeps the outcome of a child whose run has already ended', function (string $status): void {
    outcomeEndRunOnly(outcomeChild($this->parentId), $status);

    app(DurableSwarmManager::class)->cancel($this->parentId);

    expect(outcomeRow()->status)->toBe($status);
})->with(['completed', 'failed']);

test('cancelling a parent cancels every child although one cannot be decrypted', function (): void {
    outcomeChild($this->parentId);
    outcomeChild($this->parentId, 'child-b');
    config()->set('swarm.persistence.decrypt_failure_policy', 'throw');
    DB::table('swarm_durable_child_runs')->where('child_run_id', 'child-a')->update(['output' => 'sw0:not-a-payload']);

    app(DurableSwarmManager::class)->cancel($this->parentId);

    expect(outcomeStatus('child-a'))->toBe('cancelled')
        ->and(outcomeStatus('child-b'))->toBe('cancelled')
        ->and(outcomeStatus($this->parentId))->toBe('cancelled');
    Event::assertDispatchedTimes(SwarmChildFailed::class, 2);
});
