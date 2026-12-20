<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Support\FinishedHistoryScenarios;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * #744 on the real engines: a status write made through the history store's update path
 * without an execution token never changes a history that has ended, decided in the
 * UPDATE itself. The same cases run on sqlite in Feature/DurableFinishedHistoryStaysFinishedTest.
 *
 * The database is shared and not refreshed: every query is scoped to the runs a case
 * creates.
 */
pest()->group('process-concurrency', 'skip-locked-real-db');

beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('#744 real-engine cases require a shared mysql/pgsql connection; current driver: '.DB::connection()->getDriverName().'.');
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
