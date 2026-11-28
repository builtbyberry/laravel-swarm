<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmStarted;
use BuiltByBerry\LaravelSwarm\Events\SwarmStepCompleted;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseContextStore;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Persistence\SwarmPersistenceCipher;
use BuiltByBerry\LaravelSwarm\Runners\DurableRunRecorder;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\ActiveRunContext;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Support\SwarmCapture;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence\ArmedFindContextStore;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence\HookedOwnershipDurableRunStore;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence\HookedStepRecordRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\DurableWaitAttributeSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeHierarchicalFullSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeParallelSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeStaticHierarchicalChainSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\JoinBoundaryWaitSwarm;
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
 * before its context), the checkpoint hook, or an event listener.
 */
beforeEach(function (): void {
    config()->set('swarm.persistence.driver', 'database');
    config()->set('queue.connections.durable-test', ['driver' => 'null']);
    config()->set('swarm.durable.queue.connection', 'durable-test');
    config()->set('swarm.durable.queue.name', 'swarm-durable');

    stepCloserForgetManager();

    // Bound before anything resolves the manager: its collaborators capture the store.
    app()->instance(ContextStore::class, app(ArmedFindContextStore::class));

    Artisan::call('migrate:fresh', ['--database' => 'testing']);

    stepCloserObservations()->exchangeArray([]);
});

function stepCloserForgetManager(): void
{
    foreach ([ContextStore::class, ArtifactRepository::class, RunHistoryStore::class, DatabaseRunHistoryStore::class, DurableRunStore::class, SwarmRunner::class, DurableSwarmManager::class] as $abstract) {
        app()->forgetInstance($abstract);
    }
}

/**
 * What each agent of the tracked run saw while it ran: its live context's metadata
 * (ActiveRunContext) and the run's history metadata at that moment.
 *
 * @return ArrayObject<string, mixed>
 */
function stepCloserObservations(): ArrayObject
{
    static $observations = null;

    return $observations ??= new ArrayObject;
}

function stepCloserTrack(string $runId): void
{
    stepCloserObservations()['run_id'] = $runId;
}

function stepCloserObserve(string $agent): void
{
    $observations = stepCloserObservations();
    $active = ActiveRunContext::current();

    if ($active === null || $active->runId !== ($observations['run_id'] ?? null)) {
        return;
    }

    $observations[$agent] = [
        'metadata' => $active->context->metadata,
        'history_metadata' => app(RunHistoryStore::class)->find($active->runId)['metadata'] ?? [],
    ];
}

/**
 * @return array{metadata: array<string, mixed>, history_metadata: array<string, mixed>}
 */
function stepCloserSeen(string $agent): array
{
    $seen = stepCloserObservations()[$agent] ?? null;

    expect($seen)->toBeArray("[{$agent}] never ran for the tracked run: ".json_encode(array_keys(stepCloserObservations()->getArrayCopy())));

    return $seen;
}

function stepCloserFakeAgents(): void
{
    FakeResearcher::fake(function (): string {
        stepCloserObserve(FakeResearcher::class);

        return 'researcher-out';
    });
    FakeWriter::fake(function (): string {
        stepCloserObserve(FakeWriter::class);

        return 'writer-out';
    });
    FakeEditor::fake(function (): string {
        stepCloserObserve(FakeEditor::class);

        return 'editor-out';
    });
}

function stepCloserStore(): ArmedFindContextStore
{
    $store = app(ContextStore::class);

    expect($store)->toBeInstanceOf(ArmedFindContextStore::class);

    return $store;
}

/**
 * The context row as committed, read by a plain store of its own.
 *
 * @return array<string, mixed>
 */
function stepCloserRow(string $runId): array
{
    return (array) (new DatabaseContextStore(DB::connection(), config(), app(SwarmPersistenceCipher::class)))->find($runId);
}

/**
 * @return array<string, mixed>
 */
function stepCloserHistoryMetadata(string $runId): array
{
    return app(RunHistoryStore::class)->find($runId)['metadata'] ?? [];
}

/**
 * Close a wait on the run through the real manager and return what closed: a signal
 * accepted, a wait timed out (only the wait's deadline is moved, then a recovery
 * scoped to the run closes it), or a child run driven to completion.
 *
 * @return array{closer: string, name: string, child: ?string}
 */
function stepCloserClose(string $runId, string $closer, string $name = 'in-step'): array
{
    $manager = app(DurableSwarmManager::class);

    if ($closer === 'signal') {
        $manager->wait($runId, $name);
        $result = $manager->signal($runId, $name, ['approved_by' => 'reviewer-652']);

        expect($result->accepted)->toBeTrue();

        return ['closer' => $closer, 'name' => $name, 'child' => null];
    }

    if ($closer === 'timeout') {
        $manager->wait($runId, $name, 'Waiting for #652', 3600);
        $past = now('UTC')->subMinute();
        DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', $name)->update(['timeout_at' => $past]);
        DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['wait_timeout_at' => $past]);
        $manager->recover(runId: $runId);

        expect(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', $name)->value('status'))->toBe('timed_out');

        return ['closer' => $closer, 'name' => $name, 'child' => null];
    }

    $child = $manager->dispatchChildSwarm($runId, FakeSequentialSwarm::class, 'child-task-652');

    foreach ([0, 1, 2] as $step) {
        (new AdvanceDurableSwarm($child->childRunId, $step))->handle($manager);
    }

    expect($manager->find($child->childRunId)['status'])->toBe('completed');

    return ['closer' => $closer, 'name' => 'child:'.$child->childRunId, 'child' => $child->childRunId];
}

/**
 * The closer's own entry is in this metadata, exactly as the closer wrote it.
 *
 * @param  array<string, mixed>  $metadata
 * @param  array{closer: string, name: string, child: ?string}  $closed
 */
function stepCloserExpectOutcome(array $metadata, array $closed, string $where): void
{
    $context = RunContext::from('step-closer-652')->mergeMetadata($metadata);
    $name = $closed['name'];

    if ($closed['closer'] === 'signal') {
        expect($context->signalPayload($name))->toBe(['approved_by' => 'reviewer-652'], "{$where}: signal payload")
            ->and($metadata['durable_wait_outcomes'][$name] ?? null)->toBe(['status' => 'signalled', 'payload' => ['approved_by' => 'reviewer-652'], 'timed_out' => false], "{$where}: wait outcome")
            ->and($context->waitOutcome($name)?->status)->toBe('signalled', "{$where}: waitOutcome()")
            ->and($context->waitOutcome($name)?->timedOut)->toBeFalse("{$where}: waitOutcome() timed out");

        return;
    }

    if ($closed['closer'] === 'timeout') {
        expect($metadata['durable_wait_outcomes'][$name] ?? null)->toBe(['status' => 'timed_out', 'payload' => null, 'timed_out' => true], "{$where}: wait outcome")
            ->and($context->waitOutcome($name)?->status)->toBe('timed_out', "{$where}: waitOutcome()")
            ->and($context->waitOutcome($name)?->timedOut)->toBeTrue("{$where}: waitOutcome() timed out")
            ->and($context->signalPayload($name))->toBeNull("{$where}: signal payload");

        return;
    }

    expect($metadata['durable_child_runs'][$closed['child']] ?? null)->toBe(['status' => 'completed', 'child_swarm_class' => FakeSequentialSwarm::class], "{$where}: child run");
}

/**
 * Exactly one wait of this name exists on the run, closed with the closer's status.
 *
 * @param  array{closer: string, name: string, child: ?string}  $closed
 */
function stepCloserExpectOneClosedWait(string $runId, array $closed): void
{
    $rows = DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', $closed['name'])->pluck('status')->all();
    $status = ['signal' => 'signalled', 'timeout' => 'timed_out', 'child' => 'child_completed'][$closed['closer']];

    expect($rows)->toBe([$status], "waits named [{$closed['name']}]: ".json_encode($rows));
}

function stepCloserAdvance(string $runId, int $step): void
{
    (new AdvanceDurableSwarm($runId, $step))->handle(app(DurableSwarmManager::class));
}

/**
 * Sequential, dynamic hierarchical and static hierarchical runs: the steps run before
 * the intercepted one, the intercepted step (a worker that is not the run's last), its
 * agent, and the agent of the step after it.
 *
 * @return array<string, array{0: Closure(): string, 1: int, 2: class-string, 3: class-string}>
 */
function stepCloserTopologies(): array
{
    return [
        'sequential' => [fn (): string => FakeSequentialSwarm::make()->dispatchDurable('step-closer-652-task')->runId, 1, FakeWriter::class, FakeEditor::class],
        'dynamic hierarchical worker node' => [function (): string {
            FakeHierarchicalCoordinator::fake([[
                'start_at' => 'writer_node',
                'nodes' => [
                    'writer_node' => ['type' => 'worker', 'agent' => FakeWriter::class, 'prompt' => 'writer-task', 'next' => 'editor_node'],
                    'editor_node' => ['type' => 'worker', 'agent' => FakeEditor::class, 'prompt' => 'editor-task', 'next' => 'finish_node'],
                    'finish_node' => ['type' => 'finish', 'output_from' => 'editor_node'],
                ],
            ]]);

            return FakeHierarchicalFullSwarm::make()->dispatchDurable('step-closer-652-task')->runId;
        }, 1, FakeWriter::class, FakeEditor::class],
        'static hierarchical worker node' => [fn (): string => FakeStaticHierarchicalChainSwarm::make()->dispatchDurable('step-closer-652-task')->runId, 1, FakeResearcher::class, FakeWriter::class],
    ];
}

$stepCloserClosers = ['signal' => 'signal', 'wait timeout' => 'timeout', 'child outcome' => 'child'];

/*
 * G1 (sequential), G3 (dynamic hierarchical), G4 (static hierarchical): the closer
 * commits after the advance loaded the step's context and before the builder starts
 * the step (the advance's plain loadContext, then markRunning).
 */
test('a wait closed after the step loaded its context reaches the step, its history and the next step (#652)', function (string $topology, string $closer): void {
    [$dispatch, $step, $stepAgent, $nextAgent] = stepCloserTopologies()[$topology];
    stepCloserFakeAgents();
    $runId = $dispatch();
    stepCloserTrack($runId);

    for ($before = 0; $before < $step; $before++) {
        stepCloserAdvance($runId, $before);
    }

    $closed = null;
    stepCloserStore()->arm($runId, function (string $runId) use ($closer, &$closed): void {
        $closed = stepCloserClose($runId, $closer);
    });

    stepCloserAdvance($runId, $step);

    expect(stepCloserStore()->armed())->toBeFalse()
        ->and($closed)->toBeArray();

    $run = app(DurableSwarmManager::class)->find($runId);

    expect($run['status'])->toBe('pending')
        ->and($run['next_step_index'])->toBe($step + 1);

    stepCloserAdvance($runId, $step + 1);

    // End to end: the next step's agent reads it, and the context row keeps it.
    stepCloserExpectOutcome(stepCloserSeen($nextAgent)['metadata'], $closed, 'next agent');
    stepCloserExpectOutcome(stepCloserRow($runId)['metadata'] ?? [], $closed, 'context row');
    stepCloserExpectOutcome(stepCloserHistoryMetadata($runId), $closed, 'history');
    stepCloserExpectOneClosedWait($runId, $closed);

    expect(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('status', 'waiting')->count())->toBe(0);

    // The builder: the intercepted step started from it (its agent's live context,
    // before the step recorder wrote anything) and its `running` history published it.
    stepCloserExpectOutcome(stepCloserSeen($stepAgent)['metadata'], $closed, 'intercepted agent');
    stepCloserExpectOutcome(stepCloserSeen($stepAgent)['history_metadata'], $closed, 'running history');
})->with(array_keys(stepCloserTopologies()))->with($stepCloserClosers);

/*
 * G2: a declared #[DurableWait] whose outcome arrived after the step loaded its context
 * is not opened a second time at the step's boundary.
 */
test('a declared wait closed after the step loaded its context is not opened again at its boundary (#652)', function (string $closer): void {
    stepCloserFakeAgents();
    $runId = DurableWaitAttributeSwarm::make()->dispatchDurable('step-closer-652-task')->runId;
    stepCloserTrack($runId);

    $started = null;
    Event::listen(SwarmStarted::class, function (SwarmStarted $event) use ($runId, &$started): void {
        if ($event->runId === $runId && $started === null) {
            $started = stepCloserHistoryMetadata($runId);
        }
    });

    $closed = null;
    stepCloserStore()->arm($runId, function (string $runId) use ($closer, &$closed): void {
        $closed = stepCloserClose($runId, $closer, 'approval_received');
    });

    stepCloserAdvance($runId, 0);

    $run = app(DurableSwarmManager::class)->find($runId);
    $waits = DB::table('swarm_durable_waits')->where('run_id', $runId)->get(['name', 'status'])->map(fn (object $wait): string => "{$wait->name}:{$wait->status}")->all();

    expect($run['status'])->toBe('pending', 'run after step 0, waits '.json_encode($waits))
        ->and($run['next_step_index'])->toBe(1)
        ->and(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('status', 'waiting')->count())->toBe(0);

    stepCloserExpectOneClosedWait($runId, $closed);

    stepCloserAdvance($runId, 1);

    expect(app(DurableSwarmManager::class)->find($runId)['status'])->toBe('completed');
    stepCloserExpectOutcome(stepCloserSeen(FakeWriter::class)['metadata'], $closed, 'step 1 agent');
    stepCloserExpectOutcome(stepCloserRow($runId)['metadata'] ?? [], $closed, 'context row');

    // The builder: step 0 started from it, and its `running` history published it.
    stepCloserExpectOutcome($started ?? [], $closed, 'history at SwarmStarted');
    stepCloserExpectOutcome(stepCloserSeen(FakeResearcher::class)['metadata'], $closed, 'step 0 agent');
    stepCloserExpectOutcome(stepCloserSeen(FakeResearcher::class)['history_metadata'], $closed, 'running history');
})->with(['signal' => 'signal', 'wait timeout' => 'timeout']);

/*
 * G5-hier: a wait closed after the fan-out step started and before its branch wait is
 * written (the checkpoint hook fires before checkpointBranchWait). The wait the swarm
 * declares at that checkpoint (completed_steps 3) is the one closed: it is not opened
 * again.
 */
test('a wait closed just before a hierarchical fan-out is kept by the fan-out and its boundary (#652)', function (string $closer): void {
    stepCloserFakeAgents();
    FakeHierarchicalCoordinator::fake([[
        'start_at' => 'parallel_node',
        'nodes' => [
            'parallel_node' => ['type' => 'parallel', 'branches' => ['writer_node', 'editor_node'], 'next' => 'finish_node'],
            'writer_node' => ['type' => 'worker', 'agent' => FakeWriter::class, 'prompt' => 'writer-branch'],
            'editor_node' => ['type' => 'worker', 'agent' => FakeEditor::class, 'prompt' => 'editor-branch'],
            'finish_node' => ['type' => 'finish', 'output_from' => 'editor_node'],
        ],
    ]]);
    $runId = JoinBoundaryWaitSwarm::make()->dispatchDurable('step-closer-652-task')->runId;
    $manager = app(DurableSwarmManager::class);
    stepCloserAdvance($runId, 0);

    $closed = null;
    $manager->beforeStepCheckpointForTesting(function (string $hookRunId) use ($runId, $closer, &$closed): void {
        if ($hookRunId === $runId && $closed === null) {
            $closed = stepCloserClose($runId, $closer, 'declared-approval');
        }
    });

    try {
        stepCloserAdvance($runId, 1);
    } finally {
        $manager->beforeStepCheckpointForTesting(null);
    }

    expect($closed)->toBeArray()
        ->and($manager->find($runId)['status'])->toBe('waiting')
        ->and(DB::table('swarm_durable_branches')->where('run_id', $runId)->count())->toBe(2);

    stepCloserExpectOutcome(stepCloserRow($runId)['metadata'] ?? [], $closed, 'context row after the fan-out');
    stepCloserExpectOutcome(stepCloserHistoryMetadata($runId), $closed, 'history after the fan-out');

    if ($closer === 'child') {
        stepCloserExpectOneClosedWait($runId, $closed);

        return;
    }

    // The boundary decided from the merged context: the declared wait it closed is
    // not opened again (the swarm's next declared wait is the one entered).
    stepCloserExpectOneClosedWait($runId, $closed);
    expect(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'declared-approval')->where('status', 'waiting')->count())->toBe(0);
})->with($stepCloserClosers);

/*
 * G5-parallel: a wait closed after the top-level parallel step started (a SwarmStarted
 * listener, after the builder) and before it fans out.
 */
test('a wait closed just before a top-level parallel fan-out is kept by the fan-out and its history (#652)', function (string $closer): void {
    stepCloserFakeAgents();
    $runId = FakeParallelSwarm::make()->dispatchDurable('step-closer-652-task')->runId;

    $closed = null;
    Event::listen(SwarmStarted::class, function (SwarmStarted $event) use ($runId, $closer, &$closed): void {
        if ($event->runId === $runId && $closed === null) {
            $closed = stepCloserClose($runId, $closer);
        }
    });

    stepCloserAdvance($runId, 0);

    expect($closed)->toBeArray()
        ->and(app(DurableSwarmManager::class)->find($runId)['status'])->toBe('waiting')
        ->and(DB::table('swarm_durable_branches')->where('run_id', $runId)->count())->toBe(3);

    stepCloserExpectOutcome(stepCloserRow($runId)['metadata'] ?? [], $closed, 'context row after the fan-out');
    stepCloserExpectOutcome(stepCloserHistoryMetadata($runId), $closed, 'history after the fan-out');
    stepCloserExpectOneClosedWait($runId, $closed);
})->with($stepCloserClosers);

/**
 * The closer runs as another process would, with the application's full active-context
 * capture (a child run cannot start without it); only the worker running the fan-out
 * step redacts.
 *
 * @return array{closer: string, name: string, child: ?string}
 */
function stepCloserCloseWithFullCapture(string $runId, string $closer, string $name = 'in-step'): array
{
    config()->set('swarm.capture.active_context', true);

    try {
        return stepCloserClose($runId, $closer, $name);
    } finally {
        config()->set('swarm.capture.active_context', false);
    }
}

/*
 * G5-distinct: the run was dispatched with full active-context capture, and the worker
 * that fans out redacts it, so the fan-out writes a separate capture-shaped object. The
 * closer's outcome merged into that object is handed back to the step's own context, so
 * the history and (hierarchical) the boundary keep it; the row stays capture-shaped.
 */
test('a wait closed just before a fan-out that writes a redacted context is kept by its history and boundary (#652)', function (string $topology, string $closer): void {
    stepCloserFakeAgents();
    $manager = app(DurableSwarmManager::class);
    $closed = null;

    if ($topology === 'hierarchical') {
        FakeHierarchicalCoordinator::fake([[
            'start_at' => 'parallel_node',
            'nodes' => [
                'parallel_node' => ['type' => 'parallel', 'branches' => ['writer_node', 'editor_node'], 'next' => 'finish_node'],
                'writer_node' => ['type' => 'worker', 'agent' => FakeWriter::class, 'prompt' => 'writer-branch'],
                'editor_node' => ['type' => 'worker', 'agent' => FakeEditor::class, 'prompt' => 'editor-branch'],
                'finish_node' => ['type' => 'finish', 'output_from' => 'editor_node'],
            ],
        ]]);
        // A child does not close the declared wait, so its cell declares none: the
        // boundary then writes no history of its own, and the history after the fan-out
        // is the one the fan-out published from the step's context.
        $swarm = $closer === 'child' ? FakeHierarchicalFullSwarm::make() : JoinBoundaryWaitSwarm::make();
        $runId = $swarm->dispatchDurable('step-closer-652-task')->runId;
        stepCloserAdvance($runId, 0);
        $manager->beforeStepCheckpointForTesting(function (string $hookRunId) use ($runId, $closer, &$closed): void {
            if ($hookRunId === $runId && $closed === null) {
                $closed = stepCloserCloseWithFullCapture($runId, $closer, 'declared-approval');
            }
        });
        $fanOutStep = 1;
    } else {
        $runId = FakeParallelSwarm::make()->dispatchDurable('step-closer-652-task')->runId;
        Event::listen(SwarmStarted::class, function (SwarmStarted $event) use ($runId, $closer, &$closed): void {
            if ($event->runId === $runId && $closed === null) {
                $closed = stepCloserCloseWithFullCapture($runId, $closer);
            }
        });
        $fanOutStep = 0;
    }

    // The worker that runs the fan-out step redacts the active context.
    config()->set('swarm.capture.active_context', false);

    try {
        stepCloserAdvance($runId, $fanOutStep);
    } finally {
        $manager->beforeStepCheckpointForTesting(null);
    }

    $row = stepCloserRow($runId);

    expect($closed)->toBeArray()
        ->and($manager->find($runId)['status'])->toBe('waiting')
        ->and($row['input'] ?? null)->toBe(SwarmCapture::REDACTED)
        ->and($row['artifacts'] ?? null)->toBe([]);

    stepCloserExpectOutcome(stepCloserHistoryMetadata($runId), $closed, 'history after the fan-out');
    stepCloserExpectOutcome($row['metadata'] ?? [], $closed, 'context row after the fan-out');
    stepCloserExpectOneClosedWait($runId, $closed);

    // The declared wait the signal or timeout closed is not opened again.
    if ($topology === 'hierarchical' && $closer !== 'child') {
        expect(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'declared-approval')->where('status', 'waiting')->count())->toBe(0);
    }
})->with(['hierarchical' => 'hierarchical', 'top-level parallel' => 'parallel'])->with($stepCloserClosers);

/*
 * G6-fail, G6-cancel: the recorder settles a run from a context loaded before a closer
 * committed, under a durable lease the closer did not touch.
 */
test('a run failed or cancelled from a context loaded before a wait closed keeps the outcome (#652)', function (string $settle, string $closer): void {
    stepCloserFakeAgents();
    $runId = FakeSequentialSwarm::make()->dispatchDurable('step-closer-652-task')->runId;
    $token = app(DurableRunStore::class)->acquireLease($runId, 0, 300);
    $stale = RunContext::fromPayload(stepCloserRow($runId), $runId);

    expect($token)->toBeString();

    $closed = stepCloserClose($runId, $closer);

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

    stepCloserExpectOutcome(stepCloserRow($runId)['metadata'] ?? [], $closed, 'terminal context row');

    if ($settle === 'cancel') {
        stepCloserExpectOutcome(stepCloserHistoryMetadata($runId), $closed, 'cancelled history');
    }
})->with(['fail' => 'fail', 'cancel' => 'cancel'])->with($stepCloserClosers);

/*
 * G6-cancel-entry: cancellation requested while the step runs; a wait closes after the
 * step wrote its context (a SwarmStepCompleted listener), and the advance then cancels
 * the run from its own context.
 */
test('a run cancelled after its step keeps an outcome that closed after the step wrote its context (#652)', function (string $closer): void {
    stepCloserFakeAgents();
    $runId = FakeSequentialSwarm::make()->dispatchDurable('step-closer-652-task')->runId;
    stepCloserAdvance($runId, 0);

    $closed = null;
    Event::listen(SwarmStepCompleted::class, function (SwarmStepCompleted $event) use ($runId, $closer, &$closed): void {
        if ($event->runId === $runId && $event->index === 1 && $closed === null) {
            app(DurableSwarmManager::class)->cancel($runId);
            $closed = stepCloserClose($runId, $closer);
        }
    });

    stepCloserAdvance($runId, 1);

    expect($closed)->toBeArray()
        ->and(app(DurableSwarmManager::class)->find($runId)['status'])->toBe('cancelled')
        ->and(app(RunHistoryStore::class)->find($runId)['status'])->toBe('cancelled');

    stepCloserExpectOutcome(stepCloserRow($runId)['metadata'] ?? [], $closed, 'terminal context row');
    stepCloserExpectOutcome(stepCloserHistoryMetadata($runId), $closed, 'cancelled history');
})->with($stepCloserClosers);

function stepCloserBindHistoryHook(): HookedStepRecordRunHistoryStore
{
    $history = app(HookedStepRecordRunHistoryStore::class);
    app()->instance(RunHistoryStore::class, $history);
    app()->instance(DatabaseRunHistoryStore::class, $history);
    app()->forgetInstance(SwarmRunner::class);
    app()->forgetInstance(DurableSwarmManager::class);

    return $history;
}

/*
 * G8: a wait closes after the step published its history and before it writes its
 * context back (the recorder's two writes are separate transactions).
 */
test('a step writing its context back keeps a wait closed after its history was recorded (#652)', function (string $closer): void {
    $history = stepCloserBindHistoryHook();
    stepCloserFakeAgents();
    $runId = FakeSequentialSwarm::make()->dispatchDurable('step-closer-652-task')->runId;
    stepCloserAdvance($runId, 0);

    $closed = null;
    $stepToken = null;
    $history->afterRecordStep = function (string $hookRunId, ?string $token) use ($runId, $closer, &$closed, &$stepToken): void {
        expect($hookRunId)->toBe($runId);
        $stepToken = $token;
        $closed = stepCloserClose($runId, $closer);
    };

    $afterWrite = null;
    Event::listen(SwarmStepCompleted::class, function (SwarmStepCompleted $event) use ($runId, &$afterWrite): void {
        if ($event->runId === $runId && $event->index === 1 && $afterWrite === null) {
            $afterWrite = [
                'row' => stepCloserRow($runId),
                'token' => app(DurableSwarmManager::class)->find($runId)['execution_token'],
            ];
        }
    });

    stepCloserAdvance($runId, 1);

    expect($closed)->toBeArray()
        ->and($afterWrite)->toBeArray()
        ->and($stepToken)->toBeString()
        ->and($afterWrite['token'])->toBe($stepToken)
        ->and($afterWrite['row']['data']['last_output'] ?? null)->toBe('writer-out')
        ->and($afterWrite['row']['data']['steps'] ?? null)->toBe(2);

    stepCloserExpectOutcome($afterWrite['row']['metadata'] ?? [], $closed, 'context row the step wrote');
})->with($stepCloserClosers);

/*
 * G8-lease: the step's lease expires and a new owner takes the run after the recorder's
 * last ownership check and before it writes the context back. The stale step's write is
 * refused (LostDurableLeaseException, caught by the advance) and the row stays as the
 * new owner left it.
 */
test('a step that lost its lease after its last ownership check does not write its context back (#652)', function (): void {
    $history = stepCloserBindHistoryHook();
    $runs = app(HookedOwnershipDurableRunStore::class);
    app()->instance(DurableRunStore::class, $runs);
    stepCloserFakeAgents();
    $runId = FakeSequentialSwarm::make()->dispatchDurable('step-closer-652-task')->runId;
    stepCloserAdvance($runId, 0);

    $newToken = null;
    $history->afterRecordStep = function (string $hookRunId) use ($runs, &$newToken): void {
        // The recorder's ownership check after the history write passes; the lease
        // moves right after it.
        $runs->afterAssertOwned = function (string $runId) use ($runs, &$newToken): void {
            DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['leased_until' => now('UTC')->subSecond()]);
            $newToken = $runs->acquireLease($runId, 1, 300);
            $context = RunContext::fromPayload(stepCloserRow($runId), $runId)->mergeData(['owner' => 'new-owner-652']);
            (new DatabaseContextStore(DB::connection(), config(), app(SwarmPersistenceCipher::class)))->put($context, 3600);
        };
    };

    $completed = false;
    Event::listen(SwarmStepCompleted::class, function (SwarmStepCompleted $event) use ($runId, &$completed): void {
        $completed = $completed || ($event->runId === $runId && $event->index === 1);
    });

    stepCloserAdvance($runId, 1);

    $row = stepCloserRow($runId);

    expect($newToken)->toBeString()
        ->and(app(DurableSwarmManager::class)->find($runId)['execution_token'])->toBe($newToken)
        ->and($row['data']['owner'] ?? null)->toBe('new-owner-652')
        ->and($row['data']['last_output'] ?? null)->toBe('researcher-out')
        ->and($completed)->toBeFalse();
});

/*
 * G9, G10, G11 — fence regression guards, green before #652 too. A wait closed after
 * the step wrote its context (a SwarmStepCompleted listener) clears the history lease,
 * so the sequential checkpoint, the hierarchical checkpoint and the run's completion
 * write nothing, and the context row keeps the outcome. #652 adds no merge to those
 * writers because of this fence; these tests keep it in place.
 */
test('fence: a wait closed after the step wrote its context stops the checkpoint or completion from writing (#652)', function (string $topology, int $step, string $closer): void {
    stepCloserFakeAgents();

    if ($topology === 'hierarchical') {
        $dispatch = stepCloserTopologies()['dynamic hierarchical worker node'][0];
        $runId = $dispatch();
    } else {
        $runId = FakeSequentialSwarm::make()->dispatchDurable('step-closer-652-task')->runId;
    }

    for ($before = 0; $before < $step; $before++) {
        stepCloserAdvance($runId, $before);
    }

    $closed = null;
    Event::listen(SwarmStepCompleted::class, function (SwarmStepCompleted $event) use ($runId, $step, $closer, &$closed): void {
        if ($event->runId === $runId && $event->index === $step && $closed === null) {
            $closed = stepCloserClose($runId, $closer);
        }
    });

    stepCloserAdvance($runId, $step);

    $run = app(DurableSwarmManager::class)->find($runId);

    expect($closed)->toBeArray()
        ->and($run['status'])->not->toBe('completed')
        ->and($run['next_step_index'])->toBe($step);

    stepCloserExpectOutcome(stepCloserRow($runId)['metadata'] ?? [], $closed, 'context row');
})->with([
    'sequential checkpoint (G9)' => ['sequential', 1],
    'hierarchical checkpoint (G10)' => ['hierarchical', 1],
    'completion (G11)' => ['sequential', 2],
])->with($stepCloserClosers);
