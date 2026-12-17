<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Tests\Support\RepeatedStepInput;
use BuiltByBerry\LaravelSwarm\Tests\Support\StepCloserOutcomes;
use Illuminate\Support\Facades\DB;

/**
 * #726 on the real engines: a sequential step that was recorded and then runs again, because
 * its checkpoint did not commit, receives the input it had. The step saves its usage in one
 * transaction and its output in the checkpoint's, each locking the run row and then the
 * context row; the cases are the Feature suite's (DurableRepeatedStepInputTest).
 *
 * The database is shared and not refreshed: everything is scoped to the runs a test creates.
 */
pest()->group('process-concurrency', 'skip-locked-real-db');

beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('#726 real-engine cases require a shared mysql/pgsql connection; current driver: '.DB::connection()->getDriverName().'.');
    }

    StepCloserOutcomes::setUp();
    config()->set('queue.default', 'null');
});

test('real engine: a recorded step that runs again receives its original input (#726)', function (string $swarm, string $stop, int $index, array $prompts): void {
    RepeatedStepInput::repeats($swarm, $stop, $index, $prompts);
})->with(RepeatedStepInput::cases());
