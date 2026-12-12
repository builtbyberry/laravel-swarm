<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Tests\Support\InStepWaitRetryScenarios;
use BuiltByBerry\LaravelSwarm\Tests\Support\StrandedRetryRecoveryScenarios;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Each case scopes every query and recovery sweep to its own run because the database is shared and is not refreshed.
 */
pest()->group('process-concurrency', 'skip-locked-real-db');

beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('#657 real-engine cases require a shared mysql/pgsql connection; current driver: '.DB::connection()->getDriverName().'.');
    }
});

afterEach(function (): void {
    Carbon::setTestNow();
});

test('recovers a stranded retry once lease and grace expire (#657)', function (string $topology, bool $running, int $delay): void {
    StrandedRetryRecoveryScenarios::recover($topology, $running, $delay);
})->with(StrandedRetryRecoveryScenarios::TOPOLOGIES)
    ->with(StrandedRetryRecoveryScenarios::CRASH_POSITIONS)
    ->with(InStepWaitRetryScenarios::delays());
