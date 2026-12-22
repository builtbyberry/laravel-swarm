<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Tests\Support\HistoryNestedCloseScenarios;

// #735: the cases are shared with the real-DB suite (HistoryNestedCloseScenarios).
beforeEach(function (): void {
    HistoryNestedCloseScenarios::setUp();
});

test('the history keeps up with a nested close, and nothing else in it changes (#735)', function (string ...$case): void {
    HistoryNestedCloseScenarios::run(...$case);
})->with(HistoryNestedCloseScenarios::cases());

test('a wait opens on a run whose context is as deep as PHP stores (#735)', function (): void {
    HistoryNestedCloseScenarios::deepContextStillWaits(511);
});
