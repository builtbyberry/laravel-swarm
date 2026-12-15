<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseContextStore;
use BuiltByBerry\LaravelSwarm\Persistence\SwarmPersistenceCipher;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\Boundary\RecordingLogger;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

/**
 * #666: a wait timeout and a child outcome delivered inside an application transaction
 * take their own savepoint, as a signal's acceptance does. When that savepoint cannot be
 * rolled back — after a real deadlock MySQL has already rolled the whole transaction
 * back — the closer reports it, naming the run and the wait, so the application knows
 * not to commit, and its usual failure handling still runs.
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
 * underneath and then fails with a deadlock.
 */
function closerRollbackFailureBind(string $runId): RecordingLogger
{
    $logger = new RecordingLogger;
    app()->instance(LoggerInterface::class, $logger);

    app()->instance(ContextStore::class, new class($runId, DB::connection(), config(), app(SwarmPersistenceCipher::class)) extends DatabaseContextStore
    {
        public function __construct(private string $failFor, mixed ...$arguments)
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
            if ($runId === $this->failFor && $this->connection->transactionLevel() > 1) {
                $this->connection->getPdo()->rollBack();

                throw new PDOException(CLOSER_ROLLBACK_FAILURE_DEADLOCK);
            }
        }
    });

    app()->forgetInstance(DurableSwarmManager::class);

    return $logger;
}

test('a wait timeout whose savepoint cannot be rolled back reports it, and recovery still skips the wait', function (): void {
    $manager = app(DurableSwarmManager::class);
    $runId = FakeSequentialSwarm::make()->dispatchDurable('timeout-rollback-failure-task')->runId;
    $manager->wait($runId, 'approval', 'Waiting for #666', 3600);
    $past = now('UTC')->subMinute();
    DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'approval')->update(['timeout_at' => $past]);
    DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['wait_timeout_at' => $past]);

    $logger = closerRollbackFailureBind($runId);

    DB::beginTransaction();
    // Recovery catches a failed timeout and goes on: nothing escapes.
    app(DurableSwarmManager::class)->recover(runId: $runId);

    $dump = json_encode($logger->entries);
    $reported = $logger->containing('could not roll a failed durable wait timeout back to its savepoint');
    $skipped = $logger->containing('skipping a timed-out durable wait during recovery');

    expect($reported)->toHaveCount(1, $dump)
        ->and($reported[0]['level'])->toBe('warning')
        ->and($reported[0]['context']['run_id'])->toBe($runId)
        ->and($reported[0]['context']['wait_name'])->toBe('approval')
        // The savepoint's own rollback failed: the transaction was already gone.
        ->and($reported[0]['context']['exception'])->toBe(PDOException::class)
        // The original failure is what recovery logs and skips.
        ->and($skipped)->toHaveCount(1, $dump)
        ->and($skipped[0]['context']['run_id'])->toBe($runId)
        ->and($skipped[0]['context']['wait_name'])->toBe('approval')
        ->and($skipped[0]['context']['exception'])->toBe(DeadlockException::class)
        ->and($skipped[0]['context']['message'])->toBe(CLOSER_ROLLBACK_FAILURE_DEADLOCK);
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
