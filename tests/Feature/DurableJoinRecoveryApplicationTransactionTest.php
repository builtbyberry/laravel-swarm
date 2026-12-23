<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmFailed;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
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
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\Boundary\RecordingLogger;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * #739: the join phases of swarm:recover — putting a stranded queued-hierarchical run back
 * at its boundary, then releasing or failing each waiting join — stop when a failure has
 * ended the application's transaction. Unlike a wait timeout (#670) they take no savepoint:
 * after each step recovery asks the database whether the transaction is still open. If it
 * is not, recovery stops and rethrows the failure: every later write would commit on its
 * own, and the application's DB::transaction() retry has to see it. A failure the
 * transaction survives is logged and skipped as before.
 *
 * The injected failure does what a MySQL deadlock does: the whole transaction is rolled
 * back underneath, and the driver error is a deadlock. Real deadlocks are covered on MySQL
 * in tests/ProcessConcurrency/DurableJoinRecoveryApplicationTransactionTest.php.
 */
const JOIN_TX_DEADLOCK = 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction';

beforeEach(function (): void {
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

    Artisan::call('migrate:fresh', ['--database' => 'testing']);

    FakeResearcher::fake(['research-out']);
    FakeWriter::fake(['writer-out']);
    FakeEditor::fake(['editor-out']);
    // One plan for each queued-hierarchical run a test starts.
    FakeHierarchicalCoordinator::fake(array_fill(0, 2, [
        'start_at' => 'parallel_node',
        'nodes' => [
            'parallel_node' => ['type' => 'parallel', 'branches' => ['writer_node', 'editor_node'], 'next' => 'finish_node'],
            'writer_node' => ['type' => 'worker', 'agent' => FakeWriter::class, 'prompt' => 'writer-branch'],
            'editor_node' => ['type' => 'worker', 'agent' => FakeEditor::class, 'prompt' => 'editor-branch'],
            'finish_node' => ['type' => 'finish', 'output_from' => 'editor_node'],
        ],
    ]));
});

afterEach(function (): void {
    // A scenario can leave Laravel's transaction counter above a transaction the database
    // already ended; a new connection starts clean.
    DB::purge();
});

/** Every branch terminal, written straight to the table so nothing dispatches the join. */
function joinTxSettleBranches(string $runId, bool $oneFailed = false): void
{
    DB::table('swarm_durable_branches')->where('run_id', $runId)->update([
        'status' => 'completed', 'output' => 'branch-out', 'usage' => json_encode([]), 'duration_ms' => 1,
        'finished_at' => now('UTC'), 'execution_token' => null, 'leased_until' => null,
    ]);

    if ($oneFailed) {
        $id = DB::table('swarm_durable_branches')->where('run_id', $runId)->min('id');
        DB::table('swarm_durable_branches')->where('id', $id)->update(['status' => 'failed', 'output' => null]);
    }
}

/** A run at its join: its branches are all done and it waits only for recovery. */
function joinTxParallelRun(int $ageMinutes, bool $oneFailed = false): string
{
    $manager = app(DurableSwarmManager::class);
    $runId = FakeParallelSwarm::make()->dispatchDurable('join-tx-task')->runId;
    (new AdvanceDurableSwarm($runId, 0))->handle($manager);
    joinTxSettleBranches($runId, $oneFailed);
    DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['updated_at' => now('UTC')->subMinutes($ageMinutes)]);
    expect($manager->find($runId)['status'])->toBe('waiting');

    return $runId;
}

/** A queued-hierarchical run a pre-upgrade wait closer left `pending` at its boundary (#615). */
function joinTxStrandedRun(int $ageMinutes, string $runId = 'join-tx-stranded'): string
{
    $manager = app(DurableSwarmManager::class);
    (new InvokeSwarm(FakeHierarchicalFullSwarm::class, RunContext::from('join-tx-task', $runId)->toQueuePayload()))->handle(app(SwarmRunner::class));
    $manager->wait($runId, 'approval', 'needs approval');
    expect($manager->signal($runId, 'approval', ['ok' => true])->accepted)->toBeTrue();
    joinTxSettleBranches($runId);
    DB::table('swarm_durable_runs')->where('run_id', $runId)->update([
        'status' => 'pending', 'wait_reason' => null, 'waiting_since' => null, 'wait_timeout_at' => null,
        'updated_at' => now('UTC')->subMinutes($ageMinutes),
    ]);
    DB::table('swarm_run_histories')->where('run_id', $runId)->update(['status' => 'pending']);

    return $runId;
}

/**
 * The run the fault hits, a second join the sweep reaches after it, and a run whose
 * timed-out wait a later phase closes.
 *
 * @return array{store: FaultingDurableRunStore, logger: RecordingLogger, events: ArrayObject<int, string>, hit: string, later: string, timed: string, outboxFrom: int}
 */
function joinTxScenario(string $shape): array
{
    $logger = new RecordingLogger;
    app()->instance(LoggerInterface::class, $logger);
    $store = app(FaultingDurableRunStore::class);
    app()->instance(DurableRunStore::class, $store);

    $hit = $shape === 'stranded' ? joinTxStrandedRun(30) : joinTxParallelRun(30, oneFailed: $shape === 'failing');
    $later = joinTxParallelRun(20);
    $manager = app(DurableSwarmManager::class);
    $timed = FakeSequentialSwarm::make()->dispatchDurable('join-tx-timed-task')->runId;
    $manager->wait($timed, 'approval', 'Waiting for #739', 3600);
    DB::table('swarm_durable_waits')->where('run_id', $timed)->update(['timeout_at' => now('UTC')->subMinute()]);
    DB::table('swarm_durable_runs')->where('run_id', $timed)->update(['wait_timeout_at' => now('UTC')->subMinute()]);

    $events = new ArrayObject;
    Event::listen(SwarmFailed::class, static function (SwarmFailed $event) use ($events): void {
        $events[] = $event->runId;
    });
    $store->faultFor = $hit;

    return [
        'store' => $store, 'logger' => $logger, 'events' => $events, 'hit' => $hit, 'later' => $later, 'timed' => $timed,
        'outboxFrom' => (int) DB::table('swarm_durable_outbox')->max('id'),
    ];
}

/**
 * What the sweep has done to the three runs: each status, the dispatches written for the
 * two joins, recovery's bookkeeping, the wait, and the SwarmFailed events sent.
 *
 * @param  array<string, mixed>  $scenario
 * @return array<string, mixed>
 */
function joinTxState(array $scenario): array
{
    $status = static fn (string $runId): string => (string) DB::table('swarm_durable_runs')->where('run_id', $runId)->value('status');
    $dispatches = static fn (string $runId): array => DB::table('swarm_durable_outbox')->where('run_id', $runId)->where('id', '>', $scenario['outboxFrom'])->orderBy('id')->pluck('dispatch_type')->all();

    return [
        'hit' => $status($scenario['hit']),
        'hit_dispatches' => $dispatches($scenario['hit']),
        'hit_recoveries' => (int) DB::table('swarm_durable_runs')->where('run_id', $scenario['hit'])->value('recovery_count'),
        'later' => $status($scenario['later']),
        'later_dispatches' => $dispatches($scenario['later']),
        'wait' => DB::table('swarm_durable_waits')->where('run_id', $scenario['timed'])->value('status'),
        'failed_events' => array_map(static fn (string $runId): string => $runId === $scenario['hit'] ? 'hit' : $runId, $scenario['events']->getArrayCopy()),
    ];
}

/** Ends the transaction underneath, then fails with $deadlock. */
function joinTxEndWith(PDOException $deadlock): Closure
{
    return static function () use ($deadlock): never {
        DB::connection()->getPdo()->rollBack();

        throw $deadlock;
    };
}

/**
 * Recovery inside the application's own DB::transaction(..., 2), which retries a deadlock.
 *
 * @param  array<string, mixed>  $scenario
 * @return array{attempts: int, escaped: list<Throwable>, outer: ?Throwable, after_first: array<string, mixed>}
 */
function joinTxRecoverWithRetry(array $scenario): array
{
    $attempts = 0;
    $escaped = [];
    $outer = null;
    $afterFirst = [];

    try {
        DB::transaction(static function () use ($scenario, &$attempts, &$escaped, &$afterFirst): void {
            $attempts++;

            try {
                app(DurableSwarmManager::class)->recover();
            } catch (Throwable $e) {
                $escaped[] = $e;

                throw $e;
            } finally {
                if ($attempts === 1) {
                    $afterFirst = joinTxState($scenario);
                }
            }
        }, 2);
    } catch (Throwable $e) {
        $outer = $e;
    }

    return ['attempts' => $attempts, 'escaped' => $escaped, 'outer' => $outer, 'after_first' => $afterFirst];
}

dataset('join recovery steps', [
    'selecting the stranded runs' => ['stranded', 'select'],
    'putting a stranded run back' => ['stranded', 'restore'],
    'reading the run just put back' => ['stranded', 'find-restored'],
    'reading what the join owes' => ['join', 'read'],
    'releasing the join' => ['join', 'release'],
    'recording a release' => ['join', 'mark'],
    'failing the parent' => ['failing', 'fail'],
    'recording a failed parent' => ['failing', 'mark'],
    'reading a failed parent' => ['failing', 'find-marked'],
]);

test('a join step that loses the application transaction stops recovery, and the application retry recovers everything once (#739)', function (string $shape, string $step): void {
    $scenario = joinTxScenario($shape);
    $before = joinTxState($scenario);
    $scenario['store']->faultAt = $step;
    $deadlock = new PDOException(JOIN_TX_DEADLOCK);
    $scenario['store']->fault = joinTxEndWith($deadlock);

    $result = joinTxRecoverWithRetry($scenario);
    $escaped = $result['escaped'][0] ?? null;
    $dump = json_encode(['result' => $result['after_first'], 'after' => joinTxState($scenario), 'attempts' => $result['attempts'], 'outer' => $result['outer']?->getMessage(), 'log' => $scenario['logger']->entries]);
    // The event of a failure that was written and then lost with the transaction has left.
    $sentEarly = $shape === 'failing' && $step !== 'fail' ? ['hit'] : [];
    $stops = $scenario['logger']->containing('do not commit that transaction');

    expect($scenario['store']->fault)->toBeNull($dump)
        // The failure itself, or Laravel's DeadlockException around it from a nested transaction.
        ->and($result['escaped'])->toHaveCount(1, $dump)
        ->and($escaped instanceof DeadlockException ? $escaped->getPrevious() : $escaped)->toBe($deadlock)
        ->and($escaped instanceof DeadlockException)->toBe(in_array($step, ['restore', 'release'], true), $dump)
        ->and($result['attempts'])->toBe(2, $dump)
        ->and($result['outer'])->toBeNull($dump)
        // The sweep stopped at once: nothing was written outside the lost transaction.
        ->and($result['after_first'])->toBe(array_merge($before, ['failed_events' => $sentEarly]), $dump)
        ->and($stops)->toHaveCount(1, $dump)
        ->and($stops[0]['level'])->toBe('warning')
        ->and($stops[0]['context']['message'])->toContain(JOIN_TX_DEADLOCK)
        ->and($stops[0]['context']['exception'])->toBe($escaped::class)
        ->and($scenario['logger']->containing('retried on the next sweep'))->toBe([], $dump)
        ->and($scenario['logger']->containing('could not record the recovery'))->toBe([], $dump)
        // The retry released each join once, with one dispatch each, or failed the parent.
        ->and(joinTxState($scenario))->toBe([
            'hit' => $shape === 'failing' ? 'failed' : 'pending',
            'hit_dispatches' => match ($shape) {
                'failing' => [],
                'stranded' => ['queued_resume'],
                default => ['step'],
            },
            'hit_recoveries' => $shape === 'failing' ? 0 : 1,
            'later' => 'pending',
            'later_dispatches' => ['step'],
            'wait' => 'timed_out',
            'failed_events' => $shape === 'failing' ? [...$sentEarly, 'hit'] : [],
        ], $dump);
})->with('join recovery steps');

test('a join step that fails while the application transaction survives is logged and skipped, and what it finished is kept (#739)', function (string $shape, string $step, bool $inTransaction): void {
    $scenario = joinTxScenario($shape);
    $scenario['store']->faultAt = $step;
    $scenario['store']->fault = static function (): never {
        throw new RuntimeException('survivable failure');
    };

    $recover = static fn (): array => app(DurableSwarmManager::class)->recover();
    $inTransaction ? DB::transaction($recover) : $recover();

    $after = joinTxState($scenario);
    $log = json_encode($scenario['logger']->entries);

    expect($scenario['store']->fault)->toBeNull($log)
        ->and($scenario['logger']->containing('do not commit that transaction'))->toBe([], $log)
        ->and(array_values(array_filter($scenario['logger']->entries, fn (array $entry): bool => ($entry['context']['message'] ?? null) === 'survivable failure')))->toHaveCount(1, $log)
        ->and($after)->toBe([
            'hit' => match ($step) {
                'restore', 'select', 'fail' => 'pending',
                'find-restored', 'read', 'release' => 'waiting',
                default => $shape === 'failing' ? 'failed' : 'pending',
            },
            // Released with its dispatch: a lost bookkeeping write takes neither back.
            'hit_dispatches' => $shape === 'join' && $step === 'mark' ? ['step'] : [],
            'hit_recoveries' => $shape === 'join' && $step === 'mark' ? 1 : 0,
            'later' => 'pending',
            'later_dispatches' => ['step'],
            'wait' => 'timed_out',
            'failed_events' => $shape === 'failing' && $step !== 'fail' ? ['hit'] : [],
        ], $log);
})->with('join recovery steps')->with(['in an application transaction' => true, 'outside one' => false]);

test('a SwarmFailed listener that throws keeps the failed run, so the next sweep sends no second event (#739)', function (): void {
    $scenario = joinTxScenario('failing');
    Event::listen(SwarmFailed::class, static function (): never {
        throw new RuntimeException('listener failed');
    });

    DB::transaction(static fn (): array => app(DurableSwarmManager::class)->recover());
    app(DurableSwarmManager::class)->recover();

    expect(joinTxState($scenario))->toBe([
        'hit' => 'failed', 'hit_dispatches' => [], 'hit_recoveries' => 0, 'later' => 'pending', 'later_dispatches' => ['step'], 'wait' => 'timed_out', 'failed_events' => ['hit'],
    ]);
});

test('a failure announced before a later join loses the transaction is announced once more by the retry, as the next sweep did before (#739)', function (): void {
    $scenario = joinTxScenario('failing');
    $scenario['store']->faultAt = 'release';
    $scenario['store']->faultFor = $scenario['later'];
    $scenario['store']->fault = joinTxEndWith(new PDOException(JOIN_TX_DEADLOCK));

    $result = joinTxRecoverWithRetry($scenario);
    $done = [
        'hit' => 'failed', 'hit_dispatches' => [], 'hit_recoveries' => 0, 'later' => 'pending', 'later_dispatches' => ['step'], 'wait' => 'timed_out', 'failed_events' => ['hit', 'hit'],
    ];

    expect($result['escaped'])->toHaveCount(1)
        ->and($result['attempts'])->toBe(2)
        ->and($result['after_first']['hit'])->toBe('waiting')
        ->and($result['after_first']['failed_events'])->toBe(['hit'])
        ->and(joinTxState($scenario))->toBe($done);

    app(DurableSwarmManager::class)->recover();

    expect(joinTxState($scenario))->toBe($done);
});

/** A logger on the application's connection that loses the transaction in one warning, unnoticed. */
function joinTxLoseWhileLogging(string $message): void
{
    app()->instance(LoggerInterface::class, new class($message) extends AbstractLogger
    {
        public function __construct(private ?string $loseAt) {}

        public function log($level, string|Stringable $message, array $context = []): void
        {
            if ($this->loseAt !== null && str_contains((string) $message, $this->loseAt)) {
                $this->loseAt = null;
                DB::connection()->getPdo()->rollBack();
            }
        }
    });
    app()->forgetInstance(DurableSwarmManager::class);
}

/** Recovery inside the application's transaction, and the package's own exception that must stop it. */
function joinTxExpectStoppedByHiddenLoss(): void
{
    $escaped = null;
    DB::beginTransaction();

    try {
        app(DurableSwarmManager::class)->recover();
    } catch (Throwable $e) {
        $escaped = $e;
    }

    expect($escaped)->toBeInstanceOf(SwarmException::class)
        ->and($escaped->getMessage())->toContain('did not reach recovery');
}

test('a lost transaction that something hid from the settle phase stops recovery before the next join (#739)', function (string $hiddenBy): void {
    $scenario = joinTxScenario('failing');

    if ($hiddenBy === 'listener') {
        // It catches the error its own query failed with, as listeners do.
        Event::listen(SwarmFailed::class, static function (): void {
            try {
                joinTxEndWith(new PDOException(JOIN_TX_DEADLOCK))();
            } catch (PDOException) {
            }
        });
    } else {
        $scenario['store']->faultAt = 'read';
        $scenario['store']->fault = static fn () => throw new RuntimeException('survivable failure');
        joinTxLoseWhileLogging('skipping a durable waiting join');
    }

    joinTxExpectStoppedByHiddenLoss();

    expect(joinTxState($scenario)['later'])->toBe('waiting')
        ->and(joinTxState($scenario)['later_dispatches'])->toBe([]);
})->with(['by a listener' => 'listener', 'by the logger of a skipped join' => 'logger']);

test('a lost transaction hidden while a stranded run is put back or skipped stops recovery before the next one (#739)', function (string $message, bool $skipped): void {
    $scenario = joinTxScenario('stranded');
    $second = joinTxStrandedRun(20, 'join-tx-stranded-second');
    joinTxLoseWhileLogging($message);

    if ($skipped) {
        $scenario['store']->faultAt = 'restore';
        $scenario['store']->fault = static fn () => throw new RuntimeException('survivable failure');
    }

    joinTxExpectStoppedByHiddenLoss();

    expect(DB::table('swarm_durable_runs')->where('run_id', $second)->value('status'))->toBe('pending')
        ->and(joinTxState($scenario)['later'])->toBe('waiting');
})->with([
    'put back' => ['back at its parallel boundary', false],
    'skipped' => ['skipping a queued-hierarchical run', true],
]);

test('a lost transaction hidden while no stranded run is found stops recovery before the joins (#739)', function (): void {
    $scenario = joinTxScenario('join');
    $before = joinTxState($scenario);
    $scenario['store']->faultAt = 'select';
    $scenario['store']->fault = static fn (): bool => DB::connection()->getPdo()->rollBack();

    joinTxExpectStoppedByHiddenLoss();

    expect(joinTxState($scenario))->toBe($before);
});

test('a lost transaction hidden while no waiting join is found stops recovery before the next phase (#739)', function (): void {
    $scenario = joinTxScenario('join');
    DB::table('swarm_durable_runs')->whereIn('run_id', [$scenario['hit'], $scenario['later']])->update(['updated_at' => now('UTC')]);
    $before = joinTxState($scenario);
    $scenario['store']->faultAt = 'select-waiting';
    $scenario['store']->fault = static fn (): bool => DB::connection()->getPdo()->rollBack();

    joinTxExpectStoppedByHiddenLoss();

    expect(joinTxState($scenario))->toBe($before);
});

test('a lost transaction hidden while the last stranded run is put back stops recovery before the waiting joins are selected (#739)', function (): void {
    $scenario = joinTxScenario('stranded');
    joinTxLoseWhileLogging('back at its parallel boundary');
    $scenario['store']->faultAt = 'select-waiting';
    $scenario['store']->fault = static fn (): null => null;

    joinTxExpectStoppedByHiddenLoss();

    // Still set, so that select was never reached.
    expect($scenario['store']->fault)->not->toBeNull();
});

test('a write cursor the application left open does not hide a lost transaction from recovery (#739)', function (): void {
    $scenario = joinTxScenario('join');
    $before = joinTxState($scenario);
    $deadlock = new PDOException(JOIN_TX_DEADLOCK);
    $scenario['store']->faultAt = 'read';
    $scenario['store']->fault = joinTxEndWith($deadlock);
    DB::statement('create table join_tx_app (id integer primary key)');
    DB::beginTransaction();
    // Unread, so SQLite refuses a savepoint while recovery runs.
    $cursor = DB::connection()->getPdo()->query('insert into join_tx_app values (1), (2) returning id');
    $cursor->fetch();
    expect(fn () => DB::connection()->getPdo()->exec('savepoint join_tx_probe'))->toThrow(PDOException::class, 'SQL statements in progress');
    $escaped = null;

    try {
        app(DurableSwarmManager::class)->recover();
    } catch (Throwable $e) {
        $escaped = $e;
    }

    expect($escaped)->toBe($deadlock)
        ->and(joinTxState($scenario))->toBe($before);
});

test('a sweep with nothing to recover does not hide that the application transaction was already lost: its commit still fails (#739)', function (): void {
    DB::statement('create table join_tx_app (id integer primary key)');
    DB::table('join_tx_app')->insert(['id' => 1]);
    DB::beginTransaction();
    DB::table('join_tx_app')->insert(['id' => 2]);

    try {
        DB::connection()->getPdo()->exec('insert or rollback into join_tx_app values (1)');
    } catch (PDOException) {
    }

    app(DurableSwarmManager::class)->recover();

    expect(fn () => DB::commit())->toThrow(PDOException::class, 'no active transaction')
        ->and(DB::table('join_tx_app')->pluck('id')->all())->toBe([1]);
});

test('recovery leaves savepoints the application made during the sweep usable (#739)', function (): void {
    $scenario = joinTxScenario('failing');
    Event::listen(SwarmFailed::class, static function (): void {
        DB::connection()->getPdo()->exec('savepoint join_tx_app');
    });

    DB::transaction(static function (): void {
        app(DurableSwarmManager::class)->recover();
        DB::connection()->getPdo()->exec('rollback to savepoint join_tx_app');
    });

    // What came before the savepoint is kept, what came after it is undone.
    expect(joinTxState($scenario))->toMatchArray(['hit' => 'failed', 'later' => 'waiting', 'later_dispatches' => []]);
});

test('a step that rolls the live transaction back past recovery is logged and skipped (#739)', function (): void {
    $scenario = joinTxScenario('join');
    $scenario['store']->faultAt = 'read';
    $scenario['store']->fault = static function (): never {
        DB::connection()->getPdo()->exec('rollback to savepoint join_tx_older');

        throw new RuntimeException('survivable failure');
    };

    DB::transaction(static function (): void {
        DB::connection()->getPdo()->exec('savepoint join_tx_older');
        app(DurableSwarmManager::class)->recover();
    });

    expect(joinTxState($scenario))->toMatchArray(['hit' => 'waiting', 'later' => 'pending', 'later_dispatches' => ['step']])
        ->and($scenario['logger']->containing('skipping a durable waiting join'))->toHaveCount(1)
        ->and($scenario['logger']->containing('do not commit that transaction'))->toBe([]);
});
