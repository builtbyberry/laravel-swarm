<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Exceptions\DurableWaitSetChangedException;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableChildSwarmCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableSignalHandler;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence\DecoratingDurableRunStore;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * #667: a wait closer (a signal, a wait timeout, a child's outcome) reads the run's
 * context with a locking read, adds its outcome and writes the whole context back. Code
 * that runs in that window, in the same database transaction (here a query listener on
 * the closer's context read), and closes another wait of the same run is refused: its
 * outcome would otherwise be written over by the outer write, with no error. The refused
 * close leaves nothing behind, and sent again once the outer publish is done it is
 * accepted.
 *
 * The listener matches the closer's own context read: a select from swarm_contexts for
 * the run, inside a transaction. Every test asserts that it fired.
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

/**
 * A waiting run whose wait `a` the outer closer will close, with wait `b` open beside it
 * (and `c` when $thirdWait). For the child closer, `a` is the wait of a child that has
 * finished; recovery delivers its outcome.
 *
 * @return array{runId: string, waitA: string, childRunId: ?string}
 */
function nestedPublishRun(string $outer, bool $thirdWait = false): array
{
    $manager = app(DurableSwarmManager::class);
    $runId = FakeSequentialSwarm::make()->dispatchDurable('nested-publish-667')->runId;
    $childRunId = null;
    $waitA = 'a';

    if ($outer === 'child') {
        $childRunId = $manager->dispatchChildSwarm($runId, FakeSequentialSwarm::class, 'child-task-667')->childRunId;
        app(DurableRunStore::class)->updateChildRun($childRunId, 'completed', 'child-out');
        $waitA = 'child:'.$childRunId;
    } else {
        $manager->wait($runId, 'a', timeoutSeconds: $outer === 'timeout' ? 3600 : null);
    }

    $manager->wait($runId, 'b');

    if ($thirdWait) {
        $manager->wait($runId, 'c');
    }

    if ($outer === 'timeout') {
        $past = now('UTC')->subMinute();
        DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'a')->update(['timeout_at' => $past]);
        DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['wait_timeout_at' => $past]);
    }

    return ['runId' => $runId, 'waitA' => $waitA, 'childRunId' => $childRunId];
}

/**
 * Close wait `a` the way the outer closer does.
 */
function nestedPublishCloseA(string $outer, string $runId): void
{
    $manager = app(DurableSwarmManager::class);

    $outer === 'signal'
        ? expect($manager->signal($runId, 'a', ['approved_by' => 'outer-667'])->accepted)->toBeTrue()
        : $manager->recover(runId: $runId);
}

/**
 * Run $nested once, at the first locking context read for $runId inside a transaction.
 * Returns a probe whose `fired` says whether it ran.
 */
function nestedPublishOnContextRead(string $runId, Closure $nested): stdClass
{
    $probe = new stdClass;
    $probe->fired = false;

    DB::listen(static function (QueryExecuted $query) use ($runId, $nested, $probe): void {
        if ($probe->fired
            || DB::transactionLevel() === 0
            || ($query->bindings[0] ?? null) !== $runId
            || preg_match('/^select \* from [`"]?swarm_contexts[`"]?/i', $query->sql) !== 1) {
            return;
        }

        $probe->fired = true;
        $nested();
    });

    return $probe;
}

/**
 * Send a signal and return the exception it threw, or null when it was accepted or
 * recorded.
 */
function nestedPublishTrySignal(string $runId, string $name, ?string $idempotencyKey = null, ?DurableSignalHandler $handler = null): ?Throwable
{
    try {
        $handler !== null
            ? $handler->signal($runId, $name, ['approved_by' => 'nested-667'], $idempotencyKey)
            : app(DurableSwarmManager::class)->signal($runId, $name, ['approved_by' => 'nested-667'], $idempotencyKey);
    } catch (Throwable $exception) {
        return $exception;
    }

    return null;
}

/**
 * @return array<string, mixed>
 */
function nestedPublishContextMetadata(string $runId): array
{
    return (array) (app(ContextStore::class)->find($runId)['metadata'] ?? []);
}

/**
 * @return array<string, mixed>
 */
function nestedPublishHistoryMetadata(string $runId): array
{
    return (array) (app(RunHistoryStore::class)->find($runId)['metadata'] ?? []);
}

/**
 * The outer closer's own outcome is in the metadata.
 *
 * @param  array<string, mixed>  $metadata
 */
function nestedPublishExpectOuterOutcome(array $metadata, string $outer, ?string $childRunId, string $where): void
{
    match ($outer) {
        'signal' => expect($metadata['durable_wait_outcomes']['a']['status'] ?? null)->toBe('signalled', $where),
        'timeout' => expect($metadata['durable_wait_outcomes']['a']['status'] ?? null)->toBe('timed_out', $where),
        default => expect($metadata['durable_child_runs'][$childRunId]['status'] ?? null)->toBe('completed', $where),
    };
}

function nestedPublishExpectRefusal(?Throwable $refusal): void
{
    expect($refusal)->toBeInstanceOf(SwarmException::class)
        ->and($refusal?->getPrevious())->toBeInstanceOf(DurableWaitSetChangedException::class)
        ->and($refusal?->getMessage())->toContain('another wait outcome of the run was being published in this database transaction');
}

/**
 * Wait `b` is open, has no signal, and the run counts it as open.
 */
function nestedPublishExpectBStillOpen(string $runId, int $openWaits): void
{
    expect(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'b')->value('status'))->toBe('waiting')
        ->and(DB::table('swarm_durable_signals')->where('run_id', $runId)->where('name', 'b')->count())->toBe(0)
        ->and((int) DB::table('swarm_durable_runs')->where('run_id', $runId)->value('open_wait_count'))->toBe($openWaits)
        ->and(nestedPublishContextMetadata($runId)['durable_wait_outcomes'] ?? [])->not->toHaveKey('b');
}

test('a signal for another wait of the run, sent during a closer\'s locking context read, is refused and leaves nothing behind (#667)', function (string $outer, bool $thirdWait): void {
    ['runId' => $runId, 'childRunId' => $childRunId] = nestedPublishRun($outer, $thirdWait);
    $refusal = null;
    $probe = nestedPublishOnContextRead($runId, static function () use ($runId, &$refusal): void {
        $refusal = nestedPublishTrySignal($runId, 'b', 'b-key-667');
    });

    nestedPublishCloseA($outer, $runId);

    expect($probe->fired)->toBeTrue();
    nestedPublishExpectRefusal($refusal);
    nestedPublishExpectOuterOutcome(nestedPublishContextMetadata($runId), $outer, $childRunId, 'context after the outer close');
    nestedPublishExpectOuterOutcome(nestedPublishHistoryMetadata($runId), $outer, $childRunId, 'history after the outer close');
    nestedPublishExpectBStillOpen($runId, $thirdWait ? 2 : 1);
    expect(app(DurableSwarmManager::class)->find($runId)['status'])->toBe('waiting');

    // Sent again with the same idempotency key once the outer publish is done: accepted,
    // and both outcomes are kept.
    $resent = app(DurableSwarmManager::class)->signal($runId, 'b', ['approved_by' => 'nested-667'], 'b-key-667');

    expect($resent->accepted)->toBeTrue();

    foreach (['context' => nestedPublishContextMetadata($runId), 'history' => nestedPublishHistoryMetadata($runId)] as $where => $metadata) {
        nestedPublishExpectOuterOutcome($metadata, $outer, $childRunId, $where.' after the resend');
        expect($metadata['durable_wait_outcomes']['b'] ?? null)->toBe(['status' => 'signalled', 'payload' => ['approved_by' => 'nested-667'], 'timed_out' => false], $where);
    }

    expect(app(DurableSwarmManager::class)->find($runId)['status'])->toBe($thirdWait ? 'waiting' : 'pending');
})->with(['signal' => 'signal', 'wait timeout' => 'timeout', 'child outcome' => 'child'])
    ->with(['b is the last open wait' => false, 'another wait stays open' => true]);

test('a refused signal can be sent again from an after-commit callback (#667)', function (): void {
    ['runId' => $runId] = nestedPublishRun('signal', thirdWait: true);
    $refusal = null;
    $probe = nestedPublishOnContextRead($runId, static function () use ($runId, &$refusal): void {
        $refusal = nestedPublishTrySignal($runId, 'b', 'b-key-667');

        if ($refusal !== null) {
            DB::afterCommit(static fn () => app(DurableSwarmManager::class)->signal($runId, 'b', ['approved_by' => 'nested-667'], 'b-key-667'));
        }
    });

    DB::transaction(static fn () => nestedPublishCloseA('signal', $runId));

    expect($probe->fired)->toBeTrue();
    nestedPublishExpectRefusal($refusal);

    $metadata = nestedPublishContextMetadata($runId);

    expect($metadata['durable_wait_outcomes']['a']['status'] ?? null)->toBe('signalled')
        ->and($metadata['durable_wait_outcomes']['b']['status'] ?? null)->toBe('signalled')
        ->and(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'b')->value('status'))->toBe('signalled');
});

test('a signal refused through a store without atomic acceptance keeps its recorded signal and says to use a new key (#667)', function (): void {
    ['runId' => $runId] = nestedPublishRun('signal', thirdWait: true);
    $refusal = null;
    $probe = nestedPublishOnContextRead($runId, static function () use ($runId, &$refusal): void {
        $handler = app()->makeWith(DurableSignalHandler::class, ['durableRuns' => new DecoratingDurableRunStore(app(DurableRunStore::class))]);
        $refusal = nestedPublishTrySignal($runId, 'b', 'b-key-667', $handler);
    });

    nestedPublishCloseA('signal', $runId);

    expect($probe->fired)->toBeTrue();
    nestedPublishExpectRefusal($refusal);
    expect($refusal?->getMessage())->toContain('new idempotency key')
        ->and(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'b')->value('status'))->toBe('waiting')
        ->and(DB::table('swarm_durable_signals')->where('run_id', $runId)->where('name', 'b')->count())->toBe(1)
        ->and(nestedPublishContextMetadata($runId)['durable_wait_outcomes']['a']['status'] ?? null)->toBe('signalled');
});

test('a signal closing the outer wait through a store without atomic acceptance holds the run too (#667)', function (): void {
    ['runId' => $runId] = nestedPublishRun('signal', thirdWait: true);
    $refusal = null;
    $probe = nestedPublishOnContextRead($runId, static function () use ($runId, &$refusal): void {
        $refusal = nestedPublishTrySignal($runId, 'b', 'b-key-667');
    });

    $outer = app()->makeWith(DurableSignalHandler::class, ['durableRuns' => new DecoratingDurableRunStore(app(DurableRunStore::class))]);

    expect($outer->signal($runId, 'a', ['approved_by' => 'outer-667'])->accepted)->toBeTrue()
        ->and($probe->fired)->toBeTrue();
    nestedPublishExpectRefusal($refusal);
    expect(nestedPublishContextMetadata($runId)['durable_wait_outcomes']['a']['status'] ?? null)->toBe('signalled');
    nestedPublishExpectBStillOpen($runId, 2);
});

test('a wait timeout or child outcome of the run delivered during a closer\'s locking context read is skipped and delivered by the next recovery (#667)', function (string $nested): void {
    $manager = app(DurableSwarmManager::class);
    ['runId' => $runId] = nestedPublishRun('signal', thirdWait: true);
    $childRunId = null;

    if ($nested === 'timeout') {
        // `b` already exists without a timeout: time out a fourth wait instead.
        $manager->wait($runId, 'd', timeoutSeconds: 3600);
        $past = now('UTC')->subMinute();
        DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'd')->update(['timeout_at' => $past]);
        DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['wait_timeout_at' => $past]);
        $waitName = 'd';
    } else {
        $childRunId = $manager->dispatchChildSwarm($runId, FakeSequentialSwarm::class, 'child-task-667')->childRunId;
        $waitName = 'child:'.$childRunId;
    }

    $warnings = [];
    Log::listen(static function ($message) use (&$warnings): void {
        if ($message->level === 'warning') {
            $warnings[] = $message->message;
        }
    });

    $probe = nestedPublishOnContextRead($runId, static function () use ($nested, $runId, $childRunId): void {
        $nested === 'timeout'
            ? app(DurableSwarmManager::class)->recover(runId: $runId)
            : app(DurableChildSwarmCoordinator::class)->markChildTerminalIfNeeded((string) $childRunId, 'completed', 'child-out', null);
    });

    nestedPublishCloseA('signal', $runId);

    expect($probe->fired)->toBeTrue()
        ->and(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', $waitName)->value('status'))->toBe('waiting')
        ->and(nestedPublishContextMetadata($runId)['durable_wait_outcomes']['a']['status'] ?? null)->toBe('signalled')
        ->and($warnings)->toContain($nested === 'timeout'
            ? 'laravel-swarm: skipping a timed-out durable wait during recovery; it is retried on the next sweep.'
            : 'laravel-swarm: a durable child outcome was not delivered because closing the parent\'s wait was refused; swarm:recover retries it on the next sweep.')
        ->and(array_filter($warnings, static fn (string $warning): bool => str_contains($warning, 'savepoint')))->toBe([]);

    $manager->recover(runId: $runId);

    $metadata = nestedPublishContextMetadata($runId);

    expect(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', $waitName)->value('status'))->not->toBe('waiting')
        ->and($metadata['durable_wait_outcomes']['a']['status'] ?? null)->toBe('signalled');

    $nested === 'timeout'
        ? expect($metadata['durable_wait_outcomes']['d']['status'] ?? null)->toBe('timed_out')
        : expect($metadata['durable_child_runs'][$childRunId]['status'] ?? null)->toBe('completed');
})->with(['wait timeout' => 'timeout', 'child outcome' => 'child']);

test('a second nested signal in the same window is refused too: a refusal does not release the outer closer\'s hold (#667)', function (): void {
    ['runId' => $runId] = nestedPublishRun('signal', thirdWait: true);
    $refusals = [];
    $probe = nestedPublishOnContextRead($runId, static function () use ($runId, &$refusals): void {
        $refusals[] = nestedPublishTrySignal($runId, 'b');
        $refusals[] = nestedPublishTrySignal($runId, 'c');
    });

    nestedPublishCloseA('signal', $runId);

    expect($probe->fired)->toBeTrue()
        ->and($refusals)->toHaveCount(2);
    nestedPublishExpectRefusal($refusals[0]);
    nestedPublishExpectRefusal($refusals[1]);
    expect(DB::table('swarm_durable_waits')->where('run_id', $runId)->whereIn('name', ['b', 'c'])->pluck('status')->unique()->all())->toBe(['waiting']);
});

test('a nested close of another run is accepted, and does not release the hold on the run being published (#667)', function (): void {
    ['runId' => $runId] = nestedPublishRun('signal', thirdWait: true);
    $otherRunId = FakeSequentialSwarm::make()->dispatchDurable('nested-publish-other-667')->runId;
    app(DurableSwarmManager::class)->wait($otherRunId, 'b');
    $other = null;
    $refusal = null;
    $probe = nestedPublishOnContextRead($runId, static function () use ($runId, $otherRunId, &$other, &$refusal): void {
        $other = app(DurableSwarmManager::class)->signal($otherRunId, 'b', ['approved_by' => 'other-667']);
        $refusal = nestedPublishTrySignal($runId, 'b');
    });

    nestedPublishCloseA('signal', $runId);

    expect($probe->fired)->toBeTrue()
        ->and($other?->accepted)->toBeTrue()
        ->and(nestedPublishContextMetadata($otherRunId)['durable_wait_outcomes']['b']['status'] ?? null)->toBe('signalled')
        ->and(nestedPublishHistoryMetadata($otherRunId)['durable_wait_outcomes']['b']['status'] ?? null)->toBe('signalled')
        ->and(nestedPublishContextMetadata($runId)['durable_wait_outcomes']['a']['status'] ?? null)->toBe('signalled');
    nestedPublishExpectRefusal($refusal);
    nestedPublishExpectBStillOpen($runId, 2);
});

test('a nested signal that closes no wait is recorded as before (#667)', function (): void {
    ['runId' => $runId] = nestedPublishRun('signal', thirdWait: true);
    $result = null;
    $probe = nestedPublishOnContextRead($runId, static function () use ($runId, &$result): void {
        $result = app(DurableSwarmManager::class)->signal($runId, 'no-such-wait', ['approved_by' => 'nested-667']);
    });

    nestedPublishCloseA('signal', $runId);

    expect($probe->fired)->toBeTrue()
        ->and($result?->accepted)->toBeFalse()
        ->and($result?->status)->toBe('recorded')
        ->and(DB::table('swarm_durable_signals')->where('run_id', $runId)->where('name', 'no-such-wait')->count())->toBe(1);
});

test('a closer whose publish fails releases its hold on the run (#667)', function (string $outer): void {
    ['runId' => $runId, 'childRunId' => $childRunId] = nestedPublishRun($outer, thirdWait: true);
    $failed = false;
    DB::listen(static function (QueryExecuted $query) use ($runId, &$failed): void {
        if (! $failed
            && in_array($runId, $query->bindings, true)
            && preg_match('/^insert into [`"]?swarm_contexts[`"]?/i', $query->sql) === 1) {
            $failed = true;

            throw new RuntimeException('context write failed (#667)');
        }
    });

    $outer === 'signal'
        ? expect(fn () => app(DurableSwarmManager::class)->signal($runId, 'a', ['approved_by' => 'outer-667']))->toThrow(RuntimeException::class, 'context write failed (#667)')
        : app(DurableSwarmManager::class)->recover(runId: $runId);

    expect($failed)->toBeTrue()
        ->and(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', $outer === 'child' ? 'child:'.$childRunId : 'a')->value('status'))->toBe('waiting');

    // The hold was released: the next close of the run publishes.
    expect(app(DurableSwarmManager::class)->signal($runId, 'b', ['approved_by' => 'after-667'])->accepted)->toBeTrue();
    nestedPublishCloseA($outer, $runId);

    $metadata = nestedPublishContextMetadata($runId);

    nestedPublishExpectOuterOutcome($metadata, $outer, $childRunId, 'context after the retry');
    expect($metadata['durable_wait_outcomes']['b']['status'] ?? null)->toBe('signalled');
})->with(['signal' => 'signal', 'wait timeout' => 'timeout', 'child outcome' => 'child']);
