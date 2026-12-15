<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Support;

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeReviewer;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use stdClass;

/**
 * #729: a closer (a signal, a wait timeout, a child's outcome) closes wait `a` of a run and,
 * in the store, describes the run from its open waits. Code in the same transaction (here a
 * query listener on one of the store's open-wait reads) closes the run's last other open
 * wait `b` after that read. The nested close releases the run; the outer close must not
 * then write it back to waiting with nothing open, which no closer, step or sweep would
 * ever move again.
 *
 * Shared by the sqlite Feature suite and the real-DB ProcessConcurrency suite
 * (DurableNestedCloseKeepsRunMovingTest in each). Everything is scoped to the run a case
 * creates. Every agent is faked.
 */
final class NestedCloseScenarios
{
    /** The store's read of the run's newest open wait (latestOpenWait()). */
    public const LATEST_OPEN_WAIT = '/^select \* from [`"]?swarm_durable_waits[`"]? where [`"]?run_id[`"]? = \? and [`"]?status[`"]? = \? order by [`"]?id[`"]? desc limit 1$/i';

    /** The store's read of the run's next timed open wait. */
    public const NEXT_TIMED_WAIT = '/^select \* from [`"]?swarm_durable_waits[`"]? where [`"]?run_id[`"]? = \? and [`"]?status[`"]? = \? and [`"]?timeout_at[`"]? is not null order by [`"]?timeout_at[`"]? asc limit 1$/i';

    /** @var array<class-string, int> */
    private static array $calls = [];

    /** @var array<string, int> */
    private static array $deliveredPushes = [];

    public static function setUp(bool $eager = false): void
    {
        InStepWaitRetryScenarios::setUp($eager);

        foreach ([ContextStore::class, ArtifactRepository::class, SwarmRunner::class] as $abstract) {
            app()->forgetInstance($abstract);
        }

        self::$calls = [];
        self::$deliveredPushes = [];

        foreach ([FakeResearcher::class, FakeWriter::class, FakeEditor::class] as $agent) {
            $agent::fake(static function () use ($agent): string {
                self::$calls[$agent] = (self::$calls[$agent] ?? 0) + 1;

                return class_basename($agent).'-out';
            });
        }

        FakeReviewer::fake(['child-out']);
    }

    /**
     * @return array<string, string>
     */
    public static function closers(): array
    {
        return ['signal' => 'signal', 'wait timeout' => 'timeout', 'child outcome' => 'child'];
    }

    /**
     * A waiting run whose wait `a` the outer closer will close, with `b` opened after it
     * (and `c` after that when $thirdWait). For the child closer `a` is the wait of a child
     * that has finished; recovery delivers its outcome. $counted false leaves the run with
     * no open-wait count (NULL).
     *
     * @return array{runId: string, waitA: string, childRunId: ?string}
     */
    public static function run(string $outer, bool $thirdWait = false, bool $counted = true): array
    {
        $manager = app(DurableSwarmManager::class);
        $runId = FakeSequentialSwarm::make()->dispatchDurable('nested-close-729')->runId;
        $childRunId = null;
        $waitA = 'a';

        if ($outer === 'child') {
            $childRunId = $manager->dispatchChildSwarm($runId, FakeSequentialSwarm::class, 'child-task-729')->childRunId;
            app(DurableRunStore::class)->updateChildRun($childRunId, 'completed', 'child-out');
            $waitA = 'child:'.$childRunId;
        } else {
            $manager->wait($runId, 'a', timeoutSeconds: $outer === 'timeout' ? 3600 : null);
        }

        $manager->wait($runId, 'b');

        if ($thirdWait) {
            $manager->wait($runId, 'c');
        }

        if ($outer === 'timeout') {
            $past = now('UTC')->subMinute();
            DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'a')->update(['timeout_at' => $past]);
            DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['wait_timeout_at' => $past]);
        }

        if (! $counted) {
            DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['open_wait_count' => null]);
        }

        expect(self::runRow($runId)['status'])->toBe('waiting', 'run before the close');

        return ['runId' => $runId, 'waitA' => $waitA, 'childRunId' => $childRunId];
    }

    /**
     * `b` is the last open wait: the nested signal is accepted, both outcomes are kept,
     * and the run moves on, its next step run once.
     */
    public static function lastOpenWait(string $outer, bool $counted = true): void
    {
        ['runId' => $runId, 'waitA' => $waitA, 'childRunId' => $childRunId] = self::run($outer, counted: $counted);
        $probe = self::signalBNested($runId, $waitA);

        self::closeA($outer, $runId);

        self::expectFiredAfterOuterClose($probe);
        expect($probe->nested->accepted)->toBeTrue('nested signal accepted');
        self::expectBothOutcomes($runId, $outer, $childRunId);

        if ($counted) {
            expect((int) self::runRow($runId)['open_wait_count'])->toBe(0, 'open_wait_count');
        }

        self::expectMovesOnOnce($runId);
    }

    /**
     * A third wait `c` stays open: the run keeps waiting on it, as it does today, and
     * closing `c` moves it on once.
     */
    public static function thirdWaitOpen(string $outer): void
    {
        ['runId' => $runId, 'waitA' => $waitA, 'childRunId' => $childRunId] = self::run($outer, thirdWait: true);
        $probe = self::signalBNested($runId, $waitA);

        self::closeA($outer, $runId);

        self::expectFiredAfterOuterClose($probe);
        expect($probe->nested->accepted)->toBeTrue('nested signal accepted');
        self::expectBothOutcomes($runId, $outer, $childRunId);
        self::expectWaitingOnC($runId);

        self::signalC($runId);
        self::expectMovesOnOnce($runId);
    }

    /**
     * The nested close of `b` stops the run counting its waits (a close with a status
     * that may leave a wait open): the run is decided from its wait rows, and moves on.
     */
    public static function nestedCloseStopsTheCount(): void
    {
        ['runId' => $runId, 'waitA' => $waitA] = self::run('signal');
        $probe = self::onRead($runId, $waitA, static function () use ($runId): void {
            expect(app(DurableRunStore::class)->releaseWaitWithOutcome($runId, 'b', 'approved', ['status' => 'approved']))->toBeTrue('nested close of b');
        });

        self::closeA('signal', $runId);

        self::expectFiredAfterOuterClose($probe);
        expect(self::runRow($runId)['open_wait_count'])->toBeNull('open_wait_count');
        self::expectMovesOnOnce($runId);
    }

    /**
     * The nested close comes after the store's other open-wait read, of the next timed
     * wait: the run moves on all the same.
     */
    public static function nestedAfterNextTimedWaitRead(): void
    {
        ['runId' => $runId, 'waitA' => $waitA] = self::run('signal');
        $probe = self::signalBNested($runId, $waitA, self::NEXT_TIMED_WAIT);

        self::closeA('signal', $runId);

        self::expectFiredAfterOuterClose($probe);
        expect($probe->nested->accepted)->toBeTrue('nested signal accepted');
        self::expectMovesOnOnce($runId);
    }

    /**
     * Run $nested once, right after the store's $read for $runId inside a transaction.
     * The probe records that it fired and whether `a` was already closed and `b` still open
     * at that moment: the nested close comes after the outer close took its wait.
     */
    public static function onRead(string $runId, string $waitA, Closure $nested, string $read = self::LATEST_OPEN_WAIT): stdClass
    {
        $probe = new stdClass;
        $probe->fired = false;
        $probe->aClosed = null;
        $probe->bOpen = null;

        DB::listen(static function (QueryExecuted $query) use ($runId, $waitA, $nested, $read, $probe): void {
            if ($probe->fired
                || DB::transactionLevel() === 0
                || ($query->bindings[0] ?? null) !== $runId
                || preg_match($read, $query->sql) !== 1) {
                return;
            }

            $probe->fired = true;
            $probe->aClosed = DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', $waitA)->value('status') !== 'waiting';
            $probe->bOpen = DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'b')->value('status') === 'waiting';
            $nested();
        });

        return $probe;
    }

    /**
     * Signal `b` nested, and keep the result on the probe.
     */
    public static function signalBNested(string $runId, string $waitA, string $read = self::LATEST_OPEN_WAIT): stdClass
    {
        $result = new stdClass;
        $result->accepted = null;
        $probe = self::onRead($runId, $waitA, static function () use ($runId, $result): void {
            $result->accepted = app(DurableSwarmManager::class)->signal($runId, 'b', ['approved_by' => 'nested-729'])->accepted;
        }, $read);
        $probe->nested = $result;

        return $probe;
    }

    /**
     * Close wait `a` the way the outer closer does.
     */
    public static function closeA(string $outer, string $runId): void
    {
        $outer === 'signal'
            ? expect(app(DurableSwarmManager::class)->signal($runId, 'a', ['approved_by' => 'outer-729'])->accepted)->toBeTrue('outer signal')
            : app(DurableSwarmManager::class)->recover(runId: $runId);
    }

    public static function expectFiredAfterOuterClose(stdClass $probe): void
    {
        expect($probe->fired)->toBeTrue('nested close ran')
            ->and($probe->aClosed)->toBeTrue('a closed before the nested close')
            ->and($probe->bOpen)->toBeTrue('b open before the nested close');
    }

    /**
     * Both outcomes are in the context and the history: the outer closer's for `a`, and the
     * nested signal's for `b`.
     */
    public static function expectBothOutcomes(string $runId, string $outer, ?string $childRunId): void
    {
        $where = [
            'context' => (array) (app(ContextStore::class)->find($runId)['metadata'] ?? []),
            'history' => (array) (app(RunHistoryStore::class)->find($runId)['metadata'] ?? []),
        ];

        foreach ($where as $store => $metadata) {
            match ($outer) {
                'signal' => expect($metadata['durable_wait_outcomes']['a']['status'] ?? null)->toBe('signalled', "{$store}: a"),
                'timeout' => expect($metadata['durable_wait_outcomes']['a']['status'] ?? null)->toBe('timed_out', "{$store}: a"),
                default => expect($metadata['durable_child_runs'][$childRunId]['status'] ?? null)->toBe('completed', "{$store}: child"),
            };

            expect($metadata['durable_wait_outcomes']['b']['status'] ?? null)->toBe('signalled', "{$store}: b");
        }
    }

    /**
     * The run is pending with no open wait; every job made for its first step runs that
     * step once between them, and the run then completes, each agent called once.
     */
    public static function expectMovesOnOnce(string $runId): void
    {
        $run = self::runRow($runId);

        expect($run['status'])->toBe('pending', 'run after the close')
            ->and(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('status', 'waiting')->count())->toBe(0, 'open waits')
            ->and($run['wait_reason'])->toBeNull('wait_reason')
            ->and($run['waiting_since'])->toBeNull('waiting_since');

        // The dispatch's own entry, the nested closer's and the outer closer's: the step
        // lease lets exactly one of them run the step.
        self::deliverStep($runId, 0);

        expect(self::$calls[FakeResearcher::class] ?? 0)->toBe(1, 'first step agent calls');

        InStepWaitRetryScenarios::finish($runId, 1);

        expect(self::runRow($runId)['status'])->toBe('completed', 'run status at the end')
            ->and(self::$calls)->toBe([FakeResearcher::class => 1, FakeWriter::class => 1, FakeEditor::class => 1], 'agent calls');
    }

    /**
     * Still waiting on `c`, exactly as when `b` is closed on its own: the count says one
     * open wait and the summary describes `c`.
     */
    public static function expectWaitingOnC(string $runId): void
    {
        $run = self::runRow($runId);
        $c = (array) DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'c')->first();

        expect($run['status'])->toBe('waiting', 'run status')
            ->and((int) $run['open_wait_count'])->toBe(1, 'open_wait_count')
            ->and($c['status'])->toBe('waiting', 'c')
            ->and($run['wait_reason'])->toBe($c['reason'], 'wait_reason')
            ->and((string) $run['waiting_since'])->toBe((string) $c['created_at'], 'waiting_since')
            ->and($run['wait_timeout_at'])->toBeNull('wait_timeout_at')
            ->and(self::$calls)->toBe([], 'no agent ran while waiting');

        self::deliverStep($runId, 0);

        expect(self::$calls)->toBe([], 'no agent runs while c is open');
    }

    public static function signalC(string $runId): void
    {
        expect(app(DurableSwarmManager::class)->signal($runId, 'c', ['approved_by' => 'last-729'])->accepted)->toBeTrue('signal c');
    }

    /**
     * Deliver every job made for this run's step: each outbox entry (removed as the relay
     * removes what it pushes) and each direct push without one (recovery's).
     */
    public static function deliverStep(string $runId, int $step): void
    {
        $manager = app(DurableSwarmManager::class);
        $entries = DB::table('swarm_durable_outbox')->where('run_id', $runId)->where('dispatch_type', 'step')->get(['id', 'payload']);

        foreach ($entries as $entry) {
            if ((int) (json_decode((string) $entry->payload, true)['step_index'] ?? -1) !== $step) {
                continue;
            }

            DB::table('swarm_durable_outbox')->where('id', $entry->id)->delete();
            (new AdvanceDurableSwarm($runId, $step))->handle($manager);
        }

        $pushes = Queue::pushed(AdvanceDurableSwarm::class, static fn (AdvanceDurableSwarm $job): bool => $job->runId === $runId && $job->stepIndex === $step && $job->outboxEntryId === null);

        foreach ($pushes->slice(self::$deliveredPushes[$runId.':'.$step] ?? 0) as $job) {
            $job->handle($manager);
        }

        self::$deliveredPushes[$runId.':'.$step] = $pushes->count();
    }

    /**
     * @return array<string, mixed>
     */
    public static function runRow(string $runId): array
    {
        return (array) DB::table('swarm_durable_runs')->where('run_id', $runId)->first();
    }
}
