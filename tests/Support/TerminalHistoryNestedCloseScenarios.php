<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Support;

use BuiltByBerry\LaravelSwarm\Contracts\CallbackDeliveryOutbox;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\ReadableCallbackDeliveryOutbox;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Enums\CallbackSlot;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableLifecycleController;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableRunContext;
use BuiltByBerry\LaravelSwarm\Runners\DurableRunRecorder;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\SerializableClosure\SerializableClosure;
use Laravel\SerializableClosure\Serializers\Signed;
use RuntimeException;
use stdClass;

/**
 * #737: a child outcome delivered while a run is failing or being cancelled keeps both the
 * outcome and the run's own terminal history. The writers are DurableRunRecorder::fail(),
 * DurableRunRecorder::cancel() and DurableLifecycleController::cancel() (immediate cancel).
 * Shared by the sqlite Feature suite (DurableTerminalHistoryNestedCloseTest) and the real-DB
 * suite (ProcessConcurrency/DurableTerminalHistoryNestedCloseRealDbTest), so every engine
 * runs the same cases. Every query is scoped to the runs a case creates: the real engines'
 * database is shared and not refreshed. Every agent is faked.
 */
final class TerminalHistoryNestedCloseScenarios
{
    public const WRITERS = ['fail', 'cancel', 'immediate cancel'];

    /** Where the child is delivered: at the writer's locking context read, or just before its context UPDATE. */
    public const NEST_POINTS = ['read', 'write'];

    private static mixed $previousSigner = null;

    public static function setUp(): void
    {
        FinishedHistoryScenarios::setUp();
        config()->set('swarm.callbacks.enabled', true);

        foreach ([RunHistoryStore::class, CallbackDeliveryOutbox::class, ReadableCallbackDeliveryOutbox::class, SwarmRunner::class, DurableSwarmManager::class, DurableRunRecorder::class] as $abstract) {
            app()->forgetInstance($abstract);
        }

        // Callbacks are only delivered when signed; the signer is process-global state.
        self::$previousSigner = Signed::$signer;
        SerializableClosure::setSecretKey('terminal-history-737');
    }

    public static function tearDown(): void
    {
        Signed::$signer = self::$previousSigner;
        Carbon::setTestNow();
    }

    /**
     * AC1: deliver a child's outcome inside $writer's transaction, at $at, and check that the
     * child is kept and the history ends with its terminal status, error (fail) and finish.
     */
    public static function assertNestedCloseKeepsTerminalHistory(string $writer, string $at): void
    {
        [$runId, $token, $child] = self::runWithChild($writer, 'terminal-history-737');
        $probe = self::nestInsideContextWrite($runId, $writer, $at, static function () use ($child): void {
            FinishedHistoryScenarios::deliverChildCompleted($child);
        });

        self::settle($runId, $writer, $token);

        $status = $writer === 'fail' ? 'failed' : 'cancelled';
        $history = FinishedHistoryScenarios::history($runId);

        expect($probe->fired)->toBe(1)
            ->and(FinishedHistoryScenarios::waitStatus($runId, 'child:'.$child))->toBe('child_completed')
            ->and(self::durableStatus($runId))->toBe($status)
            ->and(self::contextChildStatus($runId, $child))->toBe('completed')
            // The closer's write neither settles nor discards the writer's callbacks.
            ->and($probe->callbacksInside)->toBe(['catch' => 'registered', 'then' => 'registered'])
            ->and($history['status'])->toBe($status)
            ->and($history['finished_at'])->not->toBeNull()
            ->and(self::historyChildStatus($history, $child))->toBe('completed');

        if ($writer === 'fail') {
            expect(self::errorMessage($history))->toBe('step failed')
                ->and(self::callbacks($runId))->toBe(['catch' => 'pending']);
        } else {
            expect(self::callbacks($runId))->toBe([]);
        }
    }

    /**
     * AC1 on a reused run id: a synchronous run finished under the id first, so the history
     * already carries a finish time. The fail must write its own finish and error.
     */
    public static function assertReusedRunIdFailWritesItsOwnFinish(): void
    {
        $runId = (string) Str::uuid();
        FakeSequentialSwarm::make()->run(RunContext::from('terminal-history-737-sync', $runId));
        $oldFinish = (string) FinishedHistoryScenarios::history($runId)['finished_at'];

        Carbon::setTestNow(Carbon::now('UTC')->addSeconds(5)->startOfSecond());
        FakeSequentialSwarm::make()->dispatchDurable(RunContext::from('terminal-history-737-durable', $runId));
        app(CallbackDeliveryOutbox::class)->register($runId, CallbackSlot::Catch, static fn (): null => null);
        $token = self::parentLease($runId);
        $child = app(DurableSwarmManager::class)->dispatchChildSwarm($runId, FakeSequentialSwarm::class, 'terminal-history-737-child')->childRunId;
        $probe = self::nestInsideContextWrite($runId, 'fail', 'read', static function () use ($child): void {
            FinishedHistoryScenarios::deliverChildCompleted($child);
        });

        $failedAt = Carbon::now('UTC')->addSeconds(5)->startOfSecond();
        Carbon::setTestNow($failedAt);
        self::settle($runId, 'fail', $token);

        $history = FinishedHistoryScenarios::history($runId);

        expect($probe->fired)->toBe(1)
            ->and($history['status'])->toBe('failed')
            ->and(Carbon::parse((string) $history['finished_at'], 'UTC')->toDateTimeString())->toBe($failedAt->toDateTimeString())
            ->and((string) $history['finished_at'])->not->toBe($oldFinish)
            ->and(self::errorMessage($history))->toBe('step failed')
            ->and(self::callbacks($runId))->toBe(['catch' => 'pending']);
    }

    /**
     * AC2: a child's outcome that arrives after $writer really finished the history (no
     * nesting) is kept in the context and writes nothing to the history.
     */
    public static function assertCloseAfterRealFinishLeavesHistory(string $writer): void
    {
        $runId = FakeSequentialSwarm::make()->dispatchDurable('terminal-history-737')->runId;
        app(CallbackDeliveryOutbox::class)->register($runId, CallbackSlot::Catch, static fn (): null => null);
        // The recorders need the parent's own lease, taken before the child's wait opens.
        $token = $writer === 'immediate cancel' ? null : self::parentLease($runId);
        $child = app(DurableSwarmManager::class)->dispatchChildSwarm($runId, FakeSequentialSwarm::class, 'terminal-history-737-child')->childRunId;

        // A child a worker has started, so an immediate cancel only requests its cancel.
        $store = app(DurableRunStore::class);
        $store->markRunning($child, (string) $store->acquireLease($child, 0, 300), 0);

        self::settle($runId, $writer, $token);
        $ended = FinishedHistoryScenarios::history($runId);

        expect($ended['status'])->toBe($writer === 'fail' ? 'failed' : 'cancelled')
            ->and($ended['finished_at'])->not->toBeNull()
            ->and(FinishedHistoryScenarios::waitStatus($runId, 'child:'.$child))->toBe('waiting');

        Carbon::setTestNow(Carbon::now('UTC')->addSeconds(5));
        FinishedHistoryScenarios::deliverChildCompleted($child);

        expect(FinishedHistoryScenarios::waitStatus($runId, 'child:'.$child))->toBe('child_completed')
            ->and(self::contextChildStatus($runId, $child))->toBe('completed')
            ->and(FinishedHistoryScenarios::history($runId))->toBe($ended)
            ->and(self::callbacks($runId))->toBe($writer === 'fail' ? ['catch' => 'pending'] : []);
    }

    /**
     * A durable run with then and catch callbacks and one child whose wait is open.
     * Returns [run, the run's own lease for the recorders (null for immediate cancel), child].
     *
     * @return array{0: string, 1: ?string, 2: string}
     */
    private static function runWithChild(string $writer, string $input): array
    {
        $runId = FakeSequentialSwarm::make()->dispatchDurable($input)->runId;
        $outbox = app(CallbackDeliveryOutbox::class);
        $outbox->register($runId, CallbackSlot::Then, static fn (): null => null);
        $outbox->register($runId, CallbackSlot::Catch, static fn (): null => null);
        $token = $writer === 'immediate cancel' ? null : self::parentLease($runId);
        $child = app(DurableSwarmManager::class)->dispatchChildSwarm($runId, FakeSequentialSwarm::class, $input.'-child')->childRunId;

        return [$runId, $token, $child];
    }

    private static function parentLease(string $runId): string
    {
        $token = app(DurableRunStore::class)->acquireLease($runId, 0, 300);

        if ($token === null) {
            throw new RuntimeException("No lease on durable run [{$runId}].");
        }

        return $token;
    }

    /**
     * Run $nested once, on the same connection, inside $writer's transaction: at its locking
     * read of the run's context ('read'), or just before its context UPDATE ('write'). The
     * callbacks are read back inside, right after $nested.
     */
    private static function nestInsideContextWrite(string $runId, string $writer, string $at, Closure $nested): stdClass
    {
        $probe = new stdClass;
        $probe->fired = 0;
        $probe->callbacksInside = null;
        $table = preg_quote((string) config('swarm.tables.contexts', 'swarm_contexts'), '/');
        $pattern = $at === 'read'
            ? '/^select (\*|[`"]?metadata[`"]?) from [`"]?'.$table.'[`"]?/i'
            : '/^update [`"]?'.$table.'[`"]?/i';
        $writerFrame = $writer === 'immediate cancel'
            ? DurableLifecycleController::class.'::cancel'
            : DurableRunRecorder::class.'::'.$writer;
        $contextFrame = DurableRunContext::class.'::'.($at === 'read' ? 'mergeCloserOutcomes' : 'putMergedContext');

        $fire = static function (string $sql, array $bindings) use ($runId, $pattern, $writerFrame, $contextFrame, $nested, $probe): void {
            if ($probe->fired > 0
                || DB::transactionLevel() === 0
                || ! in_array($runId, $bindings, true)
                || preg_match($pattern, $sql) !== 1) {
                return;
            }

            $frames = array_map(
                static fn (array $frame): string => ($frame['class'] ?? '').'::'.$frame['function'],
                debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS),
            );

            if (! in_array($writerFrame, $frames, true) || ! in_array($contextFrame, $frames, true)) {
                return;
            }

            $probe->fired++;
            $nested();
            $probe->callbacksInside = self::callbacks($runId);
        };

        if ($at === 'read') {
            DB::listen(static function (QueryExecuted $query) use ($fire): void {
                $fire($query->sql, $query->bindings);
            });
        } else {
            DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use ($fire): void {
                $fire($sql, $bindings);
            });
        }

        return $probe;
    }

    private static function settle(string $runId, string $writer, ?string $token): void
    {
        if ($writer === 'immediate cancel') {
            app(DurableSwarmManager::class)->cancel($runId);

            return;
        }

        $context = RunContext::fromPayload((array) app(ContextStore::class)->find($runId), $runId);

        $writer === 'fail'
            ? app(DurableRunRecorder::class)->fail($runId, (string) $token, new RuntimeException('step failed'), $context, 300)
            : app(DurableRunRecorder::class)->cancel($runId, (string) $token, $context);
    }

    /**
     * @return array<string, string> slot => status
     */
    private static function callbacks(string $runId): array
    {
        return DB::table((string) config('swarm.tables.callback_deliveries', 'swarm_callback_deliveries'))
            ->useWritePdo()
            ->where('run_id', $runId)
            ->orderBy('slot')
            ->pluck('status', 'slot')
            ->map(static fn (mixed $status): string => (string) $status)
            ->all();
    }

    private static function durableStatus(string $runId): ?string
    {
        $status = DB::table((string) config('swarm.tables.durable', 'swarm_durable_runs'))->useWritePdo()->where('run_id', $runId)->value('status');

        return $status === null ? null : (string) $status;
    }

    private static function contextChildStatus(string $runId, string $child): mixed
    {
        return app(ContextStore::class)->find($runId)['metadata']['durable_child_runs'][$child]['status'] ?? null;
    }

    /**
     * @param  array<string, mixed>  $history
     */
    private static function historyChildStatus(array $history, string $child): mixed
    {
        return json_decode((string) $history['metadata'], true)['durable_child_runs'][$child]['status'] ?? null;
    }

    /**
     * @param  array<string, mixed>  $history
     */
    private static function errorMessage(array $history): mixed
    {
        return json_decode((string) ($history['error'] ?? 'null'), true)['message'] ?? null;
    }
}
