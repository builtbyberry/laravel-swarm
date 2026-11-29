<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Support;

use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Responses\DurableRetryPolicy;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Support\ActiveRunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeReviewer;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence\HookedCloseDurableRunStore;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\InStepWaitRetryChildSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\InStepWaitRetryHierarchicalSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\InStepWaitRetrySequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\InStepWaitRetryStaticHierarchicalSwarm;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

/**
 * #653 — a durable step that opens a wait (wait() or a child-swarm dispatch) and then
 * throws a retryable exception is not retried until that wait closes; closing it
 * dispatches the retry once. Shared by the sqlite Feature suite
 * (DurableRetryWaitsForInStepWaitTest) and the real-DB suite
 * (ProcessConcurrency/DurableRetryWaitsForInStepWaitTest), so every engine runs the same
 * cases. Everything is scoped to the run a case creates: the real engines' database is
 * shared and not refreshed.
 *
 * A dispatch is counted where it is made, never by advancing the run by hand: a closer
 * writes a step entry to the durable outbox (with eager dispatch on it also pushes that
 * entry's job), and recovery pushes a job of its own. Queue::fake() records the pushes.
 */
final class InStepWaitRetryScenarios
{
    public const TASK = 'in-step-wait-retry-653';

    public const WAIT = 'approval';

    /** The retry backoff the fixture swarms' policy uses. */
    public static int $backoffSeconds = 0;

    /** @var array<string, int> */
    private static array $calls = [];

    private static ?string $childRunId = null;

    /** @var array<string, int> */
    private static array $deliveredPushes = [];

    public static function policy(): DurableRetryPolicy
    {
        return new DurableRetryPolicy(3, [self::$backoffSeconds]);
    }

    public static function setUp(bool $eager = false): void
    {
        config()->set('swarm.persistence.driver', 'database');
        config()->set('queue.connections.durable-test', ['driver' => 'null']);
        config()->set('swarm.durable.queue.connection', 'durable-test');
        config()->set('swarm.durable.queue.name', 'swarm-durable');
        config()->set('swarm.durable.eager_dispatch', $eager);

        foreach ([DurableRunStore::class, RunHistoryStore::class, DurableSwarmManager::class] as $abstract) {
            app()->forgetInstance($abstract);
        }

        Queue::fake();

        self::$backoffSeconds = 0;
        self::$calls = [];
        self::$childRunId = null;
        self::$deliveredPushes = [];
    }

    /**
     * Sequential, dynamic hierarchical and static hierarchical runs: the dispatch, the
     * failing step, its agent, and the agent of the step after it.
     *
     * @return array<string, array{0: Closure(): string, 1: int, 2: class-string, 3: class-string}>
     */
    public static function topologies(): array
    {
        return [
            'sequential' => [static fn (): string => InStepWaitRetrySequentialSwarm::make()->dispatchDurable(self::TASK)->runId, 1, FakeWriter::class, FakeEditor::class],
            'dynamic hierarchical worker node' => [static function (): string {
                FakeHierarchicalCoordinator::fake([[
                    'start_at' => 'writer_node',
                    'nodes' => [
                        'writer_node' => ['type' => 'worker', 'agent' => FakeWriter::class, 'prompt' => 'writer-task', 'next' => 'editor_node'],
                        'editor_node' => ['type' => 'worker', 'agent' => FakeEditor::class, 'prompt' => 'editor-task', 'next' => 'finish_node'],
                        'finish_node' => ['type' => 'finish', 'output_from' => 'editor_node'],
                    ],
                ]]);

                return InStepWaitRetryHierarchicalSwarm::make()->dispatchDurable(self::TASK)->runId;
            }, 1, FakeWriter::class, FakeEditor::class],
            'static hierarchical worker node' => [static fn (): string => InStepWaitRetryStaticHierarchicalSwarm::make()->dispatchDurable(self::TASK)->runId, 1, FakeResearcher::class, FakeWriter::class],
        ];
    }

    /**
     * What the failing step opens before it throws: an application wait, or a child swarm.
     *
     * @return array<string, string>
     */
    public static function waitKinds(): array
    {
        return ['wait()' => 'wait', 'child swarm' => 'child'];
    }

    /**
     * A zero-delay retry, and a delayed one closed before its deadline.
     *
     * @return array<string, int>
     */
    public static function delays(): array
    {
        return ['zero-delay retry' => 0, 'delayed retry' => 60];
    }

    public static function calls(string $agent): int
    {
        return self::$calls[$agent] ?? 0;
    }

    /**
     * Fake every agent: the failing step's agent runs $open on its first call and then
     * throws a retryable exception; every later call, and every other agent, succeeds.
     *
     * @param  class-string  $failingAgent
     * @param  Closure(string): void  $open
     */
    public static function fakeAgents(string $failingAgent, Closure $open): void
    {
        foreach ([FakeResearcher::class, FakeWriter::class, FakeEditor::class] as $agent) {
            $agent::fake(static function () use ($agent, $failingAgent, $open): string {
                self::$calls[$agent] = (self::$calls[$agent] ?? 0) + 1;

                if ($agent === $failingAgent && self::$calls[$agent] === 1) {
                    $open(ActiveRunContext::current()->runId);

                    throw new RuntimeException('in-step wait then a retryable failure (#653)');
                }

                return class_basename($agent).'-out';
            });
        }

        FakeReviewer::fake(['child-out']);
    }

    /**
     * Open what $kind names on the run, from inside its step.
     */
    public static function open(string $kind, string $runId): void
    {
        $manager = app(DurableSwarmManager::class);

        if ($kind === 'wait') {
            $manager->wait($runId, self::WAIT, 'Waiting for #653');

            return;
        }

        if ($kind === 'timeout') {
            $manager->wait($runId, self::WAIT, 'Waiting for #653', 3600);

            return;
        }

        self::$childRunId = $manager->dispatchChildSwarm($runId, InStepWaitRetryChildSwarm::class, 'child-task-653')->childRunId;
    }

    /**
     * Close what $kind opened: signal the wait, or run the child to completion.
     */
    public static function close(string $kind, string $runId): void
    {
        $manager = app(DurableSwarmManager::class);

        if ($kind === 'wait') {
            expect($manager->signal($runId, self::WAIT, ['approved' => true])->accepted)->toBeTrue();

            return;
        }

        if ($kind === 'timeout') {
            // Only the wait's deadline is moved; recovery scoped to the run times it out.
            $past = now('UTC')->subMinute();
            DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', self::WAIT)->update(['timeout_at' => $past]);
            DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['wait_timeout_at' => $past]);
            $manager->recover(runId: $runId);

            expect(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', self::WAIT)->value('status'))->toBe('timed_out');

            return;
        }

        expect(self::$childRunId)->toBeString();
        (new AdvanceDurableSwarm((string) self::$childRunId, 0))->handle($manager);

        expect($manager->find((string) self::$childRunId)['status'])->toBe('completed');
    }

    public static function advance(string $runId, int $step): void
    {
        (new AdvanceDurableSwarm($runId, $step))->handle(app(DurableSwarmManager::class));
    }

    /**
     * Run the steps before $step, then clear the run's outbox, so every entry found
     * afterwards was written by the failure or a closer.
     */
    public static function advanceTo(string $runId, int $step): void
    {
        for ($before = 0; $before < $step; $before++) {
            self::advance($runId, $before);
        }

        DB::table('swarm_durable_outbox')->where('run_id', $runId)->delete();
    }

    /**
     * Step entries in the outbox for this run's step (a closer's or the failure's).
     */
    public static function stepEntries(string $runId, int $step): int
    {
        return DB::table('swarm_durable_outbox')
            ->where('run_id', $runId)
            ->where('dispatch_type', 'step')
            ->get(['payload'])
            ->filter(static fn (object $entry): bool => (int) (json_decode((string) $entry->payload, true)['step_index'] ?? -1) === $step)
            ->count();
    }

    /**
     * Advance jobs pushed for this run's step that own no outbox entry: recovery's.
     */
    public static function recoveryPushes(string $runId, int $step): int
    {
        return Queue::pushed(AdvanceDurableSwarm::class, static fn (AdvanceDurableSwarm $job): bool => $job->runId === $runId && $job->stepIndex === $step && $job->outboxEntryId === null)->count();
    }

    /**
     * Advance jobs pushed for this run's step on behalf of an outbox entry: eager pushes.
     */
    public static function eagerPushes(string $runId, int $step): int
    {
        return Queue::pushed(AdvanceDurableSwarm::class, static fn (AdvanceDurableSwarm $job): bool => $job->runId === $runId && $job->stepIndex === $step && $job->outboxEntryId !== null)->count();
    }

    /**
     * Deliver every job a closer or recovery made for this run's step: each outbox entry
     * (removed as the relay removes what it pushes) and each recovery push.
     */
    public static function deliver(string $runId, int $step, int &$delivered): void
    {
        $manager = app(DurableSwarmManager::class);
        $entries = DB::table('swarm_durable_outbox')->where('run_id', $runId)->where('dispatch_type', 'step')->get(['id', 'payload']);

        foreach ($entries as $entry) {
            if ((int) (json_decode((string) $entry->payload, true)['step_index'] ?? -1) !== $step) {
                continue;
            }

            DB::table('swarm_durable_outbox')->where('id', $entry->id)->delete();
            (new AdvanceDurableSwarm($runId, $step))->handle($manager);
            $delivered++;
        }

        $pushes = Queue::pushed(AdvanceDurableSwarm::class, static fn (AdvanceDurableSwarm $job): bool => $job->runId === $runId && $job->stepIndex === $step && $job->outboxEntryId === null);

        foreach ($pushes->slice(self::$deliveredPushes[$runId.':'.$step] ?? 0) as $job) {
            $job->handle($manager);
            $delivered++;
        }

        self::$deliveredPushes[$runId.':'.$step] = $pushes->count();
    }

    public static function recover(string $runId): void
    {
        app(DurableSwarmManager::class)->recover(runId: $runId);
    }

    /**
     * @return array<string, mixed>
     */
    public static function run(string $runId): array
    {
        return (array) DB::table('swarm_durable_runs')->where('run_id', $runId)->first();
    }

    /**
     * @return array<string, mixed>
     */
    public static function history(string $runId): array
    {
        return (array) DB::table('swarm_run_histories')->where('run_id', $runId)->first(['status', 'execution_token', 'leased_until', 'metadata', 'context']);
    }

    /**
     * The run context row's metadata, as the wait's opener and closers committed it.
     *
     * @return array<string, mixed>
     */
    public static function contextMetadata(string $runId): array
    {
        $metadata = app(ContextStore::class)->find($runId)['metadata'] ?? [];

        expect($metadata)->not->toBe([], 'context metadata');

        return $metadata;
    }

    /**
     * The retry is held: the run is waiting with the attempt counted and the step's lease
     * released, history says waiting and owns nothing, and nothing was dispatched. The
     * attempt is in history's metadata until a closer next publishes history from the
     * run's context ($annotated false), as before #653.
     */
    public static function expectHeld(string $runId, int $step, int $attempt = 1, bool $annotated = true): void
    {
        $run = self::run($runId);
        $history = self::history($runId);

        expect($run['status'])->toBe('waiting', 'run status')
            ->and((int) $run['retry_attempt'])->toBe($attempt, 'retry attempt')
            ->and($run['next_retry_at'])->not->toBeNull('next_retry_at')
            ->and($run['execution_token'])->toBeNull('the failed step\'s lease token')
            ->and($run['leased_until'])->toBeNull('the failed step\'s lease')
            ->and((int) $run['next_step_index'])->toBe($step, 'cursor')
            ->and($history['status'])->toBe('waiting', 'history status')
            ->and($history['execution_token'])->toBeNull('history ownership')
            ->and(json_decode((string) $history['metadata'], true)['durable_retry_attempt'] ?? null)->toBe($annotated ? $attempt : null, 'history retry attempt')
            ->and(array_diff_key(self::contextMetadata($runId), json_decode((string) $history['metadata'], true) ?? []))->toBe([], 'history keeps the metadata the wait published')
            ->and(self::stepEntries($runId, $step))->toBe(0, 'step entries while held')
            ->and(self::recoveryPushes($runId, $step))->toBe(0, 'recovery pushes while held');
    }

    /**
     * A step opens a wait (or a child swarm) and then throws a retryable exception. The
     * run stays waiting with nothing dispatched, a recovery sweep dispatches nothing, and
     * closing the wait dispatches the retry once: at once for a zero-delay retry, or by
     * recovery when a delayed retry's deadline passes. The retry runs the same step once,
     * and the run completes.
     */
    public static function heldUntilClosed(string $topology, string $kind, int $delay): void
    {
        [$dispatch, $step, $stepAgent, $nextAgent] = self::topologies()[$topology];
        self::$backoffSeconds = $delay;
        self::fakeAgents($stepAgent, static fn (string $runId) => self::open($kind, $runId));
        $runId = $dispatch();
        self::advanceTo($runId, $step);
        $before = self::run($runId);
        // The previous step's checkpoint already pushed this step once with eager dispatch on.
        $eagerBefore = self::eagerPushes($runId, $step);

        self::advance($runId, $step);

        self::expectHeld($runId, $step);
        // Held at the same cursor: the step index and route cursor the step started from.
        expect(self::calls($stepAgent))->toBe(1)
            ->and((int) self::run($runId)['next_step_index'])->toBe((int) $before['next_step_index'])
            ->and(self::run($runId)['route_cursor'])->toBe($before['route_cursor']);

        if ($kind === 'child') {
            $history = json_decode((string) self::history($runId)['metadata'], true);

            expect(DB::table('swarm_durable_runs')->where('parent_run_id', $runId)->count())->toBe(1, 'child runs')
                ->and($history['durable_dispatched_child_swarms'] ?? [])->not->toBe([], 'the child marker in history');
        }

        $eager = (bool) config('swarm.durable.eager_dispatch');

        expect(self::eagerPushes($runId, $step) - $eagerBefore)->toBe(0, 'eager pushes while held');

        // Nothing runs while the wait is open: a recovery sweep, and every job made for
        // the step, leave the agent alone.
        self::recover($runId);
        $delivered = 0;
        self::deliver($runId, $step, $delivered);

        expect($delivered)->toBe(0)
            ->and(self::calls($stepAgent))->toBe(1)
            ->and(self::run($runId)['status'])->toBe('waiting');

        self::close($kind, $runId);

        expect(self::run($runId)['status'])->toBe('pending')
            ->and((int) self::run($runId)['next_step_index'])->toBe($step);

        if ($delay === 0) {
            // The closer dispatches the retry once, and recovery leaves it to the closer.
            // A timeout's closer is recovery itself, which pushes the step directly.
            self::recover($runId);

            expect(self::stepEntries($runId, $step))->toBe($kind === 'timeout' ? 0 : 1, 'closer entries')
                ->and(self::recoveryPushes($runId, $step))->toBe($kind === 'timeout' ? 1 : 0, 'recovery pushes')
                ->and(self::run($runId)['next_retry_at'])->toBeNull('the due marker the close consumed')
                ->and(self::eagerPushes($runId, $step) - $eagerBefore)->toBe($eager && $kind !== 'timeout' ? 1 : 0, 'eager pushes after the close');
        } else {
            // Closed before the deadline: the closer dispatches nothing; recovery does,
            // once, when the deadline passes.
            self::recover($runId);
            self::deliver($runId, $step, $delivered);

            expect(self::stepEntries($runId, $step) + $delivered)->toBe(0, 'dispatches before the deadline')
                ->and(self::calls($stepAgent))->toBe(1);

            test()->travel($delay + 1)->seconds();
            self::recover($runId);
            self::recover($runId);

            expect(self::stepEntries($runId, $step))->toBe(0, 'closer entries')
                ->and(self::recoveryPushes($runId, $step))->toBe(1, 'recovery pushes');
        }

        self::deliver($runId, $step, $delivered);

        expect($delivered)->toBe(1)
            ->and(self::calls($stepAgent))->toBe(2, 'the failing agent: once, then its retry')
            ->and((int) self::run($runId)['next_step_index'])->toBeGreaterThan($step);

        if ($kind === 'child') {
            $metadata = app(RunHistoryStore::class)->find($runId)['metadata'] ?? [];

            expect($metadata['durable_child_runs'][self::$childRunId]['status'] ?? null)->toBe('completed', 'child outcome')
                ->and(DB::table('swarm_durable_runs')->where('parent_run_id', $runId)->count())->toBe(1, 'child runs');
        }

        self::finish($runId, $step + 1);

        expect(self::calls($stepAgent))->toBe(2)
            ->and(self::calls($nextAgent))->toBe(1)
            ->and(self::run($runId)['status'])->toBe('completed');
    }

    /**
     * A delayed retry whose deadline passes while its wait is still open: recovery does
     * not dispatch it (the run is waiting), and the close dispatches it once.
     */
    public static function deadlinePassesWhileWaiting(): void
    {
        self::$backoffSeconds = 60;
        self::fakeAgents(FakeWriter::class, static fn (string $runId) => self::open('wait', $runId));
        $runId = InStepWaitRetrySequentialSwarm::make()->dispatchDurable(self::TASK)->runId;
        self::advanceTo($runId, 1);
        self::advance($runId, 1);
        self::expectHeld($runId, 1);

        test()->travel(61)->seconds();
        self::recover($runId);

        expect(self::recoveryPushes($runId, 1))->toBe(0)
            ->and(self::run($runId)['status'])->toBe('waiting');

        self::close('wait', $runId);
        self::recover($runId);

        expect(self::stepEntries($runId, 1))->toBe(1, 'closer entries')
            ->and(self::recoveryPushes($runId, 1))->toBe(0, 'recovery pushes')
            ->and(self::run($runId)['next_retry_at'])->toBeNull();

        $delivered = 0;
        self::deliver($runId, 1, $delivered);
        self::finish($runId, 2);

        expect(self::calls(FakeWriter::class))->toBe(2)
            ->and(self::calls(FakeEditor::class))->toBe(1)
            ->and(self::run($runId)['status'])->toBe('completed');
    }

    /**
     * Two waits open when the step fails: closing the first keeps the retry held (and its
     * outcome reaches history); closing the last releases it.
     */
    public static function twoOpenWaits(): void
    {
        self::fakeAgents(FakeWriter::class, static function (string $runId): void {
            app(DurableSwarmManager::class)->wait($runId, self::WAIT);
            app(DurableSwarmManager::class)->wait($runId, 'second');
        });
        $runId = InStepWaitRetrySequentialSwarm::make()->dispatchDurable(self::TASK)->runId;
        self::advanceTo($runId, 1);
        self::advance($runId, 1);
        self::expectHeld($runId, 1);

        expect(app(DurableSwarmManager::class)->signal($runId, 'second', ['n' => 2])->accepted)->toBeTrue();

        self::expectHeld($runId, 1, annotated: false);
        expect(json_decode((string) self::history($runId)['metadata'], true)['durable_wait_outcomes']['second']['status'] ?? null)->toBe('signalled');

        self::close('wait', $runId);

        expect(self::stepEntries($runId, 1))->toBe(1);

        $delivered = 0;
        self::deliver($runId, 1, $delivered);
        self::finish($runId, 2);

        expect(self::calls(FakeWriter::class))->toBe(2)
            ->and(self::run($runId)['status'])->toBe('completed');
    }

    /**
     * The opener gap: the step's wait row is committed (the run waiting) but its history
     * was never moved to waiting — the step threw before wait() published it, so history
     * is still the step's own `running` row. The retry is held all the same, and history
     * is moved to waiting without the step's ownership.
     */
    public static function openerGap(): void
    {
        self::fakeAgents(FakeWriter::class, static function (string $runId): void {
            app(DurableRunStore::class)->createWait($runId, self::WAIT, 'opened by the store only');
        });
        $runId = InStepWaitRetrySequentialSwarm::make()->dispatchDurable(self::TASK)->runId;
        self::advanceTo($runId, 1);
        self::advance($runId, 1);

        self::expectHeld($runId, 1);

        self::close('wait', $runId);
        $delivered = 0;
        self::deliver($runId, 1, $delivered);
        self::finish($runId, 2);

        expect(self::calls(FakeWriter::class))->toBe(2)
            ->and(self::run($runId)['status'])->toBe('completed');
    }

    /**
     * A retry with no open wait is scheduled exactly as before #653: pending at once,
     * whether the run's waits are counted, not counted (open_wait_count NULL), or counted
     * too high with no open wait row (a count that drifted).
     */
    public static function noOpenWait(int $delay, string $count = 'counted'): void
    {
        self::$backoffSeconds = $delay;
        self::fakeAgents(FakeWriter::class, static function (string $runId) use ($count): void {
            if ($count !== 'counted') {
                DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['open_wait_count' => $count === 'uncounted' ? null : 1]);
            }
        });
        $runId = InStepWaitRetrySequentialSwarm::make()->dispatchDurable(self::TASK)->runId;
        self::advanceTo($runId, 1);
        test()->freezeSecond();
        self::advance($runId, 1);

        $run = self::run($runId);

        expect($run['status'])->toBe('pending')
            ->and((int) $run['retry_attempt'])->toBe(1)
            ->and($run['execution_token'])->toBeNull()
            ->and(self::history($runId)['status'])->toBe('pending')
            ->and(self::stepEntries($runId, 1))->toBe($delay === 0 ? 1 : 0)
            ->and(Carbon::parse((string) $run['next_retry_at'], 'UTC')->getTimestamp())->toBe(now('UTC')->addSeconds($delay)->getTimestamp());

        if ($delay === 0) {
            $delivered = 0;
            self::deliver($runId, 1, $delivered);
            self::finish($runId, 2);

            expect(self::calls(FakeWriter::class))->toBe(2)
                ->and(self::run($runId)['status'])->toBe('completed');
        }
    }

    /**
     * A held delayed retry whose deadline is still ahead when the closer takes its
     * timestamp, and has passed by the time the close is decided under the run lock: the
     * close clears it and the closer dispatches it once, so recovery does not (neither its
     * due-retry sweep nor, with a short grace, its stale-run sweep).
     */
    public static function deadlinePassesDuringTheClose(): void
    {
        $store = app(HookedCloseDurableRunStore::class);
        app()->instance(DurableRunStore::class, $store);
        app()->forgetInstance(DurableSwarmManager::class);

        self::$backoffSeconds = 60;
        self::fakeAgents(FakeWriter::class, static fn (string $runId) => self::open('wait', $runId));
        $runId = InStepWaitRetrySequentialSwarm::make()->dispatchDurable(self::TASK)->runId;
        self::advanceTo($runId, 1);
        self::advance($runId, 1);
        self::expectHeld($runId, 1);

        // With a short recovery grace, a release stamped with the closer's start time
        // would already look stale to the sweep below, which would dispatch it again.
        config()->set('swarm.durable.recovery.grace_seconds', 1);
        test()->travel(59)->seconds();
        $store->beforeSync = static function (): void {
            test()->travel(2)->seconds();
        };

        self::close('wait', $runId);
        self::recover($runId);

        expect(self::stepEntries($runId, 1))->toBe(1, 'closer entries')
            ->and(self::recoveryPushes($runId, 1))->toBe(0, 'recovery pushes')
            ->and(self::run($runId)['next_retry_at'])->toBeNull();

        $delivered = 0;
        self::deliver($runId, 1, $delivered);
        self::finish($runId, 2);

        expect(self::calls(FakeWriter::class))->toBe(2)
            ->and(self::run($runId)['status'])->toBe('completed');
    }

    /**
     * A run whose waits are not counted (open_wait_count NULL, as a custom closer may
     * leave it) holds its retry while it is still waiting.
     */
    public static function uncountedWaits(): void
    {
        self::fakeAgents(FakeWriter::class, static function (string $runId): void {
            app(DurableSwarmManager::class)->wait($runId, self::WAIT);
            DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['open_wait_count' => null]);
        });
        $runId = InStepWaitRetrySequentialSwarm::make()->dispatchDurable(self::TASK)->runId;
        self::advanceTo($runId, 1);
        self::advance($runId, 1);

        self::expectHeld($runId, 1);

        self::close('wait', $runId);
        $delivered = 0;
        self::deliver($runId, 1, $delivered);
        self::finish($runId, 2);

        expect(self::calls(FakeWriter::class))->toBe(2)
            ->and(self::run($runId)['status'])->toBe('completed');
    }

    /**
     * Run the remaining steps from $from, each the moment it is runnable.
     */
    public static function finish(string $runId, int $from): void
    {
        for ($step = $from; $step < $from + 5 && self::run($runId)['status'] !== 'completed'; $step++) {
            self::advance($runId, (int) self::run($runId)['next_step_index']);
        }
    }
}
