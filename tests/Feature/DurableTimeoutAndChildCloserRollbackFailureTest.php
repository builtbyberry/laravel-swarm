<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmWaitTimedOut;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseContextStore;
use BuiltByBerry\LaravelSwarm\Persistence\SwarmPersistenceCipher;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\Boundary\RecordingLogger;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Psr\Log\LoggerInterface;

/**
 * #666: a wait timeout and a child outcome delivered inside an application transaction
 * take their own savepoint, as a signal's acceptance does. When that savepoint cannot be
 * rolled back — after a real deadlock MySQL has already rolled the whole transaction
 * back — the closer reports it, naming the run and the wait, so the application knows
 * not to commit. #670: recovery then stops and rethrows the failure, so no later wait is
 * closed outside the transaction and the application's own retry can run.
 *
 * The context write here does what a MySQL deadlock does: the whole transaction is rolled
 * back underneath and the driver error is a deadlock, so Laravel takes its concurrency
 * path (its own savepoint rollback fails and is swallowed; DeadlockException is thrown)
 * and the closer's savepoint no longer exists. The real lock-wait timeout, whose
 * savepoint does roll back, is covered on MySQL and Postgres in
 * tests/ProcessConcurrency/DurableCloserApplicationBoundaryTest.php.
 */
beforeEach(function (): void {
    config()->set('swarm.persistence.driver', 'database');
    config()->set('queue.connections.durable-test', ['driver' => 'null']);
    config()->set('swarm.durable.queue.connection', 'durable-test');
    config()->set('swarm.durable.queue.name', 'swarm-durable');

    foreach ([ContextStore::class, ArtifactRepository::class, RunHistoryStore::class, DurableRunStore::class, SwarmRunner::class, DurableSwarmManager::class] as $abstract) {
        app()->forgetInstance($abstract);
    }

    Artisan::call('migrate:fresh', ['--database' => 'testing']);
});

afterEach(function (): void {
    // The scenario leaves Laravel's transaction counter above a transaction the database
    // already ended; a new connection starts clean.
    DB::purge();
});

const CLOSER_ROLLBACK_FAILURE_DEADLOCK = 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction';

/**
 * Binds, before anything resolves the manager (its collaborators capture both), a
 * recording logger and a context store whose write for $runId ends the whole transaction
 * underneath and then fails with a deadlock — or, given $failure, throws that instead
 * and leaves the transaction alone. With $once only the first such write fails.
 */
function closerRollbackFailureBind(string $runId, bool $once = false, ?Throwable $failure = null): RecordingLogger
{
    $logger = new RecordingLogger;
    app()->instance(LoggerInterface::class, $logger);

    app()->instance(ContextStore::class, new class($runId, $once, $failure, DB::connection(), config(), app(SwarmPersistenceCipher::class)) extends DatabaseContextStore
    {
        private bool $failed = false;

        public function __construct(private string $failFor, private bool $once, private ?Throwable $failure, mixed ...$arguments)
        {
            parent::__construct(...$arguments);
        }

        public function put(RunContext $context, int $ttlSeconds): void
        {
            $this->failIfClosing($context->runId);

            parent::put($context, $ttlSeconds);
        }

        public function putMetadataIfUnchanged(string $runId, array $metadata, int $ttlSeconds, string $expectedMetadata): int
        {
            // A wait closer writes the context's metadata alone (#733).
            $this->failIfClosing($runId);

            return parent::putMetadataIfUnchanged($runId, $metadata, $ttlSeconds, $expectedMetadata);
        }

        private function failIfClosing(string $runId): void
        {
            if ($runId !== $this->failFor || $this->connection->transactionLevel() <= 1 || ($this->once && $this->failed)) {
                return;
            }

            $this->failed = true;

            if ($this->failure !== null) {
                throw $this->failure;
            }

            $this->connection->getPdo()->rollBack();

            throw new PDOException(CLOSER_ROLLBACK_FAILURE_DEADLOCK);
        }
    });

    app()->forgetInstance(DurableSwarmManager::class);

    return $logger;
}

/**
 * A run with two timed-out waits: 'approval' is due first, so recovery closes it first.
 * Each SwarmWaitTimedOut for the run is recorded for closerRollbackFailureWaits().
 */
function closerRollbackFailureTwoWaits(string $task): string
{
    $announced = new ArrayObject;
    app()->instance('closer-rollback-failure.announced', $announced);

    $manager = app(DurableSwarmManager::class);
    $runId = FakeSequentialSwarm::make()->dispatchDurable($task)->runId;
    $manager->wait($runId, 'approval', 'Waiting for #666', 3600);
    $manager->wait($runId, 'review', 'Waiting for #670', 3600);
    DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'approval')->update(['timeout_at' => now('UTC')->subMinutes(2)]);
    DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'review')->update(['timeout_at' => now('UTC')->subMinute()]);
    DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['wait_timeout_at' => now('UTC')->subMinutes(2)]);
    Event::listen(SwarmWaitTimedOut::class, static function (SwarmWaitTimedOut $event) use ($announced, $runId): void {
        if ($event->runId === $runId) {
            $announced[] = $event->waitName;
        }
    });

    return $runId;
}

/**
 * The wait timeouts announced, and the state of each wait and its published outcome.
 *
 * @return array<string, mixed>
 */
function closerRollbackFailureWaits(string $runId): array
{
    $metadata = json_decode((string) DB::table('swarm_contexts')->where('run_id', $runId)->value('metadata'), true);
    $outcomes = is_array($metadata['durable_wait_outcomes'] ?? null) ? $metadata['durable_wait_outcomes'] : [];

    return [
        'approval' => DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'approval')->value('status'),
        'review' => DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'review')->value('status'),
        'outcomes' => array_keys($outcomes),
        'announced' => app('closer-rollback-failure.announced')->getArrayCopy(),
    ];
}

test('a wait timeout whose savepoint cannot be rolled back stops recovery and rethrows the failure (#670)', function (): void {
    $runId = closerRollbackFailureTwoWaits('timeout-rollback-failure-task');
    $logger = closerRollbackFailureBind($runId, once: true);
    $escaped = null;

    DB::beginTransaction();

    try {
        app(DurableSwarmManager::class)->recover(runId: $runId);
    } catch (Throwable $e) {
        $escaped = $e;
    }

    $dump = json_encode($logger->entries);
    $reported = $logger->containing('could not roll a failed durable wait timeout back to its savepoint');

    // The original deadlock reaches the caller, as Laravel raised it: its DB::transaction
    // retry can run.
    expect($escaped)->toBeInstanceOf(DeadlockException::class)
        ->and($escaped?->getMessage())->toBe(CLOSER_ROLLBACK_FAILURE_DEADLOCK)
        ->and($escaped?->getPrevious())->toBeInstanceOf(PDOException::class)
        // The savepoint's own rollback failure is still reported, naming the run and wait.
        ->and($reported)->toHaveCount(1, $dump)
        ->and($reported[0]['level'])->toBe('warning')
        ->and($reported[0]['context']['run_id'])->toBe($runId)
        ->and($reported[0]['context']['wait_name'])->toBe('approval')
        ->and($reported[0]['context']['exception'])->toBe(PDOException::class)
        // It also names the error the close failed with, which the retry may swallow.
        ->and($reported[0]['context']['cause_exception'])->toBe(DeadlockException::class)
        ->and($reported[0]['context']['cause_message'])->toBe(CLOSER_ROLLBACK_FAILURE_DEADLOCK)
        // Not skipped and carried on from.
        ->and($logger->containing('skipping a timed-out durable wait during recovery'))->toBe([], $dump)
        // The sweep stopped: the later wait was not closed on the session the deadlock left
        // without a transaction, its outcome was not published and it was not announced.
        ->and(closerRollbackFailureWaits($runId))->toBe([
            'approval' => 'waiting',
            'review' => 'waiting',
            'outcomes' => [],
            'announced' => [],
        ], $dump);
});

test('any closer failure whose savepoint cannot be rolled back is rethrown as it was raised, not only a deadlock (#670)', function (): void {
    $runId = closerRollbackFailureTwoWaits('timeout-rollback-failure-any-task');
    $failure = new RuntimeException('closer failed for #670');
    $logger = closerRollbackFailureBind($runId, once: true, failure: $failure);

    // The application's transaction stays open, but its own rollback to an older savepoint,
    // made while Laravel rolls the closer's nested transaction back, takes the closer's
    // savepoint with it: that savepoint can no longer be rolled back.
    DB::beginTransaction();
    DB::getPdo()->exec('SAVEPOINT app_before_recover');
    $rolledBackToApp = false;
    Event::listen(TransactionRolledBack::class, function () use (&$rolledBackToApp): void {
        if (! $rolledBackToApp) {
            $rolledBackToApp = true;
            DB::getPdo()->exec('ROLLBACK TO SAVEPOINT app_before_recover');
        }
    });
    $escaped = null;

    try {
        app(DurableSwarmManager::class)->recover(runId: $runId);
    } catch (Throwable $e) {
        $escaped = $e;
    }

    $dump = json_encode($logger->entries);
    $reported = $logger->containing('could not roll a failed durable wait timeout back to its savepoint');

    expect($rolledBackToApp)->toBeTrue()
        ->and($escaped)->toBe($failure)
        ->and($reported)->toHaveCount(1, $dump)
        ->and($reported[0]['context']['wait_name'])->toBe('approval')
        ->and($reported[0]['context']['cause_exception'])->toBe(RuntimeException::class)
        ->and($logger->containing('skipping a timed-out durable wait during recovery'))->toBe([], $dump)
        ->and(closerRollbackFailureWaits($runId))->toBe([
            'approval' => 'waiting',
            'review' => 'waiting',
            'outcomes' => [],
            'announced' => [],
        ], $dump);

    DB::rollBack();
});

test('a wait timeout that fails while its savepoint still rolls back is skipped, and recovery goes on to the next wait (#670)', function (): void {
    $runId = closerRollbackFailureTwoWaits('timeout-rollback-failure-skip-task');
    // A deadlock the database survives, as on Postgres: the transaction is not ended
    // underneath, so the closer's savepoint rolls back.
    $logger = closerRollbackFailureBind($runId, once: true, failure: new PDOException(CLOSER_ROLLBACK_FAILURE_DEADLOCK));
    $escaped = null;

    DB::beginTransaction();

    try {
        app(DurableSwarmManager::class)->recover(runId: $runId);
    } catch (Throwable $e) {
        $escaped = $e;
    }

    $dump = json_encode($logger->entries);
    $skipped = $logger->containing('skipping a timed-out durable wait during recovery');

    expect($escaped)->toBeNull()
        ->and($skipped)->toHaveCount(1, $dump)
        ->and($skipped[0]['context']['run_id'])->toBe($runId)
        ->and($skipped[0]['context']['wait_name'])->toBe('approval')
        ->and($skipped[0]['context']['exception'])->toBe(DeadlockException::class)
        ->and($logger->containing('back to its savepoint'))->toBe([], $dump)
        // The failed close was undone and left for the next sweep; the sweep went on and
        // closed the later wait.
        ->and(closerRollbackFailureWaits($runId))->toBe([
            'approval' => 'waiting',
            'review' => 'timed_out',
            'outcomes' => ['review'],
            'announced' => ['review'],
        ], $dump);

    DB::rollBack();
});

test('a child outcome whose savepoint cannot be rolled back reports it, and the failure still reaches the caller', function (): void {
    $manager = app(DurableSwarmManager::class);
    $runId = FakeSequentialSwarm::make()->dispatchDurable('child-rollback-failure-task')->runId;
    $childRunId = $manager->dispatchChildSwarm($runId, FakeSequentialSwarm::class, 'child-task-666')->childRunId;

    // A child that finished but whose outcome never reached its parent, as a worker that
    // died in between leaves it: recovery delivers it.
    expect(app(DurableRunStore::class)->updateChildRun($childRunId, 'completed', 'child-output'))->toBeTrue()
        ->and(array_column(app(DurableRunStore::class)->parentsWaitingOnTerminalChildren(runId: $runId), 'run_id'))->toBe([$runId]);

    $logger = closerRollbackFailureBind($runId);
    $escaped = null;

    DB::beginTransaction();

    try {
        app(DurableSwarmManager::class)->recover(runId: $runId);
    } catch (Throwable $e) {
        $escaped = $e;
    }

    $reported = $logger->containing('could not roll a failed durable child outcome delivery back to its savepoint');

    // As before #666, a failed delivery escapes recover() — the original deadlock, not
    // the savepoint's rollback failure; only the report is new.
    expect($escaped)->toBeInstanceOf(DeadlockException::class)
        ->and($escaped?->getMessage())->toBe(CLOSER_ROLLBACK_FAILURE_DEADLOCK)
        ->and($escaped?->getPrevious())->toBeInstanceOf(PDOException::class)
        ->and($reported)->toHaveCount(1, json_encode($logger->entries))
        ->and($reported[0]['level'])->toBe('warning')
        ->and($reported[0]['context']['parent_run_id'])->toBe($runId)
        ->and($reported[0]['context']['child_run_id'])->toBe($childRunId)
        ->and($reported[0]['context']['wait_name'])->toBe('child:'.$childRunId)
        ->and($reported[0]['context']['exception'])->toBe(PDOException::class);
});
