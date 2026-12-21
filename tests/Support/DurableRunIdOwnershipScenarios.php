<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Support;

use BuiltByBerry\LaravelSwarm\Contracts\CallbackDeliveryOutbox;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\ReadableCallbackDeliveryOutbox;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Jobs\BroadcastSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\InvokeSwarm;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Guardrails\BlocksInputWhenMatches;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeHierarchicalFullSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeParallelSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Closure;
use Illuminate\Broadcasting\Channel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\SerializableClosure\SerializableClosure;
use Laravel\SerializableClosure\Serializers\Signed;

/**
 * #748: a run started or rejected under a run ID that belongs to a durable run, live or
 * ended, leaves that durable run's history, stored context and callbacks untouched.
 * Shared by the sqlite Feature suite (DurableRunIdOwnershipTest) and the real-DB suite
 * (ProcessConcurrency/DurableRunIdOwnershipRealDbTest), so every engine runs the same
 * cases. Every query is scoped to the runs a case creates: the real engines' database is
 * shared and not refreshed. Every agent is faked.
 */
final class DurableRunIdOwnershipScenarios
{
    public const BLOCKED = 'blocked-input-748';

    private static mixed $previousSigner = null;

    private static int $prompts = 0;

    public static function setUp(): void
    {
        FinishedHistoryScenarios::setUp();

        // The test app sets app.key after the framework read it, so a callback closure
        // is unsigned unless a key is set here. The signer is process-global: tearDown()
        // puts the previous one back.
        self::$previousSigner = Signed::$signer;
        SerializableClosure::setSecretKey('durable-run-id-748-signing-key');

        config()->set('swarm.callbacks.enabled', true);
        config()->set('broadcasting.default', 'null');
        config()->set('swarm.guardrails.input', [BlocksInputWhenMatches::class]);
        app()->bind(BlocksInputWhenMatches::class, static fn (): BlocksInputWhenMatches => new BlocksInputWhenMatches(self::BLOCKED));

        foreach ([RunHistoryStore::class, CallbackDeliveryOutbox::class, ReadableCallbackDeliveryOutbox::class, DurableRunStore::class] as $abstract) {
            app()->forgetInstance($abstract);
        }

        GuardrailContainer::refresh(app());
    }

    public static function tearDown(): void
    {
        Signed::$signer = self::$previousSigner;
    }

    /**
     * Fake every agent afresh with responses that count their calls. Laravel AI keeps
     * the prompts of earlier fakes, so a count taken from here on sees only what the
     * action under test did, not the owner's own run.
     */
    public static function refakeAgents(): void
    {
        self::$prompts = 0;
        $count = static function (string $output): Closure {
            return static function () use ($output): string {
                self::$prompts++;

                return $output;
            };
        };

        FakeResearcher::fake($count('researcher-out'));
        FakeWriter::fake($count('writer-out'));
        FakeEditor::fake($count('editor-out'));
    }

    public static function assertNoAgentRan(): void
    {
        expect(self::$prompts)->toBe(0);
    }

    /**
     * A durable run a worker has started, with a then() and a catch() callback registered.
     */
    public static function liveRun(): string
    {
        $response = FakeSequentialSwarm::make()->dispatchDurable(RunContext::from('live-748', 'durable-748-live-'.Str::uuid()));
        $response->then(static fn () => null);
        $response->catch(static fn () => null);
        $runId = $response->runId;

        $store = app(DurableRunStore::class);
        $token = (string) $store->acquireLease($runId, 0, 300);
        $store->markRunning($runId, $token, 0);

        return $runId;
    }

    /**
     * A durable run that has ended as $ending (cancelled, failed or completed).
     */
    public static function endedRun(string $ending): string
    {
        return FinishedHistoryScenarios::endedRun($ending);
    }

    /**
     * The durable owners every suite runs against: live, and ended three ways.
     *
     * @return array<string, array{0: Closure(): string}>
     */
    public static function owners(): array
    {
        return [
            'live' => [static fn (): string => self::liveRun()],
            'cancelled' => [static fn (): string => self::endedRun('cancelled')],
            'failed' => [static fn (): string => self::endedRun('failed')],
            'completed' => [static fn (): string => self::endedRun('completed')],
        ];
    }

    /**
     * What #748 keeps unchanged: the durable run's history row, stored context, callback
     * rows and durable row, each read on the write connection.
     *
     * @return array<string, mixed>
     */
    public static function snapshot(string $runId): array
    {
        return [
            'history' => self::row('history', 'swarm_run_histories', $runId),
            'context' => self::row('contexts', 'swarm_contexts', $runId),
            'durable' => self::row('durable', 'swarm_durable_runs', $runId),
            'callbacks' => DB::table((string) config('swarm.tables.callback_deliveries', 'swarm_callback_deliveries'))
                ->useWritePdo()
                ->where('run_id', $runId)
                ->orderBy('id')
                ->get()
                ->map(static fn (object $row): array => (array) $row)
                ->all(),
        ];
    }

    /**
     * prompt, run, stream, broadcast, broadcastNow, queue and broadcastOnQueue, each
     * given $runId. A streamed response is read to its end, so its writes happen.
     *
     * @return array<string, Closure(string, string): mixed>
     */
    public static function entryPoints(): array
    {
        $channel = static fn (): Channel => new Channel('swarm.run-748');
        $drain = static function (iterable $events): null {
            foreach ($events as $event) {
                // read every event
            }

            return null;
        };

        return [
            'prompt' => static fn (string $input, string $runId): mixed => FakeSequentialSwarm::make()->prompt(RunContext::from($input, $runId)),
            'run' => static fn (string $input, string $runId): mixed => FakeSequentialSwarm::make()->run(RunContext::from($input, $runId)),
            'stream' => static fn (string $input, string $runId): mixed => $drain(FakeSequentialSwarm::make()->stream(RunContext::from($input, $runId))),
            'broadcast' => static fn (string $input, string $runId): mixed => $drain(FakeSequentialSwarm::make()->broadcast(RunContext::from($input, $runId), $channel())),
            'broadcastNow' => static fn (string $input, string $runId): mixed => $drain(FakeSequentialSwarm::make()->broadcastNow(RunContext::from($input, $runId), $channel())),
            'queue' => static fn (string $input, string $runId): mixed => FakeSequentialSwarm::make()->queue(RunContext::from($input, $runId)),
            'broadcastOnQueue' => static fn (string $input, string $runId): mixed => FakeSequentialSwarm::make()->broadcastOnQueue(RunContext::from($input, $runId), $channel()),
        ];
    }

    /**
     * The worker side: an InvokeSwarm and a BroadcastSwarm job handled under $runId, as
     * when the job was queued before a durable run took the ID.
     *
     * @return array<string, Closure(string, string): mixed>
     */
    public static function workers(): array
    {
        return [
            'InvokeSwarm' => static function (string $input, string $runId): null {
                (new InvokeSwarm(FakeSequentialSwarm::class, RunContext::from($input, $runId)->toQueuePayload()))->handle(app(SwarmRunner::class));

                return null;
            },
            'BroadcastSwarm' => static fn (string $input, string $runId): mixed => app()->call([
                new BroadcastSwarm(FakeSequentialSwarm::class, RunContext::from($input, $runId)->toQueuePayload(), new Channel('swarm.run-748')),
                'handle',
            ]),
        ];
    }

    /**
     * Calls a parallel swarm cannot make by default (live parallel streaming is off), so
     * their own validation fails. Under a durable run's ID the ownership check comes
     * first. The stream is not read: the refusal is eager.
     *
     * @return array<string, Closure(string): mixed>
     */
    public static function invalidCalls(): array
    {
        $channel = static fn (): Channel => new Channel('swarm.run-748');

        return [
            'stream' => static fn (string $runId): mixed => FakeParallelSwarm::make()->stream(RunContext::from('valid-748', $runId)),
            'broadcastOnQueue' => static fn (string $runId): mixed => FakeParallelSwarm::make()->broadcastOnQueue(RunContext::from('valid-748', $runId), $channel()),
        ];
    }

    /**
     * A swarm whose #[WithoutBroadcasting] names a class that is not a stream event, so
     * reading its exclusions throws. Under a durable run's ID the ownership check comes
     * first, in broadcast(), broadcastNow() and the BroadcastSwarm job.
     *
     * @return array<string, Closure(string): mixed>
     */
    public static function invalidBroadcastCalls(): array
    {
        $channel = static fn (): Channel => new Channel('swarm.run-748');

        return [
            'broadcast' => static fn (string $runId): mixed => InvalidBroadcastExclusionSwarm::make()->broadcast(RunContext::from('valid-748', $runId), $channel()),
            'broadcastNow' => static fn (string $runId): mixed => InvalidBroadcastExclusionSwarm::make()->broadcastNow(RunContext::from('valid-748', $runId), $channel()),
            'BroadcastSwarm' => static fn (string $runId): mixed => app()->call([
                new BroadcastSwarm(InvalidBroadcastExclusionSwarm::class, RunContext::from('valid-748', $runId)->toQueuePayload(), $channel()),
                'handle',
            ]),
        ];
    }

    /**
     * This process keeps the named stores in the cache through the per-store overrides
     * docs/persistence-and-history.md describes; the global driver stays database, so
     * callbacks are still kept in the database.
     */
    public static function useCacheFor(string ...$stores): void
    {
        $bindings = ['history' => RunHistoryStore::class, 'context' => ContextStore::class];

        foreach ($stores as $store) {
            config()->set("swarm.{$store}.driver", 'cache');
            app()->forgetInstance($bindings[$store]);
        }

        GuardrailContainer::refresh(app());
    }

    public static function dispatchDurable(string $input, string $runId): mixed
    {
        return FakeSequentialSwarm::make()->dispatchDurable(RunContext::from($input, $runId));
    }

    /**
     * #748 control: a multi-worker queued hierarchical run keeps its own durable record
     * under its own run ID. A redelivered InvokeSwarm job for that run is not refused.
     */
    public static function queuedHierarchicalRun(): string
    {
        return FinishedHistoryScenarios::queuedHierarchicalRunReleasedToJoin();
    }

    public static function redeliverQueuedHierarchical(string $runId): void
    {
        (new InvokeSwarm(FakeHierarchicalFullSwarm::class, RunContext::from('finished-history-745', $runId)->toQueuePayload()))->handle(app(SwarmRunner::class));
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function row(string $key, string $default, string $runId): ?array
    {
        $row = DB::table((string) config('swarm.tables.'.$key, $default))->useWritePdo()->where('run_id', $runId)->first();

        return $row === null ? null : (array) $row;
    }
}
