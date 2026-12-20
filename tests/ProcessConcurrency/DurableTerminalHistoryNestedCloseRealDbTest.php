<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Tests\Support\TerminalHistoryNestedCloseScenarios;
use Illuminate\Support\Facades\DB;

/**
 * #737 on the real engines: a child outcome delivered while a run is failing or being
 * cancelled keeps both the outcome and the run's own terminal history, and an outcome after
 * a real finish leaves the history unchanged. The same cases run on sqlite in
 * Feature/DurableTerminalHistoryNestedCloseTest.
 *
 * The database is shared and not refreshed: every query is scoped to the runs a case
 * creates.
 */
pest()->group('process-concurrency', 'skip-locked-real-db');

beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('#737 real-engine cases require a shared mysql/pgsql connection; current driver: '.DB::connection()->getDriverName().'.');
    }

    TerminalHistoryNestedCloseScenarios::setUp();
});

afterEach(function (): void {
    TerminalHistoryNestedCloseScenarios::tearDown();
});

test('real db: a child outcome delivered inside a terminal writer keeps the outcome and the terminal history', function (string $writer, string $at): void {
    TerminalHistoryNestedCloseScenarios::assertNestedCloseKeepsTerminalHistory($writer, $at);
})->with(TerminalHistoryNestedCloseScenarios::WRITERS)->with(TerminalHistoryNestedCloseScenarios::NEST_POINTS);

test('real db: a fail on a reused run id writes its own finish and error', function (): void {
    TerminalHistoryNestedCloseScenarios::assertReusedRunIdFailWritesItsOwnFinish();
});

test('real db: a child outcome after a real finish leaves the history unchanged', function (string $writer): void {
    TerminalHistoryNestedCloseScenarios::assertCloseAfterRealFinishLeavesHistory($writer);
})->with(TerminalHistoryNestedCloseScenarios::WRITERS);
