<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Tests\Support\InStepWaitRetryScenarios;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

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

test('a retry with no open wait is scheduled exactly as before (#653)', function (int $delay, string $count): void {
    InStepWaitRetryScenarios::noOpenWait($delay, $count);
})->with(InStepWaitRetryScenarios::delays())->with(['counted waits' => 'counted', 'uncounted waits' => 'uncounted', 'a count drifted high' => 'drifted']);

test('a held retry whose deadline passes while its close waits for the run lock is dispatched once, by the close (#653)', function (): void {
    InStepWaitRetryScenarios::deadlinePassesDuringTheClose();
});

test('a retry held by a wait that times out is dispatched once (#653)', function (int $delay): void {
    InStepWaitRetryScenarios::heldUntilClosed('sequential', 'timeout', $delay);
})->with(InStepWaitRetryScenarios::delays());

test('a retry is held by a wait on a run whose waits are not counted (#653)', function (): void {
    InStepWaitRetryScenarios::uncountedWaits();
});

test('a held retry logs that it waits for the open wait, and a retry with no open wait does not (#653)', function (): void {
    Log::spy();

    InStepWaitRetryScenarios::twoOpenWaits();

    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === "Durable swarm step retry held until the run's open wait closes." && $context['retry_attempt'] === 1 && $context['step_index'] === 1)->once();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => $message === 'Durable swarm step failed — scheduling retry.')->once();
});

test('a retry with no open wait logs no hold (#653)', function (): void {
    Log::spy();

    InStepWaitRetryScenarios::noOpenWait(0);

    Log::shouldNotHaveReceived('info', fn (string $message): bool => str_contains($message, 'retry held'));
});
