<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmStarted;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseContextStore;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Persistence\SwarmPersistenceCipher;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\ActiveRunContext;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence\ArmedFindContextStore;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\DurableWaitAttributeSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeHierarchicalFullSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeStaticHierarchicalChainSwarm;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\StepCloser\StepCloserWorker;
use Illuminate\Concurrency\ConcurrencyManager;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * #652 on the real engines: a durable step loads the run's context before it runs and
 * keeps that copy; a wait closer (a signal, a wait timeout, a child's outcome) that
 * commits in between must reach the step, its history, the next step and the run's
 * terminal context.
 *
 * The matrix (R1) runs the Feature scenarios on MySQL and Postgres in this process: the
 * closer runs from ArmedFindContextStore's hook, after the advance's own context load and
 * before the builder, and commits on its own. The cross-process cases run the step (R2,
 * R4 builder) or the terminal settlement (R4 fail, cancel) in one worker and the closer in
 * another, each on its own connection: the worker stops at a barrier once it has read its
 * context, and the closer opens and closes the wait and verifies what it committed before
 * it releases the worker. R4 makes that read inside the transaction that merges, so on
 * MySQL's REPEATABLE READ the transaction's snapshot predates the closer: only the merge's
 * locking read sees it.
 *
 * The database is shared and not refreshed: everything is scoped to the runs a test
 * creates.
 */
pest()->group('process-concurrency', 'skip-locked-real-db');

/**
 * @return array<int, string>
 */
function keepsCloserDirs(?string $add = null, bool $clear = false): array
{
    static $dirs = [];

    if ($add !== null) {
        $dirs[] = $add;
    }

    $current = $dirs;

    if ($clear) {
        $dirs = [];
    }

    return $current;
}

function keepsCloserDir(): string
{
    $dir = sys_get_temp_dir().'/laravel-swarm-keeps-closer-'.bin2hex(random_bytes(6));
    mkdir($dir, 0777, true);
    keepsCloserDirs($dir);

    return $dir;
}

/**
 * A worker closure built outside any test, so it has no scope class and serializes to the
 * child process, which runs it against bare testbench.
 *
 * @param  array<int, mixed>  $arguments
 */
function keepsCloserWorker(string $method, array $arguments): Closure
{
    return static fn (): array => StepCloserWorker::{$method}(...$arguments);
}

beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('#652 real-engine cases require a shared mysql/pgsql connection; current driver: '.DB::connection()->getDriverName().'.');
    }

    config()->set('swarm.persistence.driver', 'database');
    config()->set('queue.connections.durable-test', ['driver' => 'null']);
    config()->set('swarm.durable.queue.connection', 'durable-test');
    config()->set('swarm.durable.queue.name', 'swarm-durable');
    config()->set('queue.default', 'null');

    foreach ([ContextStore::class, ArtifactRepository::class, RunHistoryStore::class, DatabaseRunHistoryStore::class, DurableRunStore::class, SwarmRunner::class, DurableSwarmManager::class] as $abstract) {
        app()->forgetInstance($abstract);
    }

    // Bound before anything resolves the manager: its collaborators capture the store.
    app()->instance(ContextStore::class, app(ArmedFindContextStore::class));

    keepsCloserObservations()->exchangeArray([]);
});

afterEach(function (): void {
    foreach (keepsCloserDirs(clear: true) as $dir) {
        (new Filesystem)->deleteDirectory($dir);
    }
});

/**
 * @return ArrayObject<string, mixed>
 */
function keepsCloserObservations(): ArrayObject
{
    static $observations = null;

    return $observations ??= new ArrayObject;
}

function keepsCloserTrack(string $runId): void
{
    keepsCloserObservations()['run_id'] = $runId;
}

function keepsCloserObserve(string $agent): void
{
    $observations = keepsCloserObservations();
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
function keepsCloserSeen(string $agent): array
{
    $seen = keepsCloserObservations()[$agent] ?? null;

    expect($seen)->toBeArray("[{$agent}] never ran for the tracked run: ".json_encode(array_keys(keepsCloserObservations()->getArrayCopy())));

    return $seen;
}

function keepsCloserFakeAgents(): void
{
    FakeResearcher::fake(function (): string {
        keepsCloserObserve(FakeResearcher::class);

        return 'researcher-out';
    });
    FakeWriter::fake(function (): string {
        keepsCloserObserve(FakeWriter::class);

        return 'writer-out';
    });
    FakeEditor::fake(function (): string {
        keepsCloserObserve(FakeEditor::class);

        return 'editor-out';
    });
}

function keepsCloserStore(): ArmedFindContextStore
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
function keepsCloserRow(string $runId): array
{
    return (array) (new DatabaseContextStore(DB::connection(), config(), app(SwarmPersistenceCipher::class)))->find($runId);
}

/**
 * @return array<string, mixed>
 */
function keepsCloserHistoryMetadata(string $runId): array
{
    return app(RunHistoryStore::class)->find($runId)['metadata'] ?? [];
}

/**
 * Close a wait on the run through the real manager, on this connection, and return what
 * closed: a signal accepted, a wait timed out (only the wait's deadline is moved, then a
 * recovery scoped to the run closes it), or a child run driven to completion.
 *
 * @return array{closer: string, name: string, child: ?string}
 */
function keepsCloserClose(string $runId, string $closer, string $name = 'in-step'): array
{
    $manager = app(DurableSwarmManager::class);

    if ($closer === 'signal') {
        $manager->wait($runId, $name);
        $result = $manager->signal($runId, $name, StepCloserWorker::PAYLOAD);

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
function keepsCloserExpectOutcome(array $metadata, array $closed, string $where): void
{
    $context = RunContext::from('keeps-closer-652')->mergeMetadata($metadata);
    $name = $closed['name'];

    if ($closed['closer'] === 'signal') {
        expect($context->signalPayload($name))->toBe(StepCloserWorker::PAYLOAD, "{$where}: signal payload")
            ->and($metadata['durable_wait_outcomes'][$name] ?? null)->toBe(['status' => 'signalled', 'payload' => StepCloserWorker::PAYLOAD, 'timed_out' => false], "{$where}: wait outcome")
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
function keepsCloserExpectOneClosedWait(string $runId, array $closed): void
{
    $rows = DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', $closed['name'])->pluck('status')->all();
    $status = ['signal' => 'signalled', 'timeout' => 'timed_out', 'child' => 'child_completed'][$closed['closer']];

    expect($rows)->toBe([$status], "waits named [{$closed['name']}]: ".json_encode($rows));
}

function keepsCloserOpenWaits(string $runId): int
{
    return DB::table('swarm_durable_waits')->where('run_id', $runId)->where('status', 'waiting')->count();
}

function keepsCloserAdvance(string $runId, int $step): void
{
    (new AdvanceDurableSwarm($runId, $step))->handle(app(DurableSwarmManager::class));
}

/**
 * Sequential, dynamic hierarchical and static hierarchical runs: the dispatch, the
 * intercepted step (a worker that is not the run's last), its agent, and the agent of
 * the step after it.
 *
 * @return array<string, array{0: Closure(): string, 1: int, 2: class-string, 3: class-string}>
 */
function keepsCloserTopologies(): array
{
    return [
        'sequential (G1)' => [fn (): string => FakeSequentialSwarm::make()->dispatchDurable('keeps-closer-652-task')->runId, 1, FakeWriter::class, FakeEditor::class],
        'dynamic hierarchical worker node (G3)' => [function (): string {
            FakeHierarchicalCoordinator::fake([[
                'start_at' => 'writer_node',
                'nodes' => [
                    'writer_node' => ['type' => 'worker', 'agent' => FakeWriter::class, 'prompt' => 'writer-task', 'next' => 'editor_node'],
                    'editor_node' => ['type' => 'worker', 'agent' => FakeEditor::class, 'prompt' => 'editor-task', 'next' => 'finish_node'],
                    'finish_node' => ['type' => 'finish', 'output_from' => 'editor_node'],
                ],
            ]]);

            return FakeHierarchicalFullSwarm::make()->dispatchDurable('keeps-closer-652-task')->runId;
        }, 1, FakeWriter::class, FakeEditor::class],
        'static hierarchical worker node (G4)' => [fn (): string => FakeStaticHierarchicalChainSwarm::make()->dispatchDurable('keeps-closer-652-task')->runId, 1, FakeResearcher::class, FakeWriter::class],
    ];
}

$keepsCloserClosers = ['signal' => 'signal', 'wait timeout' => 'timeout', 'child outcome' => 'child'];

/*
 * R1 — G1, G3, G4: the closer commits after the advance loaded the step's context and
 * before the builder starts the step.
 */
test('real engine: a wait closed after the step loaded its context reaches the step, its history and the next step (#652)', function (string $topology, string $closer): void {
    [$dispatch, $step, $stepAgent, $nextAgent] = keepsCloserTopologies()[$topology];
    keepsCloserFakeAgents();
    $runId = $dispatch();
    keepsCloserTrack($runId);

    for ($before = 0; $before < $step; $before++) {
        keepsCloserAdvance($runId, $before);
    }

    $closed = null;
    keepsCloserStore()->arm($runId, function (string $runId) use ($closer, &$closed): void {
        $closed = keepsCloserClose($runId, $closer);
    });

    keepsCloserAdvance($runId, $step);

    expect(keepsCloserStore()->armed())->toBeFalse()
        ->and($closed)->toBeArray();

    $run = app(DurableSwarmManager::class)->find($runId);

    expect($run['status'])->toBe('pending')
        ->and($run['next_step_index'])->toBe($step + 1);

    keepsCloserAdvance($runId, $step + 1);

    // End to end: the next step's agent reads it, and the context row keeps it.
    keepsCloserExpectOutcome(keepsCloserSeen($nextAgent)['metadata'], $closed, 'next agent');
    keepsCloserExpectOutcome(keepsCloserRow($runId)['metadata'] ?? [], $closed, 'context row');
    keepsCloserExpectOutcome(keepsCloserHistoryMetadata($runId), $closed, 'history');
    keepsCloserExpectOneClosedWait($runId, $closed);

    expect(keepsCloserOpenWaits($runId))->toBe(0);

    // The builder: the intercepted step started from it (its agent's live context,
    // before the step recorder wrote anything) and its `running` history published it.
    keepsCloserExpectOutcome(keepsCloserSeen($stepAgent)['metadata'], $closed, 'intercepted agent');
    keepsCloserExpectOutcome(keepsCloserSeen($stepAgent)['history_metadata'], $closed, 'running history');
})->with(array_keys(keepsCloserTopologies()))->with($keepsCloserClosers);

/*
 * R1 — G2: a declared #[DurableWait] whose outcome arrived after the step loaded its
 * context is not opened a second time at the step's boundary.
 */
test('real engine: a declared wait closed after the step loaded its context is not opened again at its boundary (#652)', function (string $closer): void {
    keepsCloserFakeAgents();
    $runId = DurableWaitAttributeSwarm::make()->dispatchDurable('keeps-closer-652-task')->runId;
    keepsCloserTrack($runId);

    $started = null;
    Event::listen(SwarmStarted::class, function (SwarmStarted $event) use ($runId, &$started): void {
        if ($event->runId === $runId && $started === null) {
            $started = keepsCloserHistoryMetadata($runId);
        }
    });

    $closed = null;
    keepsCloserStore()->arm($runId, function (string $runId) use ($closer, &$closed): void {
        $closed = keepsCloserClose($runId, $closer, 'approval_received');
    });

    keepsCloserAdvance($runId, 0);

    $run = app(DurableSwarmManager::class)->find($runId);
    $waits = DB::table('swarm_durable_waits')->where('run_id', $runId)->get(['name', 'status'])->map(fn (object $wait): string => "{$wait->name}:{$wait->status}")->all();

    // The checkpoint committed and the cursor advanced, with exactly one closed
    // `approval_received` wait and none open.
    expect($closed)->toBeArray()
        ->and($run['status'])->toBe('pending', 'run after step 0, waits '.json_encode($waits))
        ->and($run['next_step_index'])->toBe(1)
        ->and(keepsCloserOpenWaits($runId))->toBe(0);

    keepsCloserExpectOneClosedWait($runId, $closed);

    keepsCloserAdvance($runId, 1);

    expect(app(DurableSwarmManager::class)->find($runId)['status'])->toBe('completed');
    keepsCloserExpectOutcome(keepsCloserSeen(FakeWriter::class)['metadata'], $closed, 'step 1 agent');
    keepsCloserExpectOutcome(keepsCloserRow($runId)['metadata'] ?? [], $closed, 'context row');

    // The builder: step 0 started from it, and its `running` history published it.
    keepsCloserExpectOutcome($started ?? [], $closed, 'history at SwarmStarted');
    keepsCloserExpectOutcome(keepsCloserSeen(FakeResearcher::class)['metadata'], $closed, 'step 0 agent');
    keepsCloserExpectOutcome(keepsCloserSeen(FakeResearcher::class)['history_metadata'], $closed, 'running history');
})->with(['signal' => 'signal', 'wait timeout' => 'timeout']);

/**
 * The closer process's report: the signal was accepted, the wait row is `signalled` and
 * the context row holds the outcome — all verified before it released the worker.
 *
 * @param  array<string, mixed>  $closer
 */
function keepsCloserExpectCloserCommitted(array $closer): array
{
    $closed = ['closer' => 'signal', 'name' => 'in-step', 'child' => null];

    expect($closer['outcome'] ?? null)->toBe('closed', json_encode($closer))
        ->and($closer['accepted'])->toBeTrue()
        ->and($closer['waits'])->toBe(['signalled']);

    keepsCloserExpectOutcome($closer['metadata'], $closed, 'context row the closer committed');

    return $closed;
}

/**
 * The worker's session isolation level is the engine default this case relies on:
 * MySQL REPEATABLE READ, Postgres READ COMMITTED.
 */
function keepsCloserExpectDefaultIsolation(string $isolation): void
{
    expect(strtoupper(str_replace('-', ' ', $isolation)))->toBe(DB::connection()->getDriverName() === 'mysql' ? 'REPEATABLE READ' : 'READ COMMITTED');
}

/*
 * R2: the step runs in a worker process that stops once it holds the lease and has made
 * the advance's plain context load; the closer process opens and signals a wait and
 * verifies the commit before releasing it.
 */
test('cross-process: a signal committed after the step loaded its context reaches the step, its running history and the next step (#652)', function (): void {
    keepsCloserFakeAgents();
    $runId = FakeSequentialSwarm::make()->dispatchDurable('keeps-closer-652-task')->runId;
    keepsCloserTrack($runId);
    keepsCloserAdvance($runId, 0);
    $dir = keepsCloserDir();

    [$worker, $closer] = $this->app->make(ConcurrencyManager::class)->driver('process')->run([
        keepsCloserWorker('advanceAfterContextLoaded', [$runId, 1, $dir]),
        keepsCloserWorker('closeAfter', [$runId, 'in-step', true, $dir, 'context-loaded']),
    ]);

    $closed = keepsCloserExpectCloserCommitted($closer);

    // The worker held the lease and had read its context, outside any transaction.
    expect($worker['outcome'] ?? null)->toBe('advanced', json_encode($worker))
        ->and($worker['armed'])->toBeFalse()
        ->and($worker['at_load'])->toBe(['lease' => ['token' => true, 'leased' => true], 'transaction_level' => 0]);

    // The builder (C1): the step's agent read it from its live context before the step
    // recorder wrote anything, and the `running` history the builder published holds it.
    keepsCloserExpectOutcome($worker['observations'][FakeWriter::class]['metadata'] ?? [], $closed, 'intercepted agent');
    keepsCloserExpectOutcome($worker['observations'][FakeWriter::class]['history_metadata'] ?? [], $closed, 'running history');

    $run = app(DurableSwarmManager::class)->find($runId);

    expect($run['status'])->toBe('pending')
        ->and($run['next_step_index'])->toBe(2);

    keepsCloserAdvance($runId, 2);

    expect(app(DurableSwarmManager::class)->find($runId)['status'])->toBe('completed');
    keepsCloserExpectOutcome(keepsCloserSeen(FakeEditor::class)['metadata'], $closed, 'next agent');
    keepsCloserExpectOutcome(keepsCloserRow($runId)['metadata'] ?? [], $closed, 'context row');
    keepsCloserExpectOneClosedWait($runId, $closed);
    expect(keepsCloserOpenWaits($runId))->toBe(0);
});

/**
 * On MySQL's REPEATABLE READ the worker's two ordinary reads come from the snapshot its
 * first read took, before the closer committed; on Postgres' READ COMMITTED the second
 * sees the commit.
 *
 * @param  array<string, mixed>  $snapshot
 */
function keepsCloserExpectSnapshot(?array $snapshot): void
{
    expect($snapshot)->toBe([
        'transaction_level' => 1,
        'lease' => ['token' => true, 'leased' => true],
        'before_close' => false,
        'after_close' => DB::connection()->getDriverName() !== 'mysql',
    ]);
}

/*
 * R4 builder: the builder's transaction reads the context row before the closer commits
 * (on MySQL that fixes its snapshot), then markRunning() and the merge run.
 */
test('cross-process: a signal committed inside the builder\'s snapshot reaches the step and its running history (#652)', function (): void {
    keepsCloserFakeAgents();
    $runId = FakeSequentialSwarm::make()->dispatchDurable('keeps-closer-652-task')->runId;
    keepsCloserTrack($runId);
    keepsCloserAdvance($runId, 0);
    $dir = keepsCloserDir();

    [$worker, $closer] = $this->app->make(ConcurrencyManager::class)->driver('process')->run([
        keepsCloserWorker('advanceWithSnapshotBeforeMarkRunning', [$runId, 1, $dir]),
        keepsCloserWorker('closeAfter', [$runId, 'in-step', true, $dir, 'snapshot-taken']),
    ]);

    keepsCloserExpectDefaultIsolation($worker['isolation'] ?? '');
    $closed = keepsCloserExpectCloserCommitted($closer);

    expect($worker['outcome'] ?? null)->toBe('advanced', json_encode($worker));
    keepsCloserExpectSnapshot($worker['snapshot']);

    // C1: the step's agent read it from its live context before the step recorder wrote
    // anything, and the `running` history the builder published holds it.
    keepsCloserExpectOutcome($worker['observations'][FakeWriter::class]['metadata'] ?? [], $closed, 'intercepted agent');
    keepsCloserExpectOutcome($worker['observations'][FakeWriter::class]['history_metadata'] ?? [], $closed, 'running history');

    keepsCloserAdvance($runId, 2);

    expect(app(DurableSwarmManager::class)->find($runId)['status'])->toBe('completed');
    keepsCloserExpectOutcome(keepsCloserSeen(FakeEditor::class)['metadata'], $closed, 'next agent');
    keepsCloserExpectOutcome(keepsCloserRow($runId)['metadata'] ?? [], $closed, 'context row');
    keepsCloserExpectOneClosedWait($runId, $closed);
});

/*
 * R4 fail / cancel: the recorder settles the run from a context read before the wait
 * closed, under the durable lease the closer does not touch. The wait is open before the
 * terminal transaction's first read, so the history is already tokenless while the
 * durable lease is valid; the terminal transaction then reads the context row before the
 * closer commits (on MySQL that fixes its snapshot), then markFailed() / markCancelled()
 * and the merge run.
 */
test('cross-process: a run failed or cancelled inside a snapshot taken before a signal committed keeps the outcome (#652)', function (string $settle): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable('keeps-closer-652-task')->runId;
    $token = app(DurableRunStore::class)->acquireLease($runId, 0, 300);

    expect($token)->toBeString();

    $stale = keepsCloserRow($runId);
    app(DurableSwarmManager::class)->wait($runId, 'in-step');

    $run = app(DurableSwarmManager::class)->find($runId);
    $history = app(RunHistoryStore::class)->find($runId);

    expect($run['execution_token'])->toBe($token)
        ->and(now('UTC')->lessThan($run['leased_until']))->toBeTrue()
        ->and($history['execution_token'] ?? null)->toBeNull()
        ->and($stale['metadata']['durable_wait_outcomes'] ?? null)->toBeNull();

    $dir = keepsCloserDir();

    [$worker, $closer] = $this->app->make(ConcurrencyManager::class)->driver('process')->run([
        keepsCloserWorker('settleWithSnapshotBeforeTerminalWrite', [$runId, $token, $settle, $stale, $dir]),
        keepsCloserWorker('closeAfter', [$runId, 'in-step', false, $dir, 'snapshot-taken']),
    ]);

    keepsCloserExpectDefaultIsolation($worker['isolation'] ?? '');
    $closed = keepsCloserExpectCloserCommitted($closer);

    expect($worker['outcome'] ?? null)->toBe('settled', json_encode($worker));
    keepsCloserExpectSnapshot($worker['snapshot']);

    $status = $settle === 'fail' ? 'failed' : 'cancelled';

    expect(app(DurableSwarmManager::class)->find($runId)['status'])->toBe($status)
        ->and(app(RunHistoryStore::class)->find($runId)['status'])->toBe($status);

    $row = keepsCloserRow($runId);

    // The terminal context committed: the parent's stale read had no outcome.
    expect($row)->not->toBe([]);
    keepsCloserExpectOutcome($row['metadata'] ?? [], $closed, 'terminal context row');

    if ($settle === 'cancel') {
        keepsCloserExpectOutcome(keepsCloserHistoryMetadata($runId), $closed, 'cancelled history');
    }
})->with(['fail' => 'fail', 'cancel' => 'cancel']);
