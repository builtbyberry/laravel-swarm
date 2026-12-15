<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Tests\Support\NestedCloseScenarios;
use Illuminate\Support\Facades\Artisan;

/**
 * #729: the cases are shared with the real-DB suite (ProcessConcurrency) in
 * NestedCloseScenarios.
 */
beforeEach(function (): void {
    NestedCloseScenarios::setUp();

    Artisan::call('migrate:fresh', ['--database' => 'testing']);
});

test('a close of the run\'s last open wait nested in another close moves the run on and runs its next step once (#729)', function (string $outer, bool $eager): void {
    NestedCloseScenarios::setUp(eager: $eager);

    NestedCloseScenarios::lastOpenWait($outer);
})->with(NestedCloseScenarios::closers())->with(['eager dispatch off' => false, 'eager dispatch on' => true]);

test('a run that does not count its waits moves on too (#729)', function (string $outer): void {
    NestedCloseScenarios::lastOpenWait($outer, counted: false);
})->with(NestedCloseScenarios::closers());

test('with a third wait open the run keeps waiting on it, as before (#729)', function (string $outer, bool $counted): void {
    NestedCloseScenarios::thirdWaitOpen($outer, $counted);
})->with(NestedCloseScenarios::closers())->with(['counted' => true, 'not counted' => false]);

test('a nested close that stops the run counting its waits moves the run on (#729)', function (): void {
    NestedCloseScenarios::nestedCloseStopsTheCount();
});

test('a close nested after the next-timed-wait read moves the run on (#729)', function (): void {
    NestedCloseScenarios::nestedAfterNextTimedWaitRead();
});
