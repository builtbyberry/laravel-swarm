<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\InvokeSwarm;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\QueuedHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence\FaultingDurableRunStore;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeHierarchicalFullSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeParallelSwarm;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\Boundary\JoinRecoveryBoundaryWorker;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\Boundary\RecordingLogger;
use Illuminate\Concurrency\ConcurrencyManager;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;

/**
 * #739 on a real engine: a recovery join step that MySQL picks as a deadlock victim inside
 * an application transaction escapes recover(), and the application's retry then does the
 * work once; a statement error the transaction outlives is handled as it was before. The injected-failure cases for every step are in
 * tests/Feature/DurableJoinRecoveryApplicationTransactionTest.php.
 */
// Tagged `skip-locked-real-db`: it requires a shared MySQL/Postgres connection.
pest()->group('process-concurrency', 'skip-locked-real-db');

beforeEach(function (): void {
    if (in_array(DB::connection()->getDriverName(), ['sqlite', 'sqlsrv'], true)) {
        $this->markTestSkipped('The join recovery transaction test requires a shared database engine (mysql/pgsql).');
    }

    config()->set('swarm.persistence.driver', 'database');
    config()->set('queue.connections.durable-test', ['driver' => 'null']);
    config()->set('swarm.durable.queue.connection', 'durable-test');
    config()->set('swarm.durable.queue.name', 'swarm-durable');
    config()->set('queue.default', 'null');
    config()->set('swarm.queue.hierarchical_parallel.coordination', 'multi_worker');
    config()->set('swarm.durable.parallel.failure_policy', 'fail_run');

    foreach ([ContextStore::class, ArtifactRepository::class, RunHistoryStore::class, DurableRunStore::class, SwarmRunner::class, QueuedHierarchicalCoordinator::class, DurableSwarmManager::class] as $abstract) {
        app()->forgetInstance($abstract);
    }

    FakeResearcher::fake(['research-out']);
    FakeHierarchicalCoordinator::fake([[
        'start_at' => 'parallel_node',
        'nodes' => [
            'parallel_node' => ['type' => 'parallel', 'branches' => ['writer_node', 'editor_node'], 'next' => 'finish_node'],
            'writer_node' => ['type' => 'worker', 'agent' => FakeWriter::class, 'prompt' => 'writer-branch'],
            'editor_node' => ['type' => 'worker', 'agent' => FakeEditor::class, 'prompt' => 'editor-branch'],
            'finish_node' => ['type' => 'finish', 'output_from' => 'editor_node'],
        ],
    ]]);

    $this->appTable = 'join_recovery_app_'.bin2hex(random_bytes(4));
    Schema::create($this->appTable, static function (Blueprint $table): void {
        $table->id();
        $table->integer('n');
    });
    DB::table($this->appTable)->insert(['n' => 0]);
});

afterEach(function (): void {
    if (isset($this->appTable)) {
        Schema::dropIfExists($this->appTable);
    }
});

/** A run only recovery can move on: stranded, ready to join, or owing a failure. */
function joinBoundaryRun(string $shape): string
{
    $manager = app(DurableSwarmManager::class);

    if ($shape === 'stranded') {
        $runId = 'join-boundary-'.Str::uuid();
        (new InvokeSwarm(FakeHierarchicalFullSwarm::class, RunContext::from('join-boundary-task', $runId)->toQueuePayload()))->handle(app(SwarmRunner::class));
        $manager->wait($runId, 'approval', 'needs approval');
        expect($manager->signal($runId, 'approval', ['ok' => true])->accepted)->toBeTrue();
    } else {
        $runId = FakeParallelSwarm::make()->dispatchDurable('join-boundary-task')->runId;
        (new AdvanceDurableSwarm($runId, 0))->handle($manager);
    }

    DB::table('swarm_durable_branches')->where('run_id', $runId)->update([
        'status' => 'completed', 'output' => 'branch-out', 'usage' => json_encode([]), 'duration_ms' => 1,
        'finished_at' => now('UTC'), 'execution_token' => null, 'leased_until' => null,
    ]);

    if ($shape === 'failing') {
        DB::table('swarm_durable_branches')->where('id', DB::table('swarm_durable_branches')->where('run_id', $runId)->min('id'))
            ->update(['status' => 'failed', 'output' => null]);
    }

    if ($shape === 'stranded') {
        DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['status' => 'pending', 'wait_reason' => null, 'waiting_since' => null, 'wait_timeout_at' => null]);
        DB::table('swarm_run_histories')->where('run_id', $runId)->update(['status' => 'pending']);
    }

    DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['updated_at' => now('UTC')->subMinutes(10)]);

    return $runId;
}

function joinBoundarySweeper(string $runId, string $appTable, int $outboxFrom, string $dir): Closure
{
    return static fn (): array => JoinRecoveryBoundaryWorker::sweep($runId, $appTable, $outboxFrom, $dir);
}

function joinBoundaryHolder(string $runId, string $lockTable, string $appTable, string $dir): Closure
{
    return static fn (): array => JoinRecoveryBoundaryWorker::hold($runId, $lockTable, $appTable, $dir);
}

// MySQL only, and registered only there: Postgres keeps a transaction through a deadlock,
// and a runtime skip would fail the real-database lanes, which run with --fail-on-skipped.
if (getenv('DB_CONNECTION') === 'mysql') {
    test('real engine: a join recovery step that deadlocks inside an application transaction escapes, and the application retry does it once (#739)', function (string $shape, string $lockTable): void {
        $runId = joinBoundaryRun($shape);
        $outboxFrom = (int) DB::table('swarm_durable_outbox')->max('id');
        $dir = sys_get_temp_dir().'/laravel-swarm-join-deadlock-'.bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        $untouched = ['app' => 0, 'run' => $shape === 'stranded' ? 'pending' : 'waiting', 'history' => DB::table('swarm_run_histories')->where('run_id', $runId)->value('status'), 'dispatches' => []];

        try {
            [$sweep, $holder] = $this->app->make(ConcurrencyManager::class)->driver('process')->run([
                joinBoundarySweeper($runId, $this->appTable, $outboxFrom, $dir),
                joinBoundaryHolder($runId, $lockTable, $this->appTable, $dir),
            ]);
        } finally {
            (new Filesystem)->deleteDirectory($dir);
        }

        $dump = json_encode(['sweep' => $sweep, 'holder' => $holder]);

        // The cycle formed, and InnoDB rolled the sweeper back.
        expect($holder['blocked'])->toBeTrue($dump)
            ->and($holder['waiting_on'])->toBe($lockTable, $dump)
            ->and($holder['updated'])->toBeTrue($dump);

        // Attempt 1: the deadlock escaped recover(); the retry returned.
        expect($sweep['attempts'])->toBe(2, $dump)
            ->and($sweep['outer'])->toBeNull($dump)
            ->and($sweep['results'][0][0]['class'] ?? null)->toBeIn([DeadlockException::class, QueryException::class], $dump)
            ->and(collect($sweep['results'][0])->contains(fn (array $link): bool => $link['sqlstate'] === '40001' && (int) $link['driver_code'] === 1213))->toBeTrue($dump)
            ->and($sweep['results'][1])->toBe('returned', $dump)
            ->and($sweep['stops'])->toBe([$runId], $dump)
            ->and($sweep['skipped'])->toBe(0, $dump)
            // Nothing of attempt 1 had been committed when the retry began.
            ->and($sweep['before_retry'])->toBe($untouched, $dump);

        $done = [
            'app' => 1002,
            'run' => $shape === 'failing' ? 'failed' : 'pending',
            'history' => match ($shape) {
                'failing' => 'failed',
                'stranded' => 'waiting',
                default => 'running',
            },
            'dispatches' => match ($shape) {
                'failing' => [],
                'stranded' => ['queued_resume'],
                default => ['step'],
            },
        ];

        expect($sweep['after_commit'])->toBe($done, $dump)
            ->and($sweep['after_next_recovery'])->toBe($done, $dump)
            ->and($sweep['failed_events_at_commit'])->toBe($shape === 'failing' ? 1 : 0, $dump)
            ->and($sweep['failed_events'])->toBe($shape === 'failing' ? 1 : 0, $dump);
    })->with([
        'putting a stranded run back' => ['stranded', 'swarm_run_histories'],
        'releasing a join' => ['join', 'swarm_durable_runs'],
        'failing a parent' => ['failing', 'swarm_durable_runs'],
    ]);
}

test('real engine: a statement error the application transaction outlives does not stop recovery, and is handled as before (#739)', function (string $step): void {
    $logger = new RecordingLogger;
    app()->instance(LoggerInterface::class, $logger);
    $store = app(FaultingDurableRunStore::class);
    app()->instance(DurableRunStore::class, $store);
    $runId = joinBoundaryRun('join');
    $outboxFrom = (int) DB::table('swarm_durable_outbox')->max('id');
    $store->faultFor = $runId;
    $store->faultAt = $step;
    $store->fault = static fn (): array => DB::select('select * from join_recovery_missing_table');
    $escaped = null;

    try {
        DB::transaction(function () use ($runId): void {
            DB::table($this->appTable)->where('id', 1)->update(['n' => 7]);
            app(DurableSwarmManager::class)->recover(runId: $runId);
        });
    } catch (QueryException $e) {
        $escaped = $e;
    }

    $log = json_encode($logger->entries);
    // The release is Laravel's own nested transaction, so its savepoint undoes the error. The
    // bookkeeping after it has none: Postgres then refuses every statement until the
    // application rolls back, which its DB::transaction() does when recovery's next query fails.
    $aborted = $step === 'mark' && DB::connection()->getDriverName() === 'pgsql';

    expect($store->fault)->toBeNull()
        ->and($logger->containing($step === 'mark' ? 'could not record the recovery' : 'skipping a durable waiting join'))->toHaveCount(1, $log)
        ->and($logger->containing('do not commit that transaction'))->toBe([], $log)
        ->and($escaped?->getCode())->toBe($aborted ? '25P02' : null)
        ->and((int) DB::table($this->appTable)->where('id', 1)->value('n'))->toBe($aborted ? 0 : 7)
        ->and(DB::table('swarm_durable_runs')->where('run_id', $runId)->value('status'))->toBe($step === 'mark' && ! $aborted ? 'pending' : 'waiting')
        ->and(DB::table('swarm_durable_outbox')->where('run_id', $runId)->where('id', '>', $outboxFrom)->count())->toBe($step === 'mark' && ! $aborted ? 1 : 0);
})->with(['releasing a join' => 'release', 'recording a release' => 'mark']);

// Postgres only, and registered only there, for the reason given above.
if (getenv('DB_CONNECTION') === 'pgsql') {
    test('real engine: recovery leaves no savepoint open in the application transaction, so it can still export its snapshot (#739)', function (): void {
        DB::beginTransaction();

        try {
            app(DurableSwarmManager::class)->recover(runId: 'join-recovery-no-such-run');

            expect(DB::selectOne('select pg_export_snapshot() as snapshot')->snapshot)->toBeString();
        } finally {
            DB::rollBack();
        }
    });
}
