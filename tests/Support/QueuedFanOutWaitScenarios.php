<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Support;

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableBranch;
use BuiltByBerry\LaravelSwarm\Jobs\InvokeSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\ResumeQueuedHierarchicalSwarm;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableChildSwarmCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableRunContext;
use BuiltByBerry\LaravelSwarm\Runners\Durable\QueuedFanOutScope;
use BuiltByBerry\LaravelSwarm\Runners\Durable\QueuedHierarchicalDurableCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\QueuedHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeHierarchicalFullSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Closure;
use Fiber;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

/**
 * #740: a wait opened, closed or timed out, or a child dispatched, inside the transaction
 * that saves a queued hierarchical run's fan-out is saved with it. Shared by the sqlite
 * Feature suite (QueuedFanOutNestedWaitTest) and the real-DB ProcessConcurrency suite
 * (QueuedFanOutNestedWaitRealDbTest).
 *
 * Every agent is faked and every query is scoped to the run a case creates: the real-DB
 * database is shared and not refreshed.
 */
final class QueuedFanOutWaitScenarios
{
    public const PAYLOAD = ['approved_by' => 'nested-740'];

    /** @var list<string> */
    private static array $runIds = [];

    /**
     * What is nested in the fan-out, and in which of a looping plan's two fan-outs.
     *
     * @return array<string, array{0: string, 1: int}>
     */
    public static function nested(): array
    {
        return [
            'signal, first fan-out' => ['signal', 1],
            'signal, second fan-out' => ['signal', 2],
            'timeout, first fan-out' => ['timeout', 1],
            'timeout, second fan-out' => ['timeout', 2],
            'child, first fan-out' => ['child', 1],
            'child, second fan-out' => ['child', 2],
        ];
    }

    public static function setUp(): void
    {
        config()->set('swarm.persistence.driver', 'database');
        // Branch and resume jobs are run by the cases, never by a queue.
        config()->set('queue.default', 'null');
        config()->set('queue.connections.durable-test', ['driver' => 'null']);
        config()->set('swarm.durable.queue.connection', 'durable-test');
        config()->set('swarm.queue.hierarchical_parallel.coordination', 'multi_worker');

        self::rebuild();
    }

    /**
     * A scope a case can look into. Every other case resolves it as an application does, so
     * that it fails if the manager graph stops sharing one.
     */
    public static function observeScope(): QueuedFanOutScope
    {
        $scope = new QueuedFanOutScope;
        app()->instance(QueuedFanOutScope::class, $scope);
        self::rebuild();

        return $scope;
    }

    /**
     * No worker drains the real-DB suite's shared outbox, and a relay takes a bounded batch
     * of it: rows left there could crowd out another test's.
     */
    public static function tearDown(): void
    {
        Carbon::setTestNow();
        DB::table('swarm_durable_outbox')->whereIn('run_id', self::$runIds)->delete();
        self::$runIds = [];
    }

    public static function rebuild(): void
    {
        foreach ([ContextStore::class, ArtifactRepository::class, RunHistoryStore::class, DurableRunStore::class, SwarmRunner::class, QueuedHierarchicalCoordinator::class, DurableSwarmManager::class] as $abstract) {
            app()->forgetInstance($abstract);
        }
    }

    public static function assertKeptWithTheFanOut(string $what, int $pass): void
    {
        $runId = self::plan(loops: $pass === 2);
        $nested = new stdClass;
        $act = static function () use ($what, $runId, $nested): void {
            $manager = app(DurableSwarmManager::class);

            if ($what === 'child') {
                $nested->childRunId = $manager->dispatchChildSwarm($runId, FakeSequentialSwarm::class, 'child-740')->childRunId;
            } elseif ($what === 'timeout') {
                $manager->wait($runId, 'b', 'nested b', 1);
                Carbon::setTestNow(Carbon::now()->addSeconds(3));
                Artisan::call('swarm:recover', ['--run-id' => $runId]);
            } else {
                $manager->wait($runId, 'b', 'nested b');
                $nested->accepted = $manager->signal($runId, 'b', self::PAYLOAD)->accepted;
            }
        };

        if ($pass === 2) {
            self::invoke($runId);
            self::runBranches($runId);
        }

        $probe = self::insideFanOut($runId, $act);
        $pass === 2 ? self::resume($runId) : self::invoke($runId);
        $probe->armed = false;

        // The fan-out and what was nested in it were saved together, and the worker let go
        // of its lease.
        expect($probe->fired)->toBe(1, 'the nested action ran')
            ->and(self::row('swarm_durable_runs', $runId)->status)->toBe('waiting')
            ->and(DB::table('swarm_durable_branches')->where('run_id', $runId)->where('status', 'pending')->count())->toBe(2, 'branches to run')
            ->and(self::row('swarm_run_histories', $runId)->status)->toBe('waiting')
            ->and(self::row('swarm_run_histories', $runId)->execution_token)->toBeNull();

        self::runBranches($runId);

        if ($what === 'child') {
            app(DurableChildSwarmCoordinator::class)->markChildTerminalIfNeeded($nested->childRunId, 'completed', 'child-out', null);
        }

        self::resume($runId);

        expect(self::row('swarm_run_histories', $runId)->status)->toBe('completed')
            ->and(self::row('swarm_durable_runs', $runId)->status)->toBe('completed');

        foreach (self::metadata($runId) as $where => $metadata) {
            if ($what === 'child') {
                expect($metadata['durable_child_runs'][$nested->childRunId]['status'] ?? null)->toBe('completed', $where);

                continue;
            }

            expect($metadata['durable_wait_outcomes']['b']['status'] ?? null)->toBe($what === 'signal' ? 'signalled' : 'timed_out', $where);

            if ($what === 'signal') {
                expect($nested->accepted)->toBeTrue()
                    ->and($metadata['durable_wait_outcomes']['b']['payload'] ?? null)->toBe(self::PAYLOAD, $where);
            }
        }
    }

    /**
     * The run's durable row exists and its worker holds the lease, but its first parallel
     * group is not saved: a wait and a child are refused there and nothing is written. The
     * same run takes both once it waits on its branches.
     */
    public static function assertRefusedBeforeTheFirstFanOut(): void
    {
        $runId = self::plan();
        $seen = new stdClass;
        $seen->fired = 0;
        $open = static fn () => app(DurableSwarmManager::class)->wait($runId, 'b', 'early b');
        $dispatch = static fn () => app(DurableSwarmManager::class)->dispatchChildSwarm($runId, FakeSequentialSwarm::class, 'child-740');

        DB::listen(static function (QueryExecuted $query) use ($runId, $seen, $open, $dispatch): void {
            if ($seen->fired > 0
                || preg_match('/^update [`"]?swarm_durable_runs/i', $query->sql) !== 1
                || ! in_array($runId, $query->bindings, true)
                || ! self::onStack(DatabaseDurableRunStore::class, 'acquireLease')) {
                return;
            }

            $seen->fired++;
            $seen->before = self::everything($runId);
            $seen->errors = [self::thrownBy($open), self::thrownBy($dispatch)];
            $seen->after = self::everything($runId);
        });

        self::invoke($runId);

        expect($seen->fired)->toBe(1, 'the early openers ran')
            ->and($seen->after)->toBe($seen->before, 'nothing was written');

        foreach ($seen->errors as $error) {
            expect($error)->toBeInstanceOf(SwarmException::class)
                ->and($error->getMessage())->toContain("for durable run [{$runId}]: its first parallel group has not been saved yet, so nothing was written.");
        }

        // The fan-out went on, and the run now has a boundary to wait at.
        expect(self::row('swarm_durable_runs', $runId)->status)->toBe('waiting');

        $open();
        $dispatch();

        expect(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('status', 'waiting')->count())->toBe(2);
    }

    /**
     * A run released to fail with waits still open is `waiting` again when one of them
     * closes, and here a stray resume holds the history lease by then. That close is not
     * part of a fan-out: it must release the lease, or the stray worker, which read the
     * context before it, writes its older copy over the accepted signal.
     */
    public static function assertStrayResumeDoesNotOverwriteAnAcceptedSignal(): void
    {
        $runId = self::plan();
        self::invoke($runId);
        app(DurableSwarmManager::class)->wait($runId, 'a');
        app(DurableSwarmManager::class)->wait($runId, 'b');

        // The sender reads the run while it is waiting, and stops there.
        $sender = new Fiber(static fn (): bool => app(DurableSwarmManager::class)->signal($runId, 'b', self::PAYLOAD)->accepted);
        $paused = false;
        $closed = false;

        DB::listen(static function (QueryExecuted $query) use ($runId, $sender, &$paused, &$closed): void {
            if (! in_array($runId, $query->bindings, true)) {
                return;
            }

            if (! $paused && Fiber::getCurrent() === $sender && preg_match('/^select .* from [`"]?swarm_durable_runs/i', $query->sql) === 1) {
                $paused = true;
                Fiber::suspend();

                return;
            }

            // The stray worker holds the lease and has just read the context.
            if ($paused && ! $closed && Fiber::getCurrent() === null
                && preg_match('/^select .* from [`"]?swarm_contexts/i', $query->sql) === 1
                && self::onStack(SwarmRunner::class, 'readQueuedHierarchicalContinuation')) {
                $closed = true;
                $sender->resume();
            }
        });

        $sender->start();
        $store = app(DurableRunStore::class);

        expect($paused)->toBeTrue('the sender read the run')
            ->and($store->releaseWaitingRunForFailure($runId, (int) self::row('swarm_durable_runs', $runId)->next_step_index))->toBeTrue('released to fail');

        $failure = self::thrownBy(static fn () => self::resume($runId));

        expect($failure)->toBeInstanceOf(SwarmException::class, 'the stray resume found unfinished branches')
            ->and($closed)->toBeTrue('the signal landed under the stray worker')
            ->and($sender->getReturn())->toBeTrue('the signal was accepted');

        foreach (self::metadata($runId) as $where => $metadata) {
            expect($metadata['durable_wait_outcomes']['b']['payload'] ?? null)->toBe(self::PAYLOAD, $where);
        }
    }

    /**
     * A wait opened from outside between the final join and the run's completion releases
     * the worker's lease, as it did before #740.
     */
    public static function assertCompletionWindowStillReleasesTheLease(): void
    {
        $runId = self::plan();
        self::invoke($runId);
        self::runBranches($runId);

        $seen = new stdClass;
        $probe = self::beforeCompletion($runId, static function () use ($runId, $seen): void {
            $seen->held = self::row('swarm_run_histories', $runId)->execution_token;
            app(DurableSwarmManager::class)->wait($runId, 'b');
            $seen->after = self::row('swarm_run_histories', $runId)->execution_token;
        });

        self::resume($runId);
        $probe->armed = false;

        expect($probe->fired)->toBe(1)
            ->and($seen->held)->toBeString()
            ->and($seen->after)->toBeNull();
    }

    // ---------------------------------------------------------------- arrange

    /**
     * Fake the agents for a plan with one parallel group of two branches, behind a worker.
     * A looping plan passes the group twice. $worker is the fake of the worker before the
     * group and, in a looping plan, after it.
     */
    public static function plan(bool $loops = false, ?Closure $worker = null, ?Closure $branch = null): string
    {
        FakeHierarchicalCoordinator::fake([[
            'start_at' => 'gather_node',
            'nodes' => [
                'gather_node' => ['type' => 'worker', 'agent' => FakeResearcher::class, 'prompt' => 'gather', 'next' => 'parallel_node'],
                'parallel_node' => ['type' => 'parallel', 'branches' => ['writer_node', 'editor_node'], 'next' => $loops ? 'join_node' : 'finish_node'],
                'writer_node' => ['type' => 'worker', 'agent' => FakeWriter::class, 'prompt' => 'write-branch'],
                'editor_node' => ['type' => 'worker', 'agent' => FakeEditor::class, 'prompt' => 'edit-branch'],
                ...($loops ? ['join_node' => ['type' => 'worker', 'agent' => FakeResearcher::class, 'prompt' => 'join', 'next' => 'finish_node', 'loop' => ['to' => 'gather_node', 'max_iterations' => 2]]] : []),
                'finish_node' => ['type' => 'finish', 'output_from' => 'editor_node'],
            ],
        ]]);

        FakeResearcher::fake($worker ?? static fn (): string => 'researcher-out');
        FakeWriter::fake($branch ?? static fn (): string => 'writer-out');
        FakeEditor::fake(static fn (): string => 'editor-out');

        return self::$runIds[] = RunContext::newRunId();
    }

    public static function invoke(string $runId): void
    {
        (new InvokeSwarm(FakeHierarchicalFullSwarm::class, RunContext::from('queued-fan-out-740', $runId)->toQueuePayload()))->handle(app(SwarmRunner::class));
    }

    public static function resume(string $runId): void
    {
        (new ResumeQueuedHierarchicalSwarm($runId))->handle(app(QueuedHierarchicalCoordinator::class));
    }

    public static function runBranches(string $runId): void
    {
        foreach (DB::table('swarm_durable_branches')->where('run_id', $runId)->where('status', 'pending')->pluck('branch_id') as $branchId) {
            (new AdvanceDurableBranch($runId, (string) $branchId))->handle(app(DurableSwarmManager::class));
        }
    }

    /**
     * Run $act once inside the fan-out's transaction, after the run was put at its branches.
     */
    public static function insideFanOut(string $runId, Closure $act): stdClass
    {
        return NestedStepWriterScenarios::probe($runId, NestedStepWriterScenarios::READ, [
            [QueuedHierarchicalDurableCoordinator::class, 'enter'],
            [DurableRunContext::class, 'mergeCloserOutcomes'],
        ], $act, [[DatabaseDurableRunStore::class, 'waitForBranches']]);
    }

    /**
     * Run $act once just before the fan-out's own history write, the one its lease guards.
     */
    public static function beforeFanOutHistory(string $runId, Closure $act): stdClass
    {
        return NestedStepWriterScenarios::probe($runId, NestedStepWriterScenarios::HISTORY, [[QueuedHierarchicalDurableCoordinator::class, 'enter']], $act);
    }

    /**
     * Run $act once after the durable run completed and before its history does.
     */
    public static function beforeCompletion(string $runId, Closure $act): stdClass
    {
        $probe = new stdClass;
        $probe->fired = 0;
        $probe->armed = true;

        DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use ($runId, $act, $probe): void {
            if (! $probe->armed || $probe->fired > 0
                || ! in_array($runId, $bindings, true)
                || preg_match('/^(update|select .* from) [`"]?swarm_run_histories/i', $sql) !== 1
                || ! self::onStack(DatabaseRunHistoryStore::class, 'complete')) {
                return;
            }

            $probe->fired++;
            $act();
        });

        return $probe;
    }

    /**
     * Another worker takes the run's history lease.
     */
    public static function takeLease(string $runId): void
    {
        DB::table('swarm_run_histories')->where('run_id', $runId)->update(['execution_token' => 'another-worker-740']);
    }

    // ---------------------------------------------------------------- read

    public static function row(string $table, string $runId): object
    {
        return DB::table($table)->where('run_id', $runId)->first();
    }

    /**
     * @return array{context: array<string, mixed>, history: array<string, mixed>}
     */
    public static function metadata(string $runId): array
    {
        return [
            'context' => (array) (app(ContextStore::class)->find($runId)['metadata'] ?? []),
            'history' => (array) (app(RunHistoryStore::class)->find($runId)['metadata'] ?? []),
        ];
    }

    public static function thrownBy(Closure $act): ?Throwable
    {
        try {
            $act();
        } catch (Throwable $exception) {
            return $exception;
        }

        return null;
    }

    private static function everything(string $runId): string
    {
        $rows = [];

        foreach (['swarm_durable_runs', 'swarm_run_histories', 'swarm_contexts', 'swarm_durable_waits', 'swarm_durable_branches', 'swarm_durable_outbox'] as $table) {
            $rows[$table] = DB::table($table)->where('run_id', $runId)->get()->all();
        }

        $rows['swarm_durable_child_runs'] = DB::table('swarm_durable_child_runs')->where('parent_run_id', $runId)->get()->all();

        return json_encode($rows, JSON_THROW_ON_ERROR);
    }

    private static function onStack(string $class, string $method): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if ($frame['function'] === $method && is_a($frame['class'] ?? '', $class, true)) {
                return true;
            }
        }

        return false;
    }
}
