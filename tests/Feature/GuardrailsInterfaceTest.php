<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\DefinesGuardrails;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\DeclaredGuardrailsSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\ProtectedGuardrailsSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\UndeclaredGuardrailsSwarm;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config()->set('swarm.persistence.driver', 'database');
    config()->set('database.default', 'testing');
    config()->set('queue.connections.guardrail-interface-test', ['driver' => 'null']);
    config()->set('swarm.durable.queue.connection', 'guardrail-interface-test');
    config()->set('swarm.durable.queue.name', 'swarm-durable');

    Artisan::call('migrate:fresh', ['--database' => 'testing']);

    FakeResearcher::fake(['r']);
    FakeWriter::fake(['w']);
    FakeEditor::fake(['e']);
});

function expectGuardrailsRefusal(callable $call): void
{
    try {
        $call();
    } catch (SwarmException $e) {
        expect($e->getMessage())
            ->toContain(UndeclaredGuardrailsSwarm::class)
            ->toContain(DefinesGuardrails::class);
        FakeResearcher::assertNeverPrompted();

        return;
    }

    throw new RuntimeException('Expected a SwarmException.');
}

test('prompt refuses a guardrails method without the interface and records no run', function () {
    $runId = 'undeclared-prompt-'.uniqid('', true);

    expectGuardrailsRefusal(fn () => UndeclaredGuardrailsSwarm::make()->prompt(RunContext::from('go', $runId)));

    expect(app(RunHistoryStore::class)->find($runId))->toBeNull();
});

test('stream refuses when called, without iterating', function () {
    expectGuardrailsRefusal(fn () => UndeclaredGuardrailsSwarm::make()->stream('go'));
});

test('queue refuses at dispatch and pushes nothing', function () {
    Queue::fake();

    expectGuardrailsRefusal(fn () => UndeclaredGuardrailsSwarm::make()->queue('go'));

    Queue::assertNothingPushed();
});

test('broadcastOnQueue refuses at dispatch and pushes nothing', function () {
    Queue::fake();

    expectGuardrailsRefusal(fn () => UndeclaredGuardrailsSwarm::make()->broadcastOnQueue('go', []));

    Queue::assertNothingPushed();
});

test('dispatchDurable refuses at dispatch and stores no durable run', function () {
    expectGuardrailsRefusal(fn () => UndeclaredGuardrailsSwarm::make()->dispatchDurable('go'));

    expect(DB::table('swarm_durable_runs')->count())->toBe(0);
});

test('swarms with the interface, without the method, or with a non-public method still run', function () {
    foreach ([DeclaredGuardrailsSwarm::class, FakeSequentialSwarm::class, ProtectedGuardrailsSwarm::class] as $class) {
        FakeResearcher::fake(['r']);
        FakeWriter::fake(['w']);
        FakeEditor::fake(['e']);

        expect($class::make()->prompt('go')->output)->toBe('e');
    }
});
