<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Tests\Support\TerminalHistoryNestedCloseScenarios;

/**
 * #737: a child outcome delivered while a run is failing or being cancelled keeps both the
 * outcome and the run's own terminal history. Before this, the closer's history sync wrote
 * the terminal status with no finish, so the writer's own finishing write found an ended
 * history and was refused: the history kept no finish time, a failure kept no error, and its
 * catch callbacks were never armed. The same cases run on MySQL and Postgres in
 * ProcessConcurrency/DurableTerminalHistoryNestedCloseRealDbTest.
 */
beforeEach(function (): void {
    TerminalHistoryNestedCloseScenarios::setUp();
});

afterEach(function (): void {
    TerminalHistoryNestedCloseScenarios::tearDown();
});

test('a child outcome delivered inside a terminal writer keeps the outcome and the terminal history', function (string $writer, string $at): void {
    TerminalHistoryNestedCloseScenarios::assertNestedCloseKeepsTerminalHistory($writer, $at);
})->with(TerminalHistoryNestedCloseScenarios::WRITERS)->with(TerminalHistoryNestedCloseScenarios::NEST_POINTS);

test('a fail on a reused run id writes its own finish and error', function (): void {
    TerminalHistoryNestedCloseScenarios::assertReusedRunIdFailWritesItsOwnFinish();
});

test('a child outcome after a real finish leaves the history unchanged', function (string $writer): void {
    TerminalHistoryNestedCloseScenarios::assertCloseAfterRealFinishLeavesHistory($writer);
})->with(TerminalHistoryNestedCloseScenarios::WRITERS);
