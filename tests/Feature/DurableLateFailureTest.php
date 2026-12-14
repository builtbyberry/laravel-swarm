<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmFailed;
use BuiltByBerry\LaravelSwarm\Exceptions\LostDurableLeaseException;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableBranch;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Runners\DurableRunRecorder;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeParallelFailingSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/**
 * Ending a run as failed is decided by the durable lease alone (#720). The lease on the
 * run's history may be one a dead worker, or a fan-out that began long ago, left to expire.
 */
beforeEach(function (): void {
    config()->set('swarm.persistence.driver', 'database');
    config()->set('swarm.durable.queue.connection', 'durable-test');
    Queue::fake();
    $this->artisan('migrate:fresh', ['--database' => 'testing'])->run();
    Event::fake([SwarmFailed::class]);
    FakeResearcher::fake(['research']);
    FakeWriter::fake(['draft']);
    FakeEditor::fake(['edited']);
});

/** Run the step's agent, then die before anything it did is written. */
function lateFailureDieDuringStep(string $runId): void
{
    $manager = app(DurableSwarmManager::class);
    $manager->beforeStepCheckpointForTesting(static fn () => throw new Error('worker killed'));

    try {
        expect(fn () => (new AdvanceDurableSwarm($runId, 0))->handle($manager))->toThrow(Error::class, 'worker killed');
    } finally {
        $manager->beforeStepCheckpointForTesting(null);
    }

    expect(lateFailureStatuses($runId))->toBe(['running', 'running']);
}

/** Let every lease and the grace period pass, then recover and run what recovery sent. */
function lateFailureSweep(): void
{
    test()->travel(301)->seconds();
    $manager = app(DurableSwarmManager::class);

    foreach ($manager->recover() as $runId) {
        (new AdvanceDurableSwarm($runId, (int) $manager->find($runId)['next_step_index']))->handle($manager);
    }
}

/** @return array{0: ?string, 1: ?string} the durable run's status, then its history's */
function lateFailureStatuses(string $runId): array
{
    return [
        app(DurableRunStore::class)->find($runId)['status'] ?? null,
        app(RunHistoryStore::class)->find($runId)['status'] ?? null,
    ];
}

test('a run whose worker died during a step fails when it is recovered after its deadline', function (): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable('task')->runId;
    lateFailureDieDuringStep($runId);

    lateFailureSweep();
    lateFailureSweep();

    expect(lateFailureStatuses($runId))->toBe(['failed', 'failed']);
    Event::assertDispatchedTimes(SwarmFailed::class, 1);
    Event::assertDispatched(SwarmFailed::class, fn (SwarmFailed $event): bool => $event->runId === $runId
        && str_contains($event->exception->getMessage(), 'exceeded its configured timeout'));
});

test('a run an earlier version already failed to end is ended by a later recovery', function (): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable('task')->runId;
    lateFailureDieDuringStep($runId);

    // What each earlier sweep left: a new durable lease, and the history as the dead worker had it.
    $this->travel(301)->seconds();
    expect(app(DurableRunStore::class)->acquireLease($runId, 0, 300))->not->toBeNull();

    lateFailureSweep();

    expect(lateFailureStatuses($runId))->toBe(['failed', 'failed']);
    Event::assertDispatchedTimes(SwarmFailed::class, 1);
});

test('a parallel run fails when a branch fails after the fan-out lease expired', function (): void {
    config()->set('swarm.durable.parallel.failure_policy', 'fail_run');
    $runId = FakeParallelFailingSwarm::make()->dispatchDurable('task')->runId;
    $manager = app(DurableSwarmManager::class);
    (new AdvanceDurableSwarm($runId, 0))->handle($manager);

    $this->travel(301)->seconds();
    (new AdvanceDurableBranch($runId, 'parallel:1'))->handle($manager);

    expect(lateFailureStatuses($runId))->toBe(['failed', 'failed']);
    Event::assertDispatchedTimes(SwarmFailed::class, 1);
});

test('a parent continues once its child, left running by a dead worker, is failed', function (): void {
    config()->set('swarm.timeout', 3600);
    $parentId = FakeSequentialSwarm::make()->dispatchDurable('parent')->runId;
    config()->set('swarm.timeout', 300);
    app(DurableSwarmManager::class)->dispatchChildSwarm($parentId, FakeSequentialSwarm::class, new RunContext('child-a', 'child task'));
    lateFailureDieDuringStep('child-a');
    expect(app(DurableRunStore::class)->find($parentId)['status'])->toBe('waiting');

    lateFailureSweep();
    lateFailureSweep();

    expect(lateFailureStatuses('child-a'))->toBe(['failed', 'failed'])
        ->and(app(DurableRunStore::class)->find($parentId)['next_step_index'])->toBe(1);
});

test('a worker that lost the durable lease cannot fail the run', function (): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable('task')->runId;
    $store = app(DurableRunStore::class);
    $lost = $store->acquireLease($runId, 0, 300);
    $this->travel(301)->seconds();
    $store->acquireLease($runId, 0, 300);

    expect(fn () => app(DurableRunRecorder::class)->fail($runId, $lost, new RuntimeException('late'), new RunContext($runId, 'task'), 300))
        ->toThrow(LostDurableLeaseException::class)
        ->and(lateFailureStatuses($runId))->toBe(['pending', 'pending']);
});

test('a history that has already ended is not changed', function (): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable('task')->runId;
    DB::table('swarm_run_histories')->where('run_id', $runId)->update(['status' => 'completed', 'finished_at' => now('UTC')]);
    $before = DB::table('swarm_run_histories')->where('run_id', $runId)->first();
    $this->travel(5)->seconds();

    $token = app(DurableRunStore::class)->acquireLease($runId, 0, 300);
    app(DurableRunRecorder::class)->fail($runId, $token, new RuntimeException('late'), new RunContext($runId, 'task'), 300);

    expect(DB::table('swarm_run_histories')->where('run_id', $runId)->first())->toEqual($before);
});
