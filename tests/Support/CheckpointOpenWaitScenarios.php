<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Support;

use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmStepCompleted;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableBranch;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableChildSwarmCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Support\ActiveRunContext;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeReviewer;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\DurableWaitAttributeSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeStaticHierarchicalParallelInLoopSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\InStepWaitRetrySequentialSwarm;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/**
 * #658 — a step checkpoint taken while one of the run's waits is open leaves the run
 * waiting with its cursor moved on and dispatches nothing; closing the last open wait
 * dispatches the next step once. Shared by the sqlite Feature suite and the real-DB
 * ProcessConcurrency suite (DurableCheckpointRespectsOpenWaitTest in each), so every
 * engine runs the same cases. Everything is scoped to the run a case creates.
 *
 * The waits are opened as an application opens them, through DurableSwarmManager::wait()
 * and dispatchChildSwarm(), from inside the step's agent: the step keeps its history
 * lease, so its checkpoint commits and can be held (#638). The dispatches are counted as
 * InStepWaitRetryScenarios counts them.
 */
final class CheckpointOpenWaitScenarios
{
    public const WAIT = 'approval';

    /** @var array<string, int> */
    private static array $calls = [];

    public static function setUp(bool $eager = false): void
    {
        InStepWaitRetryScenarios::setUp($eager);
        // A sweep moments after the checkpoint already finds whatever it would recover.
        config()->set('swarm.durable.recovery.grace_seconds', 1);
        self::$calls = [];
    }

    /**
     * @return array<string, string>
     */
    public static function closers(): array
    {
        return ['signal' => 'signal', 'timeout' => 'timeout', 'child outcome' => 'child'];
    }

    /**
     * Every agent succeeds; $agent runs $open on its first call.
     *
     * @param  class-string  $agent
     * @param  Closure(string): void  $open
     */
    private static function fakeAgents(string $agent, Closure $open): void
    {
        foreach ([FakeResearcher::class, FakeWriter::class, FakeEditor::class, FakeReviewer::class] as $fake) {
            $fake::fake(static function () use ($fake, $agent, $open): string {
                self::$calls[$fake] = (self::$calls[$fake] ?? 0) + 1;

                if ($fake === $agent && self::$calls[$fake] === 1) {
                    $open(ActiveRunContext::current()->runId);
                }

                return class_basename($fake).'-out';
            });
        }
    }

    private static function openWait(string $runId, string $name = self::WAIT, ?int $timeoutSeconds = null): void
    {
        app(DurableSwarmManager::class)->wait($runId, $name, timeoutSeconds: $timeoutSeconds);
    }

    private static function openChild(string $runId, string $childRunId, bool $required = false): void
    {
        app(DurableSwarmManager::class)->dispatchChildSwarm($runId, FakeSequentialSwarm::class, RunContext::from('child-task', $childRunId), required: $required);
    }

    private static function finishChild(string $childRunId, string $status): void
    {
        app(DurableChildSwarmCoordinator::class)->markChildTerminalIfNeeded($childRunId, $status, $status === 'completed' ? 'child-out' : null, $status === 'failed' ? ['class' => 'ChildFailed', 'message' => 'no'] : null);
    }

    private static function close(string $closer, string $runId, ?string $childRunId = null): void
    {
        match ($closer) {
            'signal' => self::signal($runId, self::WAIT),
            'timeout' => InStepWaitRetryScenarios::close('timeout', $runId),
            default => self::finishChild((string) $childRunId, 'completed'),
        };
    }

    private static function signal(string $runId, string $name): void
    {
        expect(app(DurableSwarmManager::class)->signal($runId, $name, ['approved' => true])->accepted)->toBeTrue("signal [{$name}]");
    }

    /**
     * The sequential run whose second step opens $open and checkpoints.
     *
     * @param  Closure(string): void  $open
     */
    private static function sequentialAfterCheckpoint(Closure $open): string
    {
        self::fakeAgents(FakeWriter::class, $open);
        $runId = InStepWaitRetrySequentialSwarm::make()->dispatchDurable('checkpoint-open-wait-658')->runId;
        InStepWaitRetryScenarios::advanceTo($runId, 1);
        InStepWaitRetryScenarios::advance($runId, 1);

        return $runId;
    }

    /**
     * Waiting, moved on to $next, owned by nobody, with nothing dispatched for it.
     */
    private static function expectHeld(string $runId, int $next): void
    {
        $run = InStepWaitRetryScenarios::run($runId);
        $history = InStepWaitRetryScenarios::history($runId);

        expect($run['status'])->toBe('waiting', 'run status')
            ->and((int) $run['next_step_index'])->toBe($next, 'cursor')
            ->and($run['execution_token'])->toBeNull('lease token')
            ->and($run['leased_until'])->toBeNull('lease')
            ->and($run['current_node_id'])->toBeNull('no node while held')
            ->and($history['status'])->toBe('waiting', 'history status')
            ->and($history['execution_token'])->toBeNull('history lease')
            ->and(InStepWaitRetryScenarios::stepEntries($runId, $next))->toBe(0, 'step entries while held')
            ->and(InStepWaitRetryScenarios::recoveryPushes($runId, $next))->toBe(0, 'recovery pushes while held');
    }

    /**
     * Exactly one job exists for $next; delivering it runs the rest of the run.
     *
     * @param  class-string  $stepAgent
     * @param  class-string  $nextAgent
     */
    private static function expectDispatchedOnceThenCompletes(string $runId, int $next, string $stepAgent = FakeWriter::class, string $nextAgent = FakeEditor::class): void
    {
        expect(InStepWaitRetryScenarios::run($runId)['status'])->toBe('pending', 'run after its last close')
            ->and(InStepWaitRetryScenarios::history($runId)['status'])->toBe('pending', 'history after its last close');

        $delivered = 0;
        InStepWaitRetryScenarios::deliver($runId, $next, $delivered);

        expect($delivered)->toBe(1, 'jobs for the next step')
            ->and(self::$calls[$nextAgent] ?? 0)->toBe(1, 'next agent calls');

        InStepWaitRetryScenarios::finish($runId, $next + 1);

        expect(InStepWaitRetryScenarios::run($runId)['status'])->toBe('completed')
            ->and(self::$calls[$stepAgent])->toBe(1, 'step agent calls')
            ->and(self::$calls[$nextAgent])->toBe(1, 'next agent calls');
    }

    public static function heldUntilClosed(string $topology, string $closer): void
    {
        [$dispatch, $step, $stepAgent, $nextAgent] = InStepWaitRetryScenarios::topologies()[$topology];
        $childRunId = (string) Str::ulid();
        self::fakeAgents($stepAgent, static fn (string $runId) => match ($closer) {
            'signal' => self::openWait($runId),
            'timeout' => self::openWait($runId, timeoutSeconds: 3600),
            default => self::openChild($runId, $childRunId),
        });
        $runId = $dispatch();
        InStepWaitRetryScenarios::advanceTo($runId, $step);
        $eagerBefore = InStepWaitRetryScenarios::eagerPushes($runId, $step + 1);

        InStepWaitRetryScenarios::advance($runId, $step);

        self::expectHeld($runId, $step + 1);

        // Neither a sweep nor a stray job for the step moves it while the wait is open.
        test()->travel(5)->seconds();
        InStepWaitRetryScenarios::recover($runId);
        InStepWaitRetryScenarios::advance($runId, $step + 1);
        self::expectHeld($runId, $step + 1);
        expect(InStepWaitRetryScenarios::eagerPushes($runId, $step + 1) - $eagerBefore)->toBe(0, 'eager pushes while held')
            ->and(self::$calls[$nextAgent] ?? 0)->toBe(0, 'next agent while held');

        self::close($closer, $runId, $childRunId);

        expect(InStepWaitRetryScenarios::eagerPushes($runId, $step + 1) - $eagerBefore)
            ->toBe(config('swarm.durable.eager_dispatch') && $closer !== 'timeout' ? 1 : 0, 'eager pushes after the close');
        self::expectDispatchedOnceThenCompletes($runId, $step + 1, $stepAgent, $nextAgent);
    }

    public static function twoOpenWaits(): void
    {
        $runId = self::sequentialAfterCheckpoint(static function (string $runId): void {
            self::openWait($runId);
            self::openWait($runId, 'second');
        });
        self::expectHeld($runId, 2);

        self::signal($runId, 'second');
        self::expectHeld($runId, 2);

        self::signal($runId, self::WAIT);
        self::expectDispatchedOnceThenCompletes($runId, 2);
    }

    /**
     * Nothing is held when no wait is open, when the count drifted high with no open wait
     * row to end the hold, or when the run stopped counting its waits.
     */
    public static function notHeld(string $case): void
    {
        $runId = self::sequentialAfterCheckpoint(static function (string $runId) use ($case): void {
            if ($case === 'count drifted high') {
                DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['open_wait_count' => 1]);
            }

            if ($case === 'waits not counted') {
                // Through the store alone, so the wait is not published to the history.
                app(DurableRunStore::class)->createWait($runId, self::WAIT);
                DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['open_wait_count' => null]);
            }
        });

        expect(InStepWaitRetryScenarios::run($runId)['current_node_id'])->not->toBeNull()
            ->and(InStepWaitRetryScenarios::stepEntries($runId, 2))->toBe(1);
        self::expectDispatchedOnceThenCompletes($runId, 2);
    }

    /**
     * A run that does not count its waits is held for one its step opened, like any other,
     * and the step runs once: whether the count was already gone when the step opened the
     * wait, or went while it ran.
     */
    public static function uncountedRunIsHeld(string $topology, string $closer, bool $fromTheStart): void
    {
        [$dispatch, $step, $stepAgent, $nextAgent] = InStepWaitRetryScenarios::topologies()[$topology];
        $childRunId = (string) Str::ulid();
        self::fakeAgents($stepAgent, static function (string $runId) use ($closer, $childRunId, $fromTheStart): void {
            if ($fromTheStart) {
                self::stopCounting($runId);
            }
            match ($closer) {
                'signal' => self::openWait($runId),
                'timeout' => self::openWait($runId, timeoutSeconds: 3600),
                default => self::openChild($runId, $childRunId),
            };
            if (! $fromTheStart) {
                self::stopCounting($runId);
            }
        });
        $runId = $dispatch();
        InStepWaitRetryScenarios::advanceTo($runId, $step);
        InStepWaitRetryScenarios::advance($runId, $step);
        self::expectHeld($runId, $step + 1);

        self::close($closer, $runId, $childRunId);
        self::expectDispatchedOnceThenCompletes($runId, $step + 1, $stepAgent, $nextAgent);
    }

    /**
     * A wait of such a run closes before the step's checkpoint: the step keeps its result.
     */
    public static function uncountedWaitClosesBeforeCheckpoint(bool $afterTheStepIsRecorded, bool $anotherStaysOpen): void
    {
        if ($afterTheStepIsRecorded) {
            Event::listen(SwarmStepCompleted::class, static function (SwarmStepCompleted $event): void {
                if ($event->agentClass === FakeWriter::class) {
                    self::signal($event->runId, self::WAIT);
                }
            });
        }

        $runId = self::sequentialAfterCheckpoint(static function (string $runId) use ($afterTheStepIsRecorded, $anotherStaysOpen): void {
            self::openWait($runId);
            if ($anotherStaysOpen) {
                self::openWait($runId, 'second');
            }
            self::stopCounting($runId);
            if (! $afterTheStepIsRecorded) {
                self::signal($runId, self::WAIT);
            }
        });

        if ($anotherStaysOpen) {
            self::expectHeld($runId, 2);
            self::signal($runId, 'second');
        }

        self::expectDispatchedOnceThenCompletes($runId, 2);
    }

    /**
     * An application closing a wait with a status of its own stops the count (UPGRADING).
     */
    private static function stopCounting(string $runId): void
    {
        self::openWait($runId, 'closed by hand');
        app(DurableRunStore::class)->releaseWaitWithOutcome($runId, 'closed by hand', 'done_by_hand', []);

        expect(InStepWaitRetryScenarios::run($runId)['open_wait_count'])->toBeNull();
    }

    /**
     * A held run is paused; its wait closes while it is paused, or after it resumes.
     */
    public static function pausedWhileHeld(bool $closedWhilePaused): void
    {
        $runId = self::sequentialAfterCheckpoint(static fn (string $runId) => self::openWait($runId));
        $manager = app(DurableSwarmManager::class);
        $manager->pause($runId);

        if ($closedWhilePaused) {
            self::signal($runId, self::WAIT);
            expect(InStepWaitRetryScenarios::stepEntries($runId, 2))->toBe(0, 'entries while paused');
            $manager->resume($runId);
        } else {
            $manager->resume($runId);
            self::expectHeld($runId, 2);
            self::signal($runId, self::WAIT);
        }

        self::expectDispatchedOnceThenCompletes($runId, 2);
    }

    /**
     * A required child (#716) fails while the parent is held on it and on another wait:
     * the parent fails at its next step job, and no later step runs.
     */
    public static function requiredChildFails(): void
    {
        $childRunId = (string) Str::ulid();
        $runId = self::sequentialAfterCheckpoint(static function (string $runId) use ($childRunId): void {
            self::openWait($runId);
            self::openChild($runId, $childRunId, required: true);
        });
        self::expectHeld($runId, 2);

        self::finishChild($childRunId, 'failed');
        $delivered = 0;
        InStepWaitRetryScenarios::deliver($runId, 2, $delivered);

        expect($delivered)->toBe(1)
            ->and(InStepWaitRetryScenarios::run($runId)['status'])->toBe('failed')
            ->and(self::$calls[FakeEditor::class] ?? 0)->toBe(0, 'the step after the hold');
    }

    /**
     * The required child fails after the step ended and before its checkpoint, when another
     * wait would keep the run waiting: one the step opened, or one the swarm declares at the
     * same boundary, which is then not entered. The child's own job was for the step that has
     * now finished, so the checkpoint dispatches the one that fails the run (#638).
     */
    public static function requiredChildFailsBeforeCheckpoint(bool $declaredWait): void
    {
        $childRunId = (string) Str::ulid();
        $agent = $declaredWait ? FakeResearcher::class : FakeWriter::class;
        self::fakeAgents($agent, static function (string $runId) use ($childRunId, $declaredWait): void {
            self::openChild($runId, $childRunId, required: true);

            if (! $declaredWait) {
                self::openWait($runId);
            }
        });
        $swarm = $declaredWait ? DurableWaitAttributeSwarm::class : InStepWaitRetrySequentialSwarm::class;
        $step = $declaredWait ? 0 : 1;
        $runId = $swarm::make()->dispatchDurable('checkpoint-open-wait-658')->runId;
        InStepWaitRetryScenarios::advanceTo($runId, $step);
        app(DurableSwarmManager::class)->beforeStepCheckpointForTesting(static fn () => self::finishChild($childRunId, 'failed'));

        InStepWaitRetryScenarios::advance($runId, $step);
        app(DurableSwarmManager::class)->beforeStepCheckpointForTesting(null);
        $delivered = 0;
        InStepWaitRetryScenarios::deliver($runId, $step + 1, $delivered);

        expect($delivered)->toBe(1)
            ->and(InStepWaitRetryScenarios::run($runId)['status'])->toBe('failed')
            ->and(InStepWaitRetryScenarios::history($runId)['status'])->toBe('failed')
            ->and(self::$calls[$agent])->toBe(1, 'the step')
            ->and(array_sum(self::$calls))->toBe($step + 1, 'no later step')
            ->and(DB::table('swarm_durable_waits')->where('run_id', $runId)->count())->toBe($declaredWait ? 1 : 2, 'nothing more is opened for a run that must fail');
    }

    /**
     * A run v0.29.0 moved past an open wait after its signal was recorded but not
     * accepted: its next checkpoint holds it, the same signal sent again is a duplicate,
     * and one with a new idempotency key releases it.
     */
    public static function waitLeftOpenBeforeUpgrade(): void
    {
        self::fakeAgents(FakeResearcher::class, static fn (string $runId) => self::openWait($runId));
        $runId = InStepWaitRetrySequentialSwarm::make()->dispatchDurable('checkpoint-open-wait-658')->runId;
        InStepWaitRetryScenarios::advance($runId, 0);
        // The row as v0.29.0's checkpoint left it.
        DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['status' => 'pending']);
        $manager = app(DurableSwarmManager::class);
        expect($manager->signal($runId, self::WAIT, ['approved' => true], 'key-1')->accepted)->toBeFalse();

        InStepWaitRetryScenarios::advance($runId, 1);
        self::expectHeld($runId, 2);
        expect($manager->signal($runId, self::WAIT, ['approved' => true], 'key-1')->accepted)->toBeFalse();
        self::expectHeld($runId, 2);

        expect($manager->signal($runId, self::WAIT, ['approved' => true], 'key-2')->accepted)->toBeTrue();
        self::expectDispatchedOnceThenCompletes($runId, 2);
    }

    /**
     * Held at a loop's back-edge, where the checkpoint also clears the parallel group's
     * branch rows: the close releases the run into the next pass, whose lease writes the
     * node back, and the group runs again.
     */
    public static function heldAtLoopBackEdge(): void
    {
        self::fakeAgents(FakeReviewer::class, static fn (string $runId) => self::openWait($runId));
        $runId = FakeStaticHierarchicalParallelInLoopSwarm::make()->dispatchDurable('checkpoint-open-wait-658')->runId;
        $manager = app(DurableSwarmManager::class);
        $advance = static function () use ($runId, $manager): void {
            $branches = DB::table('swarm_durable_branches')->where('run_id', $runId)->where('status', 'pending')->pluck('branch_id');

            foreach ($branches as $branchId) {
                (new AdvanceDurableBranch($runId, $branchId))->handle($manager);
            }

            if ($branches->isEmpty()) {
                InStepWaitRetryScenarios::advance($runId, (int) InStepWaitRetryScenarios::run($runId)['next_step_index']);
            }
        };

        for ($i = 0; $i < 10 && (self::$calls[FakeReviewer::class] ?? 0) === 0; $i++) {
            $advance();
        }

        $next = (int) InStepWaitRetryScenarios::run($runId)['next_step_index'];
        self::expectHeld($runId, $next);
        expect(DB::table('swarm_durable_branches')->where('run_id', $runId)->count())->toBe(0, 'the group cleared for the next pass');

        self::signal($runId, self::WAIT);

        expect(InStepWaitRetryScenarios::stepEntries($runId, $next))->toBe(1);

        $delivered = 0;
        InStepWaitRetryScenarios::deliver($runId, $next, $delivered);

        expect($delivered)->toBe(1)
            ->and(InStepWaitRetryScenarios::run($runId)['current_node_id'])->not->toBeNull('the node after the next step');

        for ($i = 0; $i < 30 && InStepWaitRetryScenarios::run($runId)['status'] !== 'completed'; $i++) {
            $advance();
        }

        expect(InStepWaitRetryScenarios::run($runId)['status'])->toBe('completed')
            ->and(self::$calls)->toBe([FakeEditor::class => 3, FakeResearcher::class => 3, FakeWriter::class => 3, FakeReviewer::class => 3]);
    }
}
