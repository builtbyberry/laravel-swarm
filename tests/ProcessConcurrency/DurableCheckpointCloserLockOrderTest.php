<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeHierarchicalFullSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeStaticHierarchicalChainSwarm;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\CheckpointCloser\CheckpointCloserWorker;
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
 * real step job; before its checkpoint transaction begins, a wait is opened on the run
 * through the store, so the step still holds its history lease
 * (CheckpointCloserWorker::openWaitKeepingHistoryLease() says when that is the case), and
 * the checkpoint then pauses inside its transaction at the entry of its cursor write until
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

function checkpointCloserCloser(string $runId, string $closer, string $dir): Closure
{
    return static fn (): array => CheckpointCloserWorker::close($runId, $closer, $dir);
}

/**
 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
 */
function checkpointCloserRace(string $runId, string $closer, ?string $childRunId = null): array
{
    $dir = checkpointCloserDir();

    return app(ConcurrencyManager::class)->driver('process')->run([
        checkpointCloserCheckpoint($runId, $closer, $childRunId, $dir),
        checkpointCloserCloser($runId, $closer, $dir),
    ]);
}

/**
 * The checkpoint committed on its first and only attempt, after the closer was observed
 * blocked on the run row it took first; the closer then finished; and neither side's
 * transaction was rolled back or logged a failure.
 *
 * @param  array<string, mixed>  $checkpoint
 * @param  array<string, mixed>  $closer
 */
function checkpointCloserAssertNoVictim(string $runId, array $checkpoint, array $closer): void
{
    $report = json_encode(['checkpoint' => $checkpoint, 'closer' => $closer]);

    expect($checkpoint['outcome'])->toBe('returned', $report)
        ->and($checkpoint['write_failures'])->toBe([], $report)
        ->and($checkpoint['transactions']['began'])->toBe(1, $report)
        ->and($checkpoint['transactions']['committed'])->toBe(1, $report)
        ->and($checkpoint['transactions']['rolled_back'])->toBe(0, $report)
        ->and($checkpoint['transactions']['warnings'])->toBe([], $report)
        ->and($checkpoint['contended'])->toBeTrue($report)
        ->and((string) $checkpoint['waiting_on'])->toContain('swarm_durable_runs')
        ->and($closer['outcome'])->toBe('returned', $report)
        ->and($closer['result'])->toBeTrue($report)
        ->and($closer['transactions']['rolled_back'])->toBe(0, $report)
        ->and($closer['transactions']['warnings'])->toBe([], $report)
        ->and(DB::table('swarm_durable_runs')->where('run_id', $runId)->value('next_step_index'))->toBe(1, $report);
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

function checkpointCloserAssertWaitOutcome(string $runId, string $status): void
{
    expect(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', CheckpointCloserWorker::WAIT)->value('status'))->toBe($status);

    foreach (checkpointCloserMetadata($runId) as $where => $metadata) {
        expect($metadata['durable_wait_outcomes'][CheckpointCloserWorker::WAIT]['status'] ?? null)->toBe($status, "{$where}: wait outcome");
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

test('sequential: a signal closing a wait while the step checkpoints waits on the run row: no deadlock, and the signal is published', function (): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable('sequential-durable-task')->runId;

    [$checkpoint, $closer] = checkpointCloserRace($runId, 'signal');

    checkpointCloserAssertNoVictim($runId, $checkpoint, $closer);
    checkpointCloserAssertWaitOutcome($runId, 'signalled');

    foreach (checkpointCloserMetadata($runId) as $where => $metadata) {
        expect($metadata['durable_signals'][CheckpointCloserWorker::WAIT]['payload'] ?? null)->toBe(CheckpointCloserWorker::PAYLOAD, "{$where}: signal");
    }
});

test('sequential: a wait timing out while the step checkpoints waits on the run row: no deadlock, and the timeout is published', function (): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable('sequential-durable-task')->runId;

    [$checkpoint, $closer] = checkpointCloserRace($runId, 'timeout');

    checkpointCloserAssertNoVictim($runId, $checkpoint, $closer);
    checkpointCloserAssertWaitOutcome($runId, 'timed_out');
});

test('sequential: a child outcome closing a wait while the step checkpoints waits on the run row: no deadlock, and the child is published', function (): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable('sequential-durable-task')->runId;
    $childRunId = (string) Str::ulid();

    [$checkpoint, $closer] = checkpointCloserRace($runId, 'child', $childRunId);

    checkpointCloserAssertNoVictim($runId, $checkpoint, $closer);
    expect(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'child:'.$childRunId)->value('status'))->toBe('child_completed');

    foreach (checkpointCloserMetadata($runId) as $where => $metadata) {
        expect($metadata['durable_child_runs'][$childRunId]['status'] ?? null)->toBe('completed', "{$where}: child outcome");
    }
});

test('generated hierarchical: a signal closing a wait while the coordinator step checkpoints waits on the run row: no deadlock, and the signal is published', function (): void {
    $runId = FakeHierarchicalFullSwarm::make()->dispatchDurable('hierarchical-durable-task')->runId;

    [$checkpoint, $closer] = checkpointCloserRace($runId, 'signal');

    checkpointCloserAssertNoVictim($runId, $checkpoint, $closer);
    checkpointCloserAssertWaitOutcome($runId, 'signalled');
});

test('static hierarchical: a signal closing a wait while the first node checkpoints waits on the run row: no deadlock, and the signal is published', function (): void {
    $runId = FakeStaticHierarchicalChainSwarm::make()->dispatchDurable('static-hierarchical-durable-task')->runId;

    [$checkpoint, $closer] = checkpointCloserRace($runId, 'signal');

    checkpointCloserAssertNoVictim($runId, $checkpoint, $closer);
    checkpointCloserAssertWaitOutcome($runId, 'signalled');
});
