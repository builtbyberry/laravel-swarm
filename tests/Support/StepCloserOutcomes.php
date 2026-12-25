<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Support;

use ArrayObject;
use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmStarted;
use BuiltByBerry\LaravelSwarm\Events\SwarmStepCompleted;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseContextStore;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Persistence\SwarmPersistenceCipher;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\ActiveRunContext;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Support\SwarmCapture;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence\ArmedFindContextStore;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence\HookedStepRecordRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\DurableWaitAttributeSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeHierarchicalFullSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeParallelSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeStaticHierarchicalChainSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\JoinBoundaryWaitSwarm;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * #652 — a durable step keeps a signal, wait timeout or child outcome that closed a wait
 * after it loaded its context. Shared by the sqlite Feature suite
 * (DurableStepContextKeepsCloserOutcomesTest) and the real-DB suite
 * (ProcessConcurrency/DurableStepKeepsCloserOutcomesTest), and by the real-DB suite's
 * worker processes (StepCloserWorker), so every engine runs the same labelled cases
 * with the same closers, payload and assertions.
 *
 * The scenarios close waits through the real manager and scope every query to the runs
 * they create, so they run on the real engines' shared database. The caller binds
 * ArmedFindContextStore as the ContextStore before anything resolves the manager.
 */
final class StepCloserOutcomes
{
    /** The payload every signal closer sends, and the outcome assertions expect. */
    public const PAYLOAD = ['approved_by' => 'reviewer-652'];

    public const TASK = 'step-closer-652-task';

    /** The wait the closers open and close unless a case names its own. */
    public const WAIT = 'in-step';

    /** @var ArrayObject<string, mixed>|null */
    private static ?ArrayObject $observations = null;

    /**
     * The collaborators that capture a store when the manager resolves.
     *
     * @return array<int, class-string>
     */
    public static function managerBindings(): array
    {
        return [ContextStore::class, ArtifactRepository::class, RunHistoryStore::class, DatabaseRunHistoryStore::class, DurableRunStore::class, SwarmRunner::class, DurableSwarmManager::class];
    }

    public static function forgetManager(): void
    {
        foreach (self::managerBindings() as $abstract) {
            app()->forgetInstance($abstract);
        }
    }

    /**
     * Configure the durable run, forget the manager, and bind the armed context store
     * before anything resolves it again; observations start empty.
     */
    public static function setUp(): void
    {
        config()->set('swarm.persistence.driver', 'database');
        config()->set('queue.connections.durable-test', ['driver' => 'null']);
        config()->set('swarm.durable.queue.connection', 'durable-test');
        config()->set('swarm.durable.queue.name', 'swarm-durable');

        self::forgetManager();

        // Bound before anything resolves the manager: its collaborators capture the store.
        app()->instance(ContextStore::class, app(ArmedFindContextStore::class));

        self::observations()->exchangeArray([]);
    }

    /**
     * What each agent of the tracked run saw while it ran: its live context's metadata
     * (ActiveRunContext, before the step recorder writes anything) and the run's history
     * metadata at that moment.
     *
     * @return ArrayObject<string, mixed>
     */
    public static function observations(): ArrayObject
    {
        return self::$observations ??= new ArrayObject;
    }

    public static function track(string $runId): void
    {
        self::observations()['run_id'] = $runId;
    }

    public static function observe(string $agent): void
    {
        $observations = self::observations();
        $active = ActiveRunContext::current();

        if ($active === null || $active->runId !== ($observations['run_id'] ?? null)) {
            return;
        }

        $observations[$agent] = [
            'metadata' => $active->context->metadata,
            'history_metadata' => app(RunHistoryStore::class)->find($active->runId)['metadata'] ?? [],
        ];
    }

    /**
     * @return array{metadata: array<string, mixed>, history_metadata: array<string, mixed>}
     */
    public static function seen(string $agent): array
    {
        $seen = self::observations()[$agent] ?? null;

        expect($seen)->toBeArray("[{$agent}] never ran for the tracked run: ".json_encode(array_keys(self::observations()->getArrayCopy())));

        return $seen;
    }

    public static function fakeAgents(): void
    {
        FakeResearcher::fake(static function (): string {
            self::observe(FakeResearcher::class);

            return 'researcher-out';
        });
        FakeWriter::fake(static function (): string {
            self::observe(FakeWriter::class);

            return 'writer-out';
        });
        FakeEditor::fake(static function (): string {
            self::observe(FakeEditor::class);

            return 'editor-out';
        });
    }

    public static function store(): ArmedFindContextStore
    {
        $store = app(ContextStore::class);

        expect($store)->toBeInstanceOf(ArmedFindContextStore::class);

        return $store;
    }

    /**
     * Bind the history store whose hook runs between the step recorder's history write
     * and its context write, and forget what captured the previous one.
     */
    public static function bindHistoryHook(): HookedStepRecordRunHistoryStore
    {
        $history = app(HookedStepRecordRunHistoryStore::class);
        app()->instance(RunHistoryStore::class, $history);
        app()->instance(DatabaseRunHistoryStore::class, $history);
        app()->forgetInstance(SwarmRunner::class);
        app()->forgetInstance(DurableSwarmManager::class);

        return $history;
    }

    /**
     * The context row as committed, read by a plain store of its own.
     *
     * @return array<string, mixed>
     */
    public static function row(string $runId): array
    {
        return (array) self::plainContextStore()->find($runId);
    }

    public static function plainContextStore(): DatabaseContextStore
    {
        return new DatabaseContextStore(DB::connection(), config(), app(SwarmPersistenceCipher::class));
    }

    /**
     * @return array<string, mixed>
     */
    public static function historyMetadata(string $runId): array
    {
        return app(RunHistoryStore::class)->find($runId)['metadata'] ?? [];
    }

    public static function openWaits(string $runId, ?string $name = null): int
    {
        return DB::table('swarm_durable_waits')->where('run_id', $runId)->when($name !== null, fn ($query) => $query->where('name', $name))->where('status', 'waiting')->count();
    }

    public static function advance(string $runId, int $step): void
    {
        (new AdvanceDurableSwarm($runId, $step))->handle(app(DurableSwarmManager::class));
    }

    /**
     * The closer dataset: a signal, a wait timeout, a child's outcome.
     *
     * @return array<string, string>
     */
    public static function closers(): array
    {
        return ['signal' => 'signal', 'wait timeout' => 'timeout', 'child outcome' => 'child'];
    }

    /**
     * The closers that close a named wait (a child closes its own `child:` wait).
     *
     * @return array<string, string>
     */
    public static function waitClosers(): array
    {
        return ['signal' => 'signal', 'wait timeout' => 'timeout'];
    }

    /**
     * The fan-out topologies of G5-distinct.
     *
     * @return array<string, string>
     */
    public static function fanOuts(): array
    {
        return ['hierarchical' => 'hierarchical', 'top-level parallel' => 'parallel'];
    }

    /**
     * Close a wait on the run through the real manager, on this connection, and return
     * what closed: a signal accepted, a wait timed out (only the wait's deadline is moved,
     * then a recovery scoped to the run closes it), or a child run driven to completion.
     *
     * @return array{closer: string, name: string, child: ?string}
     */
    public static function close(string $runId, string $closer, string $name = self::WAIT): array
    {
        $manager = app(DurableSwarmManager::class);

        if ($closer === 'signal') {
            $manager->wait($runId, $name);
            $result = $manager->signal($runId, $name, self::PAYLOAD);

            expect($result->accepted)->toBeTrue();

            return ['closer' => $closer, 'name' => $name, 'child' => null];
        }

        if ($closer === 'timeout') {
            $manager->wait($runId, $name, 'Waiting for #652', 3600);
            $past = now('UTC')->subMinute();
            DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', $name)->update(['timeout_at' => $past]);
            DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['wait_timeout_at' => $past]);
            $manager->recover(runId: $runId);

            expect(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', $name)->value('status'))->toBe('timed_out');

            return ['closer' => $closer, 'name' => $name, 'child' => null];
        }

        $child = $manager->dispatchChildSwarm($runId, FakeSequentialSwarm::class, 'child-task-652');

        foreach ([0, 1, 2] as $step) {
            (new AdvanceDurableSwarm($child->childRunId, $step))->handle($manager);
        }

        expect($manager->find($child->childRunId)['status'])->toBe('completed');

        return ['closer' => $closer, 'name' => 'child:'.$child->childRunId, 'child' => $child->childRunId];
    }

    /**
     * The closer runs as another process would, with the application's full active-context
     * capture (a child run cannot start without it); only the worker running the fan-out
     * step redacts.
     *
     * @return array{closer: string, name: string, child: ?string}
     */
    public static function closeWithFullCapture(string $runId, string $closer, string $name = self::WAIT): array
    {
        config()->set('swarm.capture.active_context', true);

        try {
            return self::close($runId, $closer, $name);
        } finally {
            config()->set('swarm.capture.active_context', false);
        }
    }

    /**
     * The closer's own entry is in this metadata, exactly as the closer wrote it.
     *
     * @param  array<string, mixed>  $metadata
     * @param  array{closer: string, name: string, child: ?string}  $closed
     */
    public static function expectOutcome(array $metadata, array $closed, string $where): void
    {
        $context = RunContext::from('step-closer-652')->mergeMetadata($metadata);
        $name = $closed['name'];

        if ($closed['closer'] === 'signal') {
            expect($context->signalPayload($name))->toBe(self::PAYLOAD, "{$where}: signal payload")
                ->and($metadata['durable_wait_outcomes'][$name] ?? null)->toBe(['status' => 'signalled', 'payload' => self::PAYLOAD, 'timed_out' => false], "{$where}: wait outcome")
                ->and($context->waitOutcome($name)?->status)->toBe('signalled', "{$where}: waitOutcome()")
                ->and($context->waitOutcome($name)?->timedOut)->toBeFalse("{$where}: waitOutcome() timed out");

            return;
        }

        if ($closed['closer'] === 'timeout') {
            expect($metadata['durable_wait_outcomes'][$name] ?? null)->toBe(['status' => 'timed_out', 'payload' => null, 'timed_out' => true], "{$where}: wait outcome")
                ->and($context->waitOutcome($name)?->status)->toBe('timed_out', "{$where}: waitOutcome()")
                ->and($context->waitOutcome($name)?->timedOut)->toBeTrue("{$where}: waitOutcome() timed out")
                ->and($context->signalPayload($name))->toBeNull("{$where}: signal payload");

            return;
        }

        expect($metadata['durable_child_runs'][$closed['child']] ?? null)->toBe(['status' => 'completed', 'child_swarm_class' => FakeSequentialSwarm::class], "{$where}: child run");
    }

    /**
     * Exactly one wait of this name exists on the run, closed with the closer's status.
     *
     * @param  array{closer: string, name: string, child: ?string}  $closed
     */
    public static function expectOneClosedWait(string $runId, array $closed): void
    {
        $rows = DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', $closed['name'])->pluck('status')->all();
        $status = ['signal' => 'signalled', 'timeout' => 'timed_out', 'child' => 'child_completed'][$closed['closer']];

        expect($rows)->toBe([$status], "waits named [{$closed['name']}]: ".json_encode($rows));
    }

    /**
     * Sequential, dynamic hierarchical and static hierarchical runs: the dispatch, the
     * intercepted step (a worker that is not the run's last), its agent, and the agent of
     * the step after it.
     *
     * @return array<string, array{0: Closure(): string, 1: int, 2: class-string, 3: class-string}>
     */
    public static function topologies(): array
    {
        return [
            'sequential (G1)' => [static fn (): string => FakeSequentialSwarm::make()->dispatchDurable(self::TASK)->runId, 1, FakeWriter::class, FakeEditor::class],
            'dynamic hierarchical worker node (G3)' => [static function (): string {
                FakeHierarchicalCoordinator::fake([[
                    'start_at' => 'writer_node',
                    'nodes' => [
                        'writer_node' => ['type' => 'worker', 'agent' => FakeWriter::class, 'prompt' => 'writer-task', 'next' => 'editor_node'],
                        'editor_node' => ['type' => 'worker', 'agent' => FakeEditor::class, 'prompt' => 'editor-task', 'next' => 'finish_node'],
                        'finish_node' => ['type' => 'finish', 'output_from' => 'editor_node'],
                    ],
                ]]);

                return FakeHierarchicalFullSwarm::make()->dispatchDurable(self::TASK)->runId;
            }, 1, FakeWriter::class, FakeEditor::class],
            'static hierarchical worker node (G4)' => [static fn (): string => FakeStaticHierarchicalChainSwarm::make()->dispatchDurable(self::TASK)->runId, 1, FakeResearcher::class, FakeWriter::class],
        ];
    }

    /**
     * A dynamic hierarchical plan whose first node fans out to two workers.
     */
    public static function fakeHierarchicalFanOut(): void
    {
        FakeHierarchicalCoordinator::fake([[
            'start_at' => 'parallel_node',
            'nodes' => [
                'parallel_node' => ['type' => 'parallel', 'branches' => ['writer_node', 'editor_node'], 'next' => 'finish_node'],
                'writer_node' => ['type' => 'worker', 'agent' => FakeWriter::class, 'prompt' => 'writer-branch'],
                'editor_node' => ['type' => 'worker', 'agent' => FakeEditor::class, 'prompt' => 'editor-branch'],
                'finish_node' => ['type' => 'finish', 'output_from' => 'editor_node'],
            ],
        ]]);
    }

    /**
     * G1 (sequential), G3 (dynamic hierarchical), G4 (static hierarchical): the closer
     * commits after the advance loaded the step's context and before the builder starts
     * the step (the advance's plain loadContext, then markRunning).
     */
    public static function closedAfterContextLoaded(string $topology, string $closer): void
    {
        [$dispatch, $step, $stepAgent, $nextAgent] = self::topologies()[$topology];
        self::fakeAgents();
        $runId = $dispatch();
        self::track($runId);

        for ($before = 0; $before < $step; $before++) {
            self::advance($runId, $before);
        }

        $closed = null;
        self::store()->arm($runId, static function (string $runId) use ($closer, &$closed): void {
            $closed = self::close($runId, $closer);
        });

        self::advance($runId, $step);

        expect(self::store()->armed())->toBeFalse()
            ->and($closed)->toBeArray();

        $run = app(DurableSwarmManager::class)->find($runId);

        expect($run['status'])->toBe('pending')
            ->and($run['next_step_index'])->toBe($step + 1);

        self::advance($runId, $step + 1);

        // End to end: the next step's agent reads it, and the context row keeps it.
        self::expectOutcome(self::seen($nextAgent)['metadata'], $closed, 'next agent');
        self::expectOutcome(self::row($runId)['metadata'] ?? [], $closed, 'context row');
        self::expectOutcome(self::historyMetadata($runId), $closed, 'history');
        self::expectOneClosedWait($runId, $closed);

        expect(self::openWaits($runId))->toBe(0);

        // The builder: the intercepted step started from it (its agent's live context,
        // before the step recorder wrote anything) and its `running` history published it.
        self::expectOutcome(self::seen($stepAgent)['metadata'], $closed, 'intercepted agent');
        self::expectOutcome(self::seen($stepAgent)['history_metadata'], $closed, 'running history');
    }

    /**
     * G2: a declared #[DurableWait] whose outcome arrived after the step loaded its context
     * is not opened a second time at the step's boundary.
     */
    public static function declaredWaitClosedAfterContextLoaded(string $closer): void
    {
        self::fakeAgents();
        $runId = DurableWaitAttributeSwarm::make()->dispatchDurable(self::TASK)->runId;
        self::track($runId);

        $started = null;
        Event::listen(SwarmStarted::class, static function (SwarmStarted $event) use ($runId, &$started): void {
            if ($event->runId === $runId && $started === null) {
                $started = self::historyMetadata($runId);
            }
        });

        $closed = null;
        self::store()->arm($runId, static function (string $runId) use ($closer, &$closed): void {
            $closed = self::close($runId, $closer, 'approval_received');
        });

        self::advance($runId, 0);

        $run = app(DurableSwarmManager::class)->find($runId);
        $waits = DB::table('swarm_durable_waits')->where('run_id', $runId)->get(['name', 'status'])->map(fn (object $wait): string => "{$wait->name}:{$wait->status}")->all();

        // The checkpoint committed and the cursor advanced, with exactly one closed
        // `approval_received` wait and none open.
        expect($closed)->toBeArray()
            ->and($run['status'])->toBe('pending', 'run after step 0, waits '.json_encode($waits))
            ->and($run['next_step_index'])->toBe(1)
            ->and(self::openWaits($runId))->toBe(0);

        self::expectOneClosedWait($runId, $closed);

        self::advance($runId, 1);

        expect(app(DurableSwarmManager::class)->find($runId)['status'])->toBe('completed');
        self::expectOutcome(self::seen(FakeWriter::class)['metadata'], $closed, 'step 1 agent');
        self::expectOutcome(self::row($runId)['metadata'] ?? [], $closed, 'context row');

        // The builder: step 0 started from it, and its `running` history published it.
        self::expectOutcome($started ?? [], $closed, 'history at SwarmStarted');
        self::expectOutcome(self::seen(FakeResearcher::class)['metadata'], $closed, 'step 0 agent');
        self::expectOutcome(self::seen(FakeResearcher::class)['history_metadata'], $closed, 'running history');
    }

    /**
     * G5-hier: a wait closed after the fan-out step started and before its branch wait is
     * written (the checkpoint hook fires before checkpointBranchWait). The wait the swarm
     * declares at that checkpoint (completed_steps 3) is the one closed: it is not opened
     * again.
     */
    public static function closedBeforeHierarchicalFanOut(string $closer): void
    {
        self::fakeAgents();
        self::fakeHierarchicalFanOut();
        $runId = JoinBoundaryWaitSwarm::make()->dispatchDurable(self::TASK)->runId;
        $manager = app(DurableSwarmManager::class);
        self::advance($runId, 0);

        $closed = null;
        $manager->beforeStepCheckpointForTesting(static function (string $hookRunId) use ($runId, $closer, &$closed): void {
            if ($hookRunId === $runId && $closed === null) {
                $closed = self::close($runId, $closer, 'declared-approval');
            }
        });

        try {
            self::advance($runId, 1);
        } finally {
            $manager->beforeStepCheckpointForTesting(null);
        }

        expect($closed)->toBeArray()
            ->and($manager->find($runId)['status'])->toBe('waiting')
            ->and(DB::table('swarm_durable_branches')->where('run_id', $runId)->count())->toBe(2);

        self::expectOutcome(self::row($runId)['metadata'] ?? [], $closed, 'context row after the fan-out');
        self::expectOutcome(self::historyMetadata($runId), $closed, 'history after the fan-out');
        self::expectOneClosedWait($runId, $closed);

        if ($closer === 'child') {
            return;
        }

        // The boundary decided from the merged context: the declared wait it closed is
        // not opened again (the swarm's next declared wait is the one entered).
        expect(self::openWaits($runId, 'declared-approval'))->toBe(0);
    }

    /**
     * G5-parallel: a wait closed after the top-level parallel step started (a SwarmStarted
     * listener, after the builder) and before it fans out.
     */
    public static function closedBeforeParallelFanOut(string $closer): void
    {
        self::fakeAgents();
        $runId = FakeParallelSwarm::make()->dispatchDurable(self::TASK)->runId;

        $closed = null;
        Event::listen(SwarmStarted::class, static function (SwarmStarted $event) use ($runId, $closer, &$closed): void {
            if ($event->runId === $runId && $closed === null) {
                $closed = self::close($runId, $closer);
            }
        });

        self::advance($runId, 0);

        expect($closed)->toBeArray()
            ->and(app(DurableSwarmManager::class)->find($runId)['status'])->toBe('waiting')
            ->and(DB::table('swarm_durable_branches')->where('run_id', $runId)->count())->toBe(3);

        self::expectOutcome(self::row($runId)['metadata'] ?? [], $closed, 'context row after the fan-out');
        self::expectOutcome(self::historyMetadata($runId), $closed, 'history after the fan-out');
        self::expectOneClosedWait($runId, $closed);
    }

    /**
     * G5-distinct: the run was dispatched with full active-context capture, and the worker
     * that fans out redacts it, so the fan-out writes a separate capture-shaped object. The
     * closer's outcome merged into that object is handed back to the step's own context, so
     * the history and (hierarchical) the boundary keep it; the row stays capture-shaped.
     */
    public static function closedBeforeRedactedFanOut(string $topology, string $closer): void
    {
        self::fakeAgents();
        $manager = app(DurableSwarmManager::class);
        $closed = null;

        if ($topology === 'hierarchical') {
            self::fakeHierarchicalFanOut();
            // A child does not close the declared wait, so its cell declares none: the
            // boundary then writes no history of its own, and the history after the fan-out
            // is the one the fan-out published from the step's context.
            $swarm = $closer === 'child' ? FakeHierarchicalFullSwarm::make() : JoinBoundaryWaitSwarm::make();
            $runId = $swarm->dispatchDurable(self::TASK)->runId;
            self::advance($runId, 0);
            $manager->beforeStepCheckpointForTesting(static function (string $hookRunId) use ($runId, $closer, &$closed): void {
                if ($hookRunId === $runId && $closed === null) {
                    $closed = self::closeWithFullCapture($runId, $closer, 'declared-approval');
                }
            });
            $fanOutStep = 1;
        } else {
            $runId = FakeParallelSwarm::make()->dispatchDurable(self::TASK)->runId;
            Event::listen(SwarmStarted::class, static function (SwarmStarted $event) use ($runId, $closer, &$closed): void {
                if ($event->runId === $runId && $closed === null) {
                    $closed = self::closeWithFullCapture($runId, $closer);
                }
            });
            $fanOutStep = 0;
        }

        // The worker that runs the fan-out step redacts the active context.
        config()->set('swarm.capture.active_context', false);

        try {
            self::advance($runId, $fanOutStep);
        } finally {
            $manager->beforeStepCheckpointForTesting(null);
        }

        $row = self::row($runId);

        expect($closed)->toBeArray()
            ->and($manager->find($runId)['status'])->toBe('waiting')
            ->and($row['input'] ?? null)->toBe(SwarmCapture::REDACTED)
            ->and($row['artifacts'] ?? null)->toBe([]);

        self::expectOutcome(self::historyMetadata($runId), $closed, 'history after the fan-out');
        self::expectOutcome($row['metadata'] ?? [], $closed, 'context row after the fan-out');
        self::expectOneClosedWait($runId, $closed);

        // The declared wait the signal or timeout closed is not opened again.
        if ($topology === 'hierarchical' && $closer !== 'child') {
            expect(self::openWaits($runId, 'declared-approval'))->toBe(0);
        }
    }

    /**
     * G8: a wait closes after the step published its history and before it writes to its
     * context row (the recorder's two writes are separate transactions). The row the step
     * wrote, under its own durable lease, holds the closer's outcome and still the previous
     * step's output; the checkpoint then saves the step's own output beside the outcome
     * (#726).
     */
    public static function closedBetweenRecorderWrites(string $closer): void
    {
        $history = self::bindHistoryHook();
        self::fakeAgents();
        $runId = FakeSequentialSwarm::make()->dispatchDurable(self::TASK)->runId;
        self::advance($runId, 0);

        $closed = null;
        $stepToken = null;
        $history->afterRecordStep = static function (string $hookRunId, ?string $token) use ($runId, $closer, &$closed, &$stepToken): void {
            expect($hookRunId)->toBe($runId);
            $stepToken = $token;
            $closed = self::close($runId, $closer);
        };

        $afterWrite = null;
        Event::listen(SwarmStepCompleted::class, static function (SwarmStepCompleted $event) use ($runId, &$afterWrite): void {
            if ($event->runId === $runId && $event->index === 1 && $afterWrite === null) {
                $afterWrite = [
                    'row' => self::row($runId),
                    'token' => app(DurableSwarmManager::class)->find($runId)['execution_token'],
                ];
            }
        });

        self::advance($runId, 1);

        expect($closed)->toBeArray()
            ->and($afterWrite)->toBeArray()
            ->and($stepToken)->toBeString()
            ->and($afterWrite['token'])->toBe($stepToken)
            ->and($afterWrite['row']['data']['last_output'] ?? null)->toBe('researcher-out')
            ->and($afterWrite['row']['data']['steps'] ?? null)->toBe(1);

        self::expectOutcome($afterWrite['row']['metadata'] ?? [], $closed, 'context row the step wrote');

        $checkpointed = self::row($runId);

        expect($checkpointed['data']['last_output'] ?? null)->toBe('writer-out')
            ->and($checkpointed['data']['steps'] ?? null)->toBe(2);

        self::expectOutcome($checkpointed['metadata'] ?? [], $closed, 'context row after the checkpoint');
    }
}
