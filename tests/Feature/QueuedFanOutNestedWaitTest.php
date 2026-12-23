<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Exceptions\LostDurableLeaseException;
use BuiltByBerry\LaravelSwarm\Exceptions\LostSwarmLeaseException;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableRunContext;
use BuiltByBerry\LaravelSwarm\Runners\Durable\QueuedFanOutScope;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence\LeaseLosingDurableRunStore;
use BuiltByBerry\LaravelSwarm\Tests\Support\QueuedFanOutWaitScenarios as Scenarios;
use Illuminate\Support\Facades\DB;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * #740 on sqlite. The database cases run on MySQL and Postgres too, in
 * ProcessConcurrency/QueuedFanOutNestedWaitRealDbTest.
 */
beforeEach(function (): void {
    $this->logger = new class extends AbstractLogger
    {
        /** @var list<array{level: mixed, message: string, context: array<string, mixed>}> */
        public array $swarm = [];

        /**
         * @param  array<string, mixed>  $context
         */
        public function log($level, string|Stringable $message, array $context = []): void
        {
            if (str_starts_with((string) $message, 'laravel-swarm: a queued ')) {
                $this->swarm[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        }
    };
    app()->instance(LoggerInterface::class, $this->logger);
    Scenarios::setUp();
});

afterEach(function (): void {
    Scenarios::tearDown();
});

test('what is nested in a queued fan-out is saved with it and reaches the end of the run (#740)', function (string $what, int $pass): void {
    Scenarios::assertKeptWithTheFanOut($what, $pass);

    expect($this->logger->swarm)->toBe([]);
})->with(Scenarios::nested());

test('a wait or child is refused before the first parallel group is saved, and nothing is written (#740)', function (): void {
    Scenarios::assertRefusedBeforeTheFirstFanOut();
});

test('a stray resume does not overwrite a signal accepted outside a fan-out (#740)', function (): void {
    Scenarios::assertStrayResumeDoesNotOverwriteAnAcceptedSignal();
});

test('a wait opened before the run completes still releases its lease (#740)', function (): void {
    Scenarios::assertCompletionWindowStillReleasesTheLease();
});

test('a queued hierarchical run keeps its lease only while its own fan-out runs and it is waiting (#740)', function (string $status, bool $keeps): void {
    $scope = new QueuedFanOutScope;
    $runs = app()->makeWith(DurableRunContext::class, ['fanOuts' => $scope]);
    $run = ['run_id' => 'run-740', 'coordination_profile' => 'queue_hierarchical_parallel', 'status' => $status];

    expect($runs->waitPublishLease($run))->toBeNull()
        ->and($scope->during('run-740', fn (): ?int => $runs->waitPublishLease($run)))->toBe($keeps ? DatabaseRunHistoryStore::KEEP_STEP_LEASE : null)
        ->and($scope->during('another-run', fn (): ?int => $runs->waitPublishLease($run)))->toBeNull()
        ->and($runs->waitPublishLease($run))->toBeNull();
})->with([
    'waiting' => ['waiting', true],
    'pending' => ['pending', false],
    'paused' => ['paused', false],
    'completed' => ['completed', false],
]);

test('a fan-out that fails is logged once, rethrown, and leaves no mark behind (#740)', function (): void {
    $scope = Scenarios::observeScope();
    $runId = Scenarios::plan();
    $marked = null;
    Scenarios::insideFanOut($runId, function () use ($runId, $scope, &$marked): void {
        $marked = $scope->contains($runId);

        throw new DomainException('fan-out broke');
    });

    expect(fn () => Scenarios::invoke($runId))->toThrow(DomainException::class, 'fan-out broke');

    expect($marked)->toBeTrue()
        ->and($scope->contains($runId))->toBeFalse()
        ->and(DB::table('swarm_durable_branches')->where('run_id', $runId)->exists())->toBeFalse()
        ->and($this->logger->swarm)->toHaveCount(1)
        ->and($this->logger->swarm[0]['level'])->toBe('warning')
        ->and($this->logger->swarm[0]['message'])->toContain('was rolled back')
        ->and($this->logger->swarm[0]['context'])->toMatchArray(['run_id' => $runId, 'exception' => DomainException::class]);
});

test('an error after the fan-out was saved is not logged as a rollback, and its callback runs unmarked (#740)', function (): void {
    $scope = Scenarios::observeScope();
    $runId = Scenarios::plan();
    $marked = null;
    Scenarios::insideFanOut($runId, function () use ($runId, $scope, &$marked): void {
        DB::afterCommit(function () use ($runId, $scope, &$marked): void {
            $marked = $scope->contains($runId);

            throw new DomainException('callback broke');
        });
    });

    // The saved fan-out released the lease, so the worker cannot fail the run with this
    // error: it stops, as before, and the second line names the error it dropped.
    Scenarios::invoke($runId);

    expect($marked)->toBeFalse()
        ->and(DB::table('swarm_durable_branches')->where('run_id', $runId)->count())->toBe(2)
        ->and($this->logger->swarm)->toHaveCount(2)
        ->and($this->logger->swarm[0]['message'])->toContain('may have been saved')->not->toContain('rolled back')
        ->and($this->logger->swarm[1]['message'])->toContain('lost the execution lease')
        ->and($this->logger->swarm[1]['context']['failure'])->toBe(DomainException::class);
});

test('a worker that lost its lease stops and says so once (#740)', function (string $where, string $lost, ?string $failure = null): void {
    $calls = 0;
    $runId = null;
    $worker = static function () use ($where, &$calls, &$runId): string {
        $calls++;

        if ($where === 'recording a failure') {
            Scenarios::takeLease((string) $runId);

            throw new DomainException('agent broke');
        }

        if (in_array($where, ['continuing after the join', 'recording a failure after the join'], true) && $calls === 2) {
            Scenarios::takeLease((string) $runId);

            if ($where === 'recording a failure after the join') {
                throw new DomainException('agent broke');
            }
        }

        return 'researcher-out';
    };
    $branch = static fn (): string => $where === 'the join policy' ? throw new DomainException('branch broke') : 'writer-out';
    $runId = Scenarios::plan(loops: in_array($where, ['continuing after the join', 'recording a failure after the join', 'a later fan-out'], true), worker: $worker, branch: $branch);
    $take = static fn () => Scenarios::takeLease($runId);

    if ($where === 'the first fan-out') {
        Scenarios::beforeFanOutHistory($runId, $take);
    }

    Scenarios::invoke($runId);

    if (! in_array($where, ['the first fan-out', 'recording a failure'], true)) {
        try {
            Scenarios::runBranches($runId);
        } catch (DomainException) {
            Scenarios::runBranches($runId);
        }

        if ($where === 'the join policy') {
            $store = app(LeaseLosingDurableRunStore::class);
            $store->loseLeaseOnFailFor = $runId;
            app()->instance(DurableRunStore::class, $store);
            app()->forgetInstance(DurableSwarmManager::class);
            app()->forgetInstance(SwarmRunner::class);
        }

        match ($where) {
            'a later fan-out' => Scenarios::beforeFanOutHistory($runId, $take),
            'completing the run' => Scenarios::beforeCompletion($runId, $take),
            default => null,
        };

        expect($this->logger->swarm)->toBe([]);

        if ($where === 'recording a failure after the join') {
            expect(fn () => Scenarios::resume($runId))->toThrow(DomainException::class, 'agent broke');
        } else {
            Scenarios::resume($runId);
        }
    }

    expect($this->logger->swarm)->toHaveCount(1)
        ->and($this->logger->swarm[0]['level'])->toBe('warning')
        ->and($this->logger->swarm[0]['message'])->toContain('lost the execution lease of its run and stopped')
        ->and($this->logger->swarm[0]['context']['run_id'])->toBe($runId)
        ->and($this->logger->swarm[0]['context']['swarm_class'])->toBe(DB::table('swarm_run_histories')->where('run_id', $runId)->value('swarm_class'))
        ->and($this->logger->swarm[0]['context']['exception'])->toBe($lost)
        ->and($this->logger->swarm[0]['context']['failure'] ?? null)->toBe($failure);
})->with([
    'the first fan-out' => ['the first fan-out', LostSwarmLeaseException::class],
    'recording a failure' => ['recording a failure', LostSwarmLeaseException::class, DomainException::class],
    'recording a failure after the join' => ['recording a failure after the join', LostSwarmLeaseException::class, DomainException::class],
    'the join policy' => ['the join policy', LostDurableLeaseException::class],
    'continuing after the join' => ['continuing after the join', LostSwarmLeaseException::class],
    'a later fan-out' => ['a later fan-out', LostSwarmLeaseException::class],
    'completing the run' => ['completing the run', LostSwarmLeaseException::class],
]);
