<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableOutbox;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableBranch;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableBranchAdmission;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableEagerDispatcher;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\QueuedHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FlakyDurableAgent;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\RetryableDurableSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\ZeroDelayRetryDurableSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\ZeroDelayRetryParallelDurableSwarm;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * #677 (CR15): a zero-delay retry stamps next_retry_at with the clock of the
 * worker that failed. With eager dispatch on, the retry is pushed at once; a
 * worker whose clock is behind that stamp is refused the lease and, before this
 * fix, the retry waited a full relay reservation timeout. The refused job now
 * re-pushes itself for when the retry falls due by its own clock.
 */
/**
 * Holds every branch, and moves the clock across the retry's due second while the
 * lease is attempted, so the attempt straddles it and the store leases the branch.
 */
final class SkewHoldingBranchAdmission extends DurableBranchAdmission
{
    public function leaseNeedsHeldCheck(string $runId): bool
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 12:00:00.001', 'UTC'));

        return true;
    }

    public function isHeld(string $runId, string $branchId): bool
    {
        return true;
    }
}

function skewConfigureRuntime(): void
{
    config()->set('swarm.persistence.driver', 'database');
    config()->set('queue.connections.durable-test', ['driver' => 'null']);
    config()->set('swarm.durable.queue.connection', 'durable-test');
    config()->set('swarm.durable.queue.name', 'swarm-durable');
    config()->set('swarm.durable.relay.reservation_timeout_seconds', 60);

    app()->forgetInstance(ContextStore::class);
    app()->forgetInstance(ArtifactRepository::class);
    app()->forgetInstance(RunHistoryStore::class);
    app()->forgetInstance(DurableRunStore::class);
    app()->forgetInstance(SwarmRunner::class);
    app()->forgetInstance(QueuedHierarchicalCoordinator::class);
    app()->forgetInstance(DurableSwarmManager::class);
}

/**
 * @return list<AdvanceDurableSwarm|AdvanceDurableBranch>
 */
function skewPushedAdvanceJobs(string $runId): array
{
    $jobs = [];

    foreach (Queue::pushedJobs() as $pushes) {
        foreach ($pushes as $push) {
            $job = $push['job'];

            if (($job instanceof AdvanceDurableSwarm || $job instanceof AdvanceDurableBranch) && $job->runId === $runId) {
                $jobs[] = $job;
            }
        }
    }

    return $jobs;
}

/**
 * @return list<AdvanceDurableSwarm>
 */
function skewDirectStepJobs(string $runId): array
{
    return array_values(array_filter(
        skewPushedAdvanceJobs($runId),
        fn (object $job): bool => $job instanceof AdvanceDurableSwarm && $job->outboxEntryId !== null,
    ));
}

/**
 * @return list<AdvanceDurableBranch>
 */
function skewDirectBranchJobs(string $runId, string $branchId): array
{
    return array_values(array_filter(
        skewPushedAdvanceJobs($runId),
        fn (object $job): bool => $job instanceof AdvanceDurableBranch && $job->branchId === $branchId && $job->outboxEntryId !== null,
    ));
}

function skewDelaySeconds(object $job): ?int
{
    $delay = $job->delay ?? null;

    if ($delay === null) {
        return null;
    }

    if ($delay instanceof DateInterval) {
        return (int) Carbon::now()->diffInSeconds(Carbon::now()->add($delay));
    }

    if ($delay instanceof DateTimeInterface) {
        return (int) round(Carbon::now()->diffInSeconds(Carbon::instance($delay)));
    }

    return (int) $delay;
}

beforeEach(function (): void {
    skewConfigureRuntime();
    Carbon::setTestNow(Carbon::parse('2026-12-07 12:00:00.250', 'UTC'));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

test('flag on: a zero-delay step retry refused by a worker whose clock is behind runs once it falls due, not after the relay timeout', function (): void {
    config()->set('swarm.durable.eager_dispatch', true);
    Queue::fake();
    FlakyDurableAgent::reset(failuresBeforeSuccess: 1);
    $runId = ZeroDelayRetryDurableSwarm::make()->dispatchDurable('retry-task')->runId;
    $manager = app(DurableSwarmManager::class);

    (new AdvanceDurableSwarm($runId, 0))->handle($manager);
    $retry = skewDirectStepJobs($runId)[0];

    // The worker that picks the retry up runs three seconds behind the one that failed.
    Carbon::setTestNow(Carbon::parse('2026-12-07 11:59:57.250', 'UTC'));
    $retry->handle($manager);

    $repushed = array_values(array_filter(skewDirectStepJobs($runId), fn (AdvanceDurableSwarm $job): bool => $job !== $retry));

    expect(FlakyDurableAgent::$attempts)->toBe(1)
        ->and($repushed)->toHaveCount(1)
        ->and($repushed[0]->stepIndex)->toBe(0)
        ->and($repushed[0]->outboxEntryId)->toBe($retry->outboxEntryId)
        ->and($repushed[0]->retryDueRedeliveries)->toBe(1)
        ->and(skewDelaySeconds($repushed[0]))->toBe(3);

    // Delivered when due by that worker's clock, it takes the lease and settles its entry.
    Carbon::setTestNow(Carbon::parse('2026-12-07 12:00:00.500', 'UTC'));
    $repushed[0]->handle($manager);

    expect($manager->find($runId)['status'])->toBe('completed')
        ->and(FlakyDurableAgent::$attempts)->toBe(2)
        ->and(DB::table('swarm_durable_outbox')->where('id', $retry->outboxEntryId)->exists())->toBeFalse();
});

test('flag on: a zero-delay branch retry refused by a worker whose clock is behind runs once it falls due', function (): void {
    config()->set('swarm.durable.eager_dispatch', true);
    Queue::fake();
    FlakyDurableAgent::reset(failuresBeforeSuccess: 1);
    FakeResearcher::fake(['stable-branch']);
    $runId = ZeroDelayRetryParallelDurableSwarm::make()->dispatchDurable('parallel-retry-task')->runId;
    $manager = app(DurableSwarmManager::class);

    (new AdvanceDurableSwarm($runId, 0))->handle($manager);
    $first = skewDirectBranchJobs($runId, 'parallel:1')[0];
    $first->handle($manager);
    $retry = array_values(array_filter(skewDirectBranchJobs($runId, 'parallel:1'), fn (AdvanceDurableBranch $job): bool => $job !== $first))[0];

    Carbon::setTestNow(Carbon::parse('2026-12-07 11:59:57.250', 'UTC'));
    $retry->handle($manager);

    $repushed = array_values(array_filter(
        skewDirectBranchJobs($runId, 'parallel:1'),
        fn (AdvanceDurableBranch $job): bool => $job !== $first && $job !== $retry,
    ));

    expect(FlakyDurableAgent::$attempts)->toBe(1)
        ->and($repushed)->toHaveCount(1)
        ->and($repushed[0]->outboxEntryId)->toBe($retry->outboxEntryId)
        ->and($repushed[0]->retryDueRedeliveries)->toBe(1)
        ->and(skewDelaySeconds($repushed[0]))->toBe(3);

    Carbon::setTestNow(Carbon::parse('2026-12-07 12:00:00.500', 'UTC'));
    $repushed[0]->handle($manager);

    expect(FlakyDurableAgent::$attempts)->toBe(2)
        ->and(app(DurableRunStore::class)->findBranch($runId, 'parallel:1')['status'])->toBe('completed')
        ->and(DB::table('swarm_durable_outbox')->where('id', $retry->outboxEntryId)->exists())->toBeFalse();
});

test('flag on: a late eager job never runs a delayed retry early; it is pushed again for when the retry is due', function (): void {
    config()->set('swarm.durable.eager_dispatch', true);
    Queue::fake();
    FlakyDurableAgent::reset(failuresBeforeSuccess: 1);
    $runId = RetryableDurableSwarm::make()->dispatchDurable('retry-task')->runId;
    $manager = app(DurableSwarmManager::class);

    // A direct job for step 0 delivered again after the step failed and a 60-second retry was scheduled.
    (new AdvanceDurableSwarm($runId, 0))->handle($manager);
    $entry = app(DurableOutbox::class)->enqueueStep($runId, 0, 'durable-test', 'swarm-durable', directDispatch: true);
    $late = new AdvanceDurableSwarm($runId, 0, outboxEntryId: $entry);
    $late->handle($manager);

    $repushed = array_values(array_filter(skewDirectStepJobs($runId), fn (AdvanceDurableSwarm $job): bool => $job !== $late));

    expect(FlakyDurableAgent::$attempts)->toBe(1)
        ->and($manager->find($runId)['status'])->toBe('pending')
        ->and($repushed)->toHaveCount(1)
        ->and(skewDelaySeconds($repushed[0]))->toBe(60);

    Carbon::setTestNow(Carbon::parse('2026-12-07 12:01:00.250', 'UTC'));
    $repushed[0]->handle($manager);

    expect(FlakyDurableAgent::$attempts)->toBe(2)
        ->and($manager->find($runId)['status'])->toBe('completed');
});

/**
 * A zero-delay retry whose direct job has been pushed, read back at a worker three
 * seconds behind the stamp.
 *
 * @return array{0: string, 1: AdvanceDurableSwarm, 2: DurableSwarmManager}
 */
function skewRefusableRetry(): array
{
    config()->set('swarm.durable.eager_dispatch', true);
    Queue::fake();
    FlakyDurableAgent::reset(failuresBeforeSuccess: 1);
    $runId = ZeroDelayRetryDurableSwarm::make()->dispatchDurable('retry-task')->runId;
    $manager = app(DurableSwarmManager::class);
    (new AdvanceDurableSwarm($runId, 0))->handle($manager);
    $retry = skewDirectStepJobs($runId)[0];
    Carbon::setTestNow(Carbon::parse('2026-12-07 11:59:57.250', 'UTC'));

    return [$runId, $retry, $manager];
}

test('a refused job is not pushed again once eager dispatch is switched off', function (): void {
    [$runId, $retry, $manager] = skewRefusableRetry();
    $before = count(skewPushedAdvanceJobs($runId));

    config()->set('swarm.durable.eager_dispatch', false);
    $retry->handle($manager);

    expect(skewPushedAdvanceJobs($runId))->toHaveCount($before)
        ->and(FlakyDurableAgent::$attempts)->toBe(1);
});

test('a refused job is not pushed again on the sync driver', function (): void {
    [$runId, $retry, $manager] = skewRefusableRetry();
    $before = count(skewPushedAdvanceJobs($runId));

    config()->set('queue.connections.durable-test', ['driver' => 'sync']);
    $retry->handle($manager);

    expect(skewPushedAdvanceJobs($runId))->toHaveCount($before);
});

test('a job refused while another holds the lease is not pushed again', function (): void {
    [$runId, $retry, $manager] = skewRefusableRetry();
    $before = count(skewPushedAdvanceJobs($runId));

    DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['leased_until' => Carbon::parse('2026-12-07 12:05:00', 'UTC')]);
    $retry->handle($manager);

    expect(skewPushedAdvanceJobs($runId))->toHaveCount($before);
});

test('a retry due further off than the reservation timeout is left to the relay', function (): void {
    [$runId, $retry, $manager] = skewRefusableRetry();
    $before = count(skewPushedAdvanceJobs($runId));

    config()->set('swarm.durable.relay.reservation_timeout_seconds', 2);
    $retry->handle($manager);

    expect(skewPushedAdvanceJobs($runId))->toHaveCount($before);
});

test('one job is pushed again at most three times', function (): void {
    [$runId, $retry, $manager] = skewRefusableRetry();
    $before = count(skewPushedAdvanceJobs($runId));

    $retry->retryDueRedeliveries = 3;
    $retry->handle($manager);
    expect(skewPushedAdvanceJobs($runId))->toHaveCount($before);

    $retry->retryDueRedeliveries = 2;
    $retry->handle($manager);
    $pushed = skewPushedAdvanceJobs($runId);

    expect($pushed)->toHaveCount($before + 1)
        ->and(end($pushed)->retryDueRedeliveries)->toBe(3);
});

test('the refusal cause is read from the clock around the lease attempt, not the re-read', function (): void {
    [$runId, $retry, $manager] = skewRefusableRetry();
    $eager = app(DurableEagerDispatcher::class);
    $run = $manager->find($runId); // next_retry_at 12:00:00
    $at = fn (string $time): Carbon => Carbon::parse('2026-12-07 '.$time, 'UTC');
    $before = count(skewPushedAdvanceJobs($runId));
    $lastDelay = function () use ($runId): ?int {
        $pushed = skewPushedAdvanceJobs($runId);

        return skewDelaySeconds(end($pushed));
    };

    // The attempt straddled the due second and the re-read is slow: pushed in one second.
    Carbon::setTestNow($at('12:00:01.100'));
    expect($eager->stepWhenRetryDue($retry->outboxEntryId, $run, 0, $at('11:59:59.999'), $at('12:00:00.001')))->toBeTrue()
        ->and(skewPushedAdvanceJobs($runId))->toHaveCount($before + 1)
        ->and($lastDelay())->toBe(1);

    // The attempt ended before the due second: pushed for when it is due.
    Carbon::setTestNow($at('11:59:58.600'));
    expect($eager->stepWhenRetryDue($retry->outboxEntryId, $run, 0, $at('11:59:58.400'), $at('11:59:58.500')))->toBeTrue()
        ->and($lastDelay())->toBe(2);

    // The retry was due before the attempt began: refused for another reason.
    Carbon::setTestNow($at('12:00:00.500'));
    expect($eager->stepWhenRetryDue($retry->outboxEntryId, $run, 0, $at('12:00:00.400'), $at('12:00:00.450')))->toBeFalse();

    // A lease ending in the second the attempt began may be what refused it.
    $leased = array_merge($run, ['leased_until' => '2026-12-07 11:59:58']);
    expect($eager->stepWhenRetryDue($retry->outboxEntryId, $leased, 0, $at('11:59:58.400'), $at('11:59:58.500')))->toBeFalse();

    // A reservation timeout of zero leaves even the straddle to the relay.
    config()->set('swarm.durable.relay.reservation_timeout_seconds', 0);
    expect($eager->stepWhenRetryDue($retry->outboxEntryId, $run, 0, $at('11:59:59.999'), $at('12:00:00.001')))->toBeFalse();
});

test('a branch the fan-out cap held is not pushed again', function (): void {
    config()->set('swarm.durable.eager_dispatch', true);
    Queue::fake();
    FlakyDurableAgent::reset(failuresBeforeSuccess: 1);
    FakeResearcher::fake(['stable-branch']);
    $runId = ZeroDelayRetryParallelDurableSwarm::make()->dispatchDurable('parallel-retry-task')->runId;
    $manager = app(DurableSwarmManager::class);
    (new AdvanceDurableSwarm($runId, 0))->handle($manager);
    $first = skewDirectBranchJobs($runId, 'parallel:1')[0];
    $first->handle($manager);
    $retry = array_values(array_filter(skewDirectBranchJobs($runId, 'parallel:1'), fn (AdvanceDurableBranch $job): bool => $job !== $first))[0];

    app()->bind(DurableBranchAdmission::class, SkewHoldingBranchAdmission::class);
    app()->forgetInstance(DurableSwarmManager::class);
    $held = app(DurableSwarmManager::class);
    $before = count(skewPushedAdvanceJobs($runId));

    Carbon::setTestNow(Carbon::parse('2026-12-07 11:59:59.999', 'UTC'));
    $retry->handle($held);

    expect(skewPushedAdvanceJobs($runId))->toHaveCount($before)
        ->and(FlakyDurableAgent::$attempts)->toBe(1);
});

test('the bundled store reads the retry gate on the write connection, not a lagging replica', function (): void {
    [$runId] = skewRefusableRetry();
    $store = app(DurableRunStore::class);
    FakeResearcher::fake(['stable-branch']);
    $branchRunId = ZeroDelayRetryParallelDurableSwarm::make()->dispatchDurable('parallel-retry-task')->runId;
    (new AdvanceDurableSwarm($branchRunId, 0))->handle(app(DurableSwarmManager::class)); // fans the branches out
    $connection = DB::connection();

    // A replica that has not caught up: it has no swarm tables at all.
    $connection->setReadPdo(new PDO('sqlite::memory:'));

    try {
        expect(fn () => $connection->table('swarm_durable_runs')->where('run_id', $runId)->first())->toThrow(QueryException::class)
            ->and($store->retryGateRow($runId)['next_retry_at'])->not->toBeNull()
            ->and($store->branchRetryGateRow($branchRunId, 'parallel:1')['status'])->toBe('pending');
    } finally {
        $connection->setReadPdo(null);
    }
});

test('the advancers re-push through the dispatcher bound to the swarm connection', function (): void {
    $manager = app(DurableSwarmManager::class);
    $read = fn (object $object, string $property): mixed => (fn () => $this->{$property})->call($object);
    $shared = $read($read($manager, 'retryHandler'), 'eager');

    expect($read($read($manager, 'advancer'), 'eager'))->toBe($shared)
        ->and($read($read($manager, 'branchAdvancer'), 'eager'))->toBe($shared);
});

test('flag off: a zero-delay retry is unchanged — relay row, no direct push, stamp at the failing clock', function (): void {
    config()->set('swarm.durable.eager_dispatch', false);
    Queue::fake();
    FlakyDurableAgent::reset(failuresBeforeSuccess: 1);
    $runId = ZeroDelayRetryDurableSwarm::make()->dispatchDurable('retry-task')->runId;
    $manager = app(DurableSwarmManager::class);

    (new AdvanceDurableSwarm($runId, 0))->handle($manager);

    $run = $manager->find($runId);
    $rows = DB::table('swarm_durable_outbox')->where('run_id', $runId)->get();

    expect(skewDirectStepJobs($runId))->toBe([])
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]->reserved_at)->toBeNull()
        ->and(Carbon::parse($run['next_retry_at'], 'UTC')->format('Y-m-d H:i:s'))->toBe('2026-12-07 12:00:00');

    // A relay-pushed job (no entry) on a worker behind is refused and pushes nothing.
    $pushedBefore = count(skewPushedAdvanceJobs($runId));
    Carbon::setTestNow(Carbon::parse('2026-12-07 11:59:57.250', 'UTC'));
    (new AdvanceDurableSwarm($runId, 0))->handle($manager);

    expect(FlakyDurableAgent::$attempts)->toBe(1)
        ->and(skewPushedAdvanceJobs($runId))->toHaveCount($pushedBefore);
});
