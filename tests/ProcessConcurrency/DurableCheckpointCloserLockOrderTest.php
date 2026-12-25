<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\BoundaryStaticHierarchicalChainSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\DurableWaitAttributeSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeHierarchicalFullSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeStaticHierarchicalChainSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\OrdinaryBoundaryHierarchicalSwarm;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\CheckpointCloser\CheckpointCloserWorker;
use BuiltByBerry\LaravelSwarm\Tests\Support\InStepWaitRetryScenarios;
use BuiltByBerry\LaravelSwarm\Tests\Support\StepCloserOutcomes;
use Illuminate\Concurrency\ConcurrencyManager;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A durable step's checkpoint takes the run row first, as every wait closer (a signal, a
 * wait timeout, a child's outcome) does, so the two cannot deadlock on the run and history
 * rows (#655, release finding FCC-CHECKPOINT-CLOSER-INVERSION). The checkpoint used to
 * write the history row first and the run row last; a closer takes the run row, then the
 * context and history rows it publishes to.
 *
 * Two workers run through the process concurrency driver. The checkpoint worker runs the
 * real step job; before its checkpoint transaction begins, a wait is opened on the run,
 * and the checkpoint then pauses inside its transaction at the entry of its cursor write until
 * LockBarrier reads, from the engine's own lock-wait view, that the closer is blocked on a
 * lock the checkpoint holds. Both workers count their outermost transactions and keep
 * their logged warnings, so a deadlock victim is seen even when the checkpoint's
 * transaction retry, the step advancer or the recovery sweep consumes its exception.
 *
 * Every worker closure is built by a free function, so it serializes cleanly to the child
 * process, which runs it against bare testbench.
 */
// Tagged `skip-locked-real-db` so the CI lane (`test:process-concurrency:ci`) excludes it
// under `--fail-on-skipped`: it requires a shared MySQL/Postgres connection.
pest()->group('process-concurrency', 'skip-locked-real-db');

function checkpointCloserDir(): string
{
    $dir = sys_get_temp_dir().'/laravel-swarm-checkpoint-closer-'.bin2hex(random_bytes(6));
    mkdir($dir, 0777, true);
    checkpointCloserDirs($dir);

    return $dir;
}

/**
 * @return array<int, string>
 */
function checkpointCloserDirs(?string $add = null, bool $clear = false): array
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

function checkpointCloserCheckpoint(string $runId, string $closer, ?string $childRunId, string $dir): Closure
{
    return static fn (): array => CheckpointCloserWorker::checkpoint($runId, 0, $closer, $childRunId, $dir);
}

function checkpointCloserCloser(string $runId, string $closer, ?string $childRunId, string $dir): Closure
{
    return static fn (): array => CheckpointCloserWorker::close($runId, $closer, $childRunId, $dir);
}

/**
 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
 */
function checkpointCloserRace(string $runId, string $closer, ?string $childRunId = null): array
{
    $dir = checkpointCloserDir();

    return app(ConcurrencyManager::class)->driver('process')->run([
        checkpointCloserCheckpoint($runId, $closer, $childRunId, $dir),
        checkpointCloserCloser($runId, $closer, $childRunId, $dir),
    ]);
}

function checkpointDuringOpen(string $runId, string $dir): Closure
{
    return static fn (): array => CheckpointCloserWorker::checkpointDuringOpen($runId, 0, $dir);
}

function openDuringCheckpoint(string $runId, string $dir): Closure
{
    return static fn (): bool => CheckpointCloserWorker::openDuringCheckpoint($runId, $dir);
}

/**
 * The checkpoint committed on its first and only attempt, after the closer was observed
 * blocked on the run row it took first; the closer then finished; and neither side's
 * transaction was rolled back or logged a failure. With $closerMayRetry the closer may
 * have been rolled back once, and then committed on its next attempt (#662).
 *
 * @param  array<string, mixed>  $checkpoint
 * @param  array<string, mixed>  $closer
 */
function checkpointCloserAssertNoVictim(string $runId, string $closerKind, array $checkpoint, array $closer, bool $closerMayRetry = false): void
{
    $report = json_encode(['checkpoint' => $checkpoint, 'closer' => $closer]);

    expect($checkpoint['outcome'])->toBe('returned', $report)
        ->and($checkpoint['write_failures'])->toBe([], $report)
        ->and($checkpoint['transactions']['began'])->toBe(1, $report)
        ->and($checkpoint['transactions']['committed'])->toBe(1, $report)
        ->and($checkpoint['transactions']['rolled_back'])->toBe(0, $report)
        ->and($checkpoint['transactions']['warnings'])->toBe([], $report)
        ->and($checkpoint['contended'])->toBeTrue($report)
        ->and(str_contains((string) $checkpoint['waiting_on'], 'swarm_durable_runs'))->toBeTrue($report)
        ->and($closer['outcome'])->toBe('returned', $report)
        ->and($closer['result'])->toBe(checkpointCloserClosedAs($closerKind, signal: true), $report)
        ->and($closer['transactions']['rolled_back'])->toBeLessThanOrEqual($closerMayRetry ? 1 : 0, $report)
        ->and($closer['transactions']['committed'])->toBeGreaterThanOrEqual(1, $report)
        ->and($closer['transactions']['began'])->toBe($closer['transactions']['rolled_back'] + $closer['transactions']['committed'], $report)
        ->and($closer['transactions']['warnings'])->toBe([], $report)
        ->and(DB::table('swarm_durable_runs')->where('run_id', $runId)->value('next_step_index'))->toBe(1, $report);
}

/**
 * What the closer reports: a signal's acceptance, or the status the sweep left the wait in.
 */
function checkpointCloserClosedAs(string $closer, bool $signal = false): bool|string
{
    return match ($closer) {
        'signal' => $signal ? true : 'signalled',
        'timeout' => 'timed_out',
        default => 'child_completed',
    };
}

/**
 * @return array{context: array<string, mixed>, history: array<string, mixed>}
 */
function checkpointCloserMetadata(string $runId): array
{
    return [
        'context' => app(ContextStore::class)->find($runId)['metadata'] ?? [],
        'history' => app(RunHistoryStore::class)->find($runId)['metadata'] ?? [],
    ];
}

/**
 * The wait is closed, and its outcome is in both the context and the history metadata: the
 * checkpoint committed first, and the closer published after it.
 */
function checkpointCloserAssertPublished(string $runId, string $closer, ?string $childRunId): void
{
    expect(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', CheckpointCloserWorker::waitName($closer, $childRunId))->value('status'))
        ->toBe(checkpointCloserClosedAs($closer));

    foreach (checkpointCloserMetadata($runId) as $where => $metadata) {
        match ($closer) {
            'signal' => expect($metadata['durable_wait_outcomes'][CheckpointCloserWorker::WAIT]['status'] ?? null)->toBe('signalled', "{$where}: wait outcome")
                ->and($metadata['durable_signals'][CheckpointCloserWorker::WAIT]['payload'] ?? null)->toBe(CheckpointCloserWorker::PAYLOAD, "{$where}: signal"),
            'timeout' => expect($metadata['durable_wait_outcomes'][CheckpointCloserWorker::WAIT]['status'] ?? null)->toBe('timed_out', "{$where}: wait outcome"),
            default => expect($metadata['durable_child_runs'][$childRunId]['status'] ?? null)->toBe('completed', "{$where}: child outcome"),
        };
    }
}

afterEach(function (): void {
    foreach (checkpointCloserDirs(clear: true) as $dir) {
        (new Filesystem)->deleteDirectory($dir);
    }
});

beforeEach(function (): void {
    if (in_array(DB::connection()->getDriverName(), ['sqlite', 'sqlsrv'], true)) {
        $this->markTestSkipped(
            'The checkpoint/closer lock-order test requires a shared database engine reachable from '
            .'child processes (mysql/pgsql). Current driver: '.DB::connection()->getDriverName().'.'
        );
    }

    config()->set('swarm.persistence.driver', 'database');
    config()->set('queue.connections.durable-test', ['driver' => 'null']);
    config()->set('swarm.durable.queue.connection', 'durable-test');
    config()->set('swarm.durable.queue.name', 'swarm-durable');
    config()->set('queue.default', 'null');

    foreach ([ContextStore::class, ArtifactRepository::class, RunHistoryStore::class, DurableRunStore::class, SwarmRunner::class, DurableSwarmManager::class] as $abstract) {
        app()->forgetInstance($abstract);
    }
});

dataset('checkpoint-closer-topologies', [
    'sequential' => [static fn (): string => FakeSequentialSwarm::make()->dispatchDurable('sequential-durable-task')->runId],
    'generated hierarchical (coordinator step)' => [static fn (): string => FakeHierarchicalFullSwarm::make()->dispatchDurable('hierarchical-durable-task')->runId],
    'static hierarchical (first node)' => [static fn (): string => FakeStaticHierarchicalChainSwarm::make()->dispatchDurable('static-hierarchical-durable-task')->runId],
]);

test('a wait closer arriving while a step checkpoints waits on the run row: no deadlock, and its outcome is published', function (Closure $dispatch, string $closer): void {
    $runId = $dispatch();
    $childRunId = $closer === 'child' ? (string) Str::ulid() : null;

    [$checkpoint, $closerReport] = checkpointCloserRace($runId, $closer, $childRunId);

    checkpointCloserAssertNoVictim($runId, $closer, $checkpoint, $closerReport);
    checkpointCloserAssertPublished($runId, $closer, $childRunId);

    // The checkpoint left the run waiting on the open wait, so the closer dispatches the
    // next step and the checkpoint does not (#658). A timeout's closer is the sweep, which
    // pushes the step directly and writes no entry.
    expect(DB::table('swarm_durable_runs')->where('run_id', $runId)->value('status'))->toBe('pending')
        ->and(InStepWaitRetryScenarios::stepEntries($runId, 1))->toBe($closer === 'timeout' ? 0 : 1);
})->with('checkpoint-closer-topologies')->with(StepCloserOutcomes::closers());

test('a step checkpointing while another process opens a wait does not go past it (#638)', function (Closure $dispatch, bool $counted): void {
    $runId = $dispatch();
    if (! $counted) {
        DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['open_wait_count' => null]);
    }
    $dir = checkpointCloserDir();

    [$run, $checkpointBlocked] = app(ConcurrencyManager::class)->driver('process')->run([
        checkpointDuringOpen($runId, $dir),
        openDuringCheckpoint($runId, $dir),
    ]);

    expect($run)->toBe(['status' => 'waiting', 'next_step_index' => 1])
        ->and($checkpointBlocked)->toBeTrue('the checkpoint waits for the opener to publish')
        ->and(InStepWaitRetryScenarios::stepEntries($runId, 1))->toBe(0);
})->with('checkpoint-closer-topologies')->with(['waits counted' => true, 'waits not counted' => false]);

dataset('boundary-checkpoint-topologies', [
    'sequential' => [static fn (): string => DurableWaitAttributeSwarm::make()->dispatchDurable('sequential-boundary-task')->runId],
    'generated hierarchical (coordinator step)' => [static fn (): string => OrdinaryBoundaryHierarchicalSwarm::make()->dispatchDurable('hierarchical-boundary-task')->runId],
    'static hierarchical (first node)' => [static fn (): string => BoundaryStaticHierarchicalChainSwarm::make()->dispatchDurable('static-hierarchical-boundary-task')->runId],
]);

// The checkpoint inserts the boundary's wait while it holds the run row and the closer is
// blocked on that row. On MySQL the insert needs the index gap the closer's wait update
// locked, so the engine rolls the closer back; its own retry must then close the wait.
// Postgres has no such lock, so there neither side is ever rolled back.
test('a checkpoint entering a declared wait boundary while a closer of another wait is blocked on the run row: both finish (#662)', function (Closure $dispatch, string $closer): void {
    $runId = $dispatch();
    $childRunId = $closer === 'child' ? (string) Str::ulid() : null;

    [$checkpoint, $closerReport] = checkpointCloserRace($runId, $closer, $childRunId);

    checkpointCloserAssertNoVictim($runId, $closer, $checkpoint, $closerReport, closerMayRetry: DB::connection()->getDriverName() !== 'pgsql');
    checkpointCloserAssertPublished($runId, $closer, $childRunId);

    // The boundary's own wait is open, so the run stays waiting and no step entry is written.
    expect(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'approval_received')->pluck('status')->all())->toBe(['waiting'])
        ->and(DB::table('swarm_durable_runs')->where('run_id', $runId)->value('status'))->toBe('waiting')
        ->and((int) DB::table('swarm_durable_runs')->where('run_id', $runId)->value('open_wait_count'))->toBe(1)
        ->and(InStepWaitRetryScenarios::stepEntries($runId, 1))->toBe(0);
})->with('boundary-checkpoint-topologies')->with(StepCloserOutcomes::closers());
