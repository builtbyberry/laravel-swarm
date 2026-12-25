<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Support;

use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmCancelled;
use BuiltByBerry\LaravelSwarm\Events\SwarmCompleted;
use BuiltByBerry\LaravelSwarm\Events\SwarmFailed;
use BuiltByBerry\LaravelSwarm\Exceptions\RequiredChildSwarmFailedException;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableChildSwarmCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Support\ActiveRunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeReviewer;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\InStepWaitRetryChildSwarm;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * #638 — a run whose last step starts a required child (#716) keeps that step's result and
 * waits for the child, then ends as the child did without running the step again. A last
 * step that opens anything else completes the run at once. Shared by the sqlite Feature
 * suite and the real-DB ProcessConcurrency suite (DurableLastStepRequiredChildTest in each).
 * Everything is scoped to the run a case creates.
 */
final class LastStepRequiredChildScenarios
{
    public const WAIT = 'approval';

    public const OUTPUT = 'last-step-output-638';

    private static int $lastStepCalls = 0;

    /** @var list<object> */
    private static array $terminalEvents = [];

    public static function setUp(): void
    {
        InStepWaitRetryScenarios::setUp();
        config()->set('swarm.durable.recovery.grace_seconds', 1);
        self::$lastStepCalls = 0;
        self::$terminalEvents = [];

        Event::listen([SwarmCompleted::class, SwarmFailed::class, SwarmCancelled::class], static function (object $event): void {
            self::$terminalEvents[] = $event;
        });
    }

    /**
     * @return list<object>
     */
    public static function terminalEvents(string $runId): array
    {
        return array_values(array_filter(self::$terminalEvents, static fn (object $event): bool => $event->runId === $runId));
    }

    public static function lastStepCalls(): int
    {
        return self::$lastStepCalls;
    }

    public static function openChild(string $runId, bool $required = true, string $key = 'last-step-child'): string
    {
        return app(DurableSwarmManager::class)->dispatchChildSwarm($runId, InStepWaitRetryChildSwarm::class, 'child-task-638', dedupeKey: $key, required: $required)->childRunId;
    }

    public static function endChild(string $childRunId, string $status): void
    {
        app(DurableChildSwarmCoordinator::class)->markChildTerminalIfNeeded($childRunId, $status, $status === 'completed' ? 'child-out' : null, $status === 'failed' ? ['class' => 'ChildFailed', 'message' => 'no'] : null);
    }

    /**
     * Run the topology to the end of its last step, whose agent runs $open.
     *
     * @param  Closure(string): void  $open
     */
    public static function runThroughLastStep(string $topology, Closure $open): string
    {
        $lastAgent = $topology === 'static hierarchical worker node' ? FakeWriter::class : FakeEditor::class;

        foreach ([FakeResearcher::class, FakeWriter::class, FakeEditor::class] as $agent) {
            $agent::fake(static function () use ($agent, $lastAgent, $open): string {
                if ($agent !== $lastAgent) {
                    return class_basename($agent).'-out';
                }

                self::$lastStepCalls++;
                $open(ActiveRunContext::current()->runId);

                return self::OUTPUT;
            });
        }

        FakeReviewer::fake(['child-out']);
        $runId = InStepWaitRetryScenarios::topologies()[$topology][0]();

        while (self::$lastStepCalls === 0) {
            DB::table('swarm_durable_outbox')->where('run_id', $runId)->delete();
            InStepWaitRetryScenarios::advance($runId, (int) InStepWaitRetryScenarios::run($runId)['next_step_index']);
        }

        return $runId;
    }

    /**
     * The last step is saved and the run waits: no job, no lease, no terminal event, and
     * neither a sweep nor a stray job moves it.
     */
    public static function expectHeld(string $runId): int
    {
        $next = (int) InStepWaitRetryScenarios::run($runId)['next_step_index'];
        InStepWaitRetryScenarios::recover($runId);
        InStepWaitRetryScenarios::advance($runId, $next);

        $run = InStepWaitRetryScenarios::run($runId);
        $history = InStepWaitRetryScenarios::history($runId);

        expect($run['status'])->toBe('waiting', 'run status')
            ->and((int) $run['next_step_index'])->toBe($next, 'cursor')
            ->and($run['execution_token'])->toBeNull('lease token')
            ->and($history['status'])->toBe('waiting', 'history status')
            ->and($history['execution_token'])->toBeNull('history lease')
            ->and(InStepWaitRetryScenarios::stepEntries($runId, $next))->toBe(0, 'step entries while held')
            ->and(InStepWaitRetryScenarios::recoveryPushes($runId, $next))->toBe(0, 'recovery pushes while held')
            ->and(self::terminalEvents($runId))->toBe([], 'terminal events while held')
            ->and(self::$lastStepCalls)->toBe(1, 'last step while held');

        return $next;
    }

    /**
     * One job exists for $next; it ends the run as $status without running an agent.
     */
    public static function expectEnds(string $runId, int $next, string $status): void
    {
        $delivered = 0;
        InStepWaitRetryScenarios::deliver($runId, $next, $delivered);

        $history = app(RunHistoryStore::class)->find($runId);

        expect($delivered)->toBe(1, 'jobs that end the run')
            ->and(InStepWaitRetryScenarios::run($runId)['status'])->toBe($status)
            ->and($history['status'])->toBe($status, 'history status')
            ->and(self::$lastStepCalls)->toBe(1, 'last step calls')
            ->and(self::terminalEvents($runId))->toHaveCount(1);
    }

    public static function waitsForRequiredChild(string $topology, string $ending): void
    {
        $child = '';
        $runId = self::runThroughLastStep($topology, static function (string $runId) use (&$child): void {
            $child = self::openChild($runId);
        });
        $stepsBefore = count(app(RunHistoryStore::class)->find($runId)['steps']);
        $next = self::expectHeld($runId);

        self::endChild($child, $ending);
        self::expectEnds($runId, $next, $ending === 'completed' ? 'completed' : 'failed');

        $history = app(RunHistoryStore::class)->find($runId);
        $event = self::terminalEvents($runId)[0];

        expect($history['steps'])->toHaveCount($stepsBefore)
            ->and($history['metadata']['durable_child_runs'][$child]['status'] ?? null)->toBe($ending, 'child outcome in history');

        if ($ending === 'completed') {
            expect($history['output'])->toBe(self::OUTPUT)
                ->and($event)->toBeInstanceOf(SwarmCompleted::class)
                ->and($event->output)->toBe(self::OUTPUT)
                ->and($event->metadata['durable_child_runs'][$child]['status'] ?? null)->toBe('completed', 'child outcome in SwarmCompleted');

            return;
        }

        expect($event)->toBeInstanceOf(SwarmFailed::class)
            ->and($event->exceptionClass)->toBe(RequiredChildSwarmFailedException::class)
            ->and($history['error']['child_run_id'] ?? null)->toBe($child);
    }

    /**
     * An ordinary child or wait does not hold the last step, and its later close leaves the
     * completed run alone.
     */
    public static function completesAtOnce(string $topology, string $opens): void
    {
        $child = '';
        $runId = self::runThroughLastStep($topology, static function (string $runId) use ($opens, &$child): void {
            if ($opens === 'child') {
                $child = self::openChild($runId, required: false);
            } else {
                app(DurableSwarmManager::class)->wait($runId, self::WAIT);
            }
        });

        $expectCompleted = static function () use ($runId): void {
            $history = app(RunHistoryStore::class)->find($runId);

            expect(InStepWaitRetryScenarios::run($runId)['status'])->toBe('completed')
                ->and($history['status'])->toBe('completed')
                ->and($history['output'])->toBe(self::OUTPUT)
                ->and(self::$lastStepCalls)->toBe(1)
                ->and(self::terminalEvents($runId))->toHaveCount(1);
        };
        $expectCompleted();

        if ($opens === 'child') {
            self::endChild($child, 'completed');
        } else {
            app(DurableSwarmManager::class)->signal($runId, self::WAIT, ['approved' => true]);
        }

        $expectCompleted();
    }

    /**
     * A run held for its required child also waits for any other wait still open.
     */
    public static function waitsForEveryOpenWait(string $topology): void
    {
        $child = '';
        $runId = self::runThroughLastStep($topology, static function (string $runId) use (&$child): void {
            $child = self::openChild($runId);
            app(DurableSwarmManager::class)->wait($runId, self::WAIT);
        });
        self::expectHeld($runId);

        self::endChild($child, 'completed');
        $next = self::expectHeld($runId);

        expect(app(DurableSwarmManager::class)->signal($runId, self::WAIT, ['approved' => true])->accepted)->toBeTrue();
        self::expectEnds($runId, $next, 'completed');
    }

    /**
     * A run whose waits are no longer counted is held all the same, not queued over and
     * over while the child runs.
     */
    public static function waitsWhenWaitsAreNotCounted(string $topology): void
    {
        $child = '';
        $runId = self::runThroughLastStep($topology, static function (string $runId) use (&$child): void {
            $child = self::openChild($runId);
            DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['open_wait_count' => null]);
        });
        $next = self::expectHeld($runId);

        self::endChild($child, 'completed');
        self::expectEnds($runId, $next, 'completed');
    }

    public static function pausedWhileHeld(string $topology, bool $closedWhilePaused): void
    {
        $child = '';
        $runId = self::runThroughLastStep($topology, static function (string $runId) use (&$child): void {
            $child = self::openChild($runId);
        });
        $next = self::expectHeld($runId);
        $manager = app(DurableSwarmManager::class);
        $manager->pause($runId);

        if ($closedWhilePaused) {
            self::endChild($child, 'completed');
            $manager->resume($runId);
        } else {
            $manager->resume($runId);
            self::expectHeld($runId);
            self::endChild($child, 'completed');
        }

        self::expectEnds($runId, $next, 'completed');
    }

    /**
     * Cancelled, or past its deadline, while it waits for the child: ended once, and the
     * child's later outcome changes nothing.
     */
    public static function endedWhileHeld(string $topology, string $how): void
    {
        $child = '';
        $runId = self::runThroughLastStep($topology, static function (string $runId) use (&$child): void {
            $child = self::openChild($runId);
        });
        $next = self::expectHeld($runId);

        if ($how === 'cancelled') {
            app(DurableSwarmManager::class)->cancel($runId);
        } else {
            self::endChild($child, 'completed');
            DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['timeout_at' => now('UTC')->subMinute()]);
            $delivered = 0;
            InStepWaitRetryScenarios::deliver($runId, $next, $delivered);
        }

        expect(InStepWaitRetryScenarios::run($runId)['status'])->toBe($how)
            ->and(InStepWaitRetryScenarios::history($runId)['status'])->toBe($how)
            ->and(self::$lastStepCalls)->toBe(1)
            ->and(self::terminalEvents($runId))->toHaveCount(1);
    }
}
