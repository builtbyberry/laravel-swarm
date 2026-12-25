<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Events\SwarmFailed;
use BuiltByBerry\LaravelSwarm\Exceptions\DurableRunIdInUseException;
use BuiltByBerry\LaravelSwarm\Exceptions\GuardrailViolation;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Jobs\InvokeSwarm;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Testing\SwarmFake;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Support\DurableRunIdOwnershipScenarios as Scenarios;
use BuiltByBerry\LaravelSwarm\Tests\Support\GuardrailContainer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * #748: a run started or rejected under a run ID that belongs to a durable run, live or
 * ended, leaves that durable run's history, stored context and callbacks untouched. The
 * same cases run on MySQL and Postgres in
 * ProcessConcurrency/DurableRunIdOwnershipRealDbTest.
 */
beforeEach(function (): void {
    Scenarios::setUp();
});

afterEach(function (): void {
    Scenarios::tearDown();
});

dataset('durable owners', Scenarios::owners());

dataset('entry points', array_map(static fn (Closure $action): array => [$action], Scenarios::entryPoints()));

dataset('workers', array_map(static fn (Closure $action): array => [$action], Scenarios::workers()));

dataset('inputs', [
    'valid input' => ['valid-748'],
    'blocked input' => [Scenarios::BLOCKED],
]);

test('a run under a durable run\'s ID throws before any agent runs and leaves that run untouched', function (Closure $owner, Closure $action, string $input): void {
    $runId = $owner();
    $before = Scenarios::snapshot($runId);
    Scenarios::refakeAgents();

    expect(fn () => $action($input, $runId))->toThrow(DurableRunIdInUseException::class);

    Scenarios::assertNoAgentRan();
    expect(Scenarios::snapshot($runId))->toBe($before);
})->with('durable owners')->with('entry points')->with('inputs');

test('a queued job handled under a durable run\'s ID throws before any agent runs and leaves that run untouched', function (Closure $owner, Closure $worker, string $input): void {
    $runId = $owner();
    $before = Scenarios::snapshot($runId);
    Scenarios::refakeAgents();

    expect(fn () => $worker($input, $runId))->toThrow(DurableRunIdInUseException::class);

    Scenarios::assertNoAgentRan();
    expect(Scenarios::snapshot($runId))->toBe($before);
})->with('durable owners')->with('workers')->with('inputs');

test('dispatchDurable with valid input under a durable run\'s ID is refused by the durable row and writes nothing, as before', function (Closure $owner): void {
    $runId = $owner();
    $before = Scenarios::snapshot($runId);

    expect(fn () => Scenarios::dispatchDurable('valid-748', $runId))->toThrow(UniqueConstraintViolationException::class);

    expect(Scenarios::snapshot($runId))->toBe($before);
})->with('durable owners');

test('dispatchDurable with blocked input under a durable run\'s ID still raises and writes nothing to that run', function (Closure $owner): void {
    $runId = $owner();
    $before = Scenarios::snapshot($runId);

    expect(fn () => Scenarios::dispatchDurable(Scenarios::BLOCKED, $runId))->toThrow(GuardrailViolation::class);

    expect(Scenarios::snapshot($runId))->toBe($before);
})->with('durable owners');

test('under a durable run\'s ID the ownership check comes before the call\'s own validation', function (Closure $call): void {
    $runId = Scenarios::liveRun();
    $before = Scenarios::snapshot($runId);

    expect(fn () => $call($runId))->toThrow(DurableRunIdInUseException::class);
    expect(Scenarios::snapshot($runId))->toBe($before);

    expect(fn () => $call('fresh-748-'.Str::uuid()))->toThrow(SwarmException::class, 'Parallel live multiplexing is default-off');
})->with(array_map(static fn (Closure $call): array => [$call], Scenarios::invalidCalls()));

test('under a durable run\'s ID the ownership check comes before reading the swarm\'s broadcast exclusions', function (Closure $call): void {
    $runId = Scenarios::liveRun();
    $before = Scenarios::snapshot($runId);
    Scenarios::refakeAgents();

    expect(fn () => $call($runId))->toThrow(DurableRunIdInUseException::class);
    Scenarios::assertNoAgentRan();
    expect(Scenarios::snapshot($runId))->toBe($before);

    expect(fn () => $call('fresh-748-'.Str::uuid()))->toThrow(InvalidArgumentException::class, 'is not a valid');
})->with(array_map(static fn (Closure $call): array => [$call], Scenarios::invalidBroadcastCalls()));

test('a process with cache history and database context is refused under a durable run\'s ID', function (): void {
    $runId = Scenarios::liveRun();
    $before = Scenarios::snapshot($runId);
    Scenarios::useCacheFor('history');
    Scenarios::refakeAgents();

    expect(fn () => Scenarios::entryPoints()['prompt']('valid-748', $runId))->toThrow(DurableRunIdInUseException::class);

    Scenarios::assertNoAgentRan();
    expect(Scenarios::snapshot($runId))->toBe($before);
});

test('a process with cache history and cache context still keeps callbacks in the database, so queue() is refused under a durable run\'s ID', function (): void {
    $runId = Scenarios::liveRun();
    $before = Scenarios::snapshot($runId);
    Scenarios::useCacheFor('history', 'context');

    expect(fn () => FakeSequentialSwarm::make()->queue(RunContext::from('valid-748', $runId))->then(static fn () => null))
        ->toThrow(DurableRunIdInUseException::class);

    Queue::assertNotPushed(InvokeSwarm::class);
    expect(Scenarios::snapshot($runId))->toBe($before);
});

test('a process that keeps everything in the cache does not look up durable runs', function (): void {
    config()->set('swarm.persistence.driver', 'cache');
    DB::flushQueryLog();
    DB::enableQueryLog();

    FakeSequentialSwarm::make()->queue(RunContext::from('valid-748', 'cache-748-'.Str::uuid()));

    expect(collect(DB::getQueryLog())->pluck('query')->filter(static fn (string $sql): bool => str_contains($sql, 'swarm_durable_runs')))->toBeEmpty();
});

test('dispatchDurable with blocked input under a durable run\'s ID still reports the rejected attempt', function (): void {
    Event::fake([SwarmFailed::class]);
    $audit = SwarmFake::interceptSwarmAuditSink();
    GuardrailContainer::refresh(app());
    $runId = Scenarios::liveRun();
    $before = Scenarios::snapshot($runId);

    expect(fn () => Scenarios::dispatchDurable(Scenarios::BLOCKED, $runId))->toThrow(GuardrailViolation::class);

    expect(Scenarios::snapshot($runId))->toBe($before);
    Event::assertDispatched(SwarmFailed::class, static fn (SwarmFailed $event): bool => $event->runId === $runId && $event->exceptionClass === GuardrailViolation::class);
    expect(collect($audit->records())->where('category', 'run.failed')->where('run_id', $runId))->toHaveCount(1);
});

test('a run under a fresh ID is unchanged: it runs, or a blocked input is still recorded as its own failure', function (): void {
    $fresh = 'fresh-748-'.Str::uuid();
    expect(Scenarios::entryPoints()['prompt']('valid-748', $fresh)->output)->not->toBe('');
    expect(Scenarios::snapshot($fresh)['history']['status'] ?? null)->toBe('completed');

    $blocked = 'fresh-748-blocked-'.Str::uuid();
    expect(fn () => Scenarios::dispatchDurable(Scenarios::BLOCKED, $blocked))->toThrow(GuardrailViolation::class);
    expect(Scenarios::snapshot($blocked)['history']['status'] ?? null)->toBe('failed');
});

test('a redelivered queued hierarchical job is not refused under its own run ID', function (): void {
    $runId = Scenarios::queuedHierarchicalRun();
    $before = Scenarios::snapshot($runId);

    Scenarios::redeliverQueuedHierarchical($runId);

    expect(Scenarios::snapshot($runId)['history']['status'])->toBe($before['history']['status']);
});
