<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Exceptions\DurableWaitSetChangedException;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableSignalHandler;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence\DecoratingDurableRunStore;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\CasedDurableWaitSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * #667: a wait closer holds the run under the run row's own run_id. A wait row keeps the
 * run id as its creator spelled it, and MySQL's case-insensitive collation lets a
 * differently-cased id open a wait on the run; the wait-timeout closer must still hold
 * the run's own spelling, or a signal nested in its publish window is not refused and its
 * outcome is written over. Postgres compares case-sensitively, so a wait there always
 * carries the run's own spelling and the same refusal holds.
 *
 * #665: the same collation lets a signal named `gate` close a wait opened as `Gate` on
 * MySQL. The signal is published under the wait's name as well as its own, so the wait's
 * outcome reads back under the name it was opened with. Postgres compares names exactly:
 * there `gate` closes nothing, and its tests here guard that this is unchanged.
 */
// Tagged `skip-locked-real-db`: it needs a case-insensitive MySQL column to show the case.
pest()->group('process-concurrency', 'skip-locked-real-db');

beforeEach(function (): void {
    if (in_array(DB::connection()->getDriverName(), ['sqlite', 'sqlsrv'], true)) {
        $this->markTestSkipped('The wait spelling test requires mysql or pgsql. Current driver: '.DB::connection()->getDriverName().'.');
    }

    config()->set('swarm.persistence.driver', 'database');
    config()->set('queue.connections.durable-test', ['driver' => 'null']);
    config()->set('swarm.durable.queue.connection', 'durable-test');
    config()->set('swarm.durable.queue.name', 'swarm-durable');

    foreach ([ContextStore::class, ArtifactRepository::class, RunHistoryStore::class, DurableRunStore::class, SwarmRunner::class, DurableSwarmManager::class] as $abstract) {
        app()->forgetInstance($abstract);
    }
});

test('a wait timeout whose wait row spells the run id differently still holds the run (#667)', function (): void {
    $manager = app(DurableSwarmManager::class);
    $runId = FakeSequentialSwarm::make()->dispatchDurable('nested-publish-spelling-667')->runId;
    $mysql = DB::connection()->getDriverName() === 'mysql';

    // On MySQL the timed-out wait is opened under the upper-case spelling of the run id.
    $manager->wait($mysql ? strtoupper($runId) : $runId, 'a', timeoutSeconds: 3600);
    $manager->wait($runId, 'b');
    $manager->wait($runId, 'c');

    expect(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'a')->value('run_id'))
        ->toBe($mysql ? strtoupper($runId) : $runId);

    $past = now('UTC')->subMinute();
    DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'a')->update(['timeout_at' => $past]);
    DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['wait_timeout_at' => $past]);

    $fired = false;
    $refusal = null;
    DB::listen(static function (QueryExecuted $query) use ($runId, &$fired, &$refusal): void {
        if ($fired
            || DB::transactionLevel() === 0
            || strcasecmp((string) ($query->bindings[0] ?? ''), $runId) !== 0
            || preg_match('/^select \* from [`"]?swarm_contexts[`"]?/i', $query->sql) !== 1) {
            return;
        }

        $fired = true;

        try {
            app(DurableSwarmManager::class)->signal($runId, 'b', ['approved_by' => 'nested-667']);
        } catch (Throwable $exception) {
            $refusal = $exception;
        }
    });

    $manager->recover(runId: $runId);

    $outcomes = (array) (app(ContextStore::class)->find($runId)['metadata']['durable_wait_outcomes'] ?? []);

    expect($fired)->toBeTrue()
        ->and($refusal)->toBeInstanceOf(SwarmException::class)
        ->and($refusal?->getPrevious())->toBeInstanceOf(DurableWaitSetChangedException::class)
        ->and($outcomes['a']['status'] ?? null)->toBe('timed_out')
        ->and($outcomes)->not->toHaveKey('b')
        ->and(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'b')->value('status'))->toBe('waiting');
});

function spellingMetadata(string $runId): array
{
    return (array) (app(ContextStore::class)->find($runId)['metadata'] ?? []);
}

function spellingContext(string $runId): RunContext
{
    return RunContext::fake(['run_id' => $runId, 'metadata' => spellingMetadata($runId)]);
}

/**
 * @return list<string>
 */
function spellingKeys(string $runId, string $key): array
{
    $keys = array_keys((array) (spellingMetadata($runId)[$key] ?? []));
    sort($keys);

    return $keys;
}

function spellingIsMysql(): bool
{
    return DB::connection()->getDriverName() === 'mysql';
}

test('a signal spelled differently from its wait is published under the wait\'s name and its own (#665)', function (string $store): void {
    $manager = app(DurableSwarmManager::class);
    $runId = FakeSequentialSwarm::make()->dispatchDurable('signal-spelling-665')->runId;
    $manager->wait($runId, 'Gate');

    $signals = $store === 'atomic'
        ? app(DurableSignalHandler::class)
        : app()->makeWith(DurableSignalHandler::class, ['durableRuns' => new DecoratingDurableRunStore(app(DurableRunStore::class))]);
    $result = $signals->signal($runId, 'gate', ['approved_by' => 'signal-665']);
    $context = spellingContext($runId);
    $waitStatus = DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'Gate')->value('status');

    if (! spellingIsMysql()) {
        // Postgres: `gate` is another name; nothing closes and nothing is published.
        expect($result->accepted)->toBeFalse()
            ->and($waitStatus)->toBe('waiting')
            ->and(spellingKeys($runId, 'durable_wait_outcomes'))->toBe([])
            ->and(spellingKeys($runId, 'durable_signals'))->toBe([]);

        return;
    }

    expect($result->accepted)->toBeTrue()
        ->and($result->name)->toBe('gate')
        ->and($waitStatus)->toBe('signalled')
        ->and(spellingKeys($runId, 'durable_wait_outcomes'))->toBe(['Gate', 'gate'])
        ->and(spellingKeys($runId, 'durable_signals'))->toBe(['Gate', 'gate'])
        ->and($context->waitOutcome('Gate')?->status)->toBe('signalled')
        ->and($context->waitOutcome('Gate')?->payload)->toBe(['approved_by' => 'signal-665'])
        ->and($context->signalPayload('Gate'))->toBe(['approved_by' => 'signal-665'])
        ->and($context->signalPayload('gate'))->toBe(['approved_by' => 'signal-665']);
})->with(['atomic', 'without atomic acceptance']);

test('a signal spelled as its wait is published under that one name (#665)', function (): void {
    $manager = app(DurableSwarmManager::class);
    $runId = FakeSequentialSwarm::make()->dispatchDurable('signal-spelling-same-665')->runId;
    $manager->wait($runId, 'Gate');

    expect($manager->signal($runId, 'Gate', ['approved_by' => 'signal-665'])->accepted)->toBeTrue()
        ->and(spellingKeys($runId, 'durable_wait_outcomes'))->toBe(['Gate'])
        ->and(spellingKeys($runId, 'durable_signals'))->toBe(['Gate']);
});

test('a signal that closes two differently spelled waits through a store without atomic acceptance is published under each (#665)', function (): void {
    $manager = app(DurableSwarmManager::class);
    $runId = FakeSequentialSwarm::make()->dispatchDurable('signal-spelling-two-665')->runId;
    $manager->wait($runId, 'Gate');
    $manager->wait($runId, 'GATE');

    $signals = app()->makeWith(DurableSignalHandler::class, ['durableRuns' => new DecoratingDurableRunStore(app(DurableRunStore::class))]);
    $result = $signals->signal($runId, 'gate', ['approved_by' => 'signal-665']);

    if (! spellingIsMysql()) {
        expect($result->accepted)->toBeFalse()
            ->and(spellingKeys($runId, 'durable_wait_outcomes'))->toBe([]);

        return;
    }

    expect($result->accepted)->toBeTrue()
        ->and(spellingKeys($runId, 'durable_wait_outcomes'))->toBe(['GATE', 'Gate', 'gate'])
        ->and(spellingKeys($runId, 'durable_signals'))->toBe(['GATE', 'Gate', 'gate']);
});

test('a declared wait signalled with another spelling is not opened again at the next step (#665)', function (): void {
    Queue::fake();
    FakeResearcher::fake(['research']);
    FakeWriter::fake(['draft']);
    FakeEditor::fake(['edit']);
    $response = CasedDurableWaitSwarm::make()->dispatchDurable('declared-spelling-665');
    $manager = app(DurableSwarmManager::class);

    (new AdvanceDurableSwarm($response->runId, 0))->handle($manager);
    expect($manager->find($response->runId)['status'])->toBe('waiting');

    $result = $response->signal('gate', ['approved_by' => 'signal-665']);

    if (! spellingIsMysql()) {
        expect($result->accepted)->toBeFalse()
            ->and($manager->find($response->runId)['status'])->toBe('waiting')
            ->and(DB::table('swarm_durable_waits')->where('run_id', $response->runId)->pluck('status')->all())->toBe(['waiting']);

        return;
    }

    expect($result->accepted)->toBeTrue();

    $run = $manager->find($response->runId);
    expect($run['status'])->toBe('pending');
    (new AdvanceDurableSwarm($response->runId, (int) $run['next_step_index']))->handle($manager);

    expect($manager->find($response->runId)['status'])->not->toBe('waiting')
        ->and(DB::table('swarm_durable_waits')->where('run_id', $response->runId)->pluck('status')->all())->toBe(['signalled']);
});
