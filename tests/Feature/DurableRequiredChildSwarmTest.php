<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Enums\CoordinationProfile;
use BuiltByBerry\LaravelSwarm\Events\SwarmChildCompleted;
use BuiltByBerry\LaravelSwarm\Events\SwarmChildFailed;
use BuiltByBerry\LaravelSwarm\Events\SwarmFailed;
use BuiltByBerry\LaravelSwarm\Exceptions\RequiredChildSwarmFailedException;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableChildSwarmCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence\DecoratingDurableRunStore;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\ChildDispatchingSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeParallelSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\RequiredChildDispatchingSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\RetryableNativeSettingsSwarm;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/**
 * A required child swarm that fails or is cancelled fails its parent (#716): no later step of
 * the parent runs, and its failure names the child. Nothing changes for any other child.
 */
beforeEach(function (): void {
    config()->set('swarm.persistence.driver', 'database');
    config()->set('swarm.durable.queue.connection', 'durable-test');
    Queue::fake();
    $this->artisan('migrate:fresh', ['--database' => 'testing'])->run();
    Event::fake([SwarmChildCompleted::class, SwarmChildFailed::class, SwarmFailed::class]);
    FakeResearcher::fake(fn (): string => 'research-out');
    FakeWriter::fake(fn (): string => 'writer-out');
    FakeEditor::fake(fn (): string => 'editor-out');
    $this->manager = app(DurableSwarmManager::class);
    $this->parentId = FakeSequentialSwarm::make()->dispatchDurable('parent')->runId;
});

function requiredChild(string $parentRunId, string $childRunId = 'child-a', bool $required = true): string
{
    app(DurableSwarmManager::class)->dispatchChildSwarm($parentRunId, FakeSequentialSwarm::class, new RunContext($childRunId, 'child task'), required: $required);

    return $childRunId;
}

/** Run every step job queued for this run: from the outbox, or pushed by swarm:recover. */
function requiredRunJobs(string $runId): int
{
    $jobs = DB::table('swarm_durable_outbox')->where('run_id', $runId)->where('dispatch_type', 'step')->orderBy('id')->pluck('payload')
        ->map(fn (string $payload): int => (int) json_decode($payload, true)['step_index'])
        ->merge(Queue::pushed(AdvanceDurableSwarm::class, fn (AdvanceDurableSwarm $job): bool => $job->runId === $runId)->map(fn (AdvanceDurableSwarm $job): int => $job->stepIndex));
    DB::table('swarm_durable_outbox')->where('run_id', $runId)->where('dispatch_type', 'step')->delete();
    Queue::fake();

    foreach ($jobs as $stepIndex) {
        (new AdvanceDurableSwarm($runId, $stepIndex))->handle(app(DurableSwarmManager::class));
    }

    return $jobs->count();
}

function requiredStatus(string $runId): ?string
{
    return app(DurableRunStore::class)->find($runId)['status'] ?? null;
}

/** @return array<string, mixed> */
function requiredFailure(string $runId): array
{
    return app(DurableRunStore::class)->find($runId)['failure'] ?? [];
}

function requiredSweep(): void
{
    test()->travel((int) config('swarm.durable.recovery.grace_seconds') + 1)->seconds();
    app(DurableSwarmManager::class)->recover();
}

/** The parent has not started: the jobs of its own dispatch are out of the way. */
function requiredForgetJobs(string $runId): void
{
    DB::table('swarm_durable_outbox')->where('run_id', $runId)->delete();
    Queue::fake();
}

test('a parent fails when its required child ends badly, however that happens', function (Closure $end, string $childStatus): void {
    $end($this->parentId);
    requiredRunJobs($this->parentId);

    expect(requiredStatus($this->parentId))->toBe('failed')
        ->and(requiredFailure($this->parentId))->toMatchArray([
            'class' => RequiredChildSwarmFailedException::class,
            'child_run_id' => 'child-a',
            'child_swarm_class' => FakeSequentialSwarm::class,
            'timed_out' => false,
        ])
        ->and(requiredFailure($this->parentId)['message'])->toContain('child-a')->toContain($childStatus === 'cancelled' ? 'was cancelled' : 'failed')
        ->and($this->manager->inspect($this->parentId)->children[0]['status'])->toBe($childStatus);
    FakeEditor::assertNeverPrompted();

    // Nothing is told twice, and the parent stays as it ended.
    requiredSweep();
    requiredRunJobs($this->parentId);
    expect(requiredStatus($this->parentId))->toBe('failed');
    Event::assertDispatchedTimes(SwarmChildFailed::class, 1);
    expect(Event::dispatched(SwarmFailed::class, fn (SwarmFailed $event): bool => $event->runId === $this->parentId
        && $event->exceptionClass === RequiredChildSwarmFailedException::class))->toHaveCount(1);
})->with([
    'failed' => [function (string $parent): void {
        FakeResearcher::fake(fn () => throw new RuntimeException('child broke'));
        $child = requiredChild($parent);
        expect(fn () => requiredRunJobs($child))->toThrow(RuntimeException::class);
    }, 'failed'],
    'cancelled' => [function (string $parent): void {
        requiredChild($parent);
        requiredForgetJobs($parent);
        app(DurableSwarmManager::class)->cancel('child-a');
    }, 'cancelled'],
    'failed, and its worker died before telling the parent' => [function (string $parent): void {
        requiredChild($parent);
        requiredForgetJobs($parent);
        $store = app(DurableRunStore::class);
        $store->markFailed('child-a', $store->acquireLease('child-a', 0, 60), ['message' => 'broke', 'class' => RuntimeException::class]);
        requiredSweep();
    }, 'failed'],
    'never started' => [function (string $parent): void {
        app()->bind(FakeSequentialSwarm::class, function (): FakeSequentialSwarm {
            static $made = 0;

            return $made++ === 0 ? new FakeSequentialSwarm : throw new RuntimeException('cannot be built');
        });
        requiredChild($parent);
        app()->offsetUnset(FakeSequentialSwarm::class);
    }, 'failed'],
    'stranded by a killed worker' => [function (string $parent): void {
        $manager = app(DurableSwarmManager::class);
        $manager->afterChildIntentForTesting(fn () => throw new RuntimeException('worker died'));
        expect(fn () => requiredChild($parent))->toThrow(RuntimeException::class, 'worker died');
        $manager->afterChildIntentForTesting(null);
        app(DurableRunStore::class)->markChildRunDispatched('child-a');
        requiredForgetJobs($parent);
        requiredSweep();
    }, 'failed'],
]);

test('a declared child fails its parent only when it is declared required', function (string $swarm, string $expected): void {
    $parentId = $swarm::make()->dispatchDurable('parent')->runId;
    requiredRunJobs($parentId);
    expect(requiredStatus($parentId))->toBe('waiting');
    FakeWriter::assertNeverPrompted();

    $this->manager->cancel((string) $this->manager->inspect($parentId)->children[0]['child_run_id']);
    requiredRunJobs($parentId);

    expect(requiredStatus($parentId))->toBe($expected);
    $expected === 'failed' ? FakeWriter::assertNeverPrompted() : FakeWriter::assertPrompted(fn (): bool => true);
    Event::assertDispatchedTimes(SwarmChildFailed::class, 1);
})->with([
    'required' => [RequiredChildDispatchingSwarm::class, 'failed'],
    'not required' => [ChildDispatchingSwarm::class, 'completed'],
]);

test('other children behave as they always did', function (bool $required, string $status): void {
    requiredChild($this->parentId, required: $required);
    $status === 'completed'
        ? collect(range(1, 3))->each(fn () => requiredRunJobs('child-a'))
        : $this->manager->cancel('child-a');
    $wait = $this->manager->inspect($this->parentId)->waits[0];

    expect(requiredStatus('child-a'))->toBe($status)
        ->and($wait['status'])->toBe('child_'.$status)
        ->and($wait['outcome'])->toBe(['status' => $status, 'child_run_id' => 'child-a', 'timed_out' => false])
        ->and(array_key_exists('child_required', $wait['metadata']))->toBe($required);

    collect(range(1, 3))->each(fn () => requiredRunJobs($this->parentId));
    expect(requiredStatus($this->parentId))->toBe('completed');
})->with([
    'not required, completed' => [false, 'completed'],
    'not required, cancelled' => [false, 'cancelled'],
    'required, completed' => [true, 'completed'],
]);

test('a parent that also waits on something else fails without waiting for it', function (bool $openedFirst): void {
    if ($openedFirst) {
        $this->manager->wait($this->parentId, 'approval');
    }
    requiredChild($this->parentId);
    if (! $openedFirst) {
        $this->manager->wait($this->parentId, 'approval');
    }
    requiredForgetJobs($this->parentId);

    $this->manager->cancel('child-a');

    expect(requiredRunJobs($this->parentId))->toBe(1)
        ->and(requiredStatus($this->parentId))->toBe('failed');
    FakeResearcher::assertNeverPrompted();
})->with([true, false]);

test('a job that finds the parent waiting still fails it when the last other wait closes meanwhile', function (): void {
    $this->manager->wait($this->parentId, 'approval');
    requiredChild($this->parentId);
    requiredForgetJobs($this->parentId);
    $this->manager->cancel('child-a');
    $closed = false;
    DB::listen(function ($query) use (&$closed): void {
        if (! $closed && str_starts_with($query->sql, 'select "status", "outcome", "metadata" from "swarm_durable_waits"')) {
            $closed = true;
            $this->manager->signal($this->parentId, 'approval');
            DB::table('swarm_durable_outbox')->where('run_id', $this->parentId)->delete();
        }
    });

    requiredRunJobs($this->parentId);

    expect($closed)->toBeTrue()
        ->and(requiredStatus($this->parentId))->toBe('failed');
});

test('a parent at its parallel join fails and its unfinished branches are cancelled', function (): void {
    $parentId = FakeParallelSwarm::make()->dispatchDurable('parallel')->runId;
    requiredRunJobs($parentId);
    requiredChild($parentId);
    expect(requiredStatus($parentId))->toBe('waiting');

    $this->manager->cancel('child-a');
    // Branch jobs already queued ahead of the step job that fails the parent.
    foreach (DB::table('swarm_durable_branches')->where('run_id', $parentId)->pluck('branch_id') as $branchId) {
        $this->manager->advanceBranch($parentId, $branchId);
    }
    FakeResearcher::assertNeverPrompted();
    FakeWriter::assertNeverPrompted();
    FakeEditor::assertNeverPrompted();
    requiredRunJobs($parentId);

    expect(requiredStatus($parentId))->toBe('failed')
        ->and(DB::table('swarm_durable_branches')->where('run_id', $parentId)->distinct()->pluck('status')->all())->toBe(['cancelled']);
});

test('a paused parent stays paused and fails when it is resumed', function (bool $otherWait): void {
    requiredChild($this->parentId);
    if ($otherWait) {
        $this->manager->wait($this->parentId, 'approval');
    }
    requiredForgetJobs($this->parentId);
    $this->manager->pause($this->parentId);

    $this->manager->cancel('child-a');
    expect(requiredRunJobs($this->parentId))->toBe(0)
        ->and(requiredStatus($this->parentId))->toBe('paused');

    $this->manager->resume($this->parentId);
    requiredRunJobs($this->parentId);
    expect(requiredStatus($this->parentId))->toBe('failed');
    FakeResearcher::assertNeverPrompted();
})->with(['alone' => [false], 'with another wait open' => [true]]);

test('a parent waiting to retry a step fails when the retry is due, before any agent runs', function (bool $otherWait): void {
    requiredChild($this->parentId);
    if ($otherWait) {
        $this->manager->wait($this->parentId, 'approval');
    }
    requiredForgetJobs($this->parentId);
    DB::table('swarm_durable_runs')->where('run_id', $this->parentId)->update(['next_retry_at' => now('UTC')->addSeconds(60)]);

    $this->manager->cancel('child-a');
    requiredRunJobs($this->parentId);
    expect(requiredStatus($this->parentId))->toBe($otherWait ? 'waiting' : 'pending');

    requiredSweep();
    requiredRunJobs($this->parentId);
    expect(requiredStatus($this->parentId))->toBe('failed');
    FakeResearcher::assertNeverPrompted();
})->with(['alone' => [false], 'with another wait open' => [true]]);

test('a required child that fails while the last step runs fails the parent, and that step does not run again', function (): void {
    requiredRunJobs($this->parentId);
    requiredRunJobs($this->parentId);
    $runs = 0;
    FakeEditor::fake(function () use (&$runs): string {
        $runs++;
        requiredChild($this->parentId);
        $this->manager->cancel('child-a');

        return 'editor-out';
    });

    requiredRunJobs($this->parentId);
    requiredSweep();
    requiredRunJobs($this->parentId);

    expect(requiredStatus($this->parentId))->toBe('failed')
        ->and(requiredFailure($this->parentId)['child_run_id'])->toBe('child-a')
        ->and($runs)->toBe(1);
});

test('a required child that fails as the last step ends keeps that step from completing the parent', function (): void {
    requiredRunJobs($this->parentId);
    requiredRunJobs($this->parentId);
    $prompted = false;
    $failed = false;
    FakeEditor::fake(function () use (&$prompted): string {
        $prompted = true;

        return 'editor-out';
    });
    DB::listen(function ($query) use (&$prompted, &$failed): void {
        // The worker's own read of the run between the step and what follows it.
        if ($prompted && ! $failed && DB::transactionLevel() === 0 && str_starts_with($query->sql, 'select * from "swarm_durable_runs"')) {
            $failed = true;
            requiredChild($this->parentId);
            $this->manager->cancel('child-a');
        }
    });

    requiredRunJobs($this->parentId);

    expect($failed)->toBeTrue()
        ->and(requiredStatus($this->parentId))->toBe('failed');
});

test('a cancellation already requested comes before the failure of a required child', function (): void {
    requiredChild($this->parentId);
    $this->manager->cancel('child-a');
    DB::table('swarm_durable_runs')->where('run_id', $this->parentId)->update(['cancel_requested_at' => now('UTC')]);

    requiredRunJobs($this->parentId);

    expect(requiredStatus($this->parentId))->toBe('cancelled');
});

test('recovery fails a waiting parent whose failing job was lost', function (bool $workerDied): void {
    requiredChild($this->parentId);
    $this->manager->wait($this->parentId, 'approval');
    $this->manager->cancel('child-a');
    requiredForgetJobs($this->parentId);
    if ($workerDied) {
        expect(app(DurableRunStore::class)->acquireLeaseForFailedRequiredChild($this->parentId, 0, 60))->toBeString();
    }

    // The job that was queued may still be on its way.
    $this->manager->recover();
    expect(requiredRunJobs($this->parentId))->toBe(0);

    $this->travel((int) config('swarm.durable.recovery.grace_seconds') + 1)->seconds();
    expect($this->manager->recover())->toContain($this->parentId);
    // Queued once per grace period, not once per sweep.
    $this->manager->recover();

    expect(requiredRunJobs($this->parentId))->toBe(1)
        ->and(requiredStatus($this->parentId))->toBe('failed');
})->with(['before it started' => [false], 'after it took the lease' => [true]]);

test('recovery reaches a failed required child past parents waiting after one that was not required', function (): void {
    $otherId = FakeSequentialSwarm::make()->dispatchDurable('other')->runId;
    foreach ([$this->parentId => false, $otherId => true] as $runId => $required) {
        requiredChild($runId, 'child-of-'.$runId, $required);
        $this->manager->wait($runId, 'approval');
        $this->manager->cancel('child-of-'.$runId);
        requiredForgetJobs($runId);
    }

    $this->travel((int) config('swarm.durable.recovery.grace_seconds') + 1)->seconds();
    $this->manager->recover(limit: 1);

    expect(requiredRunJobs($otherId))->toBe(1)
        ->and(requiredStatus($otherId))->toBe('failed')
        ->and(requiredRunJobs($this->parentId))->toBe(0)
        ->and(requiredStatus($this->parentId))->toBe('waiting');
});

test('a step that throws after a required child failed leaves the child named, and its own error reported', function (): void {
    FakeResearcher::fake(function (): string {
        requiredChild($this->parentId);
        $this->manager->cancel('child-a');

        throw new RuntimeException('the step broke too');
    });

    expect(fn () => (new AdvanceDurableSwarm($this->parentId, 0))->handle($this->manager))->toThrow(RuntimeException::class, 'the step broke too')
        ->and(requiredStatus($this->parentId))->toBe('failed')
        ->and(requiredFailure($this->parentId))->toMatchArray(['class' => RequiredChildSwarmFailedException::class, 'child_run_id' => 'child-a']);
});

test('a step that throws after the parent was asked to cancel leaves it cancelled', function (string $swarm): void {
    $parentId = $swarm::make()->dispatchDurable('parent')->runId;
    FakeResearcher::fake(function () use ($parentId): string {
        $this->manager->cancel($parentId);
        expect(requiredStatus($parentId))->toBe('running');
        requiredChild($parentId);
        $this->manager->cancel('child-a');

        throw new RuntimeException('the step broke too');
    });

    expect(fn () => (new AdvanceDurableSwarm($parentId, 0))->handle($this->manager))->toThrow(RuntimeException::class, 'the step broke too')
        ->and(requiredStatus($parentId))->toBe('cancelled');
})->with(['without a retry policy' => [FakeSequentialSwarm::class], 'with a retry left' => [RetryableNativeSettingsSwarm::class]]);

test('a parallel parent fails when its required child ends while its branches are fanned out', function (): void {
    $parentId = FakeParallelSwarm::make()->dispatchDurable('parallel')->runId;
    $raced = false;
    DB::listen(function ($query) use (&$raced, $parentId): void {
        // After the step's own check for a failed required child, before its branches exist.
        if (! $raced && str_starts_with($query->sql, 'select "status", "outcome", "metadata" from "swarm_durable_waits"')) {
            $raced = true;
            requiredChild($parentId);
            $this->manager->cancel('child-a');
        }
    });
    (new AdvanceDurableSwarm($parentId, 0))->handle($this->manager);
    requiredRunJobs($parentId);
    expect($raced)->toBeTrue()
        ->and(requiredStatus($parentId))->toBe('waiting');

    foreach (DB::table('swarm_durable_branches')->where('run_id', $parentId)->pluck('branch_id') as $branchId) {
        $this->manager->advanceBranch($parentId, $branchId);
    }
    requiredRunJobs($parentId);

    expect(requiredStatus($parentId))->toBe('failed')
        ->and(requiredFailure($parentId)['child_run_id'])->toBe('child-a');
    FakeResearcher::assertNeverPrompted();
});

test('a job that reaches a waiting parent runs nothing while nothing it requires has failed', function (): void {
    requiredChild($this->parentId, 'child-a', required: false);
    requiredChild($this->parentId, 'child-b');
    $this->manager->cancel('child-a');
    requiredForgetJobs($this->parentId);

    requiredSweep();
    expect(requiredRunJobs($this->parentId))->toBe(0);

    (new AdvanceDurableSwarm($this->parentId, 0))->handle($this->manager);
    expect(requiredStatus($this->parentId))->toBe('waiting');
    FakeResearcher::assertNeverPrompted();
});

test('a required child that is a parent itself passes its failure up', function (): void {
    $childId = requiredChild($this->parentId);
    requiredChild($childId, 'grandchild');
    requiredForgetJobs($childId);
    requiredForgetJobs($this->parentId);

    $this->manager->cancel('grandchild');
    requiredRunJobs($childId);
    requiredRunJobs($this->parentId);

    expect(requiredFailure($childId)['child_run_id'])->toBe('grandchild')
        ->and($this->manager->inspect($this->parentId)->children[0]['failure'])->toMatchArray(['class' => RequiredChildSwarmFailedException::class, 'child_run_id' => 'grandchild'])
        ->and(requiredStatus($this->parentId))->toBe('failed')
        ->and(requiredFailure($this->parentId)['child_run_id'])->toBe('child-a');
});

test('the failure names the child even when nothing is captured', function (): void {
    foreach (['inputs', 'outputs', 'artifacts'] as $kind) {
        config()->set('swarm.capture.'.$kind, false);
    }
    requiredChild($this->parentId);
    $this->manager->cancel('child-a');
    requiredRunJobs($this->parentId);

    $named = ['class' => RequiredChildSwarmFailedException::class, 'child_run_id' => 'child-a', 'child_swarm_class' => FakeSequentialSwarm::class];
    $error = json_decode((string) DB::table('swarm_run_histories')->where('run_id', $this->parentId)->value('error'), true);
    expect(requiredFailure($this->parentId))->toMatchArray($named)
        ->and(requiredFailure($this->parentId)['message'] ?? '')->not->toContain('child-a')
        ->and($error)->toMatchArray($named);
});

test('a child class or run id that says timeout does not mark the parent as timed out', function (): void {
    requiredChild($this->parentId, 'timeout-report');
    $this->manager->cancel('timeout-report');
    requiredRunJobs($this->parentId);

    expect(requiredFailure($this->parentId)['timed_out'])->toBeFalse()
        ->and(app(DurableRunStore::class)->find($this->parentId)['timed_out_at'])->toBeNull();
});

test('a parent past its deadline fails naming the child, not as timed out', function (): void {
    requiredChild($this->parentId);
    $this->travel((int) config('swarm.timeout') + 1)->seconds();
    $this->manager->cancel('child-a');
    requiredRunJobs($this->parentId);

    expect(requiredFailure($this->parentId))->toMatchArray(['class' => RequiredChildSwarmFailedException::class, 'child_run_id' => 'child-a']);
});

test('the other children of the parent keep running', function (): void {
    requiredChild($this->parentId);
    requiredChild($this->parentId, 'child-b');
    $this->manager->cancel('child-a');
    requiredRunJobs($this->parentId);

    expect(requiredStatus($this->parentId))->toBe('failed')
        ->and(requiredStatus('child-b'))->toBe('pending');
    collect(range(0, 2))->each(fn (int $step) => (new AdvanceDurableSwarm('child-b', $step))->handle($this->manager));
    expect(requiredStatus('child-b'))->toBe('completed')
        ->and(requiredStatus($this->parentId))->toBe('failed');
});

test('a child dispatched twice is required if either dispatch said so', function (bool $first): void {
    requiredChild($this->parentId, required: $first);
    requiredChild($this->parentId, required: ! $first);
    $this->manager->cancel('child-a');
    requiredRunJobs($this->parentId);

    expect(requiredStatus($this->parentId))->toBe('failed');
})->with(['required first' => [true], 'required second' => [false]]);

test('a signal sent by hand to a required child wait overrides it', function (): void {
    requiredChild($this->parentId);
    requiredForgetJobs($this->parentId);
    $this->manager->signal($this->parentId, 'child:child-a');
    $this->manager->cancel('child-a');

    requiredRunJobs($this->parentId);

    expect(requiredStatus($this->parentId))->toBe('pending');
    FakeResearcher::assertPrompted(fn (): bool => true);
});

test('a required child is refused where its failure could not fail the parent', function (Closure $dispatch, string $message): void {
    expect(fn () => $dispatch($this->parentId))->toThrow(SwarmException::class, $message);

    expect(DB::table('swarm_durable_child_runs')->count())->toBe(0)
        ->and(DB::table('swarm_durable_waits')->count())->toBe(0);
})->with([
    'custom store' => [function (string $parent): void {
        app()->makeWith(DurableChildSwarmCoordinator::class, ['durableRuns' => new DecoratingDurableRunStore(app(DurableRunStore::class))])
            ->dispatchChildSwarm($parent, FakeSequentialSwarm::class, 'task', required: true);
    }, 'bundled database durable run store'],
    'queued hierarchical parent' => [function (string $parent): void {
        DB::table('swarm_durable_runs')->where('run_id', $parent)->update(['coordination_profile' => CoordinationProfile::QueueHierarchicalParallel->value]);
        requiredChild($parent);
    }, 'queued hierarchical run'],
]);
