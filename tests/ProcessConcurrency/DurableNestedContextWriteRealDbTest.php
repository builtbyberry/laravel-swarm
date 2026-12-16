<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseContextStore;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableRunContext;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Support\ActiveRunContext;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Support\InStepWaitRetryScenarios;
use BuiltByBerry\LaravelSwarm\Tests\Support\NestedStepWriterScenarios;
use BuiltByBerry\LaravelSwarm\Tests\Support\StepCloserOutcomes;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * #733 on the real engines. A durable context write lands only while the row's metadata
 * is still the text its locking read returned, and the condition is written per engine:
 * MySQL compares its JSON column as JSON, Postgres compares the `json` column's text.
 * MySQL also reports changed rows, not matched ones, so a write that changes nothing
 * reports 0 and must still count as landed.
 *
 * The database is shared and not refreshed: every query is scoped to the run a case
 * creates.
 */
pest()->group('process-concurrency', 'skip-locked-real-db');

beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('#733 real-engine cases require a shared mysql/pgsql connection; current driver: '.DB::connection()->getDriverName().'.');
    }

    InStepWaitRetryScenarios::setUp();
    app()->forgetInstance(ContextStore::class);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * @return array<string, mixed>
 */
function realDbNestedMetadata(string $runId, string $from = 'context'): array
{
    return $from === 'context'
        ? (array) (app(ContextStore::class)->find($runId)['metadata'] ?? [])
        : (array) (app(RunHistoryStore::class)->find($runId)['metadata'] ?? []);
}

/**
 * Signal $name once, at the first locking context read for $runId inside a transaction.
 */
function realDbNestedSignalAtRead(string $runId, string $name): stdClass
{
    $probe = new stdClass;
    $probe->fired = false;
    $probe->accepted = null;

    DB::listen(static function (QueryExecuted $query) use ($runId, $name, $probe): void {
        if ($probe->fired
            || DB::transactionLevel() === 0
            || ! in_array($runId, $query->bindings, true)
            || preg_match('/^select (\*|[`"]?metadata[`"]?) from [`"]?swarm_contexts[`"]?/i', $query->sql) !== 1) {
            return;
        }

        $probe->fired = true;
        $probe->accepted = app(DurableSwarmManager::class)->signal($runId, $name, ['approved_by' => 'nested-733'])->accepted;
    });

    return $probe;
}

test('real engine: the metadata condition matches the text the locking read returned, and only that text (#733)', function (): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable('real-db-nested-write-733')->runId;
    $store = app(ContextStore::class);

    expect($store)->toBeInstanceOf(DatabaseContextStore::class);

    $written = DB::transaction(static function () use ($store, $runId): array {
        $read = $store->findForWrite($runId);
        $metadata = array_replace($read['payload']['metadata'], ['marker_733' => ['ö' => 'ü', 'n' => 1.5]]);

        return [
            'stale' => $store->putMetadataIfUnchanged($runId, $metadata, 3600, json_encode(['stale_733' => true])),
            'current' => $store->putMetadataIfUnchanged($runId, $metadata, 3600, $read['metadata_text']),
        ];
    });

    expect($written)->toBe(['stale' => 0, 'current' => 1])
        // MySQL keeps JSON object keys in its own order.
        ->and(realDbNestedMetadata($runId)['marker_733'] ?? null)->toEqual(['ö' => 'ü', 'n' => 1.5]);

    // The text the engine returns after that write is what the next write lands under.
    $again = DB::transaction(static function () use ($store, $runId): int {
        $read = $store->findForWrite($runId);

        return $store->putMetadataIfUnchanged($runId, array_replace($read['payload']['metadata'], ['marker_733' => 'second']), 3600, $read['metadata_text']);
    });

    expect($again)->toBe(1)
        ->and(realDbNestedMetadata($runId)['marker_733'] ?? null)->toBe('second');
});

test('real engine: a write that changes nothing counts as landed (#733)', function (): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable('real-db-nested-write-733')->runId;
    Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
    $runs = app(DurableRunContext::class);
    $store = app(ContextStore::class);
    $mark = static fn (RunContext $context) => $context->mergeMetadata(['marker_733' => 'same']);

    DB::transaction(static fn () => $runs->writeContextMetadata($runId, $store, $mark, static fn () => null));

    // The same metadata, updated_at and expires_at: MySQL reports 0 changed rows.
    $context = DB::transaction(static fn () => $runs->writeContextMetadata($runId, $store, $mark, static fn () => null));

    expect($context->metadata['marker_733'] ?? null)->toBe('same')
        ->and(realDbNestedMetadata($runId)['marker_733'] ?? null)->toBe('same');
});

test('real engine: a signal nested in another signal\'s publish is kept (#733)', function (): void {
    $manager = app(DurableSwarmManager::class);
    $runId = FakeSequentialSwarm::make()->dispatchDurable('real-db-nested-write-733')->runId;
    $manager->wait($runId, 'a');
    $manager->wait($runId, 'b');
    $manager->wait($runId, 'c');
    $probe = realDbNestedSignalAtRead($runId, 'b');

    expect($manager->signal($runId, 'a', ['approved_by' => 'outer-733'])->accepted)->toBeTrue()
        ->and($probe->fired)->toBeTrue()
        ->and($probe->accepted)->toBeTrue();

    foreach (['context', 'history'] as $from) {
        $outcomes = (array) (realDbNestedMetadata($runId, $from)['durable_wait_outcomes'] ?? []);

        expect($outcomes['a']['status'] ?? null)->toBe('signalled', $from)
            ->and($outcomes['b']['status'] ?? null)->toBe('signalled', $from);
    }
});

test('real engine: a step checkpoint keeps a signal nested in it (#733)', function (string $topology): void {
    [$dispatch, $step, $stepAgent] = StepCloserOutcomes::topologies()[$topology];
    $opened = false;

    foreach ([FakeResearcher::class, FakeWriter::class, FakeEditor::class] as $agent) {
        $agent::fake(static function () use ($agent, $stepAgent, &$opened): string {
            if ($agent === $stepAgent && ! $opened) {
                $opened = true;
                app(DurableSwarmManager::class)->wait(ActiveRunContext::current()->runId, 'b', 'step opened b');
            }

            return class_basename($agent).'-out';
        });
    }

    $runId = $dispatch();

    for ($before = 0; $before < $step; $before++) {
        InStepWaitRetryScenarios::advance($runId, $before);
    }

    $probe = new stdClass;
    $probe->fired = false;
    $probe->accepted = null;
    // At the checkpoint's own locking read: the step's usage write (sequential) reads first.
    DB::listen(static function (QueryExecuted $query) use ($runId, $probe): void {
        if ($probe->fired
            || DB::transactionLevel() === 0
            || ! in_array($runId, $query->bindings, true)
            || preg_match('/^select (\*|[`"]?metadata[`"]?) from [`"]?swarm_contexts[`"]?/i', $query->sql) !== 1) {
            return;
        }

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (in_array($frame['function'], ['checkpointSequential', 'checkpointHierarchical'], true)) {
                $probe->fired = true;
                $probe->accepted = app(DurableSwarmManager::class)->signal($runId, 'b', ['approved_by' => 'nested-733'])->accepted;

                return;
            }
        }
    });

    InStepWaitRetryScenarios::advance($runId, $step);

    expect($probe->fired)->toBeTrue()
        ->and($probe->accepted)->toBeTrue();

    foreach (['context', 'history'] as $from) {
        expect(realDbNestedMetadata($runId, $from)['durable_wait_outcomes']['b']['status'] ?? null)->toBe('signalled', $from);
    }
})->with(array_keys(StepCloserOutcomes::topologies()));

// #730: the per-writer matrix (NestedStepWriterScenarios), on the real engines.
test('real engine: a step writer keeps a close nested in its own context write (#730)', function (string $writer, string $point, string $target): void {
    NestedStepWriterScenarios::setUp();

    NestedStepWriterScenarios::run($writer, $point, $target);
})->with(NestedStepWriterScenarios::cases());

test('real engine: a queued fan-out past its waits only records a signal nested in it (#730)', function (): void {
    NestedStepWriterScenarios::setUp();

    NestedStepWriterScenarios::queuedSignalOnlyRecorded();
});
