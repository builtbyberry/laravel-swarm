<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Exceptions\DurableWaitSetChangedException;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * #667: a wait closer holds the run under the run row's own run_id. A wait row keeps the
 * run id as its creator spelled it, and MySQL's case-insensitive collation lets a
 * differently-cased id open a wait on the run; the wait-timeout closer must still hold
 * the run's own spelling, or a signal nested in its publish window is not refused and its
 * outcome is written over. Postgres compares case-sensitively, so a wait there always
 * carries the run's own spelling and the same refusal holds.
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
