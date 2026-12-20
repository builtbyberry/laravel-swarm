<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Support;

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ClaimsQueuedRunExecution;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableBranch;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\InvokeSwarm;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableChildSwarmCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\DurableRunRecorder;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\QueuedHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\QueuedRunAcquisition;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeHierarchicalFullSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;

/**
 * #744: once a run's history has ended, a later status write made through the history
 * store's update path without an execution token does not change it. Shared by the
 * sqlite Feature suite (DurableFinishedHistoryStaysFinishedTest) and the real-DB suite
 * (ProcessConcurrency/DurableFinishedHistoryStaysFinishedRealDbTest), so every engine
 * runs the same cases. Every query is scoped to the runs a case creates: the real
 * engines' database is shared and not refreshed. Every agent is faked.
 */
final class FinishedHistoryScenarios
{
    public static function setUp(): void
    {
        InStepWaitRetryScenarios::setUp();
        app()->forgetInstance(ContextStore::class);

        FakeResearcher::fake(static fn (): string => 'researcher-out');
        FakeWriter::fake(static fn (): string => 'writer-out');
        FakeEditor::fake(static fn (): string => 'editor-out');
    }

    /**
     * Start a durable run and end it as $ending: cancelled, failed or completed.
     */
    public static function endedRun(string $ending): string
    {
        $manager = app(DurableSwarmManager::class);
        $runId = FakeSequentialSwarm::make()->dispatchDurable('finished-history-744')->runId;

        match ($ending) {
            'cancelled' => $manager->cancel($runId),
            'failed' => app(DurableRunRecorder::class)->fail(
                $runId,
                (string) app(DurableRunStore::class)->acquireLease($runId, 0, 300),
                new RuntimeException('step failed'),
                self::context($runId),
                300,
            ),
            'completed' => self::driveToCompletion($runId, $manager),
            default => throw new RuntimeException("Unknown ending [{$ending}]."),
        };

        return $runId;
    }

    /**
     * The history row as a plain array, read on the write connection.
     *
     * @return array<string, mixed>
     */
    public static function history(string $runId): array
    {
        return (array) DB::table(self::historyTable())->useWritePdo()->where('run_id', $runId)->first();
    }

    public static function waitStatus(string $runId, string $name): ?string
    {
        $status = DB::table((string) config('swarm.tables.durable_waits', 'swarm_durable_waits'))
            ->useWritePdo()
            ->where('run_id', $runId)
            ->where('name', $name)
            ->value('status');

        return $status === null ? null : (string) $status;
    }

    /**
     * A parent with one child that a worker has started. Returns [parent, child].
     *
     * @return array{0: string, 1: string}
     */
    public static function parentWithRunningChild(): array
    {
        $manager = app(DurableSwarmManager::class);
        $parent = FakeSequentialSwarm::make()->dispatchDurable('finished-history-744-parent')->runId;
        $child = $manager->dispatchChildSwarm($parent, FakeSequentialSwarm::class, 'finished-history-744-child')->childRunId;

        $store = app(DurableRunStore::class);
        $token = (string) $store->acquireLease($child, 0, 300);
        $store->markRunning($child, $token, 0);

        return [$parent, $child];
    }

    public static function deliverChildCompleted(string $child): void
    {
        app(DurableChildSwarmCoordinator::class)->markChildTerminalIfNeeded($child, 'completed', 'child-out', null);
    }

    /**
     * Cancel $runId once, from inside the history UPDATE that publishes 'waiting' for it,
     * on the same connection. The flag is set before the cancel so the cancel's own
     * writes cannot fire it again; the history is read back inside the hook.
     */
    public static function cancelInsideWaitingPublish(string $runId): stdClass
    {
        $probe = new stdClass;
        $probe->fired = 0;
        $probe->seenInside = null;
        $table = self::historyTable();

        DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use ($runId, $table, $probe): void {
            if ($probe->fired > 0
                || preg_match('/^update [`"]?'.preg_quote($table, '/').'[`"]? /i', $sql) !== 1
                || ! in_array($runId, $bindings, true)
                || ! in_array('waiting', $bindings, true)) {
                return;
            }

            $probe->fired++;
            app(DurableSwarmManager::class)->cancel($runId);
            $probe->seenInside = self::history($runId)['status'] ?? null;
        });

        return $probe;
    }

    /**
     * #745: a multi-worker queued hierarchical run whose join has released it: its durable
     * row is 'pending' and its history 'waiting' for the continuation lease.
     */
    public static function queuedHierarchicalRunReleasedToJoin(): string
    {
        config()->set('queue.default', 'null');
        config()->set('swarm.queue.hierarchical_parallel.coordination', 'multi_worker');

        foreach ([ContextStore::class, ArtifactRepository::class, RunHistoryStore::class, DurableRunStore::class, SwarmRunner::class, QueuedHierarchicalCoordinator::class, DurableSwarmManager::class] as $abstract) {
            app()->forgetInstance($abstract);
        }

        FakeHierarchicalCoordinator::fake([[
            'start_at' => 'parallel_node',
            'nodes' => [
                'parallel_node' => ['type' => 'parallel', 'branches' => ['writer_node', 'editor_node'], 'next' => 'finish_node'],
                'writer_node' => ['type' => 'worker', 'agent' => FakeWriter::class, 'prompt' => 'w'],
                'editor_node' => ['type' => 'worker', 'agent' => FakeEditor::class, 'prompt' => 'e'],
                'finish_node' => ['type' => 'finish', 'output_from' => 'editor_node'],
            ],
        ]]);

        $runId = (string) Str::uuid();
        (new InvokeSwarm(FakeHierarchicalFullSwarm::class, RunContext::from('finished-history-745', $runId)->toQueuePayload()))->handle(app(SwarmRunner::class));

        $manager = app(DurableSwarmManager::class);
        $branches = DB::table((string) config('swarm.tables.durable_branches', 'swarm_durable_branches'))->useWritePdo()->where('run_id', $runId)->pluck('branch_id');

        foreach ($branches as $branchId) {
            (new AdvanceDurableBranch($runId, (string) $branchId))->handle($manager);
        }

        return $runId;
    }

    public static function continuationLease(string $runId): QueuedRunAcquisition
    {
        $store = app(RunHistoryStore::class);

        if (! $store instanceof ClaimsQueuedRunExecution) {
            throw new RuntimeException('The continuation lease needs the database history store.');
        }

        return $store->acquireQueuedRunContinuationLease($runId, 3600, 300);
    }

    /**
     * Travel to $seconds past the history's stored lease, read on the write connection.
     */
    public static function travelPastLease(string $runId, float $seconds): void
    {
        $leasedUntil = Carbon::parse((string) self::history($runId)['leased_until'], 'UTC');

        Carbon::setTestNow($leasedUntil->addMilliseconds((int) round($seconds * 1000)));
    }

    public static function recordPreflightFailure(string $runId, string $swarmClass = FakeSequentialSwarm::class): void
    {
        app(RunHistoryStore::class)->recordPreflightFailure(
            $runId,
            $swarmClass,
            'sequential',
            RunContext::from('finished-history-745-preflight', $runId),
            ['preflight' => true],
            new RuntimeException('preflight failed'),
            3600,
        );
    }

    /**
     * #745: run $nested once, on the same connection, just before the first $verb
     * ('update', 'insert' or 'exists', the existence check) of the history row for $runId
     * that $match accepts. The match
     * never depends on the write's status condition, so it fires with and without the fix.
     * The flag is set before $nested runs so its own writes cannot fire it again; the
     * history is read back inside the hook as $probe->inside.
     *
     * @param  Closure(): void  $nested
     * @param  (Closure(string, array<int, mixed>): bool)|null  $match
     */
    public static function nestBeforeHistoryWrite(string $runId, string $verb, Closure $nested, ?Closure $match = null): stdClass
    {
        $probe = new stdClass;
        $probe->fired = 0;
        $probe->inside = null;
        $table = self::historyTable();

        DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use ($runId, $verb, $nested, $match, $table, $probe): void {
            if ($probe->fired > 0
                || preg_match(self::historyWritePattern($verb, $table), $sql) !== 1
                || ! in_array($runId, $bindings, true)
                || ($match !== null && ! $match($sql, $bindings))) {
                return;
            }

            $probe->fired++;
            $nested();
            $probe->inside = self::history($runId);
        });

        return $probe;
    }

    private static function historyWritePattern(string $verb, string $table): string
    {
        $quoted = '[`"]?'.preg_quote($table, '/').'[`"]?';

        return $verb === 'exists'
            ? '/^select exists ?\\(select \\* from '.$quoted.' /i'
            : '/^'.$verb.' (into )?'.$quoted.' /i';
    }

    public static function cancel(string $runId): Closure
    {
        return static function () use ($runId): void {
            app(DurableSwarmManager::class)->cancel($runId);
        };
    }

    /**
     * Write $values to the history row of $runId directly, leaving the other columns as
     * they are.
     *
     * @param  array<string, mixed>  $values
     */
    public static function setHistory(string $runId, array $values): void
    {
        DB::table(self::historyTable())->where('run_id', $runId)->update($values);
    }

    private static function driveToCompletion(string $runId, DurableSwarmManager $manager): void
    {
        for ($step = 0; $step < 10; $step++) {
            if (($manager->find($runId)['status'] ?? null) === 'completed') {
                return;
            }

            (new AdvanceDurableSwarm($runId, $step))->handle($manager);
        }

        throw new RuntimeException("Durable run [{$runId}] did not complete.");
    }

    private static function context(string $runId): RunContext
    {
        return RunContext::fromPayload((array) app(ContextStore::class)->find($runId), $runId);
    }

    private static function historyTable(): string
    {
        return (string) config('swarm.tables.history', 'swarm_run_histories');
    }
}
