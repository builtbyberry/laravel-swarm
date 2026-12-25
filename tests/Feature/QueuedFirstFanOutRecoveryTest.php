<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Audit\Actor;
use BuiltByBerry\LaravelSwarm\Audit\CaptureDecision;
use BuiltByBerry\LaravelSwarm\Audit\SwarmAuditDispatcher;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\MemoryCapturePolicy;
use BuiltByBerry\LaravelSwarm\Contracts\MemoryStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Contracts\SwarmAuditSink;
use BuiltByBerry\LaravelSwarm\Contracts\SwarmMemory;
use BuiltByBerry\LaravelSwarm\Enums\ExecutionMode;
use BuiltByBerry\LaravelSwarm\Enums\MemoryScope;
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
use BuiltByBerry\LaravelSwarm\Memory\ConversationPropagationPolicy;
use BuiltByBerry\LaravelSwarm\Memory\RunContextMemoryReader;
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
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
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

/**
 * A run whose agents were given one-shot messages, stranded in its first fan-out.
 *
 * @param  array<string, NativeInputRecipient>  $recipients
 * @return array{0: string, 1: RunContext}
 */
function firstFanOutNativeRun(array $recipients): array
{
    config()->set('swarm.native_inputs.enabled', true);
    config()->set('swarm.native_agent_settings.enabled', true);
    config()->set('swarm.persistence.encrypt_at_rest', true);
    config()->set('swarm.history.driver', 'database');
    config()->set('swarm.native_inputs.disk', 'local');
    app()->forgetInstance(NativeInputManager::class);
    FanOuts::rebuild();

    $runId = Scenarios::plan();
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

    return [$runId, $context];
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
    Scenarios::assertLeftAloneUnderLiveLease();
});

test('a run cancelled while its first fan-out is replayed calls no further agent and stays cancelled (#756)', function (string $when): void {
    $runId = Scenarios::plan();
    Scenarios::strand($runId);
    Scenarios::recover($runId);
    $armed = true;
    $atCancel = null;
    $snapshot = static fn (): string => json_encode(DB::table('swarm_memory_snapshots')->where('run_id', $runId)->where('step_index', 1)->get());
    $firstSnapshot = $snapshot();
    expect($firstSnapshot)->not->toBe('[]');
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
        ->and($when !== 'before the worker is prompted' || $snapshot() === $firstSnapshot)->toBeTrue('the first attempt keeps its snapshot')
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

test('a recovered run whose durable lease ended before its error was recorded still ends failed (#756)', function (): void {
    config()->set('swarm.durable.step_timeout', 60);
    FanOuts::rebuild();
    $runId = Scenarios::plan();
    Scenarios::strand($runId);
    Scenarios::recover($runId);
    FakeRoutedHierarchicalSwarm::$onRoute = static function (): never {
        Carbon::setTestNow(Carbon::now()->addSeconds(61)); // The queue lease lasts 300 seconds or more.

        throw new DomainException('the application broke');
    };

    expect(fn () => FanOuts::resume($runId))->toThrow(DomainException::class, 'the application broke');

    expect(FanOuts::row('swarm_run_histories', $runId)->status)->toBe('failed')
        ->and(FanOuts::row('swarm_durable_runs', $runId)->status)->toBe('failed')
        ->and($this->failed)->toBe([$runId]);
});

test('a worker that runs again is not shown the output of the lost attempt (#756)', function (bool $transcript): void {
    if ($transcript) {
        config()->set('swarm.memory.capture_step_output', true);
        config()->set('swarm.memory.propagation_policy', ConversationPropagationPolicy::class);
        FanOuts::rebuild();
    }

    $views = [];
    $see = static function (string $prompt, string $agent) use (&$views): string {
        // What an agent with RemembersRunContext sends to its provider.
        $views[$agent][] = array_map(static fn ($message): string => (string) $message->content, app(RunContextMemoryReader::class)->messages(null));

        return $agent.' output '.count($views[$agent]);
    };
    $runId = Scenarios::plan();
    FakeHierarchicalCoordinator::fake([['start_at' => 'first', 'nodes' => [
        'first' => ['type' => 'worker', 'agent' => FakeResearcher::class, 'prompt' => 'first', 'next' => 'second'],
        'second' => ['type' => 'worker', 'agent' => FakeWriter::class, 'prompt' => 'second', 'next' => 'group'],
        'group' => ['type' => 'parallel', 'branches' => ['left', 'right'], 'next' => 'end'],
        'left' => ['type' => 'worker', 'agent' => FakeWriter::class, 'prompt' => 'left'],
        'right' => ['type' => 'worker', 'agent' => FakeEditor::class, 'prompt' => 'right'],
        'end' => ['type' => 'finish', 'output_from' => 'right'],
    ]]]);
    FakeResearcher::fake(static fn (string $prompt): string => $see($prompt, 'first'));
    FakeWriter::fake(static fn (string $prompt): string => $see($prompt, 'second'));
    Scenarios::strand($runId);
    app(SwarmMemory::class)->put(MemoryScope::Run, $runId, 'brief', 'written by the application');

    Scenarios::recover($runId);
    FanOuts::resume($runId);

    expect($views['first'])->toHaveCount(2)
        ->and($views['second'])->toHaveCount(2)
        ->and(implode("\n", $views['first'][1]))->toContain('start_at')->not->toContain(' output ')->not->toContain('steps: 3')
        ->and(implode("\n", $views['second'][1]))->toContain('first output 2')->not->toContain('first output 1')->not->toContain('second output')
        ->and(count($views['first'][1]))->toBe(count($views['first'][0]) + ($transcript ? 0 : 1), 'the first view, and what the application wrote')
        ->and(app(SwarmMemory::class)->get(MemoryScope::Run, $runId, 'brief'))->toBe('written by the application')
        ->and(FanOuts::row('swarm_run_histories', $runId)->status)->toBe('waiting');
})->with(['default view' => false, 'transcript of step outputs' => true]);

test('a capture policy that skips the reset does not leave the lost output in memory (#756)', function (): void {
    $runId = Scenarios::plan();
    Scenarios::strand($runId);
    expect(app(SwarmMemory::class)->get(MemoryScope::Run, $runId, 'last_output'))->toBe('gathered 1');
    Scenarios::recover($runId);
    // The policy's answer changed after the lost attempt.
    app()->instance(MemoryCapturePolicy::class, new class implements MemoryCapturePolicy
    {
        public function memory(MemoryScope $scope, string $key, ?RunContext $context = null, ?Actor $actor = null): CaptureDecision
        {
            return in_array($key, ['last_output', 'steps'], true) ? CaptureDecision::Skip : CaptureDecision::Full;
        }
    });
    app()->forgetInstance(MemoryStore::class);
    app()->forgetInstance(SwarmMemory::class);
    FanOuts::rebuild();

    FanOuts::resume($runId);

    expect(firstFanOutCalls('researcher'))->toBe(2)
        ->and(app(SwarmMemory::class)->get(MemoryScope::Run, $runId, 'last_output'))->toBeNull()
        ->and(app(SwarmMemory::class)->get(MemoryScope::Run, $runId, 'steps'))->toBeNull();
});

test('a run cancelled after its recovery was claimed keeps its memory (#756)', function (): void {
    $runId = Scenarios::plan();
    Scenarios::strand($runId);
    Scenarios::recover($runId);
    $armed = true;
    DB::listen(static function (QueryExecuted $query) use ($runId, &$armed): void {
        // The continuation reads its context once it holds the lease.
        if ($armed && str_starts_with($query->sql, 'select * from "swarm_contexts"') && FanOuts::row('swarm_run_histories', $runId)->execution_token !== null
            && in_array('readQueuedHierarchicalContinuation', array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)) {
            $armed = false;
            app(DurableSwarmManager::class)->cancel($runId);
        }
    });

    FanOuts::resume($runId);

    expect($armed)->toBeFalse('the run was cancelled')
        ->and(FanOuts::row('swarm_run_histories', $runId)->status)->toBe('cancelled')
        ->and(app(SwarmMemory::class)->get(MemoryScope::Run, $runId, 'last_output'))->toBe('gathered 1')
        ->and(firstFanOutCalls('researcher'))->toBe(1);
});

test('a stored plan without a parallel group cannot be replayed (#756)', function (): void {
    $runId = Scenarios::plan();
    Scenarios::strand($runId);
    Scenarios::recover($runId);
    $state = DB::table('swarm_durable_run_state')->where('run_id', $runId);
    $plan = json_decode((string) $state->value('route_plan'), true);
    $plan['nodes'] = ['gather_node' => [...$plan['nodes']['gather_node'], 'next' => 'finish_node'], 'finish_node' => ['type' => 'finish', 'output_from' => 'gather_node']];
    $state->update(['route_plan' => json_encode($plan)]);

    expect(fn () => FanOuts::resume($runId))->toThrow(SwarmException::class, 'its stored route plan has none');

    expect(FanOuts::row('swarm_run_histories', $runId)->status)->toBe('failed');
});

test('a run cancelled while a replayed worker is given its native input is not prompted (#756)', function (): void {
    [$runId] = firstFanOutNativeRun(['gather_node' => NativeInputRecipient::generatedNode('gather_node')]);
    $armed = false;
    $sink = Mockery::mock(SwarmAuditSink::class);
    $sink->shouldReceive('emit')->andReturnUsing(static function (string $category) use ($runId, &$armed): void {
        if ($armed && $category === 'native_input.released') {
            $armed = false;
            app(DurableSwarmManager::class)->cancel($runId);
        }
    });
    app()->instance(SwarmAuditSink::class, $sink);
    app()->forgetInstance(SwarmAuditDispatcher::class);
    app()->forgetInstance(NativeInputManager::class);
    FanOuts::rebuild();

    Scenarios::recover($runId);
    $armed = true;
    (new ResumeNativeAgentSettingsQueuedHierarchicalSwarm($runId))->handle(app(QueuedHierarchicalCoordinator::class));

    expect($armed)->toBeFalse('the run was cancelled from the audit sink')
        ->and(firstFanOutCalls('researcher'))->toBe(1)
        ->and(FanOuts::row('swarm_run_histories', $runId)->status)->toBe('cancelled');
});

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
    $recipients = ['coordinator' => NativeInputRecipient::generatedCoordinator()];
    foreach (['gather_node', 'writer_node', 'editor_node'] as $node) {
        $recipients[$node] = NativeInputRecipient::generatedNode($node);
    }
    [$runId, $context] = firstFanOutNativeRun($recipients);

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
