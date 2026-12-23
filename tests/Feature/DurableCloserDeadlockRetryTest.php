<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableSignalHandler;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence\DecoratingDurableRunStore;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\Boundary\RecordingLogger;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Psr\Log\LoggerInterface;

/**
 * #662: on MySQL a wait closer can be rolled back as the deadlock victim of a step
 * checkpoint inserting its declared wait. Each closer's own transaction is then run again.
 * The deadlock here is injected once, after the closer has closed its wait and as it
 * publishes to the context; the real one is covered on MySQL in
 * tests/ProcessConcurrency/DurableCheckpointCloserLockOrderTest.php.
 */
beforeEach(function (): void {
    config()->set('swarm.persistence.driver', 'database');
    config()->set('queue.connections.durable-test', ['driver' => 'null']);
    config()->set('swarm.durable.queue.connection', 'durable-test');
    config()->set('swarm.durable.queue.name', 'swarm-durable');

    foreach ([ContextStore::class, ArtifactRepository::class, RunHistoryStore::class, DurableRunStore::class, SwarmRunner::class, DurableSwarmManager::class] as $abstract) {
        app()->forgetInstance($abstract);
    }

    Artisan::call('migrate:fresh', ['--database' => 'testing']);
    Queue::fake();
    $this->closerLogger = new RecordingLogger;
    app()->instance(LoggerInterface::class, $this->closerLogger);
});

/**
 * The next context write fails once with a deadlock. Returns how often it did.
 *
 * @return Closure(): int
 */
function closerRetryDeadlockOnce(): Closure
{
    $injected = 0;

    DB::listen(static function (QueryExecuted $query) use (&$injected): void {
        if ($injected === 0 && str_starts_with($query->sql, 'update') && str_contains($query->sql, 'swarm_contexts')) {
            $injected++;

            throw new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
        }
    });

    return static function () use (&$injected): int {
        return $injected;
    };
}

function closerRetryRun(): string
{
    return FakeSequentialSwarm::make()->dispatchDurable('closer-retry-task')->runId;
}

function closerRetryStepEntries(string $runId): int
{
    return DB::table('swarm_durable_outbox')->where('run_id', $runId)->where('dispatch_type', 'step')->count();
}

test('a signal rolled back by a deadlock is accepted on the next attempt, once', function (bool $atomicStore): void {
    $runId = closerRetryRun();
    app(DurableSwarmManager::class)->wait($runId, 'approval');
    $entries = closerRetryStepEntries($runId);
    $signals = $atomicStore
        ? app(DurableSignalHandler::class)
        : app()->makeWith(DurableSignalHandler::class, ['durableRuns' => new DecoratingDurableRunStore(app(DurableRunStore::class))]);
    $deadlocks = closerRetryDeadlockOnce();

    $result = $signals->signal($runId, 'approval', ['approved' => true], 'key-1');

    $signal = DB::table('swarm_durable_signals')->where('run_id', $runId)->sole();
    $wait = DB::table('swarm_durable_waits')->where('run_id', $runId)->sole();

    expect($deadlocks())->toBe(1)
        ->and($result->accepted)->toBeTrue()
        ->and($result->duplicate)->toBeFalse()
        ->and($signal->status)->toBe('consumed')
        ->and($wait->status)->toBe('signalled')
        ->and((int) $wait->signal_id)->toBe((int) $signal->id)
        ->and(app(DurableRunStore::class)->find($runId)['status'])->toBe('pending')
        ->and(closerRetryStepEntries($runId) - $entries)->toBe(1);
})->with(['the bundled store' => true, 'a store without atomic acceptance' => false]);

test('a wait timeout rolled back by a deadlock closes in the same sweep and continues the run once', function (): void {
    $runId = closerRetryRun();
    app(DurableSwarmManager::class)->wait($runId, 'approval', timeoutSeconds: 60);
    $past = now('UTC')->subMinute();
    DB::table('swarm_durable_waits')->where('run_id', $runId)->update(['timeout_at' => $past]);
    DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['wait_timeout_at' => $past]);
    $entries = closerRetryStepEntries($runId);
    $pushed = Queue::pushed(AdvanceDurableSwarm::class)->count();
    $deadlocks = closerRetryDeadlockOnce();

    app(DurableSwarmManager::class)->recover($runId);

    expect($deadlocks())->toBe(1)
        ->and(DB::table('swarm_durable_waits')->where('run_id', $runId)->value('status'))->toBe('timed_out')
        ->and(app(ContextStore::class)->find($runId)['metadata']['durable_wait_outcomes']['approval']['status'] ?? null)->toBe('timed_out')
        ->and($this->closerLogger->containing('skipping a timed-out durable wait'))->toBe([])
        // The sweep pushes the step itself and writes no entry.
        ->and(Queue::pushed(AdvanceDurableSwarm::class)->count() - $pushed)->toBe(1)
        ->and(closerRetryStepEntries($runId) - $entries)->toBe(0);
});

test('a child outcome rolled back by a deadlock is delivered in the same sweep, once', function (): void {
    $runId = closerRetryRun();
    $child = app(DurableSwarmManager::class)->dispatchChildSwarm($runId, FakeSequentialSwarm::class, 'child-task');
    app(DurableRunStore::class)->updateChildRun($child->childRunId, 'completed', 'child-out');
    $entries = closerRetryStepEntries($runId);
    $deadlocks = closerRetryDeadlockOnce();

    app(DurableSwarmManager::class)->recover($runId);

    expect($deadlocks())->toBe(1)
        ->and(DB::table('swarm_durable_waits')->where('run_id', $runId)->value('status'))->toBe('child_completed')
        ->and(app(ContextStore::class)->find($runId)['metadata']['durable_child_runs'][$child->childRunId]['status'] ?? null)->toBe('completed')
        ->and(DB::table('swarm_durable_child_runs')->where('child_run_id', $child->childRunId)->value('terminal_event_dispatched_at'))->not->toBeNull()
        ->and(closerRetryStepEntries($runId) - $entries)->toBe(1);
});
