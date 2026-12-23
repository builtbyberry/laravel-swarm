<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Tests\Support\QueuedFanOutWaitScenarios as Scenarios;
use Illuminate\Support\Facades\DB;

/**
 * #740 on the real engines: the fan-out's transaction is a real one there, so what is
 * nested in it is read back under MySQL's and Postgres's own isolation and locks. The same
 * cases run on sqlite in Feature/QueuedFanOutNestedWaitTest.
 *
 * The database is shared and not refreshed: every query is scoped to the run a case
 * creates.
 */
pest()->group('process-concurrency', 'skip-locked-real-db');

beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('#740 real-engine cases require a shared mysql/pgsql connection; current driver: '.DB::connection()->getDriverName().'.');
    }

    Scenarios::setUp();
});

afterEach(function (): void {
    Scenarios::tearDown();
});

test('real db: what is nested in a queued fan-out is saved with it and reaches the end of the run (#740)', function (string $what, int $pass): void {
    Scenarios::assertKeptWithTheFanOut($what, $pass);
})->with(Scenarios::nested());

test('real db: a wait or child is refused before the first parallel group is saved, and nothing is written (#740)', function (): void {
    Scenarios::assertRefusedBeforeTheFirstFanOut();
});

test('real db: a stray resume does not overwrite a signal accepted outside a fan-out (#740)', function (): void {
    Scenarios::assertStrayResumeDoesNotOverwriteAnAcceptedSignal();
});

test('real db: a wait opened before the run completes still releases its lease (#740)', function (): void {
    Scenarios::assertCompletionWindowStillReleasesTheLease();
});
