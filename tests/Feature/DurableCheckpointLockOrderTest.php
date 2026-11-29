<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeHierarchicalFullSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeStaticHierarchicalChainSwarm;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * A durable step's checkpoint writes the run row first, then the context row, then the
 * history row: the order every wait closer takes (#655). The real-engine race, where the
 * old order (history first) deadlocked with a closer holding the run row, is proven on
 * MySQL and Postgres by tests/ProcessConcurrency/DurableCheckpointCloserLockOrderTest.php;
 * SQLite takes one database-wide write lock and has no row-lock wait graph, so on SQLite the
 * order is checked from the statements the checkpoint transaction runs.
 */
beforeEach(function (): void {
    config()->set('swarm.persistence.driver', 'database');
    config()->set('queue.connections.durable-test', ['driver' => 'null']);
    config()->set('swarm.durable.queue.connection', 'durable-test');
    config()->set('swarm.durable.queue.name', 'swarm-durable');

    foreach ([ContextStore::class, ArtifactRepository::class, RunHistoryStore::class, DurableRunStore::class, SwarmRunner::class, DurableSwarmManager::class] as $abstract) {
        app()->forgetInstance($abstract);
    }

    Artisan::call('migrate:fresh', ['--database' => 'testing']);

    FakeResearcher::fake(static fn (): string => 'research-out');
    FakeWriter::fake(static fn (): string => 'writer-out');
    FakeEditor::fake(static fn (): string => 'editor-out');
    FakeHierarchicalCoordinator::fake(static fn (): array => [
        'start_at' => 'writer_node',
        'nodes' => [
            'writer_node' => ['type' => 'worker', 'agent' => FakeWriter::class, 'prompt' => 'writer-task', 'next' => 'editor_node'],
            'editor_node' => ['type' => 'worker', 'agent' => FakeEditor::class, 'prompt' => 'editor-task', 'next' => 'finish_node'],
            'finish_node' => ['type' => 'finish', 'output_from' => 'editor_node'],
        ],
    ]);
});

/**
 * Run step 0 of the run through the real step job and return the SQL of every statement
 * its checkpoint transaction ran (between the checkpoint's before and after seams).
 *
 * @return list<string>
 */
function checkpointLockOrderStatements(string $runId): array
{
    $manager = app(DurableSwarmManager::class);
    $recording = false;
    $statements = [];

    DB::listen(static function (QueryExecuted $query) use (&$recording, &$statements): void {
        if ($recording) {
            $statements[] = $query->sql;
        }
    });
    $manager->beforeStepCheckpointForTesting(static function () use (&$recording): void {
        $recording = true;
    });
    $manager->afterStepCheckpointForTesting(static function () use (&$recording): void {
        $recording = false;
    });

    (new AdvanceDurableSwarm($runId, 0))->handle($manager);

    expect(DB::table('swarm_durable_runs')->where('run_id', $runId)->value('next_step_index'))->toBe(1);

    return $statements;
}

/**
 * @param  list<string>  $statements
 */
function checkpointLockOrderFirst(array $statements, string $verb, string $table): int
{
    foreach ($statements as $index => $sql) {
        if (preg_match('/^\s*'.$verb.'\b.*"'.$table.'"/is', $sql) === 1) {
            return $index;
        }
    }

    throw new RuntimeException("No [{$verb}] on [{$table}] in the checkpoint transaction: ".json_encode($statements));
}

/**
 * The first statement of the checkpoint transaction is the guarded write of the run row,
 * and the history row is written only after it.
 *
 * @param  list<string>  $statements
 */
function checkpointLockOrderAssertRunFirst(array $statements): void
{
    expect($statements)->not->toBe([])
        ->and($statements[0])->toMatch('/^\s*update\s+"swarm_durable_runs"/i', json_encode($statements))
        ->and(checkpointLockOrderFirst($statements, 'update', 'swarm_run_histories'))->toBeGreaterThan(0);
}

test('a sequential checkpoint writes the run row first and the history row after it', function (): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable('sequential-durable-task')->runId;

    checkpointLockOrderAssertRunFirst(checkpointLockOrderStatements($runId));
});

test('a generated hierarchical checkpoint writes the run row, then the context row, then the history row', function (): void {
    $runId = FakeHierarchicalFullSwarm::make()->dispatchDurable('hierarchical-durable-task')->runId;

    $statements = checkpointLockOrderStatements($runId);

    checkpointLockOrderAssertRunFirst($statements);
    expect(checkpointLockOrderFirst($statements, 'insert', 'swarm_contexts'))
        ->toBeLessThan(checkpointLockOrderFirst($statements, 'update', 'swarm_run_histories'), json_encode($statements));
});

test('a static hierarchical checkpoint writes the run row, then the context row, then the history row', function (): void {
    $runId = FakeStaticHierarchicalChainSwarm::make()->dispatchDurable('static-hierarchical-durable-task')->runId;

    $statements = checkpointLockOrderStatements($runId);

    checkpointLockOrderAssertRunFirst($statements);
    expect(checkpointLockOrderFirst($statements, 'insert', 'swarm_contexts'))
        ->toBeLessThan(checkpointLockOrderFirst($statements, 'update', 'swarm_run_histories'), json_encode($statements));
});
