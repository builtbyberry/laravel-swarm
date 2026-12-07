<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Compaction\SwarmCompactor;
use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableBranch;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\CompactSwarmRun;
use BuiltByBerry\LaravelSwarm\Jobs\InvokeSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\ResumeQueuedHierarchicalSwarm;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseColdArchiveDriver;
use BuiltByBerry\LaravelSwarm\Persistence\TieredStreamEventStore;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\QueuedHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\BatchingStreamEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FlakyStreamEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\PlainStreamEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FanOutFinishStreamingSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FinalNodeBatchingStreamingSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FinalNodeUnpinnedSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\HierarchicalBatchingStreamingSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\ParallelDurableStreamingSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\StaticHierarchicalBatchingStreamingSwarm;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
 * A durable streaming run's final node is sealed like every other node (#678).
 *
 * The terminal step completes the run instead of checkpointing it, so before
 * #678 it wrote no seal barrier: the last node's events stayed above every
 * barrier and were never graduated by compaction.
 */

function configureFinalNodeSealRuntime(): void
{
    config()->set('swarm.persistence.driver', 'database');
    config()->set('queue.connections.durable-test', ['driver' => 'null']);
    config()->set('swarm.durable.queue.connection', 'durable-test');
    config()->set('swarm.durable.queue.name', 'swarm-durable');

    foreach ([
        ContextStore::class,
        ArtifactRepository::class,
        RunHistoryStore::class,
        DurableRunStore::class,
        SwarmRunner::class,
        DurableSwarmManager::class,
    ] as $abstract) {
        app()->forgetInstance($abstract);
    }
}

/** Drive a durable run, branches included, until it stops at a terminal status. */
function driveFinalNodeSealRun(string $runId): array
{
    $manager = app(DurableSwarmManager::class);
    $guard = 0;

    while (! in_array(($current = $manager->find($runId))['status'], ['completed', 'failed', 'cancelled'], true)) {
        if ($guard++ > 50) {
            throw new RuntimeException('Final-node seal run did not converge.');
        }

        if ($current['status'] === 'waiting') {
            foreach (app(DurableRunStore::class)->branchesFor($runId, $current['current_node_id']) as $branch) {
                if (in_array(($branch['status'] ?? null), ['pending', null], true)) {
                    (new AdvanceDurableBranch($runId, $branch['branch_id']))->handle($manager);
                }
            }

            continue;
        }

        (new AdvanceDurableSwarm($runId, (int) $current['next_step_index']))->handle($manager);
    }

    return $manager->find($runId);
}

function finalNodeSealBarriers(string $runId): int
{
    return DB::table('swarm_stream_events')->where('run_id', $runId)
        ->where('event_type', 'swarm_causal_seal_barrier')->count();
}

function finalNodeSealLastBarrierId(string $runId): int
{
    return (int) DB::table('swarm_stream_events')->where('run_id', $runId)
        ->where('event_type', 'swarm_causal_seal_barrier')->max('id');
}

function finalNodeSealMaxNodeRowId(string $runId, string $nodeId): int
{
    return (int) DB::table('swarm_stream_events')->where('run_id', $runId)->where('node_id', $nodeId)
        ->where('event_type', '!=', 'swarm_causal_seal_barrier')->max('id');
}

/** @return list<array{0: string, 1: ?string, 2: ?int}> */
function finalNodeSealReplay(string $runId): array
{
    $sequence = [];

    foreach (app(TieredStreamEventStore::class)->events($runId) as $event) {
        $sequence[] = [$event->type(), $event->toArray()['node_id'] ?? null, $event->attemptEpoch];
    }

    return $sequence;
}

beforeEach(function () {
    configureFinalNodeSealRuntime();
    Artisan::call('migrate:fresh', ['--database' => 'testing']);
    BatchingStreamEditor::reset();
});

test('a sequential run\'s final step is sealed when the run completes, above all of its events', function (bool $batching) {
    if ($batching) {
        config()->set('swarm.durable.stream_batching', ['enabled' => true, 'max_events' => 50, 'max_bytes' => 262144, 'max_age_ms' => 600_000]);
    }
    BatchingStreamEditor::reset(deltas: 4); // no TextEnd: under batching only the flush writes them

    $runId = FinalNodeBatchingStreamingSwarm::make()->dispatchDurable('final-task')->runId;

    expect(driveFinalNodeSealRun($runId)['status'])->toBe('completed');

    $finalRows = DB::table('swarm_stream_events')->where('run_id', $runId)->where('node_id', 'step:1')
        ->where('event_type', 'swarm_text_delta')->count();

    expect($finalRows)->toBe(4)
        ->and(finalNodeSealBarriers($runId))->toBe(2)
        ->and(finalNodeSealLastBarrierId($runId))->toBeGreaterThan(finalNodeSealMaxNodeRowId($runId, 'step:1'));
})->with(['batching off' => false, 'batching on' => true]);

test('a hierarchical run\'s final worker is sealed when the run completes', function (string $swarm) {
    BatchingStreamEditor::reset(deltas: 4);
    FakeHierarchicalCoordinator::fake([[
        'start_at' => 'writer_node',
        'nodes' => [
            'writer_node' => ['type' => 'worker', 'agent' => PlainStreamEditor::class, 'prompt' => 'writer-task', 'next' => 'editor_node'],
            'editor_node' => ['type' => 'worker', 'agent' => BatchingStreamEditor::class, 'prompt' => 'editor-task', 'next' => 'finish'],
            'finish' => ['type' => 'finish', 'output_from' => 'editor_node'],
        ],
    ]]);

    $runId = $swarm::make()->dispatchDurable('final-task')->runId;

    expect(driveFinalNodeSealRun($runId)['status'])->toBe('completed')
        ->and(finalNodeSealMaxNodeRowId($runId, 'editor_node'))->toBeGreaterThan(0)
        ->and(finalNodeSealLastBarrierId($runId))->toBeGreaterThan(finalNodeSealMaxNodeRowId($runId, 'editor_node'));
})->with([
    'generated hierarchy' => [HierarchicalBatchingStreamingSwarm::class],
    'static hierarchy' => [StaticHierarchicalBatchingStreamingSwarm::class],
]);

test('a hierarchical fan-out whose join completes the run seals its branches', function () {
    BatchingStreamEditor::reset(deltas: 4);

    $runId = FanOutFinishStreamingSwarm::make()->dispatchDurable('fan-out-task')->runId;

    expect(driveFinalNodeSealRun($runId)['status'])->toBe('completed');

    $lastBarrier = finalNodeSealLastBarrierId($runId);

    expect(finalNodeSealMaxNodeRowId($runId, 'research_node'))->toBeGreaterThan(0)
        ->and(finalNodeSealMaxNodeRowId($runId, 'write_node'))->toBeGreaterThan(0)
        ->and($lastBarrier)->toBeGreaterThan(finalNodeSealMaxNodeRowId($runId, 'research_node'))
        ->and($lastBarrier)->toBeGreaterThan(finalNodeSealMaxNodeRowId($runId, 'write_node'));
});

test('with the kill switch off, the final step still runs blocking and is still sealed', function () {
    config()->set('swarm.durable.streaming_enabled', false);

    $runId = FinalNodeBatchingStreamingSwarm::make()->dispatchDurable('final-task')->runId;

    expect(driveFinalNodeSealRun($runId)['status'])->toBe('completed')
        ->and(BatchingStreamEditor::$attempts)->toBe(0)
        ->and(finalNodeSealBarriers($runId))->toBe(2);
});

test('a run that never pinned durable streaming writes no seal when it completes', function () {
    $runId = FinalNodeUnpinnedSequentialSwarm::make()->dispatchDurable('final-task')->runId;

    expect(driveFinalNodeSealRun($runId)['status'])->toBe('completed')
        ->and(DB::table('swarm_stream_events')->where('run_id', $runId)->count())->toBe(0);
});

test('a final step whose lease is lost before completion writes no seal', function () {
    BatchingStreamEditor::reset(deltas: 4);

    $runId = FinalNodeBatchingStreamingSwarm::make()->dispatchDurable('final-task')->runId;
    BatchingStreamEditor::$midStream = fn () => DB::table('swarm_durable_runs')->where('run_id', $runId)
        ->update(['execution_token' => 'another-worker']);
    $manager = app(DurableSwarmManager::class);

    (new AdvanceDurableSwarm($runId, 0))->handle($manager);
    expect(finalNodeSealBarriers($runId))->toBe(1);

    (new AdvanceDurableSwarm($runId, 1))->handle($manager);

    expect($manager->find($runId)['status'])->not->toBe('completed')
        ->and(finalNodeSealBarriers($runId))->toBe(1);
});

test('a top-level parallel run still completes with its branch events unsealed (documented exception)', function () {
    FlakyStreamEditor::reset(failuresBeforeSuccess: 0);

    $runId = ParallelDurableStreamingSwarm::make()->dispatchDurable('branch-task')->runId;

    expect(driveFinalNodeSealRun($runId)['status'])->toBe('completed')
        ->and(DB::table('swarm_stream_events')->where('run_id', $runId)->whereNotNull('node_id')->count())->toBeGreaterThan(0)
        ->and(finalNodeSealBarriers($runId))->toBe(0);
});

test('compaction graduates a completed run\'s final node, and the tiered read is unchanged', function () {
    BatchingStreamEditor::reset(deltas: 4, textEnd: true);

    $runId = FinalNodeBatchingStreamingSwarm::make()->dispatchDurable('final-task')->runId;
    expect(driveFinalNodeSealRun($runId)['status'])->toBe('completed');

    $lastBarrier = finalNodeSealLastBarrierId($runId);
    $before = finalNodeSealReplay($runId);

    expect($lastBarrier)->toBeGreaterThan(finalNodeSealMaxNodeRowId($runId, 'step:1'));

    $guard = 0;
    do {
        (new CompactSwarmRun($runId))->handle(app(SwarmCompactor::class));
    } while (app(DatabaseColdArchiveDriver::class)->basePointer($runId) < $lastBarrier && $guard++ < 5);

    expect(app(DatabaseColdArchiveDriver::class)->basePointer($runId))->toBe($lastBarrier)
        ->and(DB::table('swarm_stream_events')->where('run_id', $runId)->where('node_id', 'step:1')->count())->toBe(0)
        ->and(finalNodeSealReplay($runId))->toBe($before);
});

test('a queued hierarchical fan-out whose join completes the run seals its branches (multi_worker)', function () {
    config()->set('queue.default', 'null');
    config()->set('swarm.queue.hierarchical_parallel.coordination', 'multi_worker');
    app()->forgetInstance(QueuedHierarchicalCoordinator::class);
    BatchingStreamEditor::reset(deltas: 4);
    FakeHierarchicalCoordinator::fake([[
        'start_at' => 'fan_out',
        'nodes' => [
            'fan_out' => ['type' => 'parallel', 'branches' => ['research_node', 'write_node'], 'next' => 'finish'],
            'research_node' => ['type' => 'worker', 'agent' => BatchingStreamEditor::class, 'prompt' => 'research-task'],
            'write_node' => ['type' => 'worker', 'agent' => PlainStreamEditor::class, 'prompt' => 'write-task'],
            'finish' => ['type' => 'finish', 'output_from' => 'research_node'],
        ],
    ]]);

    $runId = 'final-seal-queued-1';
    (new InvokeSwarm(HierarchicalBatchingStreamingSwarm::class, RunContext::from('queued-task', $runId)->toQueuePayload()))
        ->handle(app(SwarmRunner::class));

    expect((bool) DB::table('swarm_durable_runs')->where('run_id', $runId)->value('durable_streaming'))->toBeTrue();

    $manager = app(DurableSwarmManager::class);
    foreach (DB::table('swarm_durable_branches')->where('run_id', $runId)->orderBy('step_index')->get() as $branch) {
        (new AdvanceDurableBranch($runId, (string) $branch->branch_id))->handle($manager);
    }
    expect(finalNodeSealBarriers($runId))->toBe(0);

    (new ResumeQueuedHierarchicalSwarm($runId))->handle(app(QueuedHierarchicalCoordinator::class));

    expect(app(RunHistoryStore::class)->find($runId)['status'])->toBe('completed')
        ->and($manager->find($runId)['status'])->toBe('completed')
        ->and(finalNodeSealMaxNodeRowId($runId, 'research_node'))->toBeGreaterThan(0)
        ->and(finalNodeSealMaxNodeRowId($runId, 'write_node'))->toBeGreaterThan(0)
        ->and(finalNodeSealBarriers($runId))->toBe(1)
        ->and(finalNodeSealLastBarrierId($runId))->toBeGreaterThan(finalNodeSealMaxNodeRowId($runId, 'research_node'))
        ->and(finalNodeSealLastBarrierId($runId))->toBeGreaterThan(finalNodeSealMaxNodeRowId($runId, 'write_node'));
});

test('completing a queued-hierarchical coordination run with no durable row is a no-op', function () {
    app(DurableSwarmManager::class)->completeQueueHierarchicalCoordination('missing-run-id');

    expect(DB::table('swarm_stream_events')->count())->toBe(0);
});
