<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Tests\Support\HistoryNestedCloseScenarios;
use Illuminate\Support\Facades\DB;

/**
 * #735 on the real engines: the history's conditional write is written per engine, and its
 * reads take locks there. The cases are shared with the sqlite suite. The database is
 * shared and not refreshed: every query is scoped to the runs a case creates.
 */
pest()->group('process-concurrency', 'skip-locked-real-db');

beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('#735 real-engine cases require a shared mysql/pgsql connection; current driver: '.DB::connection()->getDriverName().'.');
    }

    HistoryNestedCloseScenarios::setUp();
});

test('real engine: the history keeps up with a nested close, and nothing else in it changes (#735)', function (string ...$case): void {
    HistoryNestedCloseScenarios::run(...$case);
})->with(HistoryNestedCloseScenarios::cases());

test('real engine: a wait opens on a run with a deep context (#735)', function (): void {
    // MySQL's JSON columns refuse more than 100 levels.
    HistoryNestedCloseScenarios::deepContextStillWaits(DB::connection()->getDriverName() === 'mysql' ? 90 : 511);
});

test('real engine: a dispatch takes no lock on its run row before the row exists (#735)', function (): void {
    HistoryNestedCloseScenarios::dispatchLocksNoMissingRun();
});

test('real engine: resume locks the run, the context and then the history (#735)', function (): void {
    HistoryNestedCloseScenarios::resumeLocksInOrder();
});

// Only Postgres has a lock an UPDATE takes that lets foreign-key checks pass. The case is not
// registered elsewhere, as the real-DB lanes fail on a skipped test.
if (getenv('DB_CONNECTION') === 'pgsql') {
    test('Postgres: an open foreign-key insert blocks no history check (#735)', function (): void {
        HistoryNestedCloseScenarios::openForeignKeyInsertBlocksNoWriter();
    });
}
