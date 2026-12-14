<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\CheckpointCloser\CheckpointCloserWorker;
use BuiltByBerry\LaravelSwarm\Tests\Support\CheckpointOpenWaitScenarios;
use BuiltByBerry\LaravelSwarm\Tests\Support\InStepWaitRetryScenarios;
use Illuminate\Concurrency\ConcurrencyManager;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;

/**
 * #658 on MySQL and Postgres: the Feature scenarios (CheckpointOpenWaitScenarios), and a
 * close made inside an application transaction whose snapshot predates the checkpoint.
 *
 * The database is shared and not refreshed: every case is scoped to the run it creates.
 */
pest()->group('process-concurrency', 'skip-locked-real-db');

// Built by free functions, so each serializes to the worker process without this file.
function checkpointOpenWaitStep(string $runId, string $dir): Closure
{
    return static fn (): array => CheckpointCloserWorker::checkpointAfterSnapshot($runId, 0, $dir);
}

function checkpointOpenWaitSignaller(string $runId, string $dir): Closure
{
    return static fn (): array => CheckpointCloserWorker::signalInOlderSnapshot($runId, $dir);
}

beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('#658 real-engine cases require a shared mysql/pgsql connection; current driver: '.DB::connection()->getDriverName().'.');
    }

    CheckpointOpenWaitScenarios::setUp();
});

test('real engine: a step that checkpoints with a wait open stays waiting, and closing the wait dispatches the next step once (#658)', function (string $topology, string $closer): void {
    CheckpointOpenWaitScenarios::heldUntilClosed($topology, $closer);
})->with(array_keys(InStepWaitRetryScenarios::topologies()))->with(CheckpointOpenWaitScenarios::closers());

test('real engine: with eager dispatch on, nothing is pushed until the wait closes, then the next step is pushed once (#658)', function (string $closer): void {
    CheckpointOpenWaitScenarios::setUp(eager: true);

    CheckpointOpenWaitScenarios::heldUntilClosed('sequential', $closer);
})->with(CheckpointOpenWaitScenarios::closers());

test('real engine: a run held by two waits is released by the last close, not the first (#658)', function (): void {
    CheckpointOpenWaitScenarios::twoOpenWaits();
});

test('real engine: a checkpoint with no counted open wait dispatches the next step as before (#658)', function (string $case): void {
    CheckpointOpenWaitScenarios::notHeld($case);
})->with(['no wait', 'count drifted high', 'waits not counted']);

test('real engine: a run that does not count its waits is held for one its step opened (#638)', function (string $closer, bool $fromTheStart): void {
    CheckpointOpenWaitScenarios::uncountedRunIsHeld('sequential', $closer, $fromTheStart);
})->with(CheckpointOpenWaitScenarios::closers())->with(['not counted from the start' => true, 'stops counting while the step runs' => false]);

test('real engine: a wait of a run that does not count them closes before the checkpoint, and the step keeps its result (#638)', function (bool $afterTheStepIsRecorded): void {
    CheckpointOpenWaitScenarios::uncountedWaitClosesBeforeCheckpoint($afterTheStepIsRecorded, true);
})->with(['while the step runs' => false, 'after the step is recorded' => true]);

test('real engine: a held run that is paused goes on once its wait is closed and it is resumed (#658)', function (bool $closedWhilePaused): void {
    CheckpointOpenWaitScenarios::pausedWhileHeld($closedWhilePaused);
})->with(['closed while paused' => true, 'closed after resume' => false]);

test('real engine: a required child that fails fails a parent held by another wait (#658)', function (): void {
    CheckpointOpenWaitScenarios::requiredChildFails();
});

test('real engine: a required child that fails before its parent checkpoints fails a parent left waiting (#638)', function (bool $declaredWait): void {
    CheckpointOpenWaitScenarios::requiredChildFailsBeforeCheckpoint($declaredWait);
})->with(['another wait the step opened' => false, 'a wait the swarm declares' => true]);

test('real engine: a run already moved past an open wait is held at its next checkpoint, and a signal with a new key releases it (#658)', function (): void {
    CheckpointOpenWaitScenarios::waitLeftOpenBeforeUpgrade();
});

test('real engine: a run held at a loop back-edge starts its next pass once the wait closes (#658)', function (): void {
    CheckpointOpenWaitScenarios::heldAtLoopBackEdge();
});

test('real engine: a held run whose wait is closed inside an application transaction older than the checkpoint dispatches its next step once (#658)', function (): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable('checkpoint-open-wait-658')->runId;
    $dir = sys_get_temp_dir().'/laravel-swarm-checkpoint-open-wait-'.bin2hex(random_bytes(6));
    mkdir($dir, 0777, true);

    try {
        [$step, $signaller] = app(ConcurrencyManager::class)->driver('process')->run([
            checkpointOpenWaitStep($runId, $dir),
            checkpointOpenWaitSignaller($runId, $dir),
        ]);
    } finally {
        (new Filesystem)->deleteDirectory($dir);
    }

    expect($step['status'])->toBe('waiting')
        ->and((int) $step['next_step_index'])->toBe(1)
        ->and($signaller)->toBe(['before' => 0, 'after' => DB::connection()->getDriverName() === 'mysql' ? 0 : 1, 'accepted' => true])
        ->and(InStepWaitRetryScenarios::stepEntries($runId, 1))->toBe(1)
        ->and(InStepWaitRetryScenarios::run($runId)['status'])->toBe('pending');
});
