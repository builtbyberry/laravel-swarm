<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\StepCloser\StepCloserWorker;
use BuiltByBerry\LaravelSwarm\Tests\Support\StepCloserOutcomes;
use Illuminate\Concurrency\ConcurrencyManager;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;

/**
 * #652 on the real engines: a durable step loads the run's context before it runs and
 * keeps that copy; a wait closer (a signal, a wait timeout, a child's outcome) that
 * commits in between must reach the step, its history, the next step and the run's
 * terminal context.
 *
 * The matrix runs the Feature scenarios (StepCloserOutcomes: G1-G4, G5-hier,
 * G5-parallel, G5-distinct, G8) on MySQL and Postgres in this process: each closer commits
 * on its own from the same hook the Feature suite uses. The cross-process cases run the step (R2,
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

    StepCloserOutcomes::setUp();
    config()->set('queue.default', 'null');
});

afterEach(function (): void {
    foreach (keepsCloserDirs(clear: true) as $dir) {
        (new Filesystem)->deleteDirectory($dir);
    }
});

/*
 * R1 — G1, G3, G4: the closer commits after the advance loaded the step's context and
 * before the builder starts the step.
 */
test('real engine: a wait closed after the step loaded its context reaches the step, its history and the next step (#652)', function (string $topology, string $closer): void {
    StepCloserOutcomes::closedAfterContextLoaded($topology, $closer);
})->with(array_keys(StepCloserOutcomes::topologies()))->with(StepCloserOutcomes::closers());

/*
 * R1 — G2: a declared #[DurableWait] whose outcome arrived after the step loaded its
 * context is not opened a second time at the step's boundary.
 */
test('real engine: a declared wait closed after the step loaded its context is not opened again at its boundary (#652)', function (string $closer): void {
    StepCloserOutcomes::declaredWaitClosedAfterContextLoaded($closer);
})->with(StepCloserOutcomes::waitClosers());

/*
 * G5-hier: a wait closed after the hierarchical fan-out step started and before its
 * branch wait is written; the fan-out and its boundary keep it.
 */
test('real engine: a wait closed just before a hierarchical fan-out is kept by the fan-out and its boundary (#652)', function (string $closer): void {
    StepCloserOutcomes::closedBeforeHierarchicalFanOut($closer);
})->with(StepCloserOutcomes::closers());

/*
 * G5-parallel: a wait closed after the top-level parallel step started and before it
 * fans out.
 */
test('real engine: a wait closed just before a top-level parallel fan-out is kept by the fan-out and its history (#652)', function (string $closer): void {
    StepCloserOutcomes::closedBeforeParallelFanOut($closer);
})->with(StepCloserOutcomes::closers());

/*
 * G5-distinct: the fan-out writes a separate, redacted capture of the step's context;
 * the outcome merged into it is handed back to the step's own context.
 */
test('real engine: a wait closed just before a fan-out that writes a redacted context is kept by its history and boundary (#652)', function (string $topology, string $closer): void {
    StepCloserOutcomes::closedBeforeRedactedFanOut($topology, $closer);
})->with(StepCloserOutcomes::fanOuts())->with(StepCloserOutcomes::closers());

/*
 * G8: a wait closes after the step published its history and before it writes to its
 * context row; the row keeps the outcome, and the checkpoint saves the step's own output
 * beside it.
 */
test('real engine: a step writing its context back keeps a wait closed after its history was recorded (#652)', function (string $closer): void {
    StepCloserOutcomes::closedBetweenRecorderWrites($closer);
})->with(StepCloserOutcomes::closers());

/**
 * The closer process's report: the signal was accepted, the wait row is `signalled` and
 * the context row holds the outcome — all verified before it released the worker.
 *
 * @param  array<string, mixed>  $closer
 */
function keepsCloserExpectCloserCommitted(array $closer): array
{
    $closed = ['closer' => 'signal', 'name' => StepCloserOutcomes::WAIT, 'child' => null];

    expect($closer['outcome'] ?? null)->toBe('closed', json_encode($closer))
        ->and($closer['accepted'])->toBeTrue()
        ->and($closer['waits'])->toBe(['signalled']);

    StepCloserOutcomes::expectOutcome($closer['metadata'], $closed, 'context row the closer committed');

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
    StepCloserOutcomes::fakeAgents();
    $runId = FakeSequentialSwarm::make()->dispatchDurable(StepCloserOutcomes::TASK)->runId;
    StepCloserOutcomes::track($runId);
    StepCloserOutcomes::advance($runId, 0);
    $dir = keepsCloserDir();

    [$worker, $closer] = $this->app->make(ConcurrencyManager::class)->driver('process')->run([
        keepsCloserWorker('advanceAfterContextLoaded', [$runId, 1, $dir]),
        keepsCloserWorker('closeAfter', [$runId, StepCloserOutcomes::WAIT, true, $dir, 'context-loaded']),
    ]);

    $closed = keepsCloserExpectCloserCommitted($closer);

    // The worker held the lease and had read its context, outside any transaction.
    expect($worker['outcome'] ?? null)->toBe('advanced', json_encode($worker))
        ->and($worker['armed'])->toBeFalse()
        ->and($worker['at_load'])->toBe(['lease' => ['token' => true, 'leased' => true], 'transaction_level' => 0]);

    // The builder (C1): the step's agent read it from its live context before the step
    // recorder wrote anything, and the `running` history the builder published holds it.
    StepCloserOutcomes::expectOutcome($worker['observations'][FakeWriter::class]['metadata'] ?? [], $closed, 'intercepted agent');
    StepCloserOutcomes::expectOutcome($worker['observations'][FakeWriter::class]['history_metadata'] ?? [], $closed, 'running history');

    $run = app(DurableSwarmManager::class)->find($runId);

    expect($run['status'])->toBe('pending')
        ->and($run['next_step_index'])->toBe(2);

    StepCloserOutcomes::advance($runId, 2);

    expect(app(DurableSwarmManager::class)->find($runId)['status'])->toBe('completed');
    StepCloserOutcomes::expectOutcome(StepCloserOutcomes::seen(FakeEditor::class)['metadata'], $closed, 'next agent');
    StepCloserOutcomes::expectOutcome(StepCloserOutcomes::row($runId)['metadata'] ?? [], $closed, 'context row');
    StepCloserOutcomes::expectOneClosedWait($runId, $closed);
    expect(StepCloserOutcomes::openWaits($runId))->toBe(0);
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
    StepCloserOutcomes::fakeAgents();
    $runId = FakeSequentialSwarm::make()->dispatchDurable(StepCloserOutcomes::TASK)->runId;
    StepCloserOutcomes::track($runId);
    StepCloserOutcomes::advance($runId, 0);
    $dir = keepsCloserDir();

    [$worker, $closer] = $this->app->make(ConcurrencyManager::class)->driver('process')->run([
        keepsCloserWorker('advanceWithSnapshotBeforeMarkRunning', [$runId, 1, $dir]),
        keepsCloserWorker('closeAfter', [$runId, StepCloserOutcomes::WAIT, true, $dir, 'snapshot-taken']),
    ]);

    keepsCloserExpectDefaultIsolation($worker['isolation'] ?? '');
    $closed = keepsCloserExpectCloserCommitted($closer);

    expect($worker['outcome'] ?? null)->toBe('advanced', json_encode($worker));
    keepsCloserExpectSnapshot($worker['snapshot']);

    // C1: the step's agent read it from its live context before the step recorder wrote
    // anything, and the `running` history the builder published holds it.
    StepCloserOutcomes::expectOutcome($worker['observations'][FakeWriter::class]['metadata'] ?? [], $closed, 'intercepted agent');
    StepCloserOutcomes::expectOutcome($worker['observations'][FakeWriter::class]['history_metadata'] ?? [], $closed, 'running history');

    StepCloserOutcomes::advance($runId, 2);

    expect(app(DurableSwarmManager::class)->find($runId)['status'])->toBe('completed');
    StepCloserOutcomes::expectOutcome(StepCloserOutcomes::seen(FakeEditor::class)['metadata'], $closed, 'next agent');
    StepCloserOutcomes::expectOutcome(StepCloserOutcomes::row($runId)['metadata'] ?? [], $closed, 'context row');
    StepCloserOutcomes::expectOneClosedWait($runId, $closed);
});

/*
 * R4 fail / cancel: the recorder settles the run from a context read before the wait
 * closed, under the durable lease the closer does not touch. The test takes only the
 * durable lease and no step has marked the history running, so the history has no token;
 * the terminal transaction then reads the context row before the
 * closer commits (on MySQL that fixes its snapshot), then markFailed() / markCancelled()
 * and the merge run.
 */
test('cross-process: a run failed or cancelled inside a snapshot taken before a signal committed keeps the outcome (#652)', function (string $settle): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable(StepCloserOutcomes::TASK)->runId;
    $token = app(DurableRunStore::class)->acquireLease($runId, 0, 300);

    expect($token)->toBeString();

    $stale = StepCloserOutcomes::row($runId);
    app(DurableSwarmManager::class)->wait($runId, StepCloserOutcomes::WAIT);

    $run = app(DurableSwarmManager::class)->find($runId);
    $history = app(RunHistoryStore::class)->find($runId);

    expect($run['execution_token'])->toBe($token)
        ->and(now('UTC')->lessThan($run['leased_until']))->toBeTrue()
        ->and($history['execution_token'] ?? null)->toBeNull()
        ->and($stale['metadata']['durable_wait_outcomes'] ?? null)->toBeNull();

    $dir = keepsCloserDir();

    [$worker, $closer] = $this->app->make(ConcurrencyManager::class)->driver('process')->run([
        keepsCloserWorker('settleWithSnapshotBeforeTerminalWrite', [$runId, $token, $settle, $stale, $dir]),
        keepsCloserWorker('closeAfter', [$runId, StepCloserOutcomes::WAIT, false, $dir, 'snapshot-taken']),
    ]);

    keepsCloserExpectDefaultIsolation($worker['isolation'] ?? '');
    $closed = keepsCloserExpectCloserCommitted($closer);

    expect($worker['outcome'] ?? null)->toBe('settled', json_encode($worker));
    keepsCloserExpectSnapshot($worker['snapshot']);

    $status = $settle === 'fail' ? 'failed' : 'cancelled';

    expect(app(DurableSwarmManager::class)->find($runId)['status'])->toBe($status)
        ->and(app(RunHistoryStore::class)->find($runId)['status'])->toBe($status);

    $row = StepCloserOutcomes::row($runId);

    // The terminal context committed: the parent's stale read had no outcome.
    expect($row)->not->toBe([]);
    StepCloserOutcomes::expectOutcome($row['metadata'] ?? [], $closed, 'terminal context row');

    if ($settle === 'cancel') {
        StepCloserOutcomes::expectOutcome(StepCloserOutcomes::historyMetadata($runId), $closed, 'cancelled history');
    }
})->with(['fail' => 'fail', 'cancel' => 'cancel']);

/*
 * The lease fence on the step's context write (SCK-CR3): the write's guarded run-row
 * update holds the run row for the write's transaction. Another process that expires the
 * step's lease and takes the run over while the write is in flight waits for it, and its
 * new owner's context is written after the step's, not erased by it. The stale step
 * then finds the run taken and moves nothing on.
 */
test('cross-process: a run taken over while the step writes its context back keeps the new owner\'s context (#652)', function (): void {
    StepCloserOutcomes::fakeAgents();
    $runId = FakeSequentialSwarm::make()->dispatchDurable(StepCloserOutcomes::TASK)->runId;
    StepCloserOutcomes::advance($runId, 0);
    $dir = keepsCloserDir();

    [$worker, $taker] = $this->app->make(ConcurrencyManager::class)->driver('process')->run([
        keepsCloserWorker('advanceWithTakeoverBeforeContextWrite', [$runId, 1, $dir]),
        keepsCloserWorker('takeOverDuringContextWrite', [$runId, 1, $dir]),
    ]);

    expect($worker['outcome'] ?? null)->toBe('advanced', json_encode($worker))
        ->and($taker['outcome'] ?? null)->toBe('taken over', json_encode($taker))
        ->and($taker['token'])->toBeString()
        ->and($taker['token'])->not->toBe($worker['step_token'] ?? null);

    $run = app(DurableSwarmManager::class)->find($runId);
    $row = StepCloserOutcomes::row($runId);

    // The new owner holds the run, and its context (built from the step's committed
    // write) is the row: the stale step did not write over it, nor move the cursor. It
    // still holds the previous step's output, the input the new owner runs on (#726).
    expect($run['execution_token'])->toBe($taker['token'])
        ->and($run['next_step_index'])->toBe(1)
        ->and($row['data']['owner'] ?? null)->toBe('new-owner-652', 'context row: '.json_encode($row['data'] ?? null))
        ->and($row['data']['last_output'] ?? null)->toBe('researcher-out');

    // Because the takeover waited on the run row the step's write holds.
    expect($worker['taker'])->toBe('blocked by the step', json_encode($worker['taker']));
});
