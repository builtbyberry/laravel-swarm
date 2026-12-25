<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * A MySQL connection whose charset has no 4-byte characters returns `?` for an emoji in a
 * JSON column. The condition a context write lands under (#733) must still match the row.
 *
 * The database is shared and not refreshed: every query is scoped to the run a case
 * creates.
 */
pest()->group('process-concurrency', 'skip-locked-real-db');

beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('Requires a shared mysql/pgsql connection; current driver: '.DB::connection()->getDriverName().'.');
    }

    config()->set('swarm.persistence.driver', 'database');
    config()->set('swarm.durable.queue.connection', 'durable-test');
    Queue::fake();
    FakeResearcher::fake(['research']);
    FakeWriter::fake(['draft']);
    FakeEditor::fake(['final']);
});

test('real engine: a run with an emoji in its metadata or a signal completes on a connection without 4-byte characters', function (string $charset): void {
    if (DB::connection()->getDriverName() === 'mysql') {
        // On the connection itself: a second one would leave services holding the first.
        DB::statement("set names {$charset}");
        (function () use ($charset): void {
            $this->config['charset'] = $charset;
        })->call(DB::connection());
    }

    $manager = app(DurableSwarmManager::class);
    $runId = 'utf8-'.bin2hex(random_bytes(6));

    FakeSequentialSwarm::make()->dispatchDurable(new RunContext($runId, 'task', [], ['customer' => 'Zoë 😀']));
    $manager->wait($runId, 'approval');

    expect($manager->signal($runId, 'approval', ['note' => 'yes 😀'])->accepted)->toBeTrue();

    foreach ([0, 1, 2] as $step) {
        (new AdvanceDurableSwarm($runId, $step))->handle($manager);
    }

    expect(DB::table('swarm_durable_runs')->where('run_id', $runId)->value('status'))->toBe('completed')
        ->and(DB::table('swarm_run_histories')->where('run_id', $runId)->value('status'))->toBe('completed');
})->with(['utf8', 'utf8mb3']);
