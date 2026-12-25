<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Support;

use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableChildSwarmCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableStepExecutionBuilder;
use BuiltByBerry\LaravelSwarm\Runners\DurableRunRecorder;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Support\NestedStepWriterScenarios as Scenarios;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;

/**
 * #735: what DatabaseRunHistoryStore::keepNestedCloses() does beyond the per-writer matrix
 * (NestedStepWriterScenarios, whose helpers these cases use): the order of its reads, a
 * paused run, a close nested in its own write, and what it leaves alone. Shared by the
 * sqlite Feature suite and the real-DB suite (DurableHistoryKeepsNestedClose*Test). Every
 * agent is faked and every query is scoped to the runs a case creates.
 */
final class HistoryNestedCloseScenarios
{
    private const HISTORY_UPDATE = '/^update swarm_run_histories /';

    /**
     * @return array<string, array{0: string, 1?: string, 2?: string}> name => [method, arguments]
     */
    public static function cases(): array
    {
        $cases = [
            'a cancel keeps a child delivered at the check\'s read of the run' => ['childAtTheChecksRead', 'swarm_durable_runs'],
            'a cancel keeps a child delivered at the check\'s read of the history' => ['childAtTheChecksRead', 'swarm_run_histories'],
            'a failure keeps two children, one nested in the other' => ['failureKeepsTwoChildren'],
            'a checkpoint of a running run follows a child that releases it after the history write' => ['checkpointFollowsAChild'],
            'a wait opener follows a signal at its own context read' => ['openerFollowsASignal'],
            'a step start follows a child that leaves another wait open' => ['stepStartFollowsAChild'],
            'a step start follows the last wait closed inside a later history write' => ['stepStartFollowsTheLastWait'],
            'a member a hook sets inside the check\'s own write is kept' => ['memberSetInsideTheChecksWrite'],
            'an entry only the history holds is kept' => ['historyOnlyEntryIsKept'],
            'a scalar under a closer key adds no entry' => ['scalarAddsNoEntry'],
            'a wait named 0 stays a list' => ['listStaysAList'],
            'a failure that finds the history ended leaves it alone' => ['endedHistoryIsLeftAlone', 'failed'],
            'a cancel that finds the history ended leaves it alone' => ['endedHistoryIsLeftAlone', 'cancelled'],
            'an immediate cancel that finds the history ended leaves it alone' => ['endedHistoryIsLeftAlone', 'cancelled', 'immediate'],
        ];

        foreach (['child dispatch', 'wait opener'] as $opener) {
            foreach (['nothing', 'a first outcome', 'a repeated outcome'] as $nested) {
                $cases["a {$opener} on a paused run, with {$nested} nested, stays paused"] = ['pausedStaysPaused', $opener, $nested];
            }
        }

        return $cases;
    }

    public static function setUp(): void
    {
        Scenarios::setUp();
        Scenarios::fakeAgents();
    }

    public static function run(string $method, string ...$arguments): void
    {
        self::{$method}(...$arguments);
    }

    /**
     * The cancel has ended the history, which refuses the child's own write: only the
     * check's later read of the context can see it.
     */
    private static function childAtTheChecksRead(string $table): void
    {
        $runId = self::dispatch();
        $child = self::child($runId);
        $probe = self::once("/^select .* from {$table} /", 'keepNestedCloses', self::finish($child), after: true, once: self::HISTORY_UPDATE);

        app(DurableSwarmManager::class)->cancel($runId);

        expect($probe->fired)->toBe(1);
        self::expectChildren($runId, [$child]);
        Scenarios::expectStatus($runId, 'cancelled');
        expect(Scenarios::history($runId)['finished_at'] ?? null)->not->toBeNull();
    }

    /**
     * H2: A is delivered at the failure's context read, and B inside A's history write.
     */
    private static function failureKeepsTwoChildren(): void
    {
        [$runId, $token, $a] = Scenarios::leasedRunWithChild();
        $b = self::child($runId);
        $inner = self::once(self::HISTORY_UPDATE, 'reconcileTerminalChild', self::finish($b));
        $outer = self::once('/^select .* from swarm_contexts /', 'mergeCloserOutcomes', self::finish($a), after: true);

        self::fail($runId, $token);

        expect($outer->fired)->toBe(1)->and($inner->fired)->toBe(1);
        self::expectChildren($runId, [$a, $b]);
        Scenarios::expectStatus($runId, 'failed');
        expect(Scenarios::history($runId)['error']['message'] ?? null)->toBe('step failed (#735)')
            ->and(Scenarios::history($runId)['finished_at'] ?? null)->not->toBeNull();
    }

    private static function checkpointFollowsAChild(): void
    {
        [$runId, $token, $child, $run] = Scenarios::leasedRunWithChild();
        app(DurableStepExecutionBuilder::class)->build($run, $token, self::context($runId), 0, 300);
        $probe = self::once(self::HISTORY_UPDATE, 'checkpointSequential', self::finish($child), after: true);

        app(DurableRunRecorder::class)->checkpointSequential($runId, $token, 1, self::context($runId), 300, false);

        expect($probe->fired)->toBe(1);
        self::expectChildren($runId, [$child]);
        Scenarios::expectStatus($runId, 'pending');
    }

    /**
     * The opener's own read has the signal's outcome, so only the status is behind.
     */
    private static function openerFollowsASignal(): void
    {
        $runId = self::dispatch();
        $signal = Scenarios::signal($runId);
        $probe = new stdClass;
        $nested = self::once('/^select .* from swarm_contexts /', 'wait', static fn () => $signal($probe), after: true);

        Scenarios::openB($runId);

        expect($nested->fired)->toBe(1)->and($probe->accepted)->toBeTrue();
        Scenarios::expectBClosedOnce($runId, $probe->waitId);
        Scenarios::expectStatus($runId, 'pending');
    }

    /**
     * The child's outcome leaves `b` open, so the run waits, and the step's own write then
     * publishes it as running.
     */
    private static function stepStartFollowsAChild(): void
    {
        [$runId, $token, $child, $run] = Scenarios::leasedRunWithChild();
        Scenarios::openB($runId);
        $probe = self::once(self::HISTORY_UPDATE, 'build', self::finish($child));

        app(DurableStepExecutionBuilder::class)->build($run, $token, self::context($runId), 0, 300);

        expect($probe->fired)->toBe(1);
        self::expectChildren($runId, [$child]);
        Scenarios::expectStatus($runId, 'waiting');
    }

    /**
     * A child is delivered inside the step's history write, and the last wait `b` is
     * signalled inside the write that repairs it.
     */
    private static function stepStartFollowsTheLastWait(): void
    {
        [$runId, $token, $child, $run] = Scenarios::leasedRunWithChild();
        Scenarios::openB($runId);
        $signal = Scenarios::signal($runId);
        $probe = new stdClass;
        $second = self::once(self::HISTORY_UPDATE, 'build', static fn () => $signal($probe), skip: 2);
        $first = self::once(self::HISTORY_UPDATE, 'build', self::finish($child));

        app(DurableStepExecutionBuilder::class)->build($run, $token, self::context($runId), 0, 300);

        expect($first->fired)->toBe(1)->and($second->fired)->toBe(1)->and($probe->accepted)->toBeTrue();
        self::expectChildren($runId, [$child]);
        Scenarios::expectBClosedOnce($runId, $probe->waitId);
        Scenarios::expectStatus($runId, 'pending');
    }

    private static function memberSetInsideTheChecksWrite(): void
    {
        [$runId, $token, $child, $run] = Scenarios::leasedRunWithChild();
        self::once(self::HISTORY_UPDATE, 'build', self::finish($child));
        $probe = self::once(self::HISTORY_UPDATE, 'keepNestedCloses', static function () use ($runId): void {
            self::editHistory($runId, static function (array $metadata): array {
                return [...$metadata, 'app_735' => 'kept'];
            });
        });

        app(DurableStepExecutionBuilder::class)->build($run, $token, self::context($runId), 0, 300);

        expect($probe->fired)->toBe(1)
            ->and(Scenarios::history($runId)['metadata']['app_735'] ?? null)->toBe('kept');
        self::expectChildren($runId, [$child]);
    }

    private static function historyOnlyEntryIsKept(): void
    {
        [$runId, $token, $child] = Scenarios::leasedRunWithChild();
        self::editHistory($runId, static fn (array $metadata): array => array_replace($metadata, ['durable_child_runs' => ['old' => ['status' => 'completed']]]));
        $probe = self::once(self::HISTORY_UPDATE, 'fail', self::finish($child), after: true);

        self::fail($runId, $token);

        expect($probe->fired)->toBe(1);

        foreach (self::historyCopies($runId) as $where => $metadata) {
            expect($metadata['durable_child_runs']['old'] ?? null)->toBe(['status' => 'completed'], $where)
                ->and($metadata['durable_child_runs'][$child]['status'] ?? null)->toBe('completed', $where);
        }
    }

    private static function scalarAddsNoEntry(): void
    {
        [$runId, $token, $child] = Scenarios::leasedRunWithChild();
        self::editHistory($runId, static fn (array $metadata): array => array_replace($metadata, ['durable_child_runs' => 'legacy']));
        $probe = self::once(self::HISTORY_UPDATE, 'fail', self::finish($child), after: true);

        self::fail($runId, $token);

        expect($probe->fired)->toBe(1);

        foreach (self::historyCopies($runId) as $where => $metadata) {
            expect(array_keys((array) $metadata['durable_child_runs']))->toBe([$child], $where);
        }
    }

    private static function listStaysAList(): void
    {
        $runId = self::dispatch();
        $manager = app(DurableSwarmManager::class);
        $manager->wait($runId, 'a');
        $manager->wait($runId, '0');
        $probe = self::once(self::HISTORY_UPDATE, 'wait', static fn () => $manager->signal($runId, '0', 'zero'));

        $manager->wait($runId, 'z');

        expect($probe->fired)->toBe(1);

        foreach (['swarm_contexts', 'swarm_run_histories'] as $table) {
            $signals = json_decode((string) DB::table($table)->where('run_id', $runId)->value('metadata'))->durable_signals ?? null;

            expect($signals)->toBeArray()->toHaveCount(1, $table);
        }
    }

    private static function endedHistoryIsLeftAlone(string $status, string $cancel = 'by its step'): void
    {
        if ($cancel === 'immediate') {
            $runId = self::dispatch();
            $child = self::child($runId);
        } else {
            [$runId, $token, $child] = Scenarios::leasedRunWithChild();
        }

        self::finish($child)();
        self::editHistory($runId, static fn (array $metadata): array => array_diff_key($metadata, ['durable_child_runs' => true]));
        DB::table('swarm_run_histories')->where('run_id', $runId)->update(['status' => $status, 'finished_at' => now('UTC')->subMinute()]);
        $ended = (array) DB::table('swarm_run_histories')->where('run_id', $runId)->first();

        match (true) {
            $cancel === 'immediate' => app(DurableSwarmManager::class)->cancel($runId),
            $status === 'cancelled' => app(DurableRunRecorder::class)->cancel($runId, $token, self::context($runId)),
            default => self::fail($runId, $token),
        };

        expect(Scenarios::runRow($runId)['status'])->toBe($status)
            ->and((array) DB::table('swarm_run_histories')->where('run_id', $runId)->first())->toBe($ended);
    }

    /**
     * An opener publishes 'waiting'; the history of a paused run says paused all the same,
     * and resume puts both back to waiting.
     */
    private static function pausedStaysPaused(string $opener, string $nested): void
    {
        $runId = self::dispatch();
        $manager = app(DurableSwarmManager::class);
        $a = self::child($runId);

        if ($nested === 'a repeated outcome') {
            self::finish($a)();
            $manager->wait($runId, 'child:'.$a);
        }

        $manager->pause($runId);
        Scenarios::expectStatus($runId, 'paused');

        $probe = $nested === 'nothing' ? null : self::once(
            self::HISTORY_UPDATE,
            $opener === 'child dispatch' ? 'persistChildIntent' : 'wait',
            $nested === 'a first outcome'
                ? self::finish($a)
                : static fn () => app(DurableChildSwarmCoordinator::class)->reconcileTerminalChildrenForParent(Scenarios::runRow($runId)),
        );

        $b = null;
        $opener === 'child dispatch' ? $b = self::child($runId) : $manager->wait($runId, 'z');

        expect($probe->fired ?? 1)->toBe(1);
        Scenarios::expectStatus($runId, 'paused');
        self::expectChildren($runId, $nested === 'nothing' ? [] : [$a]);

        if ($nested !== 'nothing') {
            expect(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'child:'.$a)->where('status', 'waiting')->exists())->toBeFalse('the wait of A closed');
        }

        if ($b !== null) {
            foreach (self::historyCopies($runId) as $where => $metadata) {
                expect($metadata['durable_dispatched_child_swarms'][$b] ?? null)->toBeTrue($where);
            }
        }

        $manager->resume($runId);
        Scenarios::expectStatus($runId, 'waiting');
    }

    /**
     * wait() on a run whose context nests $depth containers in its data: the history holds
     * the same context one level deeper, and is still read and left as it is.
     */
    public static function deepContextStillWaits(int $depth): void
    {
        $deep = 1;

        for ($level = 1; $level < $depth; $level++) {
            $deep = [$deep];
        }

        $runId = FakeSequentialSwarm::make()->dispatchDurable(new RunContext(runId: (string) Str::uuid(), input: 'deep-735', data: ['deep' => $deep]))->runId;

        app(DurableSwarmManager::class)->wait($runId, 'a');

        // The store's find() cannot decode a history that deep; the columns say enough.
        foreach (['swarm_durable_runs', 'swarm_run_histories'] as $table) {
            expect(DB::table($table)->where('run_id', $runId)->value('status'))->toBe('waiting', $table);
        }
    }

    /**
     * Before the run's own row exists, a dispatch makes no locking read of it: on MySQL two
     * such reads of missing rows and the inserts that follow deadlock.
     */
    public static function dispatchLocksNoMissingRun(): void
    {
        $locked = [];
        $inserted = false;
        DB::listen(static function (QueryExecuted $query) use (&$locked, &$inserted): void {
            $sql = strtolower(str_replace(['`', '"'], '', $query->sql));
            $inserted = $inserted || str_starts_with($sql, 'insert into swarm_durable_runs ');

            if (! $inserted && str_contains($sql, ' from swarm_durable_runs ') && preg_match('/ for (no key )?update$/', $sql) === 1) {
                $locked[] = $sql;
            }
        });

        self::dispatch();

        expect($inserted)->toBeTrue()->and($locked)->toBe([]);
    }

    /**
     * Resume locks the run, then the context, then the history (#655).
     */
    public static function resumeLocksInOrder(): void
    {
        $runId = self::dispatch();
        app(DurableSwarmManager::class)->pause($runId);
        $locked = [];
        DB::listen(static function (QueryExecuted $query) use (&$locked): void {
            $sql = str_replace(['`', '"'], '', $query->sql);

            // Either statement locks the row it names.
            if (preg_match('/^(?:update |select .* from (?=.* for (?:no key )?update$))(swarm_durable_runs|swarm_contexts|swarm_run_histories) /i', $sql, $match) === 1) {
                $locked[] = $match[1];
            }
        });

        app(DurableSwarmManager::class)->resume($runId);

        expect(array_values(array_unique($locked)))->toBe(['swarm_durable_runs', 'swarm_contexts', 'swarm_run_histories']);
    }

    /**
     * Postgres: an open transaction that inserted a row referring to the run or to its
     * history holds KEY SHARE on that row. A writer's own UPDATE does not wait for it, so
     * its locking reads must not either.
     */
    public static function openForeignKeyInsertBlocksNoWriter(): void
    {
        $runId = self::dispatch();
        $failed = self::dispatch();
        $token = app(DurableRunStore::class)->acquireLease($failed, 0, 300);
        expect($token)->toBeString();

        config()->set('database.connections.other-735', config('database.connections.'.DB::getDefaultConnection()));
        $other = DB::connection('other-735');
        $other->beginTransaction();
        DB::statement("set lock_timeout = '2s'");

        try {
            foreach (['swarm_durable_runs', 'swarm_run_histories'] as $table) {
                expect($other->table($table)->whereIn('run_id', [$runId, $failed])->lock('for key share')->pluck('run_id'))->toHaveCount(2);
            }

            app(DurableSwarmManager::class)->pause($runId);
            self::fail($failed, (string) $token);
        } finally {
            $other->rollBack();
            DB::purge('other-735');
            DB::statement('set lock_timeout = 0');
        }

        expect(Scenarios::history($runId)['status'])->toBe('paused')
            ->and(Scenarios::history($failed)['status'])->toBe('failed');
    }

    // ---------------------------------------------------------------- helpers

    private static function dispatch(): string
    {
        return FakeSequentialSwarm::make()->dispatchDurable('history-nested-close-735')->runId;
    }

    private static function child(string $runId): string
    {
        return app(DurableSwarmManager::class)->dispatchChildSwarm($runId, FakeSequentialSwarm::class, 'history-nested-close-child-735')->childRunId;
    }

    private static function finish(string $childRunId): Closure
    {
        return static fn () => app(DurableChildSwarmCoordinator::class)->markChildTerminalIfNeeded($childRunId, 'completed', 'child-out', null);
    }

    private static function context(string $runId): RunContext
    {
        return RunContext::fromPayload(Scenarios::contextRow($runId), $runId);
    }

    private static function fail(string $runId, string $token): void
    {
        app(DurableRunRecorder::class)->fail($runId, $token, new RuntimeException('step failed (#735)'), self::context($runId), 300);
    }

    /**
     * Run $nested once, just before (or just $after) a statement matching $sql, quotes
     * removed, runs with a method named $method on the stack: the first such statement, or
     * the first after $skip others, or after one matching $once has run.
     */
    private static function once(string $sql, string $method, Closure $nested, bool $after = false, int $skip = 0, ?string $once = null): stdClass
    {
        $probe = (object) ['fired' => 0, 'skip' => $skip, 'ready' => $once === null];
        $hit = static function (string $statement) use ($sql, $method, $nested, $once, $probe): void {
            $statement = str_replace(['`', '"'], '', $statement);

            if (! $probe->ready) {
                $probe->ready = preg_match((string) $once, $statement) === 1;

                return;
            }

            if ($probe->fired > 0
                || preg_match($sql, $statement) !== 1
                || ! in_array($method, array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)
                || $probe->skip-- > 0) {
                return;
            }

            $probe->fired++;
            $nested();
        };

        $after
            ? DB::listen(static fn (QueryExecuted $query) => $hit($query->sql))
            : DB::connection()->beforeExecuting(static fn (string $statement, array $bindings, Connection $on) => $hit($statement));

        return $probe;
    }

    /**
     * Change both copies of the metadata in the stored history.
     *
     * @param  Closure(array<string, mixed>): array<string, mixed>  $change
     */
    private static function editHistory(string $runId, Closure $change): void
    {
        $row = DB::table('swarm_run_histories')->where('run_id', $runId)->first(['metadata', 'context']);
        $context = json_decode((string) $row->context, true);
        $context['metadata'] = $change($context['metadata']);

        DB::table('swarm_run_histories')->where('run_id', $runId)->update([
            'metadata' => json_encode($change(json_decode((string) $row->metadata, true))),
            'context' => json_encode($context),
        ]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function historyCopies(string $runId): array
    {
        $history = Scenarios::history($runId);

        return ['history' => $history['metadata'], 'history context' => $history['context']['metadata'] ?? []];
    }

    /**
     * The context and both history copies hold the outcomes of exactly these children.
     *
     * @param  list<string>  $children
     */
    private static function expectChildren(string $runId, array $children): void
    {
        foreach (['context' => Scenarios::contextRow($runId)['metadata'] ?? [], ...self::historyCopies($runId)] as $where => $metadata) {
            expect(array_keys($metadata['durable_child_runs'] ?? []))->toEqualCanonicalizing($children, $where);
        }
    }
}
