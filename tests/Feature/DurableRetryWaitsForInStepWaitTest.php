<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Tests\Support\InStepWaitRetryScenarios;
use Illuminate\Support\Facades\Artisan;

/**
 * #653: a durable step that opens a wait (wait() or a child-swarm dispatch) and then
 * throws a retryable exception is not retried until that wait closes, and closing it
 * dispatches the retry once. The scenarios are shared with the real-DB suite
 * (ProcessConcurrency/DurableRetryWaitsForInStepWaitTest) in InStepWaitRetryScenarios.
 */
beforeEach(function (): void {
    InStepWaitRetryScenarios::setUp();

    Artisan::call('migrate:fresh', ['--database' => 'testing']);
});

test('a step that opens a wait and then fails is retried once, after the wait closes (#653)', function (string $topology, string $kind, int $delay): void {
    InStepWaitRetryScenarios::heldUntilClosed($topology, $kind, $delay);
})->with(array_keys(InStepWaitRetryScenarios::topologies()))->with(InStepWaitRetryScenarios::waitKinds())->with(InStepWaitRetryScenarios::delays());

test('with eager dispatch on, closing the wait dispatches the held retry once (#653)', function (string $kind): void {
    InStepWaitRetryScenarios::setUp(eager: true);

    InStepWaitRetryScenarios::heldUntilClosed('sequential', $kind, 0);
})->with(InStepWaitRetryScenarios::waitKinds());

test('a delayed retry whose deadline passes while its wait is open is dispatched once, by the close (#653)', function (): void {
    InStepWaitRetryScenarios::deadlinePassesWhileWaiting();
});

test('a retry held by two waits is released by the last close, not the first (#653)', function (): void {
    InStepWaitRetryScenarios::twoOpenWaits();
});

test('a retry is held when the step threw after its wait was created and before history moved to waiting (#653)', function (): void {
    InStepWaitRetryScenarios::openerGap();
});

test('a retry with no open wait is scheduled exactly as before (#653)', function (int $delay): void {
    InStepWaitRetryScenarios::noOpenWait($delay);
})->with(InStepWaitRetryScenarios::delays());

test('a retry held by a wait that times out is dispatched once (#653)', function (int $delay): void {
    InStepWaitRetryScenarios::heldUntilClosed('sequential', 'timeout', $delay);
})->with(InStepWaitRetryScenarios::delays());

test('a retry is held by a wait on a run whose waits are not counted (#653)', function (): void {
    InStepWaitRetryScenarios::uncountedWaits();
});
