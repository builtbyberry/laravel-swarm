<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence\OpenHistoryWriteRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Support\FinishedHistoryScenarios;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * #744: a status write made through the history store's update path without an
 * execution token never changes a history that has ended. Before this, wait() on a
 * cancelled, failed or completed durable run set its history back to 'waiting', which
 * took the run out of status queries for ended runs and out of swarm:prune.
 */
beforeEach(function (): void {
    FinishedHistoryScenarios::setUp();
});

afterEach(function (): void {
    Carbon::setTestNow();
});

test('wait() on an ended run leaves its history unchanged', function (string $ending): void {
    $runId = FinishedHistoryScenarios::endedRun($ending);
    $before = FinishedHistoryScenarios::history($runId);

    expect($before['status'])->toBe($ending)
        ->and($before['finished_at'])->not->toBeNull();

    $this->travel(5)->seconds();
    app(DurableSwarmManager::class)->wait($runId, 'late-wait');

    expect(FinishedHistoryScenarios::history($runId))->toBe($before);
})->with(['cancelled', 'failed', 'completed']);

test('a cancelled run keeps its history through a later wait() and a late child outcome', function (): void {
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

test('a reused run id still starts a new run over a finished history', function (): void {
    $runId = (string) Str::uuid();
    FakeSequentialSwarm::make()->run(RunContext::from('sync-first', $runId));
    $finished = FinishedHistoryScenarios::history($runId);

    expect($finished['status'])->toBe('completed')
        ->and($finished['finished_at'])->not->toBeNull();

    $this->travel(5)->seconds();
    FakeSequentialSwarm::make()->dispatchDurable(RunContext::from('durable-second', $runId));

    // start() resets the status of a reused run id, not its finish time: the history is
    // the new run's 'pending' while it still carries the old finished_at. This is why the
    // guard reads the stored status and not finished_at.
    expect(FinishedHistoryScenarios::history($runId)['status'])->toBe('pending')
        ->and(FinishedHistoryScenarios::history($runId)['finished_at'])->toBe($finished['finished_at']);

    app(DurableSwarmManager::class)->pause($runId);

    expect(FinishedHistoryScenarios::history($runId)['status'])->toBe('paused');
});

test('a cancel nested inside the waiting publish is not overwritten by it', function (): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable('finished-history-744-race')->runId;
    $probe = FinishedHistoryScenarios::cancelInsideWaitingPublish($runId);

    app(DurableSwarmManager::class)->wait($runId, 'live-wait');

    expect($probe->fired)->toBe(1)
        ->and($probe->seenInside)->toBe('cancelled')
        ->and(FinishedHistoryScenarios::history($runId)['status'])->toBe('cancelled')
        ->and(FinishedHistoryScenarios::history($runId)['finished_at'])->not->toBeNull();
});

test('a running sync for a step does not reopen an ended history or give it a lease', function (): void {
    $runId = FinishedHistoryScenarios::endedRun('cancelled');
    $before = FinishedHistoryScenarios::history($runId);
    $context = RunContext::fromPayload((array) app(ContextStore::class)->find($runId), $runId);

    $this->travel(5)->seconds();
    app(RunHistoryStore::class)->syncDurableState($runId, 'running', $context, [], 300, false, 'late-step-token', 300);

    expect(FinishedHistoryScenarios::history($runId))->toBe($before);
});

test('updateOpenHistory writes only an open history and reports what it wrote', function (): void {
    $store = app(OpenHistoryWriteRunHistoryStore::class);
    $open = FakeSequentialSwarm::make()->dispatchDurable('finished-history-744-open')->runId;
    $ended = FinishedHistoryScenarios::endedRun('cancelled');
    $legacyEnded = FinishedHistoryScenarios::endedRun('failed');
    DB::table('swarm_run_histories')->where('run_id', $legacyEnded)->update(['finished_at' => null]);
    $endedBefore = FinishedHistoryScenarios::history($ended);
    $legacyBefore = FinishedHistoryScenarios::history($legacyEnded);

    $this->travel(5)->seconds();
    $stamped = Carbon::now('UTC')->format('Y-m-d H:i:s');

    expect($store->writeOpenHistory($open, ['status' => 'paused']))->toBe(1)
        ->and(FinishedHistoryScenarios::history($open)['status'])->toBe('paused')
        ->and(FinishedHistoryScenarios::history($open)['updated_at'])->toBe($stamped);

    $explicit = Carbon::parse('2026-01-02 03:04:05', 'UTC');

    expect($store->writeOpenHistory($open, ['status' => 'waiting', 'updated_at' => $explicit]))->toBe(1)
        ->and(FinishedHistoryScenarios::history($open)['updated_at'])->toBe('2026-01-02 03:04:05')
        ->and($store->writeOpenHistory('no-such-run-744', ['status' => 'paused']))->toBe(0)
        ->and($store->writeOpenHistory($ended, ['status' => 'paused']))->toBe(0)
        ->and(FinishedHistoryScenarios::history($ended))->toBe($endedBefore)
        // An ended history written before finished_at was recorded is still ended.
        ->and($store->writeOpenHistory($legacyEnded, ['status' => 'paused']))->toBe(0)
        ->and(FinishedHistoryScenarios::history($legacyEnded))->toBe($legacyBefore);
});

/*
 * #745: the continuation lease and a preflight failure decide the ended check in their own
 * write. Each nested write below runs on the same connection between the writer's locking
 * read and its write; the history is compared with what the nested write left.
 */
test('a cancel nested before the fresh continuation lease is kept and takes no lease', function (): void {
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
        ->and($acquisition->acquired())->toBeFalse()
        ->and($acquisition->executionToken)->toBeNull();
});

test('a cancel nested before the continuation lease reclaim is kept and takes no lease', function (): void {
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
        ->and($acquisition->acquired())->toBeFalse()
        ->and($acquisition->executionToken)->toBeNull();
});

test('the continuation lease reclaim loses to any change to the row it read', function (Closure $change): void {
    $runId = FinishedHistoryScenarios::queuedHierarchicalRunReleasedToJoin();
    FinishedHistoryScenarios::continuationLease($runId);

    FinishedHistoryScenarios::travelPastLease($runId, 30);
    $probe = FinishedHistoryScenarios::nestBeforeHistoryWrite($runId, 'update', static fn () => $change($runId));
    $acquisition = FinishedHistoryScenarios::continuationLease($runId);

    expect($probe->fired)->toBe(1)
        ->and(FinishedHistoryScenarios::history($runId))->toBe($probe->inside)
        ->and($acquisition->outcome)->toBe('duplicate_running')
        ->and($acquisition->executionToken)->toBeNull();
})->with([
    'the lease is renewed' => [static fn (string $runId) => FinishedHistoryScenarios::setHistory($runId, ['leased_until' => Carbon::now('UTC')->addMinutes(5)])],
    'the status changes' => [static fn (string $runId) => FinishedHistoryScenarios::setHistory($runId, ['status' => 'paused'])],
    'another owner takes it' => [static fn (string $runId) => FinishedHistoryScenarios::setHistory($runId, ['execution_token' => 'another-owner-745'])],
]);

test('the continuation lease is reclaimed in the first second after it expires', function (): void {
    $runId = FinishedHistoryScenarios::queuedHierarchicalRunReleasedToJoin();
    $taken = FinishedHistoryScenarios::continuationLease($runId);

    FinishedHistoryScenarios::travelPastLease($runId, 0.5);
    $reclaim = FinishedHistoryScenarios::continuationLease($runId);

    expect($reclaim->outcome)->toBe('reclaimed')
        ->and($reclaim->executionToken)->not->toBe($taken->executionToken)
        ->and(FinishedHistoryScenarios::history($runId)['execution_token'])->toBe($reclaim->executionToken);
});

test('a cancel nested before a preflight failure is kept', function (): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable('finished-history-745-preflight')->runId;
    $probe = FinishedHistoryScenarios::nestBeforeHistoryWrite($runId, 'update', FinishedHistoryScenarios::cancel($runId),
        static fn (string $sql, array $bindings): bool => in_array('failed', $bindings, true));

    FinishedHistoryScenarios::recordPreflightFailure($runId);

    expect($probe->fired)->toBe(1)
        ->and($probe->inside['status'])->toBe('cancelled')
        ->and($probe->inside['finished_at'])->not->toBeNull()
        ->and(FinishedHistoryScenarios::history($runId))->toBe($probe->inside);
});

test('a preflight failure for a history created since its read is written only while it is open', function (string $created): void {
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
