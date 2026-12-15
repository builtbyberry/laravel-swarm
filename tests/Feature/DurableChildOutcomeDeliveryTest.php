<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmChildCompleted;
use BuiltByBerry\LaravelSwarm\Events\SwarmChildFailed;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Persistence\SwarmPersistenceCipher;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Crypt;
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
function outcomeEndRunOnly(string $childRunId, string $status, string $message = 'it broke', string $class = RuntimeException::class): void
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
        : $store->markFailed($childRunId, $token, ['message' => $message, 'class' => $class, 'timed_out' => str_contains($message, 'timeout')]);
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

test('an outcome recovery delivers carries the child output, and is delivered without it when it cannot be read', function (string $policy, string $stored, ?string $expected): void {
    config()->set('swarm.persistence.decrypt_failure_policy', $policy);
    $child = outcomeChild($this->parentId);
    outcomeEndRunOnly($child, 'completed');
    DB::table('swarm_run_histories')->where('run_id', $child)->update(['output' => $stored, 'context' => 'null']);

    outcomeSweep();

    expect(outcomeRow()->status)->toBe('completed')
        ->and(outcomeStatus($this->parentId))->toBe('pending')
        ->and(app(DurableRunStore::class)->childRunForChild($child)['output'])->toBe($expected);
})->with([
    'readable' => ['throw', 'the answer', 'the answer'],
    'undecryptable' => ['throw', 'sw0:not-a-payload', null],
    'undecryptable, legacy policy' => ['legacy', 'sw0:not-a-payload', null],
]);

test('a logger that throws does not keep an outcome from its parent', function (Throwable $error): void {
    $child = outcomeChild($this->parentId);
    outcomeEndRunOnly($child, 'completed');
    DB::table('swarm_run_histories')->where('run_id', $child)->update(['output' => 'sw0:not-a-payload']);
    $logged = 0;
    Event::listen(MessageLogged::class, function () use (&$logged, $error): void {
        $logged++;
        throw $error;
    });

    outcomeSweep();

    expect($logged)->toBeGreaterThan(0)
        ->and(outcomeRow()->status)->toBe('completed')
        ->and(outcomeStatus($this->parentId))->toBe('pending');
})->with(['any error' => [new RuntimeException('logger broke')], 'a logger that writes to a database' => [new PDOException('logger broke')]]);

test('recovery marks a child as timed out only when its run passed its deadline', function (bool $pastDeadline, string $message, string $class, ?bool $expected): void {
    $child = outcomeChild($this->parentId);
    $this->travel($pastDeadline ? (int) config('swarm.timeout') + 1 : 1)->seconds();
    outcomeEndRunOnly($child, 'failed', $message, $class);

    outcomeSweep();

    expect(json_decode(outcomeRow()->failure, true)['timed_out'] ?? null)->toBe($expected);
})->with([
    'ordinary failure that mentions a timeout' => [false, 'connection timeout', SwarmException::class, null],
    'the same after the deadline' => [true, 'connection timeout', RuntimeException::class, null],
    'ordinary failure past the deadline' => [true, 'it broke', SwarmException::class, null],
    'past its deadline' => [true, 'exceeded its configured timeout', SwarmException::class, true],
]);

test('a listener that throws does not undo, repeat or hide a delivery', function (): void {
    $other = FakeSequentialSwarm::make()->dispatchDurable('other parent')->runId;
    outcomeEndRunOnly(outcomeChild($this->parentId), 'completed');
    outcomeEndRunOnly(outcomeChild($other, 'child-b'), 'completed');
    $calls = 0;
    $throw = function () use (&$calls): void {
        $calls++;
        throw new RuntimeException('listener broke');
    };
    Event::swap(Event::getFacadeRoot()->dispatcher);
    app()->forgetInstance(DurableSwarmManager::class);
    Event::listen(SwarmChildCompleted::class, $throw);
    Event::listen(SwarmChildFailed::class, $throw);
    $this->travel((int) config('swarm.durable.recovery.grace_seconds') + 1)->seconds();

    expect(app(DurableSwarmManager::class)->recover(limit: 1))->toContain($this->parentId)
        ->and(outcomeStatus($this->parentId))->toBe('pending')
        ->and(outcomeStatus($other))->toBe('waiting')
        ->and($calls)->toBe(1);

    $third = FakeSequentialSwarm::make()->dispatchDurable('third parent')->runId;
    app(DurableSwarmManager::class)->cancel(outcomeChild($third, 'child-c'));
    expect(outcomeStatus($third))->toBe('pending')->and($calls)->toBe(2);

    // The application's transaction decides what is kept, so there the error reaches it.
    $fourth = FakeSequentialSwarm::make()->dispatchDurable('fourth parent')->runId;
    outcomeChild($fourth, 'child-d');
    expect(fn () => DB::transaction(fn () => app(DurableSwarmManager::class)->cancel('child-d')))->toThrow(RuntimeException::class, 'listener broke');
});

test('a failed delivery does not write the database error to the log', function (bool $cancel): void {
    $child = outcomeChild($this->parentId);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged): void {
        $logged[] = $message->message.json_encode($message->context);
    });
    $parentId = $this->parentId;
    $break = function () use ($parentId): void {
        DB::listen(function ($query) use ($parentId): void {
            if (preg_match('/^(insert into|update) "swarm_contexts"/', $query->sql) === 1 && in_array($parentId, $query->bindings, true)) {
                throw new RuntimeException('bound-secret');
            }
        });
    };

    if ($cancel) {
        $break();
        app(DurableSwarmManager::class)->cancel($child);
    } else {
        outcomeEndRunOnly($child, 'completed');
        $break();
        outcomeSweep();
    }

    expect(implode($logged))->toContain($this->parentId)->toContain('RuntimeException')->not->toContain('bound-secret');
})->with(['cancel' => [true], 'recovery' => [false]]);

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

test('a child that cannot be delivered does not stop the next child of the same parent', function (): void {
    foreach (['child-a', 'child-b'] as $child) {
        outcomeEndRunOnly(outcomeChild($this->parentId, $child), 'completed');
    }
    DB::listen(function ($query): void {
        if (str_starts_with($query->sql, 'update "swarm_durable_waits"') && in_array('child:child-a', $query->bindings, true)) {
            throw new RuntimeException('child-a cannot be delivered');
        }
    });

    outcomeSweep();

    expect(DB::table('swarm_durable_waits')->pluck('status', 'name')->all())
        ->toBe(['child:child-a' => 'waiting', 'child:child-b' => 'child_completed']);
});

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
    // Telling the parent needs none of the child's prompts and files.
    DB::table('swarm_native_inputs')->insert(['id' => 'n1', 'run_id' => $child, 'format_version' => 1, 'state' => 'ready', 'payload_hash' => str_repeat('0', 64), 'payload' => SwarmPersistenceCipher::PREFIX.Crypt::encryptString('{}'), 'expires_at' => now()->subDay(), 'created_at' => now(), 'updated_at' => now()]);
    // A null run_id must stay prunable while a run is protected.
    DB::table('swarm_durable_webhook_idempotency')->insert(['scope' => 's', 'idempotency_key' => 'k', 'request_hash' => 'h', 'status' => 'failed', 'run_id' => null, 'created_at' => now()->subYear(), 'updated_at' => now()->subYear()]);

    $this->artisan('swarm:prune')->assertSuccessful();

    expect(outcomeStatus($child))->toBe('completed')
        ->and(app(DatabaseRunHistoryStore::class)->find($child)['output'])->toBe('the answer')
        ->and(DB::table('swarm_native_inputs')->count())->toBe(0)
        ->and(DB::table('swarm_durable_webhook_idempotency')->count())->toBe(0);

    // Recorded on the child, with the parent still waiting: it has not been told yet.
    app(DurableRunStore::class)->updateChildRun($child, 'completed', 'the answer');
    $this->artisan('swarm:prune')->assertSuccessful();
    expect(outcomeStatus($child))->toBe('completed');

    outcomeSweep();
    expect(outcomeStatus($this->parentId))->toBe('pending');
    Event::assertDispatchedTimes(SwarmChildCompleted::class, 1);

    $this->artisan('swarm:prune')->assertSuccessful();
    expect(outcomeStatus($child))->toBeNull()
        ->and(app(DatabaseRunHistoryStore::class)->find($child))->toBeNull();
});

test('prune does not keep the run of an untold child that recovery will not deliver', function (bool $customStore): void {
    $child = outcomeChild($this->parentId);
    outcomeEndRunOnly($child, 'completed');
    DB::table('swarm_run_histories')->where('run_id', $child)->update(['status' => 'completed', 'expires_at' => now()->subDay()]);
    $customStore
        ? app()->instance(DurableRunStore::class, Mockery::mock(DurableRunStore::class))
        : app(DurableRunStore::class)->cancel($this->parentId);

    $this->artisan('swarm:prune')->assertSuccessful();

    expect(DB::table('swarm_durable_runs')->where('run_id', $child)->exists())->toBeFalse();
})->with(['parent ended' => [false], 'custom store' => [true]]);

test('cancelling a parent keeps the outcome of a child whose run has already ended', function (string $status): void {
    outcomeEndRunOnly(outcomeChild($this->parentId), $status);
    DB::table('swarm_run_histories')->where('run_id', 'child-a')->update(['output' => 'the answer']);

    app(DurableSwarmManager::class)->cancel($this->parentId);

    $child = app(DurableRunStore::class)->childRunForChild('child-a');
    expect($child['status'])->toBe($status)
        ->and($child['output'])->toBe($status === 'completed' ? 'the answer' : null)
        ->and($child['failure']['message'] ?? null)->toBe($status === 'failed' ? 'it broke' : null);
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
