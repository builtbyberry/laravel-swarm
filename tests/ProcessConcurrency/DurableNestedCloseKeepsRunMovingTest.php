<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Tests\Support\NestedCloseScenarios;
use Illuminate\Support\Facades\DB;

/**
 * #729 on MySQL and Postgres: the Feature scenarios (NestedCloseScenarios).
 *
 * The database is shared and not refreshed: every case is scoped to the run it creates.
 */
pest()->group('process-concurrency', 'skip-locked-real-db');

beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('#729 real-engine cases require a shared mysql/pgsql connection; current driver: '.DB::connection()->getDriverName().'.');
    }

    NestedCloseScenarios::setUp();
});

test('real engine: a close of the run\'s last open wait nested in another close moves the run on and runs its next step once (#729)', function (string $outer, bool $eager): void {
    NestedCloseScenarios::setUp(eager: $eager);

    NestedCloseScenarios::lastOpenWait($outer);
})->with(NestedCloseScenarios::closers())->with(['eager dispatch off' => false, 'eager dispatch on' => true]);

test('real engine: a run that does not count its waits moves on too (#729)', function (string $outer): void {
    NestedCloseScenarios::lastOpenWait($outer, counted: false);
})->with(NestedCloseScenarios::closers());

test('real engine: with a third wait open the run keeps waiting on it, as before (#729)', function (string $outer, bool $counted): void {
    NestedCloseScenarios::thirdWaitOpen($outer, $counted);
})->with(NestedCloseScenarios::closers())->with(['counted' => true, 'not counted' => false]);

test('real engine: a nested close that stops the run counting its waits moves the run on (#729)', function (): void {
    NestedCloseScenarios::nestedCloseStopsTheCount();
});

test('real engine: a close nested after the next-timed-wait read moves the run on (#729)', function (): void {
    NestedCloseScenarios::nestedAfterNextTimedWaitRead();
});
