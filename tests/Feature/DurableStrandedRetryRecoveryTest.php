<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Tests\Support\InStepWaitRetryScenarios;
use BuiltByBerry\LaravelSwarm\Tests\Support\StrandedRetryRecoveryScenarios;
use Illuminate\Support\Carbon;

afterEach(function (): void {
    Carbon::setTestNow();
});

test('recovers a stranded retry once lease and grace expire (#657)', function (string $topology, bool $running, int $delay): void {
    StrandedRetryRecoveryScenarios::recover($topology, $running, $delay);
})->with(StrandedRetryRecoveryScenarios::TOPOLOGIES)
    ->with(StrandedRetryRecoveryScenarios::CRASH_POSITIONS)
    ->with(InStepWaitRetryScenarios::delays());
