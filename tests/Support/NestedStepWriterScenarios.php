<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Support;

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmStarted;
use BuiltByBerry\LaravelSwarm\Events\SwarmStepCompleted;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableBranch;
use BuiltByBerry\LaravelSwarm\Jobs\InvokeSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\ResumeQueuedHierarchicalSwarm;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use BuiltByBerry\LaravelSwarm\Responses\SwarmResponse;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableChildSwarmCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableLifecycleController;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableRecoveryCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableRunContext;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableSignalHandler;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableStepExecutionBuilder;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableTopLevelParallelAdvancer;
use BuiltByBerry\LaravelSwarm\Runners\Durable\QueuedHierarchicalDurableCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\DurableRunRecorder;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\QueuedHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\ActiveRunContext;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeReviewer;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeHierarchicalFullSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeParallelSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\InStepWaitRetryChildSwarm;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\TextResponse;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * #730, #735: each durable writer of a run's context and history keeps a close of the same run nested inside
 * its own read and save of the row, in the same transaction (#733 made the writes
 * conditional). Shared by the sqlite Feature suite (DurableNestedContextWriteTest) and the
 * real-DB ProcessConcurrency suite (DurableNestedContextWriteRealDbTest).
 *
 * The matrix is a list of named cases, each a (writer, point, target) tuple that can
 * happen; nothing is skipped at run time:
 * - writer: one physical context write, named by the class::method frames on the stack
 *   (its gates);
 * - point: where in that write the nested action runs (probe()): just after the writer's
 *   locking read of the context row, just before or just after its UPDATE of the row, or
 *   just before or just after its UPDATE of the history (#735);
 * - target: the writer's own run, or another run. The other run is a control: its close is
 *   kept on its own run, and nothing of it reaches the writer's.
 * A point is listed for a writer only where a nested close is lost there without #733 or
 * #735. The writers that change no context themselves (a wait opener, pause, resume, a held
 * checkpoint, a step's start) are listed at their history write alone.
 *
 * The nested action on the writer's own run is what can happen there: a signal of a wait
 * the step opened, a child's outcome once the run is failing or cancelled (a signal is
 * only recorded then), and, inside a queued fan-out, a write committed straight to the row
 * (a signal there is only recorded: queuedSignalOnlyRecorded()).
 *
 * Every agent is faked, and every case creates its own runs: the real-DB database is
 * shared and not refreshed, so every query is scoped to those run ids.
 */
final class NestedStepWriterScenarios
{
    public const READ = 'read';

    public const WRITE = 'write';

    public const AFTER = 'after its write';

    public const HISTORY = 'history write';

    public const HISTORY_AFTER = 'after its history write';

    public const SAME_RUN = 'same run';

    public const OTHER_RUN = 'another run';

    /** The payload of every nested signal. */
    public const PAYLOAD = ['approved_by' => 'nested-730'];

    /** The payload of a write committed straight to the row inside a queued fan-out. */
    public const COMMITTED = ['approved_by' => 'committed-730'];

    private const LOCKING_READ = '/^select (\*|[`"]?metadata[`"]?) from [`"]?swarm_contexts[`"]? /i';

    private const CONTEXT_UPDATE = '/^update [`"]?swarm_contexts[`"]? /i';

    private const HISTORY_UPDATE = '/^update [`"]?swarm_run_histories[`"]? /i';

    /**
     * Hierarchical worker nodes: [the node the step runs, the next node, its output]. Keyed
     * by, and must match, the plans of StepCloserOutcomes::topologies().
     */
    private const HIERARCHICAL_NODES = [
        'dynamic hierarchical worker node (G3)' => ['writer_node', 'editor_node', 'FakeWriter-out'],
        'static hierarchical worker node (G4)' => ['researcher_node', 'writer_node', 'FakeResearcher-out'],
    ];

    public static function setUp(): void
    {
        InStepWaitRetryScenarios::setUp();

        foreach ([ContextStore::class, ArtifactRepository::class, SwarmRunner::class] as $abstract) {
            app()->forgetInstance($abstract);
        }
    }

    /**
     * Every case: name => [writer, point, target].
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function cases(): array
    {
        $cases = [];

        foreach (self::writers() as $writer => $points) {
            foreach ($points as $point) {
                $cases["{$writer}, at its {$point}"] = [$writer, $point, self::SAME_RUN];
            }

            if (in_array(self::READ, $points, true)) {
                $cases["{$writer}, another run's close at its read"] = [$writer, self::READ, self::OTHER_RUN];
            }
        }

        return $cases;
    }

    /**
     * Each writer and the points at which a close of its own run can be nested in it.
     *
     * @return array<string, list<string>>
     */
    public static function writers(): array
    {
        return [
            // Its history is written by the step's checkpoint, which reads the context again.
            'step usage' => [self::READ, self::WRITE],
            'sequential checkpoint' => [self::READ, self::WRITE, self::AFTER, self::HISTORY],
            // By the context's UPDATE the run is marked completed in this transaction, and a
            // signal then closes no wait; a child's outcome is still delivered.
            'completion' => [self::READ],
            'completion, child outcome' => [self::AFTER, self::HISTORY, self::HISTORY_AFTER],
            'child dispatch record' => [self::READ, self::WRITE, self::AFTER, self::HISTORY],
            // The run is moved on before the history write, and a signal then closes no wait.
            'dynamic hierarchical worker node (G3)' => [self::READ, self::WRITE, self::AFTER],
            'static hierarchical worker node (G4)' => [self::READ, self::WRITE, self::AFTER],
            'dynamic hierarchical worker node (G3), child outcome' => [self::HISTORY],
            'static hierarchical worker node (G4), child outcome' => [self::HISTORY],
            'hierarchical fan-out' => [self::READ, self::WRITE, self::AFTER, self::HISTORY],
            'top-level parallel fan-out' => [self::READ, self::WRITE, self::AFTER, self::HISTORY],
            'queued fan-out, branch write' => [self::READ, self::WRITE],
            'queued fan-out, coordinator write' => [self::READ, self::WRITE, self::AFTER, self::HISTORY, self::HISTORY_AFTER],
            'failure' => [self::READ, self::WRITE, self::HISTORY_AFTER],
            'cancellation' => [self::READ, self::WRITE, self::AFTER, self::HISTORY, self::HISTORY_AFTER],
            'immediate cancellation' => [self::READ, self::WRITE, self::AFTER, self::HISTORY, self::HISTORY_AFTER],
            'signal' => [self::AFTER, self::HISTORY],
            'wait timeout' => [self::AFTER, self::HISTORY],
            'child outcome' => [self::AFTER, self::HISTORY],
            'wait opener' => [self::HISTORY],
            'pause' => [self::HISTORY],
            'pause at a step boundary' => [self::HISTORY],
            'resume' => [self::HISTORY],
            'held checkpoint' => [self::HISTORY],
            'step start' => [self::HISTORY],
        ];
    }

    public static function run(string $writer, string $point, string $target): void
    {
        match ($writer) {
            'step usage' => self::stepUsage($point, $target),
            'sequential checkpoint' => self::sequentialCheckpoint($point, $target),
            'completion' => self::completion($point, $target),
            'child dispatch record' => self::childDispatch($point, $target),
            'dynamic hierarchical worker node (G3)',
            'static hierarchical worker node (G4)' => self::hierarchicalCheckpoint($writer, $point, $target),
            'hierarchical fan-out' => self::hierarchicalFanOut($point, $target),
            'top-level parallel fan-out' => self::parallelFanOut($point, $target),
            'queued fan-out, branch write',
            'queued fan-out, coordinator write' => self::queuedFanOut($writer, $point, $target),
            'failure', 'cancellation', 'immediate cancellation' => self::terminal($writer, $point, $target),
            'completion, child outcome' => self::completionWithChild($point),
            'dynamic hierarchical worker node (G3), child outcome',
            'static hierarchical worker node (G4), child outcome' => self::hierarchicalCheckpointWithChild(substr($writer, 0, -strlen(', child outcome')), $point),
            'signal', 'wait timeout', 'child outcome' => self::closer($writer, $point),
            'wait opener', 'resume', 'held checkpoint' => self::publisherWithSignal($writer, $point),
            'pause', 'pause at a step boundary', 'step start' => self::publisherWithChild($writer, $point),
            default => throw new RuntimeException("No #730 writer [{$writer}]."),
        };
    }

    // ---------------------------------------------------------------- writers

    /**
     * DurableStepExecutionBuilder::persistStepContext(): a step's usage, written to the
     * context's metadata alone just after the step ran, before its checkpoint.
     */
    private static function stepUsage(string $point, string $target): void
    {
        [$runId, $other] = self::sequentialRun(FakeWriter::class, $target);
        self::advance($runId, 0);

        $atStepEnd = null;
        Event::listen(SwarmStepCompleted::class, static function (SwarmStepCompleted $event) use ($runId, &$atStepEnd): void {
            if ($event->runId === $runId && $event->index === 1 && $atStepEnd === null) {
                $atStepEnd = self::contextRow($runId);
            }
        });

        $probe = self::advanceWithSignal($runId, 1, $point, [[DurableStepExecutionBuilder::class, 'persistStepContext']], $other ?? $runId);

        // The usage write, before the checkpoint: the usage of both steps (1 + 10 input
        // tokens), and still the previous step's output.
        expect($atStepEnd)->toBeArray()
            ->and($atStepEnd['metadata']['usage']['input_tokens'] ?? null)->toBe(11, 'usage at the step\'s end')
            ->and($atStepEnd['data']['last_output'] ?? null)->toBe('FakeResearcher-out', 'output at the step\'s end');

        self::expectNestedSignal($probe, $runId, $other);

        if ($other === null) {
            self::expectBIn($atStepEnd['metadata'] ?? [], self::signalId($runId), 'context at the step\'s end');
        }

        $history = self::history($runId);
        $step = self::historyStep($history, 1);

        expect($step['metadata']['usage']['input_tokens'] ?? null)->toBe(10, 'history step usage')
            ->and($history['metadata']['usage']['input_tokens'] ?? null)->toBe(11, 'history usage');

        self::expectCheckpointed($runId, 1, 'FakeWriter-out');
    }

    /**
     * DurableRunRecorder::checkpointSequential(): the step's whole context, written with
     * the run's cursor.
     */
    private static function sequentialCheckpoint(string $point, string $target): void
    {
        [$runId, $other] = self::sequentialRun(FakeWriter::class, $target);
        self::advance($runId, 0);

        $probe = self::advanceWithSignal($runId, 1, $point, [[DurableRunRecorder::class, 'checkpointSequential']], $other ?? $runId);

        self::expectNestedSignal($probe, $runId, $other);
        self::expectCheckpointed($runId, 1, 'FakeWriter-out');
    }

    /**
     * DurableRunRecorder::complete(): the last step's context, written as the run completes.
     */
    private static function completion(string $point, string $target): void
    {
        [$runId, $other] = self::sequentialRun(FakeEditor::class, $target);
        self::advance($runId, 0);
        self::advance($runId, 1);

        $probe = self::advanceWithSignal($runId, 2, $point, [[DurableRunRecorder::class, 'complete']], $other ?? $runId);

        self::expectNestedSignal($probe, $runId, $other);

        $history = self::history($runId);

        expect(self::runRow($runId)['status'])->toBe('completed')
            ->and($history['status'])->toBe('completed')
            ->and($history['output'])->toBe('FakeEditor-out')
            ->and(self::contextRow($runId)['data']['last_output'] ?? null)->toBe('FakeEditor-out', 'context output')
            ->and($history['context']['data']['last_output'] ?? null)->toBe('FakeEditor-out', 'history context output');
    }

    /**
     * DurableChildSwarmCoordinator::persistChildIntent(): the record that the step
     * dispatched a child, written to the context's metadata alone as the child is
     * dispatched.
     */
    private static function childDispatch(string $point, string $target): void
    {
        $other = $target === self::OTHER_RUN ? self::otherRun() : null;
        $dispatched = new stdClass;

        // The step dispatches its own child either way: on its own run's case it opens `b`
        // first.
        self::fakeAgents(FakeWriter::class, static function (string $runId) use ($other, $dispatched): void {
            if ($other === null) {
                self::openB($runId);
            }

            $dispatched->childRunId = app(DurableSwarmManager::class)->dispatchChildSwarm($runId, InStepWaitRetryChildSwarm::class, 'nested-step-writer-child-730')->childRunId;
            $dispatched->context = self::contextRow($runId)['metadata'] ?? [];
            $dispatched->history = self::history($runId)['metadata'];
        });

        $runId = FakeSequentialSwarm::make()->dispatchDurable('nested-step-writer-730')->runId;
        self::advance($runId, 0);

        $probe = self::advanceWithSignal($runId, 1, $point, [[DurableChildSwarmCoordinator::class, 'persistChildIntent']], $other ?? $runId);

        self::expectNestedSignal($probe, $runId, $other);

        $childRunId = $dispatched->childRunId ?? null;

        expect($childRunId)->toBeString();

        // The record, as the dispatch returned and after the step.
        foreach (['context at the dispatch' => $dispatched->context, 'history at the dispatch' => $dispatched->history, 'context' => self::contextRow($runId)['metadata'] ?? [], 'history' => self::history($runId)['metadata']] as $where => $metadata) {
            expect($metadata['durable_dispatched_child_swarms'] ?? null)->toBe([$childRunId => true], "{$where}: dispatch record");
        }

        if ($other === null) {
            self::expectBIn($dispatched->context, self::signalId($runId), 'context at the dispatch');
            self::expectBIn($dispatched->history, self::signalId($runId), 'history at the dispatch');
        }

        expect(DB::table('swarm_durable_runs')->where('parent_run_id', $runId)->pluck('run_id')->all())->toBe([$childRunId], 'child runs')
            ->and(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'child:'.$childRunId)->pluck('status')->all())->toBe(['waiting'], 'child wait')
            ->and(self::runRow($runId)['status'])->toBe('waiting', 'run status');
    }

    /**
     * DatabaseDurableRunStore::checkpointHierarchicalStep(), from
     * DurableRunRecorder::checkpointHierarchical(): a worker node's context, written with
     * the node's output and the route cursor. The probe is at the store's own locking read,
     * whose metadata the conditional write compares (not the recorder's earlier read).
     */
    private static function hierarchicalCheckpoint(string $topology, string $point, string $target): void
    {
        [$dispatch, $step, $stepAgent] = StepCloserOutcomes::topologies()[$topology];
        [$node, $nextNode, $output] = self::HIERARCHICAL_NODES[$topology];
        $other = $target === self::OTHER_RUN ? self::otherRun() : null;

        $other === null ? self::fakeAgents($stepAgent, self::openB(...)) : self::fakeAgents();
        $runId = $dispatch();

        for ($before = 0; $before < $step; $before++) {
            self::advance($runId, $before);
        }

        $probe = self::advanceWithSignal($runId, $step, $point, [
            [DurableRunRecorder::class, 'checkpointHierarchical'],
            [DatabaseDurableRunStore::class, 'checkpointHierarchicalStep'],
        ], $other ?? $runId);

        self::expectNestedSignal($probe, $runId, $other);

        $run = self::runRow($runId);

        expect((int) $run['next_step_index'])->toBe($step + 1, 'next step')
            ->and($run['status'])->toBe('pending', 'run status')
            ->and(self::history($runId)['status'])->toBe('pending', 'history status')
            ->and($run['route_cursor']['completed_node_ids'] ?? null)->toBe([$node], 'cursor: completed nodes')
            ->and($run['route_cursor']['current_node_id'] ?? null)->toBe($nextNode, 'cursor: current node')
            ->and(app(DurableRunStore::class)->hierarchicalNodeOutputsFor($runId, [$node]))->toBe([$node => $output], 'node output')
            ->and(self::contextRow($runId)['data']['last_output'] ?? null)->toBe($output, 'context output');

        foreach (['context' => self::contextRow($runId)['metadata'] ?? [], 'history' => self::history($runId)['metadata']] as $where => $metadata) {
            expect($metadata['completed_node_ids'] ?? null)->toBe([$node], "{$where}: completed nodes")
                ->and($metadata['current_node_id'] ?? null)->toBe($nextNode, "{$where}: current node");
        }
    }

    /**
     * DatabaseDurableRunStore::waitForBranches(), from
     * DurableHierarchicalCoordinator::checkpointBranchWait(): the context written as a
     * hierarchical parallel node fans out. The step runs no worker agent: `b` is opened
     * from the checkpoint hook, under the step's lease just before checkpointBranchWait().
     */
    private static function hierarchicalFanOut(string $point, string $target): void
    {
        $other = $target === self::OTHER_RUN ? self::otherRun() : null;
        self::fakeAgents();
        StepCloserOutcomes::fakeHierarchicalFanOut();
        $runId = FakeHierarchicalFullSwarm::make()->dispatchDurable('nested-step-writer-730')->runId;
        $manager = app(DurableSwarmManager::class);
        self::advance($runId, 0);

        if ($other === null) {
            $manager->beforeStepCheckpointForTesting(static function (string $hookRunId) use ($runId): void {
                if ($hookRunId === $runId && DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'b')->doesntExist()) {
                    self::openB($runId);
                }
            });
        }

        try {
            $probe = self::advanceWithSignal($runId, 1, $point, [
                [DatabaseDurableRunStore::class, 'waitForBranches'],
                [DurableHierarchicalCoordinator::class, 'checkpointBranchWait'],
            ], $other ?? $runId);
        } finally {
            $manager->beforeStepCheckpointForTesting(null);
        }

        self::expectNestedSignal($probe, $runId, $other);
        self::expectFannedOut($runId, 'parallel_node', ['parallel_node:editor_node', 'parallel_node:writer_node'], 3, 'running');

        foreach (['context' => self::contextRow($runId)['metadata'] ?? [], 'history' => self::history($runId)['metadata']] as $where => $metadata) {
            expect($metadata['completed_steps'] ?? null)->toBe(3, "{$where}: completed steps")
                ->and($metadata['current_node_id'] ?? null)->toBe('parallel_node', "{$where}: current node");
        }
    }

    /**
     * DatabaseDurableRunStore::waitForBranches(), from
     * DurableTopLevelParallelAdvancer::startBranches(): the context written as a top-level
     * parallel run fans out. The branches run the agents: `b` is opened from a SwarmStarted
     * listener, after the builder and before the fan-out.
     */
    private static function parallelFanOut(string $point, string $target): void
    {
        $other = $target === self::OTHER_RUN ? self::otherRun() : null;
        self::fakeAgents();
        $runId = FakeParallelSwarm::make()->dispatchDurable('nested-step-writer-730')->runId;

        if ($other === null) {
            Event::listen(SwarmStarted::class, static function (SwarmStarted $event) use ($runId): void {
                if ($event->runId === $runId && DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'b')->doesntExist()) {
                    self::openB($runId);
                }
            });
        }

        $probe = self::advanceWithSignal($runId, 0, $point, [
            [DatabaseDurableRunStore::class, 'waitForBranches'],
            [DurableTopLevelParallelAdvancer::class, 'startBranches'],
        ], $other ?? $runId);

        self::expectNestedSignal($probe, $runId, $other);
        // No branch summary yet: the join adds them.
        self::expectFannedOut($runId, 'parallel', ['parallel:0', 'parallel:1', 'parallel:2'], 3, 'running');
    }

    /**
     * QueuedHierarchicalDurableCoordinator::enter(), pass 2 of a looping plan: the fan-out
     * writes the context twice in one transaction, in DatabaseDurableRunStore::
     * waitForBranches() (the branch write) and then in DurableRunContext::putMergedContext()
     * (the coordinator write). A join released past its waits opens no new wait, so on the
     * run's own case the nested action is a write committed straight to the row (`z`).
     */
    private static function queuedFanOut(string $writer, string $point, string $target): void
    {
        $other = $target === self::OTHER_RUN ? self::otherRun() : null;
        $runId = self::queuedRunAtJoin();

        $nested = $other !== null ? self::signal($other) : static function () use ($runId): void {
            $metadata = self::contextRow($runId)['metadata'] ?? [];
            $metadata['durable_wait_outcomes']['z'] = ['status' => 'signalled'];
            $metadata['durable_signals']['z'] = ['payload' => self::COMMITTED];
            DB::table('swarm_contexts')->where('run_id', $runId)->update(['metadata' => json_encode($metadata)]);
        };

        // The coordinator write's read is in mergeCloserOutcomes(), its UPDATE in
        // putMergedContext(); both after waitForBranches() has returned.
        $probe = $writer === 'queued fan-out, branch write'
            ? self::probe($runId, $point, [[DatabaseDurableRunStore::class, 'waitForBranches'], [QueuedHierarchicalDurableCoordinator::class, 'enter']], $nested)
            : self::probe($runId, $point, [
                [QueuedHierarchicalDurableCoordinator::class, 'enter'],
                [DurableRunContext::class, $point === self::READ ? 'mergeCloserOutcomes' : 'putMergedContext'],
            ], $nested, [[DatabaseDurableRunStore::class, 'waitForBranches']]);

        try {
            (new ResumeQueuedHierarchicalSwarm($runId))->handle(app(QueuedHierarchicalCoordinator::class));
        } finally {
            $probe->armed = false;
        }

        if ($other !== null) {
            self::expectNestedSignal($probe, $runId, $other);
        } else {
            expect($probe->fired)->toBe(1, 'nested write ran');

            foreach (['context' => self::contextRow($runId)['metadata'] ?? [], 'history' => self::history($runId)['metadata']] as $where => $metadata) {
                expect($metadata['durable_wait_outcomes']['z']['status'] ?? null)->toBe('signalled', "{$where}: durable_wait_outcomes.z")
                    ->and($metadata['durable_signals']['z']['payload'] ?? null)->toBe(self::COMMITTED, "{$where}: durable_signals.z");
            }
        }

        // Pass 2's branches, and the run waiting on them.
        self::expectFannedOut($runId, 'parallel_node', ['parallel_node:editor_node', 'parallel_node:writer_node'], null, 'waiting', 2);

        foreach (['context' => self::contextRow($runId)['metadata'] ?? [], 'history' => self::history($runId)['metadata']] as $where => $metadata) {
            expect($metadata['queue_hierarchical_waiting_parallel'] ?? null)->toBeTrue("{$where}: waiting on the fan-out")
                ->and($metadata['current_node_id'] ?? null)->toBe('parallel_node', "{$where}: current node");
        }
    }

    /**
     * DurableRunRecorder::fail() / cancel(), and DurableLifecycleController::cancel() for a
     * run no step holds: the context written as the run settles. A signal is only recorded
     * once the run is terminal, but a child's outcome is delivered whatever the parent's
     * status, so the nested close is a child's outcome. The probe is in the conditional
     * write: at its read in mergeCloserOutcomes() (for the immediate cancel, not the
     * full-context load before it), or at its UPDATE in putMergedContext().
     */
    private static function terminal(string $writer, string $point, string $target): void
    {
        self::fakeAgents();
        $manager = app(DurableSwarmManager::class);
        $runId = FakeSequentialSwarm::make()->dispatchDurable('nested-step-writer-730')->runId;
        // The step that fails or is cancelled holds the lease; taken before the child's
        // wait opens.
        $token = $writer === 'immediate cancellation' ? null : app(DurableRunStore::class)->acquireLease($runId, 0, 300);
        $parent = $target === self::SAME_RUN ? $runId : FakeSequentialSwarm::make()->dispatchDurable('nested-step-writer-other-730')->runId;
        $childRunId = $manager->dispatchChildSwarm($parent, FakeSequentialSwarm::class, 'nested-step-writer-child-730')->childRunId;

        $probe = self::probe($runId, $point, [match ($writer) {
            'failure' => [DurableRunRecorder::class, 'fail'],
            'cancellation' => [DurableRunRecorder::class, 'cancel'],
            'immediate cancellation' => [DurableLifecycleController::class, 'cancel'],
            default => throw new RuntimeException("No #730 terminal writer [{$writer}]."),
        }, [DurableRunContext::class, $point === self::READ ? 'mergeCloserOutcomes' : 'putMergedContext']], self::childOutcome($parent, $childRunId));

        try {
            if ($writer === 'immediate cancellation') {
                $manager->cancel($runId);
            } else {
                expect($token)->toBeString();
                $context = RunContext::fromPayload((array) app(ContextStore::class)->find($runId), $runId);

                $writer === 'failure'
                    ? app(DurableRunRecorder::class)->fail($runId, (string) $token, new RuntimeException('step failed (#730)'), $context, 300)
                    : app(DurableRunRecorder::class)->cancel($runId, (string) $token, $context);
            }
        } finally {
            $probe->armed = false;
        }

        expect($probe->fired)->toBe(1, 'nested child outcome ran')
            ->and($probe->waitId ?? null)->not->toBeNull('the child\'s wait was open at the nested outcome');

        self::expectChildClosedOnce($parent, $childRunId, $probe->waitId);

        if ($parent !== $runId) {
            foreach (['context' => self::contextRow($runId)['metadata'] ?? [], 'history' => self::history($runId)['metadata']] as $where => $metadata) {
                expect($metadata['durable_child_runs'] ?? [])->not->toHaveKey($childRunId, "{$where}: the other run's child");
            }
        }

        // The run settled, in full (#737 keeps the history's error and finish time when a
        // child's outcome is nested in the terminal write).
        $status = $writer === 'failure' ? 'failed' : 'cancelled';
        $history = self::history($runId);

        expect(self::runRow($runId)['status'])->toBe($status, 'run status')
            ->and($history['status'])->toBe($status, 'history status')
            ->and($history['finished_at'] ?? null)->not->toBeNull('history finished_at');

        if ($writer === 'failure') {
            expect($history['error']['message'] ?? null)->toBe('step failed (#730)', 'history error');
        }
    }

    /**
     * DurableRunRecorder::complete() with an optional child still open: its outcome is
     * delivered whatever the parent's status.
     */
    private static function completionWithChild(string $point): void
    {
        self::fakeAgents();
        [$runId, $token, $childRunId] = self::leasedRunWithChild();
        $context = RunContext::fromPayload(self::contextRow($runId), $runId);
        $probe = self::probe($runId, $point, [[DurableRunRecorder::class, 'complete']], self::childOutcome($runId, $childRunId));

        // The step's start publishes its lease to the history; complete() checks it.
        DB::table('swarm_run_histories')->where('run_id', $runId)->update(['execution_token' => $token, 'leased_until' => now('UTC')->addMinutes(5)]);

        try {
            app(DurableRunRecorder::class)->complete($runId, $token, $context, new SwarmResponse(output: 'out', context: $context, metadata: $context->metadata), 300);
        } finally {
            $probe->armed = false;
        }

        self::expectNestedChild($probe, $runId, $childRunId, 'completed');
        expect(self::history($runId)['output'])->toBe('out', 'history output')
            ->and(self::history($runId)['finished_at'] ?? null)->not->toBeNull('history finished_at');
    }

    /**
     * DurableRunRecorder::checkpointHierarchical() with a child the step dispatched, whose
     * outcome closes the run's only wait once the checkpoint has written the context.
     */
    private static function hierarchicalCheckpointWithChild(string $topology, string $point): void
    {
        [$dispatch, $step, $stepAgent] = StepCloserOutcomes::topologies()[$topology];
        $child = new stdClass;
        self::fakeAgents($stepAgent, static function (string $runId) use ($child): void {
            $child->runId = app(DurableSwarmManager::class)->dispatchChildSwarm($runId, FakeSequentialSwarm::class, 'nested-step-writer-child-735')->childRunId;
        });
        $runId = $dispatch();

        for ($before = 0; $before < $step; $before++) {
            self::advance($runId, $before);
        }

        $probe = self::probe($runId, $point, [[DurableRunRecorder::class, 'checkpointHierarchical']], static function (stdClass $probe) use ($runId, $child): void {
            self::childOutcome($runId, $child->runId)($probe);
        });

        try {
            self::advance($runId, $step);
        } finally {
            $probe->armed = false;
        }

        self::expectNestedChild($probe, $runId, $child->runId, 'pending');
        expect((int) self::runRow($runId)['next_step_index'])->toBe($step + 1, 'next step');
    }

    /**
     * A closer of wait `a` (NestedCloseScenarios), with the run's last open wait `b`
     * signalled inside its publish: the run is released, and the history says so.
     */
    private static function closer(string $closer, string $point): void
    {
        NestedCloseScenarios::setUp();
        $outer = NestedCloseScenarios::closers()[$closer];
        ['runId' => $runId, 'childRunId' => $childRunId] = NestedCloseScenarios::run($outer);

        $probe = self::probe($runId, $point, [match ($outer) {
            'signal' => [DurableSignalHandler::class, 'publishAcceptance'],
            'timeout' => [DurableRecoveryCoordinator::class, 'closeTimedOutWait'],
            default => [DurableChildSwarmCoordinator::class, 'reconcileTerminalChild'],
        }], self::signal($runId));

        try {
            NestedCloseScenarios::closeA($outer, $runId);
        } finally {
            $probe->armed = false;
        }

        self::expectNestedSignal($probe, $runId, null);
        NestedCloseScenarios::expectBothOutcomes($runId, $outer, $childRunId);
        self::expectStatus($runId, 'pending');
    }

    /**
     * A writer that publishes the run's status and changes no context itself, with `b`
     * signalled inside its history write: DurableSignalHandler::wait() opening `a`,
     * DurableLifecycleController::resume(), and DurableRunRecorder::publishHeld() for a step
     * checkpointed while `b` holds the run.
     */
    private static function publisherWithSignal(string $writer, string $point): void
    {
        self::fakeAgents($writer === 'held checkpoint' ? FakeWriter::class : null, self::openB(...));
        $manager = app(DurableSwarmManager::class);
        $runId = FakeSequentialSwarm::make()->dispatchDurable('nested-step-writer-735')->runId;

        if ($writer === 'held checkpoint') {
            self::advance($runId, 0);
        } else {
            self::openB($runId);
        }

        if ($writer === 'resume') {
            $manager->pause($runId);
        }

        $probe = self::probe($runId, $point, [match ($writer) {
            'wait opener' => [DurableSignalHandler::class, 'wait'],
            'resume' => [DurableLifecycleController::class, 'resume'],
            default => [DurableRunRecorder::class, 'publishHeld'],
        }], self::signal($runId));

        try {
            match ($writer) {
                'wait opener' => $manager->wait($runId, 'a'),
                'resume' => $manager->resume($runId),
                default => self::advance($runId, 1),
            };
        } finally {
            $probe->armed = false;
        }

        self::expectNestedSignal($probe, $runId, null);
        // The opener's own wait `a` still holds the run.
        self::expectStatus($runId, $writer === 'wait opener' ? 'waiting' : 'pending');
    }

    /**
     * The same with a child's outcome, which is delivered to a run in any status:
     * DurableLifecycleController::pause(), DurableRunRecorder::pauseAtBoundary(), and
     * DurableStepExecutionBuilder::build() as a step starts.
     */
    private static function publisherWithChild(string $writer, string $point): void
    {
        self::fakeAgents();
        [$runId, $token, $childRunId, $run] = self::leasedRunWithChild();
        $context = RunContext::fromPayload(self::contextRow($runId), $runId);
        $probe = self::probe($runId, $point, [match ($writer) {
            'pause' => [DurableLifecycleController::class, 'pause'],
            'pause at a step boundary' => [DurableRunRecorder::class, 'pauseAtBoundary'],
            default => [DurableStepExecutionBuilder::class, 'build'],
        }], self::childOutcome($runId, $childRunId));

        try {
            match ($writer) {
                'pause' => app(DurableSwarmManager::class)->pause($runId),
                'pause at a step boundary' => app(DurableRunRecorder::class)->pauseAtBoundary($runId, $token, $context),
                default => app(DurableStepExecutionBuilder::class)->build($run, $token, $context, 0, 300),
            };
        } finally {
            $probe->armed = false;
        }

        self::expectNestedChild($probe, $runId, $childRunId, $writer === 'step start' ? 'running' : 'paused');
    }

    /**
     * A queued fan-out's join released past its waits opens no wait, so a signal nested in
     * pass 2's fan-out is only recorded: the open is refused, the signal stays recorded,
     * and no outcome of it is written.
     */
    public static function queuedSignalOnlyRecorded(): void
    {
        $runId = RunContext::newRunId();
        $refused = new stdClass;

        // Pass 2's gather (the third researcher call) tries to open `b`.
        $calls = 0;
        self::queuedRunAtJoin($runId, static function () use (&$calls, $refused, $runId): string {
            if (++$calls === 3) {
                try {
                    self::openB($runId);
                } catch (Throwable $exception) {
                    $refused->exception = $exception;
                }
            }

            return 'researcher-out';
        });

        $probe = self::probe($runId, self::READ, [[DatabaseDurableRunStore::class, 'waitForBranches'], [QueuedHierarchicalDurableCoordinator::class, 'enter']], static function (stdClass $probe) use ($runId): void {
            $probe->accepted = app(DurableSwarmManager::class)->signal($runId, 'b', self::PAYLOAD)->accepted;
        });

        try {
            (new ResumeQueuedHierarchicalSwarm($runId))->handle(app(QueuedHierarchicalCoordinator::class));
        } finally {
            $probe->armed = false;
        }

        expect($probe->fired)->toBe(1, 'nested signal ran')
            ->and($probe->accepted ?? null)->toBeFalse('nested signal accepted')
            ->and($refused->exception ?? null)->toBeInstanceOf(SwarmException::class)
            ->and($refused->exception->getMessage())->toContain('its branch join has already been released')
            ->and(DB::table('swarm_durable_signals')->where('run_id', $runId)->where('name', 'b')->pluck('status')->all())->toBe(['recorded'], 'signals of b')
            ->and(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'b')->exists())->toBeFalse('wait b');

        foreach (['context' => self::contextRow($runId)['metadata'] ?? [], 'history' => self::history($runId)['metadata']] as $where => $metadata) {
            expect($metadata['durable_wait_outcomes'] ?? [])->not->toHaveKey('b', "{$where}: durable_wait_outcomes");
        }
    }

    // ---------------------------------------------------------------- arrange

    /**
     * Fake the three agents. Each call returns "<Agent>-out" with 10^(n-1) input tokens for
     * the n-th agent call; $openingAgent runs $open (with the active run id) on its first
     * call only.
     */
    public static function fakeAgents(?string $openingAgent = null, ?Closure $open = null): void
    {
        $calls = new stdClass;
        $calls->count = 0;
        $calls->opened = false;

        foreach ([FakeResearcher::class, FakeWriter::class, FakeEditor::class] as $agent) {
            $agent::fake(static function () use ($agent, $openingAgent, $open, $calls): TextResponse {
                if ($agent === $openingAgent && $open !== null && ! $calls->opened) {
                    $calls->opened = true;
                    $open(ActiveRunContext::current()->runId);
                }

                return new TextResponse(class_basename($agent).'-out', new TextUsage(10 ** $calls->count++, 0), new Meta('fake', 'fake'));
            });
        }

        FakeReviewer::fake(['child-out']);
    }

    public static function openB(string $runId): void
    {
        app(DurableSwarmManager::class)->wait($runId, 'b', 'step opened b (#730)');
    }

    /**
     * A sequential run whose $openingAgent opens `b` on its own run (same run), or, for
     * another run's close, a second waiting run with `b` open and the first opening nothing.
     *
     * @return array{0: string, 1: ?string} the writer's run, and the other run
     */
    private static function sequentialRun(string $openingAgent, string $target): array
    {
        if ($target === self::SAME_RUN) {
            self::fakeAgents($openingAgent, self::openB(...));

            return [FakeSequentialSwarm::make()->dispatchDurable('nested-step-writer-730')->runId, null];
        }

        self::fakeAgents();

        return [FakeSequentialSwarm::make()->dispatchDurable('nested-step-writer-730')->runId, self::otherRun()];
    }

    /**
     * A run whose first step holds the lease and that has one open child, dispatched after
     * the lease was taken: [run, lease token, child, the run's row as dispatched].
     *
     * @return array{0: string, 1: string, 2: string, 3: array<string, mixed>}
     */
    public static function leasedRunWithChild(): array
    {
        $runId = FakeSequentialSwarm::make()->dispatchDurable('nested-step-writer-735')->runId;
        $run = self::runRow($runId);
        $token = app(DurableRunStore::class)->acquireLease($runId, 0, 300);

        expect($token)->toBeString();

        return [$runId, (string) $token, app(DurableSwarmManager::class)->dispatchChildSwarm($runId, FakeSequentialSwarm::class, 'nested-step-writer-child-735')->childRunId, $run];
    }

    /**
     * A second run, waiting on `b`, ready before the writer's transaction begins.
     */
    public static function otherRun(): string
    {
        $other = FakeSequentialSwarm::make()->dispatchDurable('nested-step-writer-other-730')->runId;
        self::openB($other);

        return $other;
    }

    /**
     * A queued multi-worker hierarchical run whose plan loops once through a parallel
     * node, past pass 1's branches and ready for its join (ResumeQueuedHierarchicalSwarm),
     * which loops back and fans out again (pass 2). $researcher, when given, is the
     * researcher's fake (it answers "researcher-out" otherwise).
     */
    private static function queuedRunAtJoin(?string $runId = null, ?Closure $researcher = null): string
    {
        config()->set('queue.default', 'null');
        config()->set('swarm.queue.hierarchical_parallel.coordination', 'multi_worker');

        foreach ([ContextStore::class, ArtifactRepository::class, RunHistoryStore::class, DurableRunStore::class, SwarmRunner::class, QueuedHierarchicalCoordinator::class, DurableSwarmManager::class] as $abstract) {
            app()->forgetInstance($abstract);
        }

        FakeHierarchicalCoordinator::fake([[
            'start_at' => 'gather_node',
            'nodes' => [
                'gather_node' => ['type' => 'worker', 'agent' => FakeResearcher::class, 'prompt' => 'gather', 'next' => 'parallel_node'],
                'parallel_node' => ['type' => 'parallel', 'branches' => ['writer_node', 'editor_node'], 'next' => 'join_node'],
                'writer_node' => ['type' => 'worker', 'agent' => FakeWriter::class, 'prompt' => 'write-branch'],
                'editor_node' => ['type' => 'worker', 'agent' => FakeEditor::class, 'prompt' => 'edit-branch'],
                'join_node' => ['type' => 'worker', 'agent' => FakeResearcher::class, 'prompt' => 'join', 'next' => 'finish_node', 'loop' => ['to' => 'gather_node', 'max_iterations' => 2]],
                'finish_node' => ['type' => 'finish', 'output_from' => 'join_node'],
            ],
        ]]);

        FakeResearcher::fake($researcher ?? static fn (): string => 'researcher-out');
        FakeWriter::fake(static fn (): string => 'writer-out');
        FakeEditor::fake(static fn (): string => 'editor-out');

        $runId ??= RunContext::newRunId();

        (new InvokeSwarm(FakeHierarchicalFullSwarm::class, RunContext::from('queued-nested-step-writer-730', $runId)->toQueuePayload()))->handle(app(SwarmRunner::class));

        $manager = app(DurableSwarmManager::class);

        foreach (DB::table('swarm_durable_branches')->where('run_id', $runId)->get() as $branch) {
            (new AdvanceDurableBranch($runId, (string) $branch->branch_id))->handle($manager);
        }

        return $runId;
    }

    public static function advance(string $runId, int $step): void
    {
        InStepWaitRetryScenarios::advance($runId, $step);
    }

    /**
     * Advance $runId's $step with a probe that signals `b` of $signalRunId inside $gates.
     *
     * @param  list<array{0: class-string, 1: string}>  $gates
     */
    private static function advanceWithSignal(string $runId, int $step, string $point, array $gates, string $signalRunId): stdClass
    {
        $probe = self::probe($runId, $point, $gates, self::signal($signalRunId));

        try {
            self::advance($runId, $step);
        } finally {
            $probe->armed = false;
        }

        return $probe;
    }

    // ---------------------------------------------------------------- probe

    /**
     * Run $nested once, on the writer's connection and inside its transaction, at the
     * writer's $point for $runId while every class::method in $gates is on the stack (and
     * none in $notIn):
     * - READ: just after the writer's locking read of the context row (a query listener;
     *   on sqlite, whose grammar has no lock clause, the same read without one);
     * - WRITE: just before the writer's UPDATE of the context row runs (a beforeExecuting
     *   callback);
     * - AFTER: just after that UPDATE ran (a query listener);
     * - HISTORY, HISTORY_AFTER: just before and just after the writer's UPDATE of the history.
     *   Only the writer's own gates count there: the frames of the context write are gone.
     * The returned probe counts the runs in `fired`; set `armed` false to disarm it.
     *
     * @param  list<array{0: class-string, 1: string}>  $gates
     * @param  list<array{0: class-string, 1: string}>  $notIn
     * @param  Closure(stdClass): void  $nested  receives the probe, to record what it saw
     */
    public static function probe(string $runId, string $point, array $gates, Closure $nested, array $notIn = []): stdClass
    {
        $probe = new stdClass;
        $probe->fired = 0;
        $probe->armed = true;
        $probe->running = false;
        $connection = DB::connection();

        if (in_array($point, [self::HISTORY, self::HISTORY_AFTER], true)) {
            $gates = array_values(array_filter($gates, static fn (array $gate): bool => ! in_array($gate[0], [DatabaseDurableRunStore::class, DurableRunContext::class], true)));
        }

        $fire = static function (Connection $on, string $sql, array $bindings) use ($runId, $point, $gates, $notIn, $nested, $probe, $connection): void {
            if (! $probe->armed
                || $probe->running
                || $probe->fired > 0
                || $on !== $connection
                || $on->transactionLevel() === 0
                || ! in_array($runId, $bindings, true)
                || ! self::matches($on, $point, $sql)
                || ! self::onStack($gates, $notIn)) {
                return;
            }

            $probe->running = true;
            $probe->fired++;

            try {
                $nested($probe);
            } finally {
                $probe->running = false;
            }
        };

        match ($point) {
            self::READ, self::AFTER, self::HISTORY_AFTER => DB::listen(static fn (QueryExecuted $query) => $fire($query->connection, $query->sql, $query->bindings)),
            self::WRITE, self::HISTORY => $connection->beforeExecuting(static fn (string $sql, array $bindings, Connection $on) => $fire($on, $sql, $bindings)),
            default => throw new RuntimeException("No #730 probe point [{$point}]."),
        };

        return $probe;
    }

    private static function matches(Connection $on, string $point, string $sql): bool
    {
        if ($point === self::WRITE || $point === self::AFTER) {
            return preg_match(self::CONTEXT_UPDATE, $sql) === 1;
        }

        if ($point === self::HISTORY || $point === self::HISTORY_AFTER) {
            return preg_match(self::HISTORY_UPDATE, $sql) === 1;
        }

        return preg_match(self::LOCKING_READ, $sql) === 1
            && ($on->getDriverName() === 'sqlite' || str_ends_with(strtolower(rtrim($sql)), 'for update'));
    }

    /**
     * @param  list<array{0: class-string, 1: string}>  $gates
     * @param  list<array{0: class-string, 1: string}>  $notIn
     */
    private static function onStack(array $gates, array $notIn): bool
    {
        $frames = array_map(
            static fn (array $frame): string => ($frame['class'] ?? '').'::'.$frame['function'],
            debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS),
        );

        foreach ($gates as [$class, $method]) {
            if (! in_array($class.'::'.$method, $frames, true)) {
                return false;
            }
        }

        foreach ($notIn as [$class, $method]) {
            if (in_array($class.'::'.$method, $frames, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A nested outcome of the child $childRunId of $parent. Records on the probe the id of
     * the child's open wait (read just before, in the same transaction).
     *
     * @return Closure(stdClass): void
     */
    public static function childOutcome(string $parent, string $childRunId): Closure
    {
        return static function (stdClass $probe) use ($parent, $childRunId): void {
            $probe->waitId = DB::table('swarm_durable_waits')->where('run_id', $parent)->where('name', 'child:'.$childRunId)->where('status', 'waiting')->value('id');
            app(DurableChildSwarmCoordinator::class)->markChildTerminalIfNeeded($childRunId, 'completed', 'child-out', null);
        };
    }

    /**
     * A nested signal of `b` on $runId. Records on the probe the id of the open wait `b`
     * it closes (read just before, in the same transaction) and what signal() returned.
     *
     * @return Closure(stdClass): void
     */
    public static function signal(string $runId): Closure
    {
        return static function (stdClass $probe) use ($runId): void {
            $probe->waitId = DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'b')->where('status', 'waiting')->value('id');
            $probe->accepted = app(DurableSwarmManager::class)->signal($runId, 'b', self::PAYLOAD)->accepted;
        };
    }

    // ---------------------------------------------------------------- assert

    /**
     * The nested signal ran once and closed `b` once, on the run it targeted ($other, or
     * the writer's own run). For another run's close, the writer's run has none of it.
     */
    private static function expectNestedSignal(stdClass $probe, string $runId, ?string $other): void
    {
        expect($probe->fired)->toBe(1, 'nested signal ran')
            ->and($probe->accepted ?? null)->toBeTrue('nested signal accepted')
            ->and($probe->waitId ?? null)->not->toBeNull('wait b was open at the nested signal');

        self::expectBClosedOnce($other ?? $runId, $probe->waitId);

        if ($other !== null) {
            self::expectNoB($runId);
        }
    }

    /**
     * `b` closed once: one wait named b (the one that was open), signalled, linked to one
     * consumed signal, whose id, payload and outcome are in the context and the history.
     */
    public static function expectBClosedOnce(string $runId, int|string $waitId): void
    {
        $waits = DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'b')->get();
        $signals = DB::table('swarm_durable_signals')->where('run_id', $runId)->where('name', 'b')->get();

        expect($waits)->toHaveCount(1, 'waits named b')
            ->and((string) $waits[0]->id)->toBe((string) $waitId, 'the wait that was open')
            ->and($waits[0]->status)->toBe('signalled', 'wait b')
            ->and($signals)->toHaveCount(1, 'signals of b')
            ->and($signals[0]->status)->toBe('consumed', 'signal of b')
            ->and((string) $waits[0]->signal_id)->toBe((string) $signals[0]->id, 'wait b names its signal');

        self::expectBIn(self::contextRow($runId)['metadata'] ?? [], (int) $signals[0]->id, 'context');
        self::expectBIn(self::history($runId)['metadata'], (int) $signals[0]->id, 'history');
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private static function expectBIn(array $metadata, int $signalId, string $where): void
    {
        expect((int) ($metadata['durable_signals']['b']['signal_id'] ?? 0))->toBe($signalId, "{$where}: durable_signals.b.signal_id")
            ->and($metadata['durable_signals']['b']['payload'] ?? null)->toBe(self::PAYLOAD, "{$where}: durable_signals.b.payload")
            ->and($metadata['durable_wait_outcomes']['b']['status'] ?? null)->toBe('signalled', "{$where}: durable_wait_outcomes.b.status")
            ->and($metadata['durable_wait_outcomes']['b']['payload'] ?? null)->toBe(self::PAYLOAD, "{$where}: durable_wait_outcomes.b.payload");
    }

    /**
     * The run has no signal or outcome named b anywhere.
     */
    public static function expectNoB(string $runId): void
    {
        expect(DB::table('swarm_durable_signals')->where('run_id', $runId)->where('name', 'b')->exists())->toBeFalse('signal of b on the writer\'s run');

        foreach (['context' => self::contextRow($runId)['metadata'] ?? [], 'history' => self::history($runId)['metadata']] as $where => $metadata) {
            expect($metadata['durable_signals'] ?? [])->not->toHaveKey('b', "{$where}: durable_signals")
                ->and($metadata['durable_wait_outcomes'] ?? [])->not->toHaveKey('b', "{$where}: durable_wait_outcomes");
        }
    }

    /**
     * The child's outcome closed its wait once (the one that was open), its lineage row is
     * completed, and its outcome is in the parent's context and history.
     */
    private static function expectChildClosedOnce(string $parent, string $childRunId, int|string $waitId): void
    {
        $waits = DB::table('swarm_durable_waits')->where('run_id', $parent)->where('name', 'child:'.$childRunId)->get();

        expect($waits)->toHaveCount(1, 'child waits')
            ->and((string) $waits[0]->id)->toBe((string) $waitId, 'the child wait that was open')
            ->and($waits[0]->status)->toBe('child_completed', 'child wait')
            ->and(DB::table('swarm_durable_child_runs')->where('parent_run_id', $parent)->where('child_run_id', $childRunId)->pluck('status')->all())->toBe(['completed'], 'child lineage');

        foreach (['context' => self::contextRow($parent)['metadata'] ?? [], 'history' => self::history($parent)['metadata']] as $where => $metadata) {
            expect($metadata['durable_child_runs'][$childRunId]['status'] ?? null)->toBe('completed', "{$where}: durable_child_runs");
        }
    }

    /**
     * The nested child's outcome ran once and is kept, and the run and its history are $status.
     */
    private static function expectNestedChild(stdClass $probe, string $runId, string $childRunId, string $status): void
    {
        expect($probe->fired)->toBe(1, 'nested child outcome ran')
            ->and($probe->waitId ?? null)->not->toBeNull('the child\'s wait was open at the nested outcome');

        self::expectChildClosedOnce($runId, $childRunId, $probe->waitId);
        self::expectStatus($runId, $status);
    }

    /**
     * The run row and the history have the same status.
     */
    public static function expectStatus(string $runId, string $status): void
    {
        expect(self::runRow($runId)['status'])->toBe($status, 'run status')
            ->and(self::history($runId)['status'])->toBe($status, 'history status');
    }

    /**
     * A sequential step checkpointed: its output is the context's last output (the next
     * step's input) in the stored context and the history's, and the run is past it.
     */
    private static function expectCheckpointed(string $runId, int $step, string $output): void
    {
        $run = self::runRow($runId);

        expect(self::contextRow($runId)['data']['last_output'] ?? null)->toBe($output, 'context output')
            ->and(self::history($runId)['context']['data']['last_output'] ?? null)->toBe($output, 'history context output')
            ->and((int) $run['next_step_index'])->toBe($step + 1, 'next step');
        self::expectStatus($runId, 'pending');
    }

    /**
     * The run fanned out: exactly $branchIds under $parentNode, each pending (and on loop
     * pass $iteration, when given), the run waiting on them, and the history published as
     * $historyStatus.
     *
     * @param  list<string>  $branchIds
     */
    private static function expectFannedOut(string $runId, string $parentNode, array $branchIds, ?int $nextStep, string $historyStatus, ?int $iteration = null): void
    {
        $branches = DB::table('swarm_durable_branches')->where('run_id', $runId)->where('parent_node_id', $parentNode)
            ->orderBy('branch_id')->get(['branch_id', 'status', 'metadata']);
        $run = self::runRow($runId);

        expect($branches->pluck('branch_id')->all())->toBe($branchIds, 'branches')
            ->and($branches->pluck('status')->unique()->all())->toBe(['pending'], 'branch status')
            ->and($run['status'])->toBe('waiting', 'run status')
            ->and(self::history($runId)['status'])->toBe($historyStatus, 'history status');

        if ($nextStep !== null) {
            expect((int) $run['next_step_index'])->toBe($nextStep, 'next step');
        }

        if ($iteration !== null) {
            foreach ($branches as $branch) {
                expect(json_decode((string) $branch->metadata, true)['loop_iteration'] ?? null)->toBe($iteration, "{$branch->branch_id}: loop iteration");
            }
        }
    }

    // ---------------------------------------------------------------- read

    /**
     * The history's record of step $index.
     *
     * @param  array<string, mixed>  $history
     * @return array<string, mixed>
     */
    private static function historyStep(array $history, int $index): array
    {
        foreach (is_array($history['steps'] ?? null) ? $history['steps'] : [] as $step) {
            if (is_array($step) && ($step['metadata']['index'] ?? null) === $index) {
                return $step;
            }
        }

        return [];
    }

    private static function signalId(string $runId): int
    {
        return (int) DB::table('swarm_durable_signals')->where('run_id', $runId)->where('name', 'b')->value('id');
    }

    /**
     * The stored context: data and metadata.
     *
     * @return array<string, mixed>
     */
    public static function contextRow(string $runId): array
    {
        return (array) app(ContextStore::class)->find($runId);
    }

    /**
     * @return array<string, mixed>
     */
    public static function history(string $runId): array
    {
        return (array) app(RunHistoryStore::class)->find($runId);
    }

    /**
     * @return array<string, mixed>
     */
    public static function runRow(string $runId): array
    {
        return (array) app(DurableRunStore::class)->find($runId);
    }
}
