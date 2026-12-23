<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Enums\ExecutionMode;
use BuiltByBerry\LaravelSwarm\Enums\Topology;
use BuiltByBerry\LaravelSwarm\Events\SwarmFailed;
use BuiltByBerry\LaravelSwarm\Events\SwarmStepCompleted;
use BuiltByBerry\LaravelSwarm\Events\SwarmStepStarted;
use BuiltByBerry\LaravelSwarm\Exceptions\LostDurableLeaseException;
use BuiltByBerry\LaravelSwarm\Exceptions\LostSwarmLeaseException;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceNativeAgentSettingsDurableBranch;
use BuiltByBerry\LaravelSwarm\Jobs\InvokeNativeAgentSettingsSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\ResumeNativeAgentSettingsQueuedHierarchicalSwarm;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\QueuedHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\NativeAgentSettingsAttempt;
use BuiltByBerry\LaravelSwarm\Support\NativeInputManager;
use BuiltByBerry\LaravelSwarm\Support\NativeInputRecipient;
use BuiltByBerry\LaravelSwarm\Support\QueuedRunAcquisition;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeRoutedHierarchicalSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Support\QueuedFanOutWaitScenarios as FanOuts;
use BuiltByBerry\LaravelSwarm\Tests\Support\QueuedFirstFanOutRecoveryScenarios as Scenarios;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Prompts\AgentPrompt;

/**
 * #756 on sqlite. The recovery cases run on MySQL and Postgres too, with a killed worker,
 * in ProcessConcurrency/QueuedFirstFanOutRecoveryRealDbTest.
 */
beforeEach(function (): void {
    Scenarios::setUp();
    $this->failed = [];
    Event::listen(SwarmFailed::class, function (SwarmFailed $event): void {
        $this->failed[] = $event->runId;
    });
});

afterEach(function (): void {
    Scenarios::tearDown();
});

function firstFanOutCalls(string $agent): int
{
    return count(array_filter(Scenarios::calls(), static fn (string $call): bool => str_starts_with($call, $agent)));
}

/** Swap in a durable store whose next lease attempt does not succeed. */
function firstFanOutLeaseRefused(bool $throws): void
{
    $store = app()->makeWith(FirstFanOutLeaseStore::class, []);
    $store->throws = $throws;
    app()->instance(DurableRunStore::class, $store);
    foreach ([DurableSwarmManager::class, SwarmRunner::class, QueuedHierarchicalCoordinator::class] as $abstract) {
        app()->forgetInstance($abstract);
    }
}

class FirstFanOutLeaseStore extends DatabaseDurableRunStore
{
    public ?bool $throws = null;

    public function acquireLease(string $runId, int $expectedStepIndex, int $stepTimeoutSeconds): ?string
    {
        $throws = $this->throws;
        $this->throws = null;

        return match ($throws) {
            null => parent::acquireLease($runId, $expectedStepIndex, $stepTimeoutSeconds),
            true => throw new LostDurableLeaseException('lost while it was taken'),
            false => null,
        };
    }
}

test('a run whose first fan-out was never saved is recovered from its stored plan (#756)', function (bool $prefix, bool $capture): void {
    if (! $capture) {
        config()->set('swarm.capture.inputs', false);
        config()->set('swarm.capture.outputs', false);
        config()->set('swarm.capture.artifacts', false);
        config()->set('swarm.capture.active_context', true);
        FanOuts::rebuild();
    }

    $runId = Scenarios::plan($prefix);
    Scenarios::strand($runId);
    Scenarios::assertRecovered($runId, $prefix);

    expect($this->failed)->toBe([]);
})->with([
    'a worker before the group' => [true, true],
    'a worker before the group, evidence capture off' => [true, false],
    'a plan that starts at the group' => [false, true],
]);

test('a saved fan-out is never replayed (#756)', function (): void {
    $runId = Scenarios::plan();
    Scenarios::invoke($runId);
    $calls = Scenarios::calls();

    expect(Scenarios::recover($runId))->toBeFalse();
    FanOuts::resume($runId);

    expect(Scenarios::calls())->toBe($calls)
        ->and(DB::table('swarm_durable_branches')->where('run_id', $runId)->count())->toBe(2);
});

test('a run whose worker may still be saving its first fan-out is left alone (#756)', function (): void {
    $runId = Scenarios::plan();
    Scenarios::strand($runId);
    DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['leased_until' => Carbon::now('UTC')->addHours(3)]);
    $calls = Scenarios::calls();

    expect(Scenarios::recover($runId))->toBeFalse('not selected');

    $rows = fn (): string => json_encode([FanOuts::row('swarm_run_histories', $runId), FanOuts::row('swarm_durable_runs', $runId)]);
    $before = $rows();
    FanOuts::resume($runId);

    expect($rows())->toBe($before, 'nothing written')
        ->and(Scenarios::calls())->toBe($calls);
});

test('a run cancelled while its first fan-out is replayed calls no further agent and stays cancelled (#756)', function (string $when): void {
    $runId = Scenarios::plan();
    Scenarios::strand($runId);
    Scenarios::recover($runId);
    $armed = true;
    $atCancel = null;
    $cancel = static function () use ($runId, &$armed, &$atCancel): void {
        $armed = false;
        app(DurableSwarmManager::class)->cancel($runId);
        $atCancel = json_encode(FanOuts::row('swarm_contexts', $runId));
    };

    if ($when === 'before the worker is prompted') {
        Event::listen(SwarmStepStarted::class, static function () use (&$armed, $cancel): void {
            $armed && $cancel();
        });
    } else {
        $written = false;
        DB::listen(static function (QueryExecuted $query) use ($when, &$armed, &$written, $cancel): void {
            // The replayed worker's step row is written; its context would be next, once the
            // worker has checked that it still holds the run.
            $written = $written || str_starts_with($query->sql, 'insert into "swarm_run_steps"');
            $checked = str_starts_with($query->sql, 'update "swarm_run_histories"')
                && in_array('assertQueuedLeaseHeld', array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true);

            if ($armed && $written && ($when === 'after its step was written' || $checked)) {
                $cancel();
            }
        });
    }

    $completed = 0;
    Event::listen(SwarmStepCompleted::class, static function () use (&$completed): void {
        $completed++;
    });

    FanOuts::resume($runId);

    expect($armed)->toBeFalse()
        ->and(firstFanOutCalls('researcher'))->toBe($when === 'before the worker is prompted' ? 1 : 2)
        ->and(FanOuts::row('swarm_run_histories', $runId)->status)->toBe('cancelled')
        ->and(FanOuts::row('swarm_durable_runs', $runId)->status)->toBe('cancelled')
        ->and(json_encode(FanOuts::row('swarm_contexts', $runId)))->toBe($atCancel, 'the ended context is not written over')
        ->and(DB::table('swarm_durable_branches')->where('run_id', $runId)->count())->toBe(0)
        ->and($completed)->toBe(0, 'no step of an ended run is announced')
        ->and($this->failed)->toBe([]);
})->with(['before the worker is prompted', 'after its step was written', 'just before its context would be written']);

test('an ordinary error that rolls back the first fan-out fails the run with that error (#756)', function (string $where, bool $recovery): void {
    $runId = Scenarios::plan();

    if ($recovery) {
        Scenarios::strand($runId);
        Scenarios::recover($runId);
    }

    $error = static fn () => throw new DomainException('the application broke');
    $where === 'routing a branch'
        ? FakeRoutedHierarchicalSwarm::$onRoute = $error
        : FanOuts::insideFanOut($runId, $error);

    expect(fn () => $recovery ? FanOuts::resume($runId) : Scenarios::invoke($runId))->toThrow(DomainException::class, 'the application broke');

    expect(FanOuts::row('swarm_run_histories', $runId)->status)->toBe('failed')
        ->and(FanOuts::row('swarm_run_histories', $runId)->error)->toContain('DomainException')
        ->and(DB::table('swarm_durable_branches')->where('run_id', $runId)->count())->toBe(0)
        ->and($this->failed)->toBe([$runId])
        ->and(Scenarios::recover($runId))->toBeFalse('a failed run is not recovered');

    // A first attempt leaves its durable row pending, as it did before #756.
    if ($recovery) {
        expect(FanOuts::row('swarm_durable_runs', $runId)->status)->toBe('failed')
            ->and(FanOuts::row('swarm_durable_runs', $runId)->finished_at)->not->toBeNull();
    }
})->with(['routing a branch', 'inside the transaction'])->with(['first attempt' => false, 'recovery' => true]);

test('an error from a worker that runs again fails the run with that error (#756)', function (): void {
    $runId = Scenarios::plan();
    Scenarios::strand($runId);
    Scenarios::recover($runId);
    FakeResearcher::fake(static fn () => throw new DomainException('the provider broke'));

    expect(fn () => FanOuts::resume($runId))->toThrow(DomainException::class, 'the provider broke');

    expect(FanOuts::row('swarm_run_histories', $runId)->status)->toBe('failed')
        ->and(FanOuts::row('swarm_durable_runs', $runId)->status)->toBe('failed')
        ->and($this->failed)->toBe([$runId]);
});

test('an ordinary error in a later fan-out still leaves the run to recovery (#756)', function (): void {
    $runId = FanOuts::plan(loops: true);
    FanOuts::invoke($runId);
    FanOuts::runBranches($runId);
    FanOuts::insideFanOut($runId, static fn () => throw new DomainException('the application broke'));

    expect(fn () => FanOuts::resume($runId))->toThrow(DomainException::class, 'the application broke');

    expect(FanOuts::row('swarm_run_histories', $runId)->status)->toBe('running')
        ->and($this->failed)->toBe([]);
});

test('a replay holds its lease through a slow worker (#756)', function (): void {
    $runId = Scenarios::plan();
    Scenarios::strand($runId);
    Scenarios::recover($runId);

    // The worker is called just before the lease taken by the claim would end, and
    // returns after it.
    Event::listen(SwarmStepStarted::class, static function () use ($runId): void {
        Carbon::setTestNow(Carbon::parse(FanOuts::row('swarm_run_histories', $runId)->leased_until, 'UTC')->subSecond());
    });
    FakeResearcher::fake(static function (): string {
        Carbon::setTestNow(Carbon::now()->addSeconds(5));

        return 'gathered';
    });

    FanOuts::resume($runId);

    expect(FanOuts::row('swarm_run_histories', $runId)->status)->toBe('waiting');
});

test('an error after a recovered fan-out was saved does not fail the run or replay it (#756)', function (): void {
    $runId = Scenarios::plan();
    Scenarios::strand($runId);
    Scenarios::recover($runId);
    FanOuts::insideFanOut($runId, static fn () => DB::afterCommit(static fn () => throw new DomainException('callback broke')));

    FanOuts::thrownBy(static fn () => FanOuts::resume($runId));
    $calls = Scenarios::calls();
    FanOuts::resume($runId);

    expect(FanOuts::row('swarm_run_histories', $runId)->status)->toBe('waiting')
        ->and(DB::table('swarm_durable_branches')->where('run_id', $runId)->count())->toBe(2)
        ->and(Scenarios::calls())->toBe($calls)
        ->and($this->failed)->toBe([]);

    Scenarios::finish($runId);
    expect(FanOuts::row('swarm_run_histories', $runId)->status)->toBe('completed');
});

test('a first fan-out that loses its durable lease is recovered, not failed (#756)', function (string $lost, bool $recovery): void {
    $runId = Scenarios::plan();

    if ($recovery) {
        Scenarios::strand($runId);
        Scenarios::recover($runId);
    }

    match ($lost) {
        'refused' => firstFanOutLeaseRefused(throws: false),
        'thrown while taken' => firstFanOutLeaseRefused(throws: true),
        'inside the transaction' => FanOuts::insideFanOut($runId, static fn () => throw new LostDurableLeaseException('gone')),
    };

    $recovery ? FanOuts::resume($runId) : Scenarios::invoke($runId);

    Scenarios::assertStranded($runId);
    expect($this->failed)->toBe([])
        ->and(Scenarios::recover($runId))->toBeTrue();

    FanOuts::resume($runId);
    Scenarios::finish($runId);

    expect(FanOuts::row('swarm_run_histories', $runId)->status)->toBe('completed')
        ->and(firstFanOutCalls('coordinator'))->toBe(1);
})->with(['refused', 'thrown while taken', 'inside the transaction'])->with(['first attempt' => false, 'recovery' => true]);

test('a slow replay cannot save its first fan-out over a run that moved on (#756)', function (): void {
    $runId = Scenarios::plan();
    Scenarios::strand($runId);
    Scenarios::recover($runId);
    Event::listen(SwarmStepStarted::class, static function () use ($runId): void {
        DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['next_step_index' => 4]);
    });

    FanOuts::resume($runId);

    expect((int) FanOuts::row('swarm_durable_runs', $runId)->next_step_index)->toBe(4)
        ->and(FanOuts::row('swarm_durable_runs', $runId)->status)->toBe('pending')
        ->and(DB::table('swarm_durable_branches')->where('run_id', $runId)->count())->toBe(0)
        ->and($this->failed)->toBe([]);
});

test('a history store that does not say a first fan-out may be replayed gets no replay (#756)', function (): void {
    $runId = Scenarios::plan();
    Scenarios::strand($runId);
    Scenarios::recover($runId);
    $inner = app(DatabaseRunHistoryStore::class);
    $store = Mockery::mock($inner)->makePartial();
    $store->shouldReceive('acquireQueuedRunContinuationLease')->andReturnUsing(static function (string $id, int $ttl, int $lease) use ($inner): QueuedRunAcquisition {
        return QueuedRunAcquisition::reclaimed((string) $inner->acquireQueuedRunContinuationLease($id, $ttl, $lease)->executionToken);
    });
    app()->instance(RunHistoryStore::class, $store);
    app()->forgetInstance(SwarmRunner::class);
    app()->forgetInstance(QueuedHierarchicalCoordinator::class);
    $calls = Scenarios::calls();

    expect(fn () => FanOuts::resume($runId))->toThrow(SwarmException::class, 'is not the state its continuation lease was taken in')
        ->and(Scenarios::calls())->toBe($calls)
        ->and(FanOuts::row('swarm_run_histories', $runId)->status)->toBe('running');
});

test('the coordination row is never saved without its route plan (#756)', function (): void {
    $runId = Scenarios::plan();
    DB::listen(static function (QueryExecuted $query) use ($runId): void {
        if (str_starts_with($query->sql, 'insert into "swarm_durable_runs"') && in_array($runId, $query->bindings, true)) {
            throw new LostSwarmLeaseException('the worker is gone');
        }
    });

    Scenarios::invoke($runId);

    expect(DB::table('swarm_durable_runs')->where('run_id', $runId)->exists())->toBeFalse()
        ->and(app(ContextStore::class)->find($runId))->not->toBeNull();
});

test('one-shot messages are sent once per agent call that counts and are used up after recovery (#756)', function (): void {
    config()->set('swarm.native_inputs.enabled', true);
    config()->set('swarm.native_agent_settings.enabled', true);
    config()->set('swarm.persistence.encrypt_at_rest', true);
    config()->set('swarm.history.driver', 'database');
    config()->set('swarm.native_inputs.disk', 'local');
    app()->forgetInstance(NativeInputManager::class);
    FanOuts::rebuild();

    $runId = Scenarios::plan();
    $recipients = ['coordinator' => NativeInputRecipient::generatedCoordinator()];
    foreach (['gather_node', 'writer_node', 'editor_node'] as $node) {
        $recipients[$node] = NativeInputRecipient::generatedNode($node);
    }
    $context = RunContext::from('first-fan-out-756', $runId)->withAgentConfiguration(array_values(array_map(
        static fn (NativeInputRecipient $recipient, string $name): NativeInputRecipient => $recipient->withMessages([new UserMessage($name.'-history')]),
        $recipients,
        array_keys($recipients),
    )));
    app(NativeInputManager::class)->admit($context, Topology::Hierarchical, ExecutionMode::Queue);

    $probe = FanOuts::insideFanOut($runId, static fn () => throw new LostSwarmLeaseException('the worker is gone'));
    (new InvokeNativeAgentSettingsSwarm(FakeRoutedHierarchicalSwarm::class, $context->toQueuePayload()))->handle(app(SwarmRunner::class));
    $probe->armed = false;
    Scenarios::assertStranded($runId);

    $unused = static function (string $recipient) use ($context): bool {
        return RunContext::fromPayload($context->toQueuePayload())->nativeInvocation($recipient, 'probe', new NativeAgentSettingsAttempt)->messages !== [];
    };
    expect($unused('generated:coordinator'))->toBeTrue('nothing was used up by the attempt that was lost');

    expect(Scenarios::recover($runId))->toBeTrue();
    $resume = static fn () => (new ResumeNativeAgentSettingsQueuedHierarchicalSwarm($runId))->handle(app(QueuedHierarchicalCoordinator::class));
    $resume();

    expect($unused('generated:coordinator'))->toBeFalse('the fan-out used up the coordinator message')
        ->and($unused('generated:gather_node'))->toBeFalse()
        ->and($unused('generated:writer_node'))->toBeTrue('a branch has not run yet');

    foreach (DB::table('swarm_durable_branches')->where('run_id', $runId)->pluck('branch_id') as $branchId) {
        (new AdvanceNativeAgentSettingsDurableBranch($runId, (string) $branchId))->handle(app(DurableSwarmManager::class));
    }
    $resume();

    // The worker before the group ran again, so it was given its message again.
    $given = [];
    FakeResearcher::assertPrompted(static function (AgentPrompt $prompt) use (&$given): bool {
        $given[] = $prompt->messages[0]->content ?? null;

        return count($given) === 2; // It stops at the first prompt accepted.
    });

    expect($given)->toBe(['gather_node-history', 'gather_node-history'])
        ->and(firstFanOutCalls('coordinator'))->toBe(1)
        ->and(FanOuts::row('swarm_run_histories', $runId)->status)->toBe('completed');

    foreach (array_keys($recipients) as $name) {
        expect($unused('generated:'.$name))->toBeFalse($name);
    }
});
