<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmCompleted;
use BuiltByBerry\LaravelSwarm\Events\SwarmStepCompleted;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Persistence\SwarmPersistenceCipher;
use BuiltByBerry\LaravelSwarm\Runners\DurableRunRecorder;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence\HookedBranchesForDurableRunStore;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence\HookedOwnershipDurableRunStore;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeParallelSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\InStepWaitRetrySequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Support\InStepWaitRetryScenarios;
use BuiltByBerry\LaravelSwarm\Tests\Support\StepCloserOutcomes;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * #652: a durable step loads the run's context before it runs and keeps that copy. A
 * wait closer (a signal, a wait timeout, a child's outcome) that commits in between
 * writes its entry into durable_signals, durable_wait_outcomes or durable_child_runs of
 * the context row. The step must not write its older copy back over that entry: it
 * merges those keys from the row before it starts (the builder), before it writes its
 * context back (the step recorder), at a fan-out, and when it fails or is cancelled.
 *
 * The closers run through the real manager. Where they commit is chosen by a fixture
 * bound before the manager resolves: ArmedFindContextStore (the advance's own context
 * load, before the builder), HookedStepRecordRunHistoryStore (after the step's history,
 * before its context), HookedBranchesForDurableRunStore (a parallel join's branch read),
 * the checkpoint hook, or an event listener.
 *
 * The scenarios shared with the real-DB suite (G1-G5, G8) live in StepCloserOutcomes,
 * with the helpers and datasets both suites use.
 */
beforeEach(function (): void {
    StepCloserOutcomes::setUp();

    Artisan::call('migrate:fresh', ['--database' => 'testing']);
});

/*
 * G1 (sequential), G3 (dynamic hierarchical), G4 (static hierarchical): the closer
 * commits after the advance loaded the step's context and before the builder starts
 * the step (the advance's plain loadContext, then markRunning).
 */
test('a wait closed after the step loaded its context reaches the step, its history and the next step (#652)', function (string $topology, string $closer): void {
    StepCloserOutcomes::closedAfterContextLoaded($topology, $closer);
})->with(array_keys(StepCloserOutcomes::topologies()))->with(StepCloserOutcomes::closers());

/*
 * G2: a declared #[DurableWait] whose outcome arrived after the step loaded its context
 * is not opened a second time at the step's boundary.
 */
test('a declared wait closed after the step loaded its context is not opened again at its boundary (#652)', function (string $closer): void {
    StepCloserOutcomes::declaredWaitClosedAfterContextLoaded($closer);
})->with(StepCloserOutcomes::waitClosers());

/*
 * G5-hier: a wait closed after the fan-out step started and before its branch wait is
 * written (the checkpoint hook fires before checkpointBranchWait).
 */
test('a wait closed just before a hierarchical fan-out is kept by the fan-out and its boundary (#652)', function (string $closer): void {
    StepCloserOutcomes::closedBeforeHierarchicalFanOut($closer);
})->with(StepCloserOutcomes::closers());

/*
 * G5-parallel: a wait closed after the top-level parallel step started (a SwarmStarted
 * listener, after the builder) and before it fans out.
 */
test('a wait closed just before a top-level parallel fan-out is kept by the fan-out and its history (#652)', function (string $closer): void {
    StepCloserOutcomes::closedBeforeParallelFanOut($closer);
})->with(StepCloserOutcomes::closers());

/*
 * G5-distinct: the fan-out writes a separate, redacted capture of the step's context;
 * the outcome merged into it is handed back to the step's own context.
 */
test('a wait closed just before a fan-out that writes a redacted context is kept by its history and boundary (#652)', function (string $topology, string $closer): void {
    StepCloserOutcomes::closedBeforeRedactedFanOut($topology, $closer);
})->with(StepCloserOutcomes::fanOuts())->with(StepCloserOutcomes::closers());

/*
 * G5-join (SCK-CR8): the third waitForBranches() caller, a top-level parallel run's join
 * step advanced again while its branches still run. The wait closes after the builder
 * started the join step (the join's own branch read) and before the join writes its
 * branch wait; that write keeps the outcome.
 */
test('a wait closed just before a non-terminal parallel join writes its branch wait is kept by the context row (#652)', function (string $closer): void {
    $runs = app(HookedBranchesForDurableRunStore::class);
    app()->instance(DurableRunStore::class, $runs);
    app()->forgetInstance(SwarmRunner::class);
    app()->forgetInstance(DurableSwarmManager::class);
    StepCloserOutcomes::fakeAgents();

    $runId = FakeParallelSwarm::make()->dispatchDurable(StepCloserOutcomes::TASK)->runId;
    StepCloserOutcomes::advance($runId, 0);

    $manager = app(DurableSwarmManager::class);

    expect($manager->find($runId)['status'])->toBe('waiting')
        ->and($manager->find($runId)['next_step_index'])->toBe(3);

    // The join advanced again while no branch has run (a redelivered join job).
    DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['status' => 'pending']);

    $closed = null;
    $runs->afterBranchesFor = function (string $hookRunId, ?string $parentNodeId) use ($runId, $closer, &$closed): void {
        expect($hookRunId)->toBe($runId)
            ->and($parentNodeId)->toBe('parallel')
            ->and(app(DurableSwarmManager::class)->find($runId)['status'])->toBe('running');
        $closed = StepCloserOutcomes::close($runId, $closer);
    };

    StepCloserOutcomes::advance($runId, 3);

    $branches = DB::table('swarm_durable_branches')->where('run_id', $runId)->pluck('status')->all();

    expect($closed)->toBeArray()
        ->and($manager->find($runId)['status'])->toBe('waiting')
        ->and($manager->find($runId)['next_step_index'])->toBe(3)
        ->and($branches)->toHaveCount(3)
        ->and(array_intersect($branches, ['completed', 'failed', 'cancelled']))->toBe([]);

    StepCloserOutcomes::expectOutcome(StepCloserOutcomes::row($runId)['metadata'] ?? [], $closed, 'context row after the join wrote its branch wait');
    StepCloserOutcomes::expectOneClosedWait($runId, $closed);
})->with(StepCloserOutcomes::closers());

/*
 * G6-fail, G6-cancel: the recorder settles a run from a context loaded before a closer
 * committed, under a durable lease the closer did not touch.
 */
test('a run failed or cancelled from a context loaded before a wait closed keeps the outcome (#652)', function (string $settle, string $closer): void {
    StepCloserOutcomes::fakeAgents();
    $runId = FakeSequentialSwarm::make()->dispatchDurable(StepCloserOutcomes::TASK)->runId;
    $token = app(DurableRunStore::class)->acquireLease($runId, 0, 300);
    $stale = RunContext::fromPayload(StepCloserOutcomes::row($runId), $runId);

    expect($token)->toBeString();

    $closed = StepCloserOutcomes::close($runId, $closer);

    expect(app(DurableSwarmManager::class)->find($runId)['execution_token'])->toBe($token);

    $recorder = app(DurableRunRecorder::class);

    if ($settle === 'fail') {
        $recorder->fail($runId, $token, new RuntimeException('step failed after the wait closed'), $stale, 300);
    } else {
        $recorder->cancel($runId, $token, $stale);
    }

    $status = $settle === 'fail' ? 'failed' : 'cancelled';

    expect(app(DurableSwarmManager::class)->find($runId)['status'])->toBe($status)
        ->and(app(RunHistoryStore::class)->find($runId)['status'])->toBe($status);

    StepCloserOutcomes::expectOutcome(StepCloserOutcomes::row($runId)['metadata'] ?? [], $closed, 'terminal context row');

    if ($settle === 'cancel') {
        StepCloserOutcomes::expectOutcome(StepCloserOutcomes::historyMetadata($runId), $closed, 'cancelled history');
    }
})->with(['fail' => 'fail', 'cancel' => 'cancel'])->with(StepCloserOutcomes::closers());

/*
 * SCK-CR2 guard: the terminal merge reads only the context row's metadata. A row whose
 * input cannot be decrypted (a sealed value under another key) after the step loaded its
 * context does not stop the failing or cancelled step from settling with the outcome.
 */
test('a run failed or cancelled keeps the outcome when the context row\'s input cannot be decrypted (#652)', function (string $settle, string $closer): void {
    StepCloserOutcomes::fakeAgents();
    $runId = FakeSequentialSwarm::make()->dispatchDurable(StepCloserOutcomes::TASK)->runId;
    $token = app(DurableRunStore::class)->acquireLease($runId, 0, 300);
    $stale = RunContext::fromPayload(StepCloserOutcomes::row($runId), $runId);

    expect($token)->toBeString()
        ->and($stale->input)->toBe(StepCloserOutcomes::TASK);

    $closed = StepCloserOutcomes::close($runId, $closer);

    DB::table('swarm_contexts')->where('run_id', $runId)->update(['input' => SwarmPersistenceCipher::PREFIX.base64_encode('not-real-ciphertext')]);

    expect(fn () => StepCloserOutcomes::row($runId))->toThrow(SwarmException::class, 'Cannot decrypt durable resume input');

    $recorder = app(DurableRunRecorder::class);

    if ($settle === 'fail') {
        $recorder->fail($runId, $token, new RuntimeException('step failed after the wait closed'), $stale, 300);
    } else {
        $recorder->cancel($runId, $token, $stale);
    }

    $status = $settle === 'fail' ? 'failed' : 'cancelled';
    $row = StepCloserOutcomes::row($runId);

    expect(app(DurableSwarmManager::class)->find($runId)['status'])->toBe($status)
        ->and(app(RunHistoryStore::class)->find($runId)['status'])->toBe($status)
        ->and($row['input'] ?? null)->toBe(StepCloserOutcomes::TASK);

    StepCloserOutcomes::expectOutcome($row['metadata'] ?? [], $closed, 'terminal context row');

    if ($settle === 'cancel') {
        StepCloserOutcomes::expectOutcome(StepCloserOutcomes::historyMetadata($runId), $closed, 'cancelled history');
    }
})->with(['fail' => 'fail', 'cancel' => 'cancel'])->with(StepCloserOutcomes::closers());

/*
 * G6-cancel-entry: cancellation requested while the step runs; a wait closes after the
 * step wrote its context (a SwarmStepCompleted listener), and the advance then cancels
 * the run from its own context.
 */
test('a run cancelled after its step keeps an outcome that closed after the step wrote its context (#652)', function (string $closer): void {
    StepCloserOutcomes::fakeAgents();
    $runId = FakeSequentialSwarm::make()->dispatchDurable(StepCloserOutcomes::TASK)->runId;
    StepCloserOutcomes::advance($runId, 0);

    $closed = null;
    Event::listen(SwarmStepCompleted::class, function (SwarmStepCompleted $event) use ($runId, $closer, &$closed): void {
        if ($event->runId === $runId && $event->index === 1 && $closed === null) {
            app(DurableSwarmManager::class)->cancel($runId);
            $closed = StepCloserOutcomes::close($runId, $closer);
        }
    });

    StepCloserOutcomes::advance($runId, 1);

    expect($closed)->toBeArray()
        ->and(app(DurableSwarmManager::class)->find($runId)['status'])->toBe('cancelled')
        ->and(app(RunHistoryStore::class)->find($runId)['status'])->toBe('cancelled');

    StepCloserOutcomes::expectOutcome(StepCloserOutcomes::row($runId)['metadata'] ?? [], $closed, 'terminal context row');
    StepCloserOutcomes::expectOutcome(StepCloserOutcomes::historyMetadata($runId), $closed, 'cancelled history');
})->with(StepCloserOutcomes::closers());

/*
 * G8: a wait closes after the step published its history and before it writes its
 * context back (the recorder's two writes are separate transactions).
 */
test('a step writing its context back keeps a wait closed after its history was recorded (#652)', function (string $closer): void {
    StepCloserOutcomes::closedBetweenRecorderWrites($closer);
})->with(StepCloserOutcomes::closers());

/*
 * G8-lease: the step's lease expires and a new owner takes the run after the recorder's
 * last ownership check and before it writes the context back. The stale step's write is
 * refused (LostDurableLeaseException, caught by the advance) and the row stays as the
 * new owner left it.
 */
test('a step that lost its lease after its last ownership check does not write its context back (#652)', function (): void {
    $history = StepCloserOutcomes::bindHistoryHook();
    $runs = app(HookedOwnershipDurableRunStore::class);
    app()->instance(DurableRunStore::class, $runs);
    StepCloserOutcomes::fakeAgents();
    $runId = FakeSequentialSwarm::make()->dispatchDurable(StepCloserOutcomes::TASK)->runId;
    StepCloserOutcomes::advance($runId, 0);

    $newToken = null;
    $history->afterRecordStep = function (string $hookRunId) use ($runs, &$newToken): void {
        // The recorder's ownership check after the history write passes; the lease
        // moves right after it.
        $runs->afterAssertOwned = function (string $runId) use ($runs, &$newToken): void {
            DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['leased_until' => now('UTC')->subSecond()]);
            $newToken = $runs->acquireLease($runId, 1, 300);
            $context = RunContext::fromPayload(StepCloserOutcomes::row($runId), $runId)->mergeData(['owner' => 'new-owner-652']);
            StepCloserOutcomes::plainContextStore()->put($context, 3600);
        };
    };

    $completed = false;
    Event::listen(SwarmStepCompleted::class, function (SwarmStepCompleted $event) use ($runId, &$completed): void {
        $completed = $completed || ($event->runId === $runId && $event->index === 1);
    });

    StepCloserOutcomes::advance($runId, 1);

    $row = StepCloserOutcomes::row($runId);

    expect($newToken)->toBeString()
        ->and(app(DurableSwarmManager::class)->find($runId)['execution_token'])->toBe($newToken)
        ->and($row['data']['owner'] ?? null)->toBe('new-owner-652')
        ->and($row['data']['last_output'] ?? null)->toBe('researcher-out')
        ->and($completed)->toBeFalse();
});

/*
 * G9, G10, G11: a wait opened and closed after the step wrote its context (a
 * SwarmStepCompleted listener). Before #638 the closer ended the step's history lease, so
 * the checkpoint or completion wrote nothing and the step ran again. Now it writes, and
 * the outcome is in the context row and the history it leaves.
 */
test('a wait closed after the step wrote its context is kept by the checkpoint or completion that follows (#638)', function (string $topology, int $step, string $closer): void {
    StepCloserOutcomes::fakeAgents();

    if ($topology === 'hierarchical') {
        $dispatch = StepCloserOutcomes::topologies()['dynamic hierarchical worker node (G3)'][0];
        $runId = $dispatch();
    } else {
        $runId = FakeSequentialSwarm::make()->dispatchDurable(StepCloserOutcomes::TASK)->runId;
    }

    for ($before = 0; $before < $step; $before++) {
        StepCloserOutcomes::advance($runId, $before);
    }

    $closed = null;
    $completed = null;
    Event::listen(SwarmStepCompleted::class, function (SwarmStepCompleted $event) use ($runId, $step, $closer, &$closed): void {
        if ($event->runId === $runId && $event->index === $step && $closed === null) {
            $closed = StepCloserOutcomes::close($runId, $closer);
        }
    });
    Event::listen(SwarmCompleted::class, function (SwarmCompleted $event) use ($runId, &$completed): void {
        $completed = $event->runId === $runId ? $event : $completed;
    });

    StepCloserOutcomes::advance($runId, $step);

    $run = app(DurableSwarmManager::class)->find($runId);
    $isLast = $topology === 'sequential' && $step === 2;

    expect($closed)->toBeArray()
        ->and($run['status'])->toBe($isLast ? 'completed' : 'pending')
        ->and(app(RunHistoryStore::class)->find($runId)['status'])->toBe($run['status']);

    if ($isLast) {
        StepCloserOutcomes::expectOutcome($completed?->metadata ?? [], $closed, 'SwarmCompleted');
    } else {
        expect($run['next_step_index'])->toBe($step + 1);
    }

    StepCloserOutcomes::expectOutcome(StepCloserOutcomes::row($runId)['metadata'] ?? [], $closed, 'context row');
    StepCloserOutcomes::expectOutcome(StepCloserOutcomes::historyMetadata($runId), $closed, 'history');
})->with([
    'sequential checkpoint (G9)' => ['sequential', 1],
    'hierarchical checkpoint (G10)' => ['hierarchical', 1],
    'completion (G11)' => ['sequential', 2],
])->with(StepCloserOutcomes::closers());

test('a wait closed while a step fails is kept in history when the step is retried (#638)', function (string $closer): void {
    InStepWaitRetryScenarios::setUp();
    $closed = null;
    InStepWaitRetryScenarios::fakeAgents(FakeWriter::class, function (string $runId) use ($closer, &$closed): void {
        $closed = StepCloserOutcomes::close($runId, $closer);
    });
    $runId = InStepWaitRetrySequentialSwarm::make()->dispatchDurable(StepCloserOutcomes::TASK)->runId;
    StepCloserOutcomes::advance($runId, 0);
    StepCloserOutcomes::advance($runId, 1);

    expect(app(DurableSwarmManager::class)->find($runId)['status'])->toBe('pending')
        ->and(app(RunHistoryStore::class)->find($runId)['status'])->toBe('pending');
    StepCloserOutcomes::expectOutcome(StepCloserOutcomes::historyMetadata($runId), $closed, 'history');
})->with(StepCloserOutcomes::waitClosers());

test('a wait closed after the step wrote its context is kept in history when the run then pauses (#638)', function (string $closer): void {
    StepCloserOutcomes::fakeAgents();
    $runId = FakeSequentialSwarm::make()->dispatchDurable(StepCloserOutcomes::TASK)->runId;
    $closed = null;
    Event::listen(SwarmStepCompleted::class, function (SwarmStepCompleted $event) use ($runId, $closer, &$closed): void {
        if ($event->runId === $runId && $closed === null) {
            app(DurableSwarmManager::class)->pause($runId);
            $closed = StepCloserOutcomes::close($runId, $closer);
        }
    });
    StepCloserOutcomes::advance($runId, 0);

    expect(app(DurableSwarmManager::class)->find($runId)['status'])->toBe('paused')
        ->and(app(RunHistoryStore::class)->find($runId)['status'])->toBe('paused');
    StepCloserOutcomes::expectOutcome(StepCloserOutcomes::historyMetadata($runId), $closed, 'history');
})->with(StepCloserOutcomes::closers());
