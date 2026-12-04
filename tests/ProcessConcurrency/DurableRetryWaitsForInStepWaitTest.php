<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Tests\Support\InStepWaitRetryScenarios;
use Illuminate\Support\Facades\DB;

/**
 * #653 on the real engines: the Feature scenarios (InStepWaitRetryScenarios) on MySQL and
 * Postgres. The retry's hold is decided by its guarded write from the run row it locks,
 * and released by the closer that makes the last wait close, each under that row lock.
 *
 * The database is shared and not refreshed: every query and recovery sweep is scoped to
 * the run a case creates.
 */
pest()->group('process-concurrency', 'skip-locked-real-db');

beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('#653 real-engine cases require a shared mysql/pgsql connection; current driver: '.DB::connection()->getDriverName().'.');
    }

    InStepWaitRetryScenarios::setUp();
});

test('real engine: a step that opens a wait and then fails is retried once, after the wait closes (#653)', function (string $topology, string $kind, int $delay): void {
    InStepWaitRetryScenarios::heldUntilClosed($topology, $kind, $delay);
})->with(array_keys(InStepWaitRetryScenarios::topologies()))->with(InStepWaitRetryScenarios::waitKinds())->with(InStepWaitRetryScenarios::delays());

test('real engine: with eager dispatch on, closing the wait dispatches the held retry once (#653)', function (string $kind): void {
    InStepWaitRetryScenarios::setUp(eager: true);

    InStepWaitRetryScenarios::heldUntilClosed('sequential', $kind, 0);
})->with(InStepWaitRetryScenarios::waitKinds());

test('real engine: a delayed retry whose deadline passes while its wait is open is dispatched once, by the close (#653)', function (): void {
    InStepWaitRetryScenarios::deadlinePassesWhileWaiting();
});

test('real engine: a retry held by two waits is released by the last close, not the first (#653)', function (): void {
    InStepWaitRetryScenarios::twoOpenWaits();
});

test('real engine: a retry is held when the step threw after its wait was created and before history moved to waiting (#653)', function (): void {
    InStepWaitRetryScenarios::openerGap();
});

test('real engine: a retry with no open wait is scheduled exactly as before (#653)', function (int $delay, string $count): void {
    InStepWaitRetryScenarios::noOpenWait($delay, $count);
})->with(InStepWaitRetryScenarios::delays())->with(['counted waits' => 'counted', 'uncounted waits' => 'uncounted', 'a count drifted high' => 'drifted']);

test('real engine: a held retry whose deadline passes while its close waits for the run lock is dispatched once, by the close (#653)', function (): void {
    InStepWaitRetryScenarios::deadlinePassesDuringTheClose();
});

test('real engine: a retry held by a wait that times out is dispatched once (#653)', function (int $delay): void {
    InStepWaitRetryScenarios::heldUntilClosed('sequential', 'timeout', $delay);
})->with(InStepWaitRetryScenarios::delays());

test('real engine: a retry is held by a wait on a run whose waits are not counted (#653)', function (): void {
    InStepWaitRetryScenarios::uncountedWaits();
});
