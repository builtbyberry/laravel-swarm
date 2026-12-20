<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Support\FinishedHistoryScenarios;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * #744 on the real engines: a status write made through the history store's update path
 * without an execution token never changes a history that has ended, decided in the
 * UPDATE itself. #745: the continuation lease and a preflight failure decide it in their
 * own write too. The same cases run on sqlite in Feature/DurableFinishedHistoryStaysFinishedTest.
 *
 * The database is shared and not refreshed: every query is scoped to the runs a case
 * creates.
 */
pest()->group('process-concurrency', 'skip-locked-real-db');

beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('#744/#745 real-engine cases require a shared mysql/pgsql connection; current driver: '.DB::connection()->getDriverName().'.');
    }

    FinishedHistoryScenarios::setUp();
});

afterEach(function (): void {
    Carbon::setTestNow();
});

test('real db: wait() on an ended run leaves its history unchanged', function (string $ending): void {
    $runId = FinishedHistoryScenarios::endedRun($ending);
    $before = FinishedHistoryScenarios::history($runId);

    expect($before['status'])->toBe($ending)
        ->and($before['finished_at'])->not->toBeNull();

    $this->travel(5)->seconds();
    app(DurableSwarmManager::class)->wait($runId, 'late-wait');

    expect(FinishedHistoryScenarios::history($runId))->toBe($before);
})->with(['cancelled', 'failed', 'completed']);

test('real db: a cancelled run keeps its history through a later wait() and a late child outcome', function (): void {
    [$parent, $child] = FinishedHistoryScenarios::parentWithRunningChild();
    $childWait = 'child:'.$child;

    app(DurableSwarmManager::class)->cancel($parent);
    $cancelled = FinishedHistoryScenarios::history($parent);

    expect($cancelled['status'])->toBe('cancelled')
        ->and($cancelled['finished_at'])->not->toBeNull();

    $this->travel(5)->seconds();
    app(DurableSwarmManager::class)->wait($parent, 'late-wait');

    expect(FinishedHistoryScenarios::history($parent)['status'])->toBe('cancelled')
        ->and(FinishedHistoryScenarios::history($parent)['finished_at'])->toBe($cancelled['finished_at'])
        ->and(FinishedHistoryScenarios::waitStatus($parent, $childWait))->toBe('waiting');

    $this->travel(5)->seconds();
    FinishedHistoryScenarios::deliverChildCompleted($child);

    expect(FinishedHistoryScenarios::waitStatus($parent, $childWait))->toBe('child_completed')
        ->and(FinishedHistoryScenarios::history($parent)['status'])->toBe('cancelled')
        ->and(FinishedHistoryScenarios::history($parent)['finished_at'])->toBe($cancelled['finished_at']);
});

test('real db: a cancel nested inside the waiting publish is not overwritten by it', function (): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable('finished-history-744-race')->runId;
    $probe = FinishedHistoryScenarios::cancelInsideWaitingPublish($runId);

    app(DurableSwarmManager::class)->wait($runId, 'live-wait');

    expect($probe->fired)->toBe(1)
        ->and($probe->seenInside)->toBe('cancelled')
        ->and(FinishedHistoryScenarios::history($runId)['status'])->toBe('cancelled')
        ->and(FinishedHistoryScenarios::history($runId)['finished_at'])->not->toBeNull();
});

test('real db: a cancel nested before the fresh continuation lease is kept and takes no lease', function (): void {
    $runId = FinishedHistoryScenarios::queuedHierarchicalRunReleasedToJoin();

    expect(FinishedHistoryScenarios::history($runId)['status'])->toBe('waiting');

    $probe = FinishedHistoryScenarios::nestBeforeHistoryWrite($runId, 'update', FinishedHistoryScenarios::cancel($runId),
        static fn (string $sql, array $bindings): bool => in_array('running', $bindings, true));
    $acquisition = FinishedHistoryScenarios::continuationLease($runId);

    expect($probe->fired)->toBe(1)
        ->and($probe->inside['status'])->toBe('cancelled')
        ->and($probe->inside['finished_at'])->not->toBeNull()
        ->and(FinishedHistoryScenarios::history($runId))->toBe($probe->inside)
        ->and($acquisition->outcome)->toBe('duplicate_running')
        ->and($acquisition->executionToken)->toBeNull();
});

test('real db: a cancel nested before the continuation lease reclaim is kept and takes no lease', function (): void {
    $runId = FinishedHistoryScenarios::queuedHierarchicalRunReleasedToJoin();

    expect(FinishedHistoryScenarios::continuationLease($runId)->outcome)->toBe('fresh');

    FinishedHistoryScenarios::travelPastLease($runId, 30);
    $probe = FinishedHistoryScenarios::nestBeforeHistoryWrite($runId, 'update', FinishedHistoryScenarios::cancel($runId));
    $acquisition = FinishedHistoryScenarios::continuationLease($runId);

    expect($probe->fired)->toBe(1)
        ->and($probe->inside['status'])->toBe('cancelled')
        ->and($probe->inside['finished_at'])->not->toBeNull()
        ->and(FinishedHistoryScenarios::history($runId))->toBe($probe->inside)
        ->and($acquisition->outcome)->toBe('duplicate_running')
        ->and($acquisition->executionToken)->toBeNull();
});

test('real db: the continuation lease is reclaimed in the first second after it expires', function (): void {
    $runId = FinishedHistoryScenarios::queuedHierarchicalRunReleasedToJoin();
    $taken = FinishedHistoryScenarios::continuationLease($runId);

    FinishedHistoryScenarios::travelPastLease($runId, 0.5);
    $reclaim = FinishedHistoryScenarios::continuationLease($runId);

    expect($reclaim->outcome)->toBe('reclaimed')
        ->and($reclaim->executionToken)->not->toBe($taken->executionToken)
        ->and(FinishedHistoryScenarios::history($runId)['execution_token'])->toBe($reclaim->executionToken);
});

test('real db: a cancel nested before a preflight failure is kept', function (): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable('finished-history-745-preflight')->runId;
    $probe = FinishedHistoryScenarios::nestBeforeHistoryWrite($runId, 'update', FinishedHistoryScenarios::cancel($runId),
        static fn (string $sql, array $bindings): bool => in_array('failed', $bindings, true));

    FinishedHistoryScenarios::recordPreflightFailure($runId);

    expect($probe->fired)->toBe(1)
        ->and($probe->inside['status'])->toBe('cancelled')
        ->and($probe->inside['finished_at'])->not->toBeNull()
        ->and(FinishedHistoryScenarios::history($runId))->toBe($probe->inside);
});

test('real db: a preflight failure for a history created since its read is written only while it is open', function (string $created): void {
    $runId = (string) Str::uuid();
    $probe = FinishedHistoryScenarios::nestBeforeHistoryWrite($runId, 'exists', static function () use ($runId, $created): void {
        app(RunHistoryStore::class)->start($runId, FakeSequentialSwarm::class, 'sequential', RunContext::from('created-745', $runId), [], 3600);

        if ($created === 'cancelled') {
            FinishedHistoryScenarios::setHistory($runId, ['status' => 'cancelled', 'finished_at' => Carbon::now('UTC')]);
        }
    });

    FinishedHistoryScenarios::recordPreflightFailure($runId);
    $history = FinishedHistoryScenarios::history($runId);

    expect($probe->fired)->toBe(1);

    if ($created === 'cancelled') {
        expect($history)->toBe($probe->inside);

        return;
    }

    expect($probe->inside['status'])->toBe('running')
        ->and($history['status'])->toBe('failed')
        ->and($history['finished_at'])->not->toBeNull()
        ->and(json_decode((string) $history['error'], true)['message'] ?? null)->toBe('preflight failed');
})->with(['running', 'cancelled']);

test('real db: a preflight failure the database rejects is still raised', function (): void {
    $runId = (string) Str::uuid();

    expect(fn () => FinishedHistoryScenarios::recordPreflightFailure($runId, str_repeat('x', 300)))->toThrow(QueryException::class)
        ->and(FinishedHistoryScenarios::history($runId))->toBe([]);
});
