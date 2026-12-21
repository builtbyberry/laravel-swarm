<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Exceptions\DurableRunIdInUseException;
use BuiltByBerry\LaravelSwarm\Exceptions\GuardrailViolation;
use BuiltByBerry\LaravelSwarm\Tests\Support\DurableRunIdOwnershipScenarios as Scenarios;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * #748 on the real engines: a run started or rejected under a run ID that belongs to a
 * durable run, live or ended, leaves that durable run's history, stored context and
 * callbacks untouched. The same cases run on sqlite in Feature/DurableRunIdOwnershipTest.
 *
 * The database is shared and not refreshed: every query is scoped to the runs a case
 * creates.
 */
pest()->group('process-concurrency', 'skip-locked-real-db');

beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('#748 real-engine cases require a shared mysql/pgsql connection; current driver: '.DB::connection()->getDriverName().'.');
    }

    Scenarios::setUp();
});

afterEach(function (): void {
    Scenarios::tearDown();
    Carbon::setTestNow();
});

dataset('real db durable owners', Scenarios::owners());

dataset('real db actions', array_map(static fn (Closure $action): array => [$action], Scenarios::entryPoints() + Scenarios::workers()));

dataset('real db inputs', [
    'valid input' => ['valid-748'],
    'blocked input' => [Scenarios::BLOCKED],
]);

test('real db: a run under a durable run\'s ID throws before any agent runs and leaves that run untouched', function (Closure $owner, Closure $action, string $input): void {
    $runId = $owner();
    $before = Scenarios::snapshot($runId);
    Scenarios::refakeAgents();

    expect(fn () => $action($input, $runId))->toThrow(DurableRunIdInUseException::class);

    Scenarios::assertNoAgentRan();
    expect(Scenarios::snapshot($runId))->toBe($before);
})->with('real db durable owners')->with('real db actions')->with('real db inputs');

test('real db: dispatchDurable under a durable run\'s ID writes nothing to that run', function (Closure $owner): void {
    $runId = $owner();
    $before = Scenarios::snapshot($runId);

    expect(fn () => Scenarios::dispatchDurable(Scenarios::BLOCKED, $runId))->toThrow(GuardrailViolation::class);
    expect(Scenarios::snapshot($runId))->toBe($before);

    expect(fn () => Scenarios::dispatchDurable('valid-748', $runId))->toThrow(UniqueConstraintViolationException::class);
    expect(Scenarios::snapshot($runId))->toBe($before);
})->with('real db durable owners');

test('real db: a run under a fresh ID is unchanged: it runs, or a blocked input is still recorded as its own failure', function (): void {
    $fresh = 'fresh-748-'.Str::uuid();
    expect(Scenarios::entryPoints()['prompt']('valid-748', $fresh)->output)->not->toBe('');
    expect(Scenarios::snapshot($fresh)['history']['status'] ?? null)->toBe('completed');

    $blocked = 'fresh-748-blocked-'.Str::uuid();
    expect(fn () => Scenarios::dispatchDurable(Scenarios::BLOCKED, $blocked))->toThrow(GuardrailViolation::class);
    expect(Scenarios::snapshot($blocked)['history']['status'] ?? null)->toBe('failed');
});

test('real db: a redelivered queued hierarchical job is not refused under its own run ID', function (): void {
    $runId = Scenarios::queuedHierarchicalRun();
    $before = Scenarios::snapshot($runId);

    Scenarios::redeliverQueuedHierarchical($runId);

    expect(Scenarios::snapshot($runId)['history']['status'])->toBe($before['history']['status']);
});

// search_path resolution is PostgreSQL only; registered only on that lane, which runs
// with --fail-on-skipped.
if (getenv('DB_CONNECTION') === 'pgsql') {
    test('real db: on PostgreSQL a durable table found later in the search_path is still checked', function (string $input): void {
        $runId = Scenarios::liveRun();
        $before = Scenarios::snapshot($runId);
        $path = (string) DB::scalar('show search_path');

        // A tenant schema first in the path, with the swarm tables only in the schema after it:
        // current_schema() is the tenant schema, while unqualified queries still reach the tables.
        DB::statement('create schema if not exists tenant_748');
        DB::statement('set search_path to tenant_748, '.$path);

        try {
            $store = app(DurableRunStore::class);
            (fn () => $this->durableTableExists = false)->call($store);
            Scenarios::refakeAgents();

            expect(fn () => Scenarios::entryPoints()['prompt']($input, $runId))->toThrow(DurableRunIdInUseException::class);
            Scenarios::assertNoAgentRan();
        } finally {
            DB::statement('set search_path to '.$path);
        }

        expect(Scenarios::snapshot($runId))->toBe($before);
    })->with('real db inputs');
}
