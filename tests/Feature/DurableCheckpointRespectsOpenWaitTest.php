<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableRunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence\DecoratingDurableRunStore;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\InStepWaitRetrySequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Support\CheckpointOpenWaitScenarios;
use BuiltByBerry\LaravelSwarm\Tests\Support\InStepWaitRetryScenarios;
use Illuminate\Support\Facades\Artisan;

/**
 * #658: the cases are shared with the real-DB suite (ProcessConcurrency) in
 * CheckpointOpenWaitScenarios.
 */
beforeEach(function (): void {
    CheckpointOpenWaitScenarios::setUp();

    Artisan::call('migrate:fresh', ['--database' => 'testing']);
});

test('a step that checkpoints with a wait open stays waiting, and closing the wait dispatches the next step once (#658)', function (string $topology, string $closer): void {
    CheckpointOpenWaitScenarios::heldUntilClosed($topology, $closer);
})->with(array_keys(InStepWaitRetryScenarios::topologies()))->with(CheckpointOpenWaitScenarios::closers());

test('with eager dispatch on, nothing is pushed until the wait closes, then the next step is pushed once (#658)', function (string $closer): void {
    CheckpointOpenWaitScenarios::setUp(eager: true);

    CheckpointOpenWaitScenarios::heldUntilClosed('sequential', $closer);
})->with(CheckpointOpenWaitScenarios::closers());

test('a run held by two waits is released by the last close, not the first (#658)', function (): void {
    CheckpointOpenWaitScenarios::twoOpenWaits();
});

test('a checkpoint with no counted open wait dispatches the next step as before (#658)', function (string $case): void {
    CheckpointOpenWaitScenarios::notHeld($case);
})->with(['no wait', 'count drifted high', 'waits not counted']);

test('a run whose waits are not counted does not go past a wait its step opened (#638)', function (string $opens, bool $fromTheStart): void {
    CheckpointOpenWaitScenarios::uncountedRunStopsAtItsWait($opens, $fromTheStart);
})->with(['wait', 'child'])->with(['not counted from the start' => [true], 'no longer counted once the wait is open' => [false]]);

test('a hierarchical run that stops counting its waits does not go past a wait its step opened (#638)', function (string $topology): void {
    CheckpointOpenWaitScenarios::uncountedRunStopsAtItsWait('wait', fromTheStart: false, topology: $topology);
})->with(['dynamic hierarchical worker node', 'static hierarchical worker node']);

test('only a run that its store can hold keeps the history lease when a wait is published (#638)', function (): void {
    $runId = InStepWaitRetrySequentialSwarm::make()->dispatchDurable('publish-lease-638')->runId;
    $store = app(DurableRunStore::class);
    $run = $store->find($runId);
    $lease = fn (DurableRunStore $durableRuns): ?int => app()->makeWith(DurableRunContext::class, ['durableRuns' => $durableRuns])->waitPublishLease($run);

    expect($lease($store))->toBe(DatabaseRunHistoryStore::KEEP_STEP_LEASE)
        ->and($lease(new DecoratingDurableRunStore($store)))->toBeNull();
});

test('a held run that is paused goes on once its wait is closed and it is resumed (#658)', function (bool $closedWhilePaused): void {
    CheckpointOpenWaitScenarios::pausedWhileHeld($closedWhilePaused);
})->with(['closed while paused' => true, 'closed after resume' => false]);

test('a required child that fails fails a parent held by another wait (#658)', function (): void {
    CheckpointOpenWaitScenarios::requiredChildFails();
});

test('a required child that fails before its parent checkpoints fails a parent left waiting (#638)', function (bool $declaredWait): void {
    CheckpointOpenWaitScenarios::requiredChildFailsBeforeCheckpoint($declaredWait);
})->with(['another wait the step opened' => false, 'a wait the swarm declares' => true]);

test('a run already moved past an open wait is held at its next checkpoint, and a signal with a new key releases it (#658)', function (): void {
    CheckpointOpenWaitScenarios::waitLeftOpenBeforeUpgrade();
});

test('a run held at a loop back-edge starts its next pass once the wait closes (#658)', function (): void {
    CheckpointOpenWaitScenarios::heldAtLoopBackEdge();
});
