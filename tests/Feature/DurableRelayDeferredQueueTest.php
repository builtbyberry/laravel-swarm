<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Audit\SwarmAuditDispatcher;
use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\CallbackDeliveryOutbox;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableOutbox;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Contracts\SwarmAuditSink;
use BuiltByBerry\LaravelSwarm\Enums\CallbackSlot;
use BuiltByBerry\LaravelSwarm\Enums\DurableDispatchType;
use BuiltByBerry\LaravelSwarm\Enums\RelayLane;
use BuiltByBerry\LaravelSwarm\Exceptions\DeferredIsolationUnsupportedException;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableBranch;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceNativeAgentSettingsDurableBranch;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceNativeAgentSettingsDurableSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceNativeInputDurableBranch;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceNativeInputDurableSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\ResumeNativeAgentSettingsQueuedHierarchicalSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\ResumeNativeInputQueuedHierarchicalSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\ResumeQueuedHierarchicalSwarm;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableOutbox;
use BuiltByBerry\LaravelSwarm\Persistence\Exceptions\InvalidOutboxEntryException;
use BuiltByBerry\LaravelSwarm\Responses\SwarmTerminalContext;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableJobDispatcher;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\QueuedHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\DeferredIsolationProbe;
use BuiltByBerry\LaravelSwarm\Support\IsolatedDeferredCallback;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\RecordingSwarmAuditSink;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeParallelSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Illuminate\Bus\Dispatcher;
use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Container\Container;
use Illuminate\Contracts\Bus\Dispatcher as DispatcherContract;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Console\Kernel;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\DeferredQueue;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Queue as BaseQueue;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Arr;
use Illuminate\Support\Defer\DeferredCallback;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Laravel\SerializableClosure\SerializableClosure;
use Laravel\SerializableClosure\Serializers\Signed;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;

use function Illuminate\Support\defer;

/**
 * #705: the relay runs a step pushed to a deferred queue connection inside its own
 * cycle, apart from the application's other defer() callbacks, and deletes the row
 * only after the job has run. Real QueueManager and a queue-aware bus; agents faked.
 */

/** Reads and writes the raw callback array, test side only. */
final class RelayDeferredRaw extends DeferredCallbackCollection
{
    /**
     * @return array<array-key, mixed>
     */
    public static function of(DeferredCallbackCollection $collection): array
    {
        return $collection->callbacks;
    }

    /**
     * @param  array<array-key, mixed>  $callbacks
     */
    public static function set(DeferredCallbackCollection $collection, array $callbacks): void
    {
        $collection->callbacks = $callbacks;
    }
}

/** What JobProcessing saw for the jobs of one run. */
enum RelayDeferredConnectionNumber: int
{
    case One = 1;
}

final class RelayDeferredSeen
{
    /** @var list<array{connection: string, row: ?object, job: object}> */
    public array $events = [];

    public int $throwOnce = 0;

    public ?Throwable $throw = null;
}

/**
 * A deferred queue that registers a decoy defer() after the real push and still
 * returns the real handle; or, in swap mode, replaces the application's collection
 * after the real push.
 */
final class RelayDeferredDecoratingQueue extends DeferredQueue
{
    public static string $mode = 'decoy';

    public static ?DeferredCallback $decoy = null;

    public static ?DeferredCallbackCollection $swapped = null;

    public function push($job, $data = '', $queue = null)
    {
        $handle = parent::push($job, $data, $queue);

        if (self::$mode === 'decoy') {
            self::$decoy = defer(static function (): void {
                throw new RuntimeException('the decoy must never run');
            });
        } else {
            self::$swapped = new DeferredCallbackCollection;
            self::$swapped[] = new DeferredCallback(static fn () => null, 'swapped-sentinel');
            app()->instance(DeferredCallbackCollection::class, self::$swapped);
        }

        return $handle;
    }
}

/**
 * A test-only queue whose push returns a fresh DeferredCallback that was never
 * added to the application's collection (#705 test 6d). Running it would run the job.
 */
final class RelayDetachedHandleQueue extends BaseQueue implements Illuminate\Contracts\Queue\Queue
{
    public static int $handles = 0;

    public function size($queue = null)
    {
        return 0;
    }

    public function pendingSize($queue = null)
    {
        return 0;
    }

    public function delayedSize($queue = null)
    {
        return 0;
    }

    public function reservedSize($queue = null)
    {
        return 0;
    }

    public function creationTimeOfOldestPendingJob($queue = null)
    {
        return null;
    }

    public function push($job, $data = '', $queue = null)
    {
        self::$handles++;

        return new DeferredCallback(function () use ($job, $queue): void {
            app('queue')->connection('sync')->push($job, '', $queue);
        });
    }

    public function pushRaw($payload, $queue = null, array $options = [])
    {
        return null;
    }

    public function later($delay, $job, $data = '', $queue = null)
    {
        return $this->push($job, $data, $queue);
    }

    public function pop($queue = null)
    {
        return null;
    }
}

/** A collection subclass that redeclares the slot with hooks (#705 test 14). */
final class RelayHookedCollection extends DeferredCallbackCollection
{
    public static int $hookCalls = 0;

    protected array $callbacks = [] {
        get {
            self::$hookCalls++;

            return $this->callbacks;
        }
        set(array $value) {
            self::$hookCalls++;
            $this->callbacks = $value;
        }
    }
}

/** An inherited slot on a final user subclass. */
final class RelayFinalCollection extends DeferredCallbackCollection {}

/** An inherited slot left uninitialized. */
final class RelayUninitializedCollection extends DeferredCallbackCollection
{
    public function __construct()
    {
        unset($this->callbacks);
    }
}

// Declarations DeferredIsolationProbe::supports() must reject, one check each.
class RelayProbePublic
{
    public array $callbacks = [];
}
class RelayProbePrivate
{
    private array $callbacks = [];
}
class RelayProbeStatic
{
    protected static array $callbacks = [];
}
class RelayProbeReadonly
{
    protected readonly array $callbacks;
}
class RelayProbeUntyped
{
    protected $callbacks = [];
}
class RelayProbeWrongType
{
    protected string $callbacks = '';
}
class RelayProbeNullable
{
    protected ?array $callbacks = [];
}
class RelayProbePrivateSet
{
    protected private(set) array $callbacks = [];
}
class RelayProbeHooked
{
    protected array $callbacks = [] {
        set(array $value) {
            $this->callbacks = $value;
        }
    }
}
final class RelayProbeFinal
{
    protected array $callbacks = [];
}
class RelayProbeMissing {}
class RelayProbeInheritedOnly extends DeferredCallbackCollection {}

function relayDeferredConfigure(): void
{
    config()->set('swarm.persistence.driver', 'database');
    config()->set('queue.connections.durable-test', ['driver' => 'null']);
    config()->set('queue.connections.deferred', ['driver' => 'deferred']);
    config()->set('queue.connections.swarm-deferred', ['driver' => 'deferred']);
    config()->set('swarm.durable.queue.connection', 'durable-test');
    config()->set('swarm.durable.queue.name', 'swarm-durable');

    app()->forgetInstance(ContextStore::class);
    app()->forgetInstance(ArtifactRepository::class);
    app()->forgetInstance(RunHistoryStore::class);
    app()->forgetInstance(DurableRunStore::class);
    app()->forgetInstance(SwarmRunner::class);
    app()->forgetInstance(DurableSwarmManager::class);
    app()->forgetInstance(DurableOutbox::class);

    // The bus a Laravel application has: it queues through the queue manager.
    app()->instance(DispatcherContract::class, new Dispatcher(app(), static fn ($connection = null) => app('queue')->connection($connection)));
}

/**
 * Start a sequential run and complete step 0, leaving exactly one relay row (step 1),
 * stored on $connection.
 *
 * @return array{0: string, 1: int}
 */
function relayDeferredStepRow(?string $connection): array
{
    $runId = FakeSequentialSwarm::make()->dispatchDurable('task')->runId;
    (new AdvanceDurableSwarm($runId, 0))->handle(app(DurableSwarmManager::class));

    $row = DB::table('swarm_durable_outbox')->where('run_id', $runId)->sole();
    DB::table('swarm_durable_outbox')->where('id', $row->id)->update(['queue_connection' => $connection]);

    return [$runId, (int) $row->id];
}

/**
 * Record each JobProcessing for a job of $runId, with the row as it stood then.
 */
function relayDeferredWatch(string $runId, ?int $rowId = null): RelayDeferredSeen
{
    $seen = new RelayDeferredSeen;

    Event::listen(JobProcessing::class, static function (JobProcessing $event) use ($seen, $runId, $rowId): void {
        $command = unserialize($event->job->payload()['data']['command']);

        if (! ($command instanceof AdvanceDurableSwarm || $command instanceof AdvanceDurableBranch || $command instanceof ResumeQueuedHierarchicalSwarm)
            || $command->runId !== $runId) {
            return;
        }

        $seen->events[] = [
            'connection' => $event->connectionName,
            'row' => $rowId === null ? null : DB::table('swarm_durable_outbox')->where('id', $rowId)->first(),
            'job' => $command,
        ];

        if ($seen->throw !== null && $seen->throwOnce > 0) {
            $seen->throwOnce--;

            throw $seen->throw;
        }
    });

    return $seen;
}

function relayDeferredCollection(): DeferredCallbackCollection
{
    return app(DeferredCallbackCollection::class);
}

function relayDeferredPending(DeferredCallback $callback, ?DeferredCallbackCollection $collection = null): bool
{
    return in_array($callback, RelayDeferredRaw::of($collection ?? relayDeferredCollection()), true);
}

function relayDeferredRowExists(int $id): bool
{
    return DB::table('swarm_durable_outbox')->where('id', $id)->exists();
}

function relayDeferredNextStep(string $runId): int
{
    return (int) app(DurableSwarmManager::class)->find($runId)['next_step_index'];
}

function relayDeferredRegisterQueue(string $driver, Closure $make): void
{
    app('queue')->extend($driver, static fn (): ConnectorInterface => new class($make) implements ConnectorInterface
    {
        public function __construct(private Closure $make) {}

        public function connect(array $config)
        {
            return ($this->make)($config);
        }
    });
}

/** Bind an outbox whose isolation seam reports the installed collection as unsupported. */
function relayDeferredUnsupportedOutbox(): DatabaseDurableOutbox
{
    $outbox = new class(DB::connection(), app('config'), app(DurableJobDispatcher::class)) extends DatabaseDurableOutbox
    {
        protected function deferredIsolationSupported(): bool
        {
            return false;
        }
    };

    app()->instance(DurableOutbox::class, $outbox);

    return $outbox;
}

/**
 * Three runs, each with one step-1 row, in id order: an earlier sync row, a row on
 * $connection, a later row on the null driver.
 *
 * @return array{earlier: array{0: string, 1: int}, affected: array{0: string, 1: int}, later: array{0: string, 1: int}}
 */
function relayDeferredThreeRows(string $connection): array
{
    return [
        'earlier' => relayDeferredStepRow('sync'),
        'affected' => relayDeferredStepRow($connection),
        'later' => relayDeferredStepRow('durable-test'),
    ];
}

beforeEach(function (): void {
    relayDeferredConfigure();
    Artisan::call('migrate:fresh', ['--database' => 'testing']);

    FakeResearcher::fake(['research-out']);
    FakeWriter::fake(['writer-out']);
    FakeEditor::fake(['editor-out']);

    RelayDeferredDecoratingQueue::$mode = 'decoy';
    RelayDeferredDecoratingQueue::$decoy = null;
    RelayDeferredDecoratingQueue::$swapped = null;
    RelayDetachedHandleQueue::$handles = 0;
    RelayHookedCollection::$hookCalls = 0;
});

afterEach(function (): void {
    // Drop anything still pending so no callback outlives the test.
    app()->instance(DeferredCallbackCollection::class, new DeferredCallbackCollection);
});

// ---------------------------------------------------------------------------
// Delivery inside the relay's cycle (fail on the old relay)
// ---------------------------------------------------------------------------

test('a relay cycle runs a step pushed to a deferred connection inside the drain, before deleting its row, leaving other deferred callbacks pending', function (string $connection): void {
    [$runId, $rowId] = relayDeferredStepRow($connection);
    $seen = relayDeferredWatch($runId, $rowId);
    $sentinelRuns = 0;
    $sentinel = defer(static function () use (&$sentinelRuns): void {
        $sentinelRuns++;
    });

    $result = app(DurableOutbox::class)->drain([], 100);

    expect($result->dispatched)->toBe(1)
        ->and($seen->events)->toHaveCount(1)
        ->and($seen->events[0]['connection'])->toBe($connection)
        ->and($seen->events[0]['job'])->toBeInstanceOf(AdvanceDurableSwarm::class)
        ->and($seen->events[0]['job']->stepIndex)->toBe(1)
        ->and($seen->events[0]['row'])->not->toBeNull()
        ->and($seen->events[0]['row']->reserved_at)->not->toBeNull()
        ->and(relayDeferredRowExists($rowId))->toBeFalse()
        ->and(relayDeferredNextStep($runId))->toBe(2)
        ->and(relayDeferredPending($sentinel))->toBeTrue()
        ->and($sentinelRuns)->toBe(0);
})->with(['the literal deferred connection' => ['deferred'], 'an alias of the deferred driver' => ['swarm-deferred']]);

test('a deferred job that fails before taking its lease leaves the row reserved and the ambient callbacks pending, and a later reclaim delivers it once', function (Throwable $failure): void {
    Exceptions::fake();
    config()->set('swarm.durable.relay.reservation_timeout_seconds', 60);
    [$runId, $rowId] = relayDeferredStepRow('swarm-deferred');
    $seen = relayDeferredWatch($runId, $rowId);
    $seen->throw = $failure;
    $seen->throwOnce = 1;
    $runs = ['ordinary' => 0, 'always' => 0];
    $ordinary = defer(static function () use (&$runs): void {
        $runs['ordinary']++;
    });
    $always = defer(static function () use (&$runs): void {
        $runs['always']++;
    })->always();

    $result = app(DurableOutbox::class)->drain([], 100);

    expect(array_map(static fn (Throwable $reported): string => $reported::class.': '.$reported->getMessage(), Exceptions::reported()))->toBe([$failure::class.': '.$failure->getMessage()]);
    expect($result->failed)->toBe(1)
        ->and($result->skipped)->toBe(0)
        ->and($result->dispatched)->toBe(0)
        ->and($seen->events)->toHaveCount(1)
        ->and(DB::table('swarm_durable_outbox')->where('id', $rowId)->value('reserved_at'))->toBe($seen->events[0]['row']->reserved_at)
        ->and(relayDeferredPending($ordinary))->toBeTrue()
        ->and(relayDeferredPending($always))->toBeTrue()
        ->and($runs)->toBe(['ordinary' => 0, 'always' => 0])
        ->and(relayDeferredNextStep($runId))->toBe(1);

    $this->travel(61)->seconds();
    $reclaim = app(DurableOutbox::class)->drain([], 100);

    expect($reclaim->reclaimed)->toBe(1)
        ->and($reclaim->dispatched)->toBe(1)
        ->and($seen->events)->toHaveCount(2)
        ->and(relayDeferredNextStep($runId))->toBe(2)
        ->and(relayDeferredRowExists($rowId))->toBeFalse();
    FakeWriter::assertPrompted('research-out');
})->with([
    'a runtime failure' => [new RuntimeException('worker died before the lease')],
    'an UnexpectedValueException, which is not a permanently invalid row here' => [new UnexpectedValueException('job payload rejected')],
]);

test('a branch pushed to a deferred connection runs inside the drain before its row is deleted', function (): void {
    $runId = FakeParallelSwarm::make()->dispatchDurable('parallel-task')->runId;
    (new AdvanceDurableSwarm($runId, 0))->handle(app(DurableSwarmManager::class));
    $rows = DB::table('swarm_durable_outbox')->where('run_id', $runId)->where('dispatch_type', 'branch')->orderBy('id')->get();
    DB::table('swarm_durable_outbox')->whereIn('id', $rows->pluck('id'))->update(['queue_connection' => 'swarm-deferred']);
    $seen = new RelayDeferredSeen;
    Event::listen(JobProcessing::class, static function (JobProcessing $event) use ($seen, $runId): void {
        $command = unserialize($event->job->payload()['data']['command']);

        if ($command instanceof AdvanceDurableBranch && $command->runId === $runId) {
            $seen->events[] = ['connection' => $event->connectionName, 'row' => DB::table('swarm_durable_outbox')->where('run_id', $runId)->where('dispatch_type', 'branch')->where('payload', 'like', '%'.$command->branchId.'%')->first(), 'job' => $command];
        }
    });

    $result = app(DurableOutbox::class)->drain([DurableDispatchType::Branch], 100);

    expect($rows)->toHaveCount(3)
        ->and($result->dispatched)->toBe(3)
        ->and($seen->events)->toHaveCount(3)
        ->and(array_map(static fn (array $event): string => $event['connection'], $seen->events))->toBe(['swarm-deferred', 'swarm-deferred', 'swarm-deferred'])
        ->and(array_filter($seen->events, static fn (array $event): bool => $event['row'] === null))->toBe([])
        ->and(DB::table('swarm_durable_outbox')->whereIn('id', $rows->pluck('id'))->count())->toBe(0);
});

test('a failover connection that falls through to a deferred member runs the step inside the drain', function (): void {
    config()->set('queue.connections.relay-failover', ['driver' => 'failover', 'connections' => ['relay-missing', 'swarm-deferred']]);
    [$runId, $rowId] = relayDeferredStepRow('relay-failover');
    $seen = relayDeferredWatch($runId, $rowId);

    $result = app(DurableOutbox::class)->drain([], 100);

    expect($result->dispatched)->toBe(1)
        ->and($seen->events)->toHaveCount(1)
        ->and($seen->events[0]['connection'])->toBe('swarm-deferred')
        ->and($seen->events[0]['row'])->not->toBeNull()
        ->and(relayDeferredRowExists($rowId))->toBeFalse()
        ->and(relayDeferredNextStep($runId))->toBe(2);
});

test('a queued resume routed by the resume override to a deferred connection runs inside the drain', function (): void {
    config()->set('queue.connections.relay-worker', ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default']);
    config()->set('swarm.queue.hierarchical_parallel.resume.connection', 'swarm-deferred');
    $resumed = new ArrayObject;
    $coordinator = app()->make(QueuedHierarchicalCoordinator::class);
    app()->instance(QueuedHierarchicalCoordinator::class, new class($coordinator, $resumed) extends QueuedHierarchicalCoordinator
    {
        public function __construct(QueuedHierarchicalCoordinator $inner, private ArrayObject $resumed)
        {
            parent::__construct($inner->application, $inner->config, $inner->durableSwarmManager, $inner->hierarchicalRunner);
        }

        public function resumeAfterParallelJoin(string $runId): void
        {
            $this->resumed[] = $runId;
        }
    });
    // A real run for the row's foreign key; its own step row is removed so only the resume is drained.
    [$runId, $stepRowId] = relayDeferredStepRow('durable-test');
    DB::table('swarm_durable_outbox')->where('id', $stepRowId)->delete();
    app(DurableOutbox::class)->enqueueQueuedResume($runId, 'relay-worker', null);
    $rowId = (int) DB::table('swarm_durable_outbox')->where('run_id', $runId)->value('id');
    $seen = relayDeferredWatch($runId, $rowId);

    $result = app(DurableOutbox::class)->drain([], 100);

    expect($result->dispatched)->toBe(1)
        ->and($seen->events)->toHaveCount(1)
        ->and($seen->events[0]['connection'])->toBe('swarm-deferred')
        ->and($seen->events[0]['row'])->not->toBeNull()
        ->and($resumed->getArrayCopy())->toBe([$runId])
        ->and(relayDeferredRowExists($rowId))->toBeFalse();
});

test('a defer() the job registers keeps Laravel\'s lifecycle: pending after the ambient ones on deferred, run by the job listener on an alias', function (string $connection, bool $jobCallbackRuns): void {
    [$runId, $rowId] = relayDeferredStepRow($connection);
    $log = new ArrayObject;
    $sentinel = defer(static function () use ($log): void {
        $log[] = 'ambient';
    });
    $jobCallback = null;
    FakeWriter::fake(static function () use ($log, &$jobCallback): string {
        $jobCallback = defer(static function () use ($log): void {
            $log[] = 'job';
        });

        return 'writer-out';
    });

    expect(app(DurableOutbox::class)->drain([], 100)->dispatched)->toBe(1);

    $raw = array_values(RelayDeferredRaw::of(relayDeferredCollection()));

    expect($jobCallback)->toBeInstanceOf(DeferredCallback::class)
        ->and(relayDeferredPending($sentinel))->toBeTrue()
        ->and(relayDeferredRowExists($rowId))->toBeFalse();

    if ($jobCallbackRuns) {
        expect($log->getArrayCopy())->toBe(['job'])
            ->and(relayDeferredPending($jobCallback))->toBeFalse();
    } else {
        expect($log->getArrayCopy())->toBe([])
            ->and(array_search($sentinel, $raw, true))->toBeLessThan(array_search($jobCallback, $raw, true));
    }
})->with([
    'the literal deferred connection' => ['deferred', false],
    'an alias of the deferred driver' => ['swarm-deferred', true],
]);

test('the relay runs the callback the push returned, not the latest one registered', function (): void {
    config()->set('queue.connections.relay-decorated', ['driver' => 'relay-decorated']);
    relayDeferredRegisterQueue('relay-decorated', static fn (): DeferredQueue => new RelayDeferredDecoratingQueue);
    [$runId, $rowId] = relayDeferredStepRow('relay-decorated');
    $seen = relayDeferredWatch($runId, $rowId);

    $result = app(DurableOutbox::class)->drain([], 100);

    expect($result->dispatched)->toBe(1)
        ->and($seen->events)->toHaveCount(1)
        ->and(relayDeferredNextStep($runId))->toBe(2)
        ->and(RelayDeferredDecoratingQueue::$decoy)->toBeInstanceOf(DeferredCallback::class)
        ->and(relayDeferredPending(RelayDeferredDecoratingQueue::$decoy))->toBeTrue()
        ->and(relayDeferredRowExists($rowId))->toBeFalse();
});

test('a collection replaced during the push stops the batch without running the callback, and a clean drain delivers the row later', function (): void {
    config()->set('swarm.durable.relay.reservation_timeout_seconds', 60);
    config()->set('queue.connections.relay-decorated', ['driver' => 'relay-decorated']);
    relayDeferredRegisterQueue('relay-decorated', static fn (): DeferredQueue => new RelayDeferredDecoratingQueue);
    RelayDeferredDecoratingQueue::$mode = 'swap';
    [$runId, $rowId] = relayDeferredStepRow('relay-decorated');
    $seen = relayDeferredWatch($runId, $rowId);
    $original = relayDeferredCollection();
    $sentinel = defer(static fn () => null);
    $reservedAt = null;

    try {
        app(DurableOutbox::class)->drain([], 100);
        $this->fail('The drain should have stopped.');
    } catch (DeferredIsolationUnsupportedException $exception) {
        $reservedAt = DB::table('swarm_durable_outbox')->where('id', $rowId)->value('reserved_at');
        expect($exception->result->claimed)->toBe(1)
            ->and($exception->result->dispatched)->toBe(0)
            ->and($exception->getMessage())->toContain('changed during the push', Application::VERSION);
    }

    $swapped = RelayDeferredDecoratingQueue::$swapped;

    expect($seen->events)->toBe([])
        ->and($reservedAt)->not->toBeNull()
        ->and(relayDeferredPending($sentinel, $original))->toBeTrue()
        ->and(RelayDeferredRaw::of($swapped))->toHaveCount(1)
        ->and(relayDeferredNextStep($runId))->toBe(1);

    // A clean drain after the reservation timeout delivers it.
    app()->instance(DeferredCallbackCollection::class, $original);
    RelayDeferredDecoratingQueue::$mode = 'decoy';
    $this->travel(61)->seconds();
    $later = app(DurableOutbox::class)->drain([], 100);

    expect($later->reclaimed)->toBe(1)
        ->and($later->dispatched)->toBe(1)
        ->and($seen->events)->toHaveCount(1)
        ->and(relayDeferredNextStep($runId))->toBe(2)
        ->and(relayDeferredRowExists($rowId))->toBeFalse();
});

test('a deferred handle missing from a collection that stores what is added stops the batch and keeps the rows reserved', function (): void {
    config()->set('queue.connections.relay-detached', ['driver' => 'relay-detached']);
    relayDeferredRegisterQueue('relay-detached', static fn (): RelayDetachedHandleQueue => new RelayDetachedHandleQueue);
    $rows = relayDeferredThreeRows('relay-detached');
    $seen = relayDeferredWatch($rows['affected'][0], $rows['affected'][1]);
    $sentinel = defer(static fn () => null);

    try {
        app(DurableOutbox::class)->drain([], 100);
        $this->fail('The drain should have stopped.');
    } catch (DeferredIsolationUnsupportedException $exception) {
        expect($exception->result->claimed)->toBe(3)
            ->and($exception->result->dispatched)->toBe(1)
            ->and($exception->getMessage())->toContain('not in the DeferredCallbackCollection');
    }

    expect(RelayDetachedHandleQueue::$handles)->toBe(1)
        ->and($seen->events)->toBe([])
        ->and(relayDeferredRowExists($rows['earlier'][1]))->toBeFalse()
        ->and(DB::table('swarm_durable_outbox')->where('id', $rows['affected'][1])->value('reserved_at'))->not->toBeNull()
        ->and(DB::table('swarm_durable_outbox')->where('id', $rows['later'][1])->value('reserved_at'))->not->toBeNull()
        ->and(relayDeferredPending($sentinel))->toBeTrue();
});

// ---------------------------------------------------------------------------
// Connection names, read as Laravel reads them (fail on the old relay)
// ---------------------------------------------------------------------------

test('a stored connection name Laravel resolves is delivered, not deleted as unknown', function (string $stored, string $runsOn): void {
    Exceptions::fake();
    config()->set('queue.connections.1', ['driver' => 'sync']);
    config()->set('queue.connections.relay-default-sync', ['driver' => 'sync']);
    config()->set('queue.default', 'relay-default-sync');
    [$runId, $rowId] = relayDeferredStepRow($stored);
    $seen = relayDeferredWatch($runId, $rowId);

    $result = app(DurableOutbox::class)->drain([], 100);

    Exceptions::assertNothingReported();
    expect($result->dispatched)->toBe(1)
        ->and($result->skipped)->toBe(0)
        ->and($seen->events)->toHaveCount(1)
        ->and($seen->events[0]['connection'])->toBe($runsOn)
        ->and(relayDeferredRowExists($rowId))->toBeFalse();
})->with([
    'a numeric name' => ['1', '1'],
    'an empty name, read as queue.default' => ['', 'relay-default-sync'],
    'the name 0, read as queue.default' => ['0', 'relay-default-sync'],
]);

test('the reserved name null is the null driver, even with no null connection configured', function (): void {
    Exceptions::fake();
    config()->set('queue.connections', Arr::except(config('queue.connections'), ['null']));
    [$runId, $rowId] = relayDeferredStepRow('null');
    $seen = relayDeferredWatch($runId, $rowId);

    $result = app(DurableOutbox::class)->drain([], 100);

    Exceptions::assertNothingReported();
    expect($result->dispatched)->toBe(1)
        ->and($result->skipped)->toBe(0)
        ->and($seen->events)->toBe([])
        ->and(relayDeferredRowExists($rowId))->toBeFalse();
});

test('a connection the queue manager already resolved is used after its config is gone', function (): void {
    config()->set('queue.connections.relay-warm', ['driver' => 'sync']);
    app('queue')->connection('relay-warm');
    config()->set('queue.connections', Arr::except(config('queue.connections'), ['relay-warm']));
    [$runId, $rowId] = relayDeferredStepRow('relay-warm');
    $seen = relayDeferredWatch($runId, $rowId);

    $result = app(DurableOutbox::class)->drain([], 100);

    expect(array_keys(config('queue.connections')))->not->toContain('relay-warm')
        ->and($result->dispatched)->toBe(1)
        ->and($result->skipped)->toBe(0)
        ->and($seen->events)->toHaveCount(1)
        ->and($seen->events[0]['connection'])->toBe('relay-warm')
        ->and(relayDeferredRowExists($rowId))->toBeFalse();
});

// ---------------------------------------------------------------------------
// Controls: unchanged behaviour (pass on the old and the new relay)
// ---------------------------------------------------------------------------

test('control: the name null stays the null driver when a null connection is configured as sync', function (): void {
    config()->set('queue.connections.null', ['driver' => 'sync']);
    [$runId, $rowId] = relayDeferredStepRow('null');
    $seen = relayDeferredWatch($runId, $rowId);

    $result = app(DurableOutbox::class)->drain([], 100);

    expect($result->dispatched)->toBe(1)
        ->and($seen->events)->toBe([])
        ->and(relayDeferredRowExists($rowId))->toBeFalse();
});

test('control: a cold name with no config is skipped, reported and deleted', function (): void {
    Exceptions::fake();
    [, $rowId] = relayDeferredStepRow('relay-nowhere');

    $result = app(DurableOutbox::class)->drain([], 100);

    Exceptions::assertReported(fn (InvalidOutboxEntryException $e): bool => str_contains($e->getMessage(), 'Unknown queue_connection [relay-nowhere]'));
    expect($result->skipped)->toBe(1)
        ->and($result->dispatched)->toBe(0)
        ->and(relayDeferredRowExists($rowId))->toBeFalse();
});

test('a dotted stored name that does not lead to a connection config is skipped, reported and deleted', function (string $stored): void {
    Exceptions::fake();
    config()->set('queue.connections.relay-dotted', ['driver' => 'sync']);
    config()->set('queue.connections.relay-failover', ['driver' => 'failover', 'connections' => ['relay-dotted']]);
    [$runId, $rowId] = relayDeferredStepRow($stored);
    $seen = relayDeferredWatch($runId, $rowId);

    $result = app(DurableOutbox::class)->drain([], 100);

    Exceptions::assertReported(fn (InvalidOutboxEntryException $e): bool => str_contains($e->getMessage(), "Unknown queue_connection [{$stored}]"));
    expect($result->skipped)->toBe(1)
        ->and($result->dispatched)->toBe(0)
        ->and($result->failed)->toBe(0)
        ->and($seen->events)->toBe([])
        ->and(relayDeferredRowExists($rowId))->toBeFalse();
})->with([
    'a driver string' => ['relay-dotted.driver'],
    'a list of connection names' => ['relay-failover.connections'],
]);

test('a dotted stored name that leads to a connection config is delivered on a cold relay, as Laravel resolves it', function (): void {
    Exceptions::fake();
    config()->set('queue.connections.relay-tenant', ['fast' => ['driver' => 'sync']]);
    [$runId, $rowId] = relayDeferredStepRow('relay-tenant.fast');
    $seen = relayDeferredWatch($runId, $rowId);

    expect(app('queue')->connected('relay-tenant.fast'))->toBeFalse();

    $result = app(DurableOutbox::class)->drain([], 100);

    Exceptions::assertNothingReported();
    expect($result->dispatched)->toBe(1)
        ->and($result->skipped)->toBe(0)
        ->and($seen->events)->toHaveCount(1)
        ->and($seen->events[0]['connection'])->toBe('relay-tenant.fast')
        ->and(relayDeferredRowExists($rowId))->toBeFalse();
});

test('the jobs the relay pushes past PendingDispatch are plain queued jobs, not unique ones', function (string $job): void {
    expect(is_subclass_of($job, ShouldQueue::class))->toBeTrue()
        ->and(is_subclass_of($job, ShouldBeUnique::class))->toBeFalse()
        ->and(is_subclass_of($job, ShouldBeUniqueUntilProcessing::class))->toBeFalse();
})->with([
    AdvanceDurableSwarm::class,
    AdvanceDurableBranch::class,
    ResumeQueuedHierarchicalSwarm::class,
    AdvanceNativeInputDurableSwarm::class,
    AdvanceNativeInputDurableBranch::class,
    ResumeNativeInputQueuedHierarchicalSwarm::class,
    AdvanceNativeAgentSettingsDurableSwarm::class,
    AdvanceNativeAgentSettingsDurableBranch::class,
    ResumeNativeAgentSettingsQueuedHierarchicalSwarm::class,
]);

test('control: ambient callbacks sharing a name are not deduplicated by the drain', function (): void {
    [, $rowId] = relayDeferredStepRow('deferred');
    $log = new ArrayObject;
    $a = defer(static function () use ($log): void {
        $log[] = 'A';
    }, 'relay-shared-name');
    defer(static function () use ($log): void {
        $log[] = 'B';
    }, 'relay-shared-name');

    expect(app(DurableOutbox::class)->drain([], 100)->dispatched)->toBe(1);

    $a->name('relay-renamed');
    event(new CommandFinished('swarm:relay', new ArrayInput([]), new NullOutput, 0));

    expect($log->getArrayCopy())->toBe(['A', 'B'])
        ->and(relayDeferredRowExists($rowId))->toBeFalse();
});

test('control: a sync connection runs the job during the push and leaves the ambient callbacks alone', function (): void {
    [$runId, $rowId] = relayDeferredStepRow('sync');
    $seen = relayDeferredWatch($runId, $rowId);
    $sentinel = defer(static fn () => null);

    $result = app(DurableOutbox::class)->drain([], 100);

    expect($result->dispatched)->toBe(1)
        ->and($seen->events)->toHaveCount(1)
        ->and($seen->events[0]['connection'])->toBe('sync')
        ->and(relayDeferredPending($sentinel))->toBeTrue()
        ->and(relayDeferredRowExists($rowId))->toBeFalse();
});

test('control: a worker connection gets one job with its connection and queue, and no entry id', function (string $connection, array $config): void {
    config()->set("queue.connections.{$connection}", $config);
    [$runId, $rowId] = relayDeferredStepRow($connection);
    DB::table('swarm_durable_outbox')->where('id', $rowId)->update(['queue_name' => 'relay-queue']);
    Queue::fake();

    $result = app(DurableOutbox::class)->drain([], 100);
    $pushed = Queue::pushedJobs()[AdvanceDurableSwarm::class] ?? [];

    expect($result->dispatched)->toBe(1)
        ->and($pushed)->toHaveCount(1)
        ->and($pushed[0]['job']->runId)->toBe($runId)
        ->and($pushed[0]['job']->connection)->toBe($connection)
        ->and($pushed[0]['queue'])->toBe('relay-queue')
        ->and($pushed[0]['job']->outboxEntryId)->toBeNull()
        ->and(relayDeferredRowExists($rowId))->toBeFalse();
})->with([
    'redis' => ['relay-redis', ['driver' => 'redis', 'connection' => 'default', 'queue' => 'default']],
    'database' => ['relay-database', ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default']],
]);

test('control: a worker connection is pushed and its row acknowledged when the DeferredCallbackCollection binding cannot be resolved', function (): void {
    config()->set('queue.connections.relay-redis', ['driver' => 'redis', 'connection' => 'default', 'queue' => 'default']);
    [$runId, $rowId] = relayDeferredStepRow('relay-redis');
    app()->bind(DeferredCallbackCollection::class, static function (): never {
        throw new RuntimeException('The DeferredCallbackCollection factory failed.');
    });
    Queue::fake();

    $result = app(DurableOutbox::class)->drain([], 100);
    $pushed = Queue::pushedJobs()[AdvanceDurableSwarm::class] ?? [];

    expect($result->dispatched)->toBe(1)
        ->and($result->failed)->toBe(0)
        ->and($pushed)->toHaveCount(1)
        ->and($pushed[0]['job']->runId)->toBe($runId)
        ->and($pushed[0]['job']->connection)->toBe('relay-redis')
        ->and(relayDeferredRowExists($rowId))->toBeFalse();
});

test('control: under withoutDefer() a deferred step runs once and its row is deleted', function (): void {
    $this->withoutDefer();
    [$runId, $rowId] = relayDeferredStepRow('swarm-deferred');
    $seen = relayDeferredWatch($runId, $rowId);

    $result = app(DurableOutbox::class)->drain([], 100);

    expect($result->dispatched)->toBe(1)
        ->and($seen->events)->toHaveCount(1)
        ->and(relayDeferredNextStep($runId))->toBe(2)
        ->and(relayDeferredRowExists($rowId))->toBeFalse();
});

test('control: a background push still leaves its spawn callback pending until the command ends (#738)', function (): void {
    config()->set('queue.connections.relay-background', ['driver' => 'background']);
    [$runId, $rowId] = relayDeferredStepRow('relay-background');
    $seen = relayDeferredWatch($runId, $rowId);
    $before = RelayDeferredRaw::of(relayDeferredCollection());

    $result = app(DurableOutbox::class)->drain([], 100);
    $after = RelayDeferredRaw::of(relayDeferredCollection());

    expect($result->dispatched)->toBe(1)
        ->and($seen->events)->toBe([])
        ->and(count($after))->toBe(count($before) + 1)
        ->and(relayDeferredRowExists($rowId))->toBeFalse();

    // Never spawn the worker process from a test.
    app()->instance(DeferredCallbackCollection::class, new DeferredCallbackCollection);
});

// ---------------------------------------------------------------------------
// Implementation contract: the isolation helper and its compatibility probe
// ---------------------------------------------------------------------------

test('Laravel declares the callback storage the isolation helper relies on, and the probe accepts it', function (): void {
    $property = new ReflectionProperty(DeferredCallbackCollection::class, 'callbacks');

    expect($property->getDeclaringClass()->getName())->toBe(DeferredCallbackCollection::class)
        ->and($property->isProtected())->toBeTrue()
        ->and($property->isStatic())->toBeFalse()
        ->and($property->isReadOnly())->toBeFalse()
        ->and((string) $property->getType())->toBe('array')
        ->and((new ReflectionClass(DeferredCallbackCollection::class))->isFinal())->toBeFalse()
        ->and(DeferredIsolationProbe::supports(DeferredCallbackCollection::class))->toBeTrue();
});

test('the probe rejects every declaration the helper cannot rely on', function (string $class): void {
    expect(DeferredIsolationProbe::supports($class))->toBeFalse();
})->with([
    'public' => [RelayProbePublic::class],
    'private' => [RelayProbePrivate::class],
    'static' => [RelayProbeStatic::class],
    'readonly' => [RelayProbeReadonly::class],
    'untyped' => [RelayProbeUntyped::class],
    'another named type' => [RelayProbeWrongType::class],
    'nullable array' => [RelayProbeNullable::class],
    'private(set)' => [RelayProbePrivateSet::class],
    'hooked' => [RelayProbeHooked::class],
    'a final class' => [RelayProbeFinal::class],
    'no such property' => [RelayProbeMissing::class],
    'an inherited declaration only' => [RelayProbeInheritedOnly::class],
    'no such class' => ['RelayProbeNoSuchClass'],
]);

test('the effective slot check accepts an inherited, initialized slot and rejects a redeclared or uninitialized one', function (): void {
    expect(DeferredIsolationProbe::slotUsable(new DeferredCallbackCollection))->toBeTrue()
        ->and(DeferredIsolationProbe::slotUsable(new RelayFinalCollection))->toBeTrue()
        ->and(DeferredIsolationProbe::slotUsable(new RelayUninitializedCollection))->toBeFalse()
        ->and(DeferredIsolationProbe::slotUsable(new RelayHookedCollection))->toBeFalse()
        ->and(RelayHookedCollection::$hookCalls)->toBe(0);

    $this->withoutDefer();

    expect(DeferredIsolationProbe::slotUsable(relayDeferredCollection()))->toBeTrue()
        ->and(DeferredIsolationProbe::storesOnInsertion(relayDeferredCollection()))->toBeFalse()
        ->and(DeferredIsolationProbe::storesOnInsertion(new DeferredCallbackCollection))->toBeTrue();
});

test('a bound collection that redeclares the slot with hooks stops the drain before the slot is read or written', function (): void {
    config()->set('queue.connections.relay-detached', ['driver' => 'relay-detached']);
    relayDeferredRegisterQueue('relay-detached', static fn (): RelayDetachedHandleQueue => new RelayDetachedHandleQueue);
    [$runId, $rowId] = relayDeferredStepRow('relay-detached');
    $seen = relayDeferredWatch($runId, $rowId);
    app()->instance(DeferredCallbackCollection::class, new RelayHookedCollection);

    try {
        app(DurableOutbox::class)->drain([], 100);
        $this->fail('The drain should have stopped.');
    } catch (DeferredIsolationUnsupportedException $exception) {
        expect($exception->result->claimed)->toBe(1)
            ->and($exception->result->dispatched)->toBe(0)
            ->and($exception->getMessage())->toContain('does not use Laravel\'s own callback storage');
    }

    expect(RelayHookedCollection::$hookCalls)->toBe(0)
        ->and($seen->events)->toBe([])
        ->and(DB::table('swarm_durable_outbox')->where('id', $rowId)->value('reserved_at'))->not->toBeNull();
});

test('the helper runs the pushed callback alone and restores the others, keys, order and identities intact', function (): void {
    $collection = new DeferredCallbackCollection;
    $a = new DeferredCallback(static fn () => null, 'x');
    $s = new DeferredCallback(static fn () => null, 'named');
    $b = new DeferredCallback(static fn () => null, 'x');
    $c = new DeferredCallback(static fn () => null, 'c');
    $d = new DeferredCallback(static fn () => null, 'd');
    $seenDuringRun = null;
    $pushed = new DeferredCallback(static function () use ($collection, $c, $d, &$seenDuringRun): void {
        $seenDuringRun = RelayDeferredRaw::of($collection);
        $collection[] = $c;
        $collection['d'] = $d;
    });
    RelayDeferredRaw::set($collection, [0 => $a, 'named' => $s, 1 => $pushed, 2 => $b]);

    expect(IsolatedDeferredCallback::run($collection, $pushed))->toBeTrue();

    $raw = RelayDeferredRaw::of($collection);

    expect($seenDuringRun)->toBe([])
        ->and(array_keys($raw))->toBe([0, 'named', 2, 3, 'd'])
        ->and($raw[0])->toBe($a)
        ->and($raw['named'])->toBe($s)
        ->and($raw[2])->toBe($b)
        ->and($raw[3])->toBe($c)
        ->and($raw['d'])->toBe($d)
        ->and($a->name)->toBe('x')
        ->and($b->name)->toBe('x');

    // A callback the collection does not hold is not run, and nothing is touched.
    $absent = new DeferredCallback(static fn () => throw new RuntimeException('must not run'));
    $before = RelayDeferredRaw::of($collection);

    expect(IsolatedDeferredCallback::run($collection, $absent))->toBeFalse()
        ->and(RelayDeferredRaw::of($collection))->toBe($before);
});

test('a callback the job registers at an existing string key replaces that entry in place', function (): void {
    $collection = new DeferredCallbackCollection;
    $s = new DeferredCallback(static fn () => null, 'named');
    $b = new DeferredCallback(static fn () => null, 'b');
    $d = new DeferredCallback(static fn () => null, 'd');
    $pushed = new DeferredCallback(static function () use ($collection, $d): void {
        $collection['named'] = $d;
    });
    RelayDeferredRaw::set($collection, ['named' => $s, 7 => $b, 8 => $pushed]);

    expect(IsolatedDeferredCallback::run($collection, $pushed))->toBeTrue();

    $raw = RelayDeferredRaw::of($collection);

    expect(array_keys($raw))->toBe(['named', 7])
        ->and($raw['named'])->toBe($d)
        ->and($raw[7])->toBe($b);
});

test('a surviving callback is kept after the parked ones even when the next int key is taken', function (): void {
    $collection = new DeferredCallbackCollection;
    $ambient = new DeferredCallback(static fn () => null, 'ambient');
    $survivor = new DeferredCallback(static fn () => null, 'survivor');
    $pushed = new DeferredCallback(static function () use ($collection, $survivor): void {
        $collection[] = $survivor;
    });
    RelayDeferredRaw::set($collection, [0 => $pushed, PHP_INT_MAX => $ambient]);

    expect(IsolatedDeferredCallback::run($collection, $pushed))->toBeTrue();

    $raw = RelayDeferredRaw::of($collection);

    expect(array_keys($raw))->toBe([PHP_INT_MAX, 0])
        ->and($raw[PHP_INT_MAX])->toBe($ambient)
        ->and($raw[0])->toBe($survivor);
});

test('the helper restores the parked callbacks when the pushed one throws', function (): void {
    $collection = new DeferredCallbackCollection;
    $a = new DeferredCallback(static fn () => null, 'a');
    $s = new DeferredCallback(static fn () => null, 's');
    $pushed = new DeferredCallback(static function () use ($collection, $s): void {
        $collection[] = $s;

        throw new RuntimeException('boom');
    });
    RelayDeferredRaw::set($collection, [0 => $a, 1 => $pushed]);

    expect(fn () => IsolatedDeferredCallback::run($collection, $pushed))->toThrow(RuntimeException::class, 'boom');

    expect(RelayDeferredRaw::of($collection))->toBe([0 => $a, 1 => $s]);
});

test('run from inside a callback Laravel is invoking leaves the enclosing iteration intact', function (): void {
    $log = new ArrayObject;
    $collection = new DeferredCallbackCollection;
    $collection[] = new DeferredCallback(static function () use ($log): void {
        $log[] = 'O1';
    }, 'o1');
    $collection[] = new DeferredCallback(static function () use ($collection, $log): void {
        $log[] = 'O2-start';
        $collection[] = $pushed = new DeferredCallback(static function () use ($collection, $log): void {
            $log[] = 'inner-job';
            $collection[] = new DeferredCallback(static function () use ($log): void {
                $log[] = 'inner-survivor';
            }, 'is');
        });
        IsolatedDeferredCallback::run($collection, $pushed);
        $log[] = 'O2-end';
    }, 'o2');
    $collection[] = new DeferredCallback(static function () use ($log): void {
        $log[] = 'O3';
    }, 'o3');

    $collection->invokeWhen(static fn (): bool => true);

    expect($log->getArrayCopy())->toBe(['O1', 'O2-start', 'inner-job', 'O2-end', 'O3', 'inner-survivor'])
        ->and(RelayDeferredRaw::of($collection))->toBe([]);
});

// ---------------------------------------------------------------------------
// Fail closed when isolation is not supported
// ---------------------------------------------------------------------------

test('without supported isolation a drain stops at the deferred row, cleans up earlier rows and keeps the rest reserved', function (): void {
    relayDeferredUnsupportedOutbox();
    $rows = relayDeferredThreeRows('swarm-deferred');
    $seen = relayDeferredWatch($rows['affected'][0], $rows['affected'][1]);

    try {
        app(DurableOutbox::class)->drain([], 100);
        $this->fail('The drain should have stopped.');
    } catch (DeferredIsolationUnsupportedException $exception) {
        expect($exception->result->claimed)->toBe(3)
            ->and($exception->result->dispatched)->toBe(1)
            ->and($exception->result->failed)->toBe(0)
            ->and($exception->getMessage())->toContain('['.$rows['affected'][1].']', Application::VERSION);
    }

    expect($seen->events)->toBe([])
        ->and(relayDeferredRowExists($rows['earlier'][1]))->toBeFalse()
        ->and(DB::table('swarm_durable_outbox')->where('id', $rows['affected'][1])->value('reserved_at'))->not->toBeNull()
        ->and(DB::table('swarm_durable_outbox')->where('id', $rows['later'][1])->value('reserved_at'))->not->toBeNull();
});

test('without supported isolation the one-shot relay exits 1 through the kernel and throws through Artisan::call, reporting the partial counts', function (string $entry): void {
    $sink = new RecordingSwarmAuditSink;
    app()->instance(SwarmAuditSink::class, $sink);
    app()->forgetInstance(SwarmAuditDispatcher::class);
    relayDeferredUnsupportedOutbox();
    $rows = relayDeferredThreeRows('swarm-deferred');

    if ($entry === 'kernel') {
        $output = new BufferedOutput;
        // Testbench's kernel rethrows from reportException; the application's kernel does not.
        $kernel = new Kernel(app(), app('events'));
        $status = $kernel->handle(new ArrayInput(['command' => 'swarm:relay', '--type' => ['step']]), $output);

        expect($status)->toBe(1)
            ->and($output->fetch())->toContain('cannot safely deliver deferred outbox entry');
    } else {
        expect(fn () => Artisan::call('swarm:relay', ['--type' => ['step']]))
            ->toThrow(DeferredIsolationUnsupportedException::class);
    }

    $events = $sink->recordsForCategory('command.relay');

    expect($events)->toHaveCount(1)
        ->and($events[0]['status'])->toBe('error')
        ->and($events[0]['exception_class'])->toBe(DeferredIsolationUnsupportedException::class)
        ->and($events[0]['dispatched_count'])->toBe(1)
        ->and(relayDeferredRowExists($rows['earlier'][1]))->toBeFalse()
        ->and(relayDeferredRowExists($rows['affected'][1]))->toBeTrue()
        ->and(relayDeferredRowExists($rows['later'][1]))->toBeTrue();
})->with(['kernel', 'artisan']);

test('without supported isolation the daemon reports one error cycle, stops with reason error and releases the lane', function (): void {
    $sink = new RecordingSwarmAuditSink;
    app()->instance(SwarmAuditSink::class, $sink);
    app()->forgetInstance(SwarmAuditDispatcher::class);
    relayDeferredUnsupportedOutbox();
    $rows = relayDeferredThreeRows('swarm-deferred');
    Sleep::fake(syncWithCarbon: true);

    try {
        expect(fn () => Artisan::call('swarm:relay', ['--daemon' => true, '--type' => ['step'], '--memory' => 0, '--max-time' => 5]))
            ->toThrow(DeferredIsolationUnsupportedException::class);
    } finally {
        Sleep::fake(false);
    }

    $cycles = $sink->recordsForCategory('command.relay');
    $lifecycle = $sink->recordsForCategory('command.relay_daemon');
    $lock = app(CacheManager::class)->store((string) config('swarm.commands.overlap.store'))->getStore()->lock(RelayLane::Durable->leaseKey(), 60);
    $leaseFree = $lock->get();

    if ($leaseFree) {
        $lock->release();
    }

    expect($cycles)->toHaveCount(1)
        ->and($cycles[0]['status'])->toBe('error')
        ->and($cycles[0]['dispatched_count'])->toBe(1)
        ->and(array_column($lifecycle, 'status'))->toBe(['started', 'stopped'])
        ->and($lifecycle[1]['reason'])->toBe('error')
        ->and($lifecycle[1]['cycles'])->toBe(1)
        ->and($leaseFree)->toBeTrue()
        ->and(relayDeferredRowExists($rows['affected'][1]))->toBeTrue();
})->skip(! extension_loaded('pcntl'), 'swarm:relay --daemon requires the pcntl extension.');

test('without supported isolation the exception names the queue connection Laravel sent the job to, read from the push', function (Closure $route, ?string $stored, string $expected): void {
    config()->set('queue.connections.relay-routed-deferred', ['driver' => 'deferred']);
    config()->set('queue.connections.relay-forwarded-deferred', ['driver' => 'deferred']);
    config()->set('queue.connections.relay-member-deferred', ['driver' => 'deferred']);
    config()->set('queue.connections.relay-chain', ['driver' => 'failover', 'connections' => ['relay-member-deferred']]);
    $route();
    relayDeferredUnsupportedOutbox();
    [$runId, $rowId] = relayDeferredStepRow($stored);

    try {
        app(DurableOutbox::class)->drain([], 100);
        $this->fail('The drain should have stopped.');
    } catch (DeferredIsolationUnsupportedException $exception) {
        expect($exception->connection)->toBe($expected)
            ->and($exception->entryId)->toBe($rowId)
            ->and($exception->getMessage())->toContain("Laravel sent this job to queue connection [{$expected}] (driver deferred); point [{$expected}] at a worker-backed driver.");
    }
})->with([
    // No stored connection: a class route on a parent of the job names the connection.
    'class route' => [static fn () => Queue::route(AdvanceDurableSwarm::class, connection: 'relay-routed-deferred'), null, 'relay-routed-deferred'],
    // No stored connection and no class route: the forward for the job's queue (the row's queue_name) names it.
    'queue forward' => [static fn () => Queue::forward('swarm-durable', connection: 'relay-forwarded-deferred'), null, 'relay-forwarded-deferred'],
    // A failover connection is named by the deferred member that took the job.
    'failover member' => [static fn () => null, 'relay-chain', 'relay-member-deferred'],
    // No stored connection and a cold default set from an int-backed enum: the queue's own name is the int 1.
    'cold int-backed default' => [static function (): void {
        config()->set('queue.connections.1', ['driver' => 'deferred']);
        app('queue')->setDefaultDriver(RelayDeferredConnectionNumber::One);
    }, null, '1'],
]);

test('after a deferred stop the relay drains the callback lane, then fails, and the stopped job cannot run from any later flush', function (): void {
    $signer = Signed::$signer;
    SerializableClosure::setSecretKey('relay-deferred-test-key');

    try {
        // Delivered inline on a sync-driver connection not named sync: Laravel's
        // JobAttempted listener flushes the defer() collection after each delivery.
        config()->set('queue.connections.relay-inline-callbacks', ['driver' => 'sync']);
        config()->set('swarm.callbacks.enabled', true);
        config()->set('swarm.callbacks.queue.connection', 'relay-inline-callbacks');
        app()->forgetInstance(CallbackDeliveryOutbox::class);

        $callbacks = app(CallbackDeliveryOutbox::class);
        $callbacks->register('relay-lanes-run', CallbackSlot::Then, static function (): void {
            cache()->forever('relay-lanes:delivered', true);
        });
        $callbacks->settle('relay-lanes-run', new SwarmTerminalContext('relay-lanes-run', CallbackSlot::Then, 'App\\Swarms\\S'));

        relayDeferredUnsupportedOutbox();
        // On the connection named deferred, so the stopped job, if it ran, would not
        // re-enter the flush that ran it (Laravel exempts that name).
        [$runId, $rowId] = relayDeferredStepRow('deferred');
        $seen = relayDeferredWatch($runId, $rowId);

        expect(fn () => Artisan::call('swarm:relay', ['--type' => ['step', 'callback']]))
            ->toThrow(DeferredIsolationUnsupportedException::class);

        expect(cache()->get('relay-lanes:delivered'))->toBeTrue()
            ->and(DB::table('swarm_callback_deliveries')->where('run_id', 'relay-lanes-run')->exists())->toBeFalse();

        // Any later flush (the end of an outer request, a successful command end).
        relayDeferredCollection()->invoke();

        expect($seen->events)->toBe([])
            ->and(relayDeferredNextStep($runId))->toBe(1)
            ->and(DB::table('swarm_durable_outbox')->where('id', $rowId)->value('reserved_at'))->not->toBeNull();
    } finally {
        Signed::$signer = $signer;
    }
});

test('a row left by a stopped drain is reclaimed and delivered by a supported relay after the reservation timeout', function (): void {
    config()->set('swarm.durable.relay.reservation_timeout_seconds', 60);
    relayDeferredUnsupportedOutbox();
    [$runId, $rowId] = relayDeferredStepRow('swarm-deferred');
    $seen = relayDeferredWatch($runId, $rowId);

    expect(fn () => app(DurableOutbox::class)->drain([], 100))->toThrow(DeferredIsolationUnsupportedException::class);

    // The failed command ends: Laravel discards the callback the push registered.
    event(new CommandFinished('swarm:relay', new ArrayInput([]), new NullOutput, 1));
    app()->forgetInstance(DurableOutbox::class);
    $this->travel(61)->seconds();

    $result = app(DurableOutbox::class)->drain([], 100);

    expect($result->reclaimed)->toBe(1)
        ->and($result->dispatched)->toBe(1)
        ->and($seen->events)->toHaveCount(1)
        ->and(relayDeferredNextStep($runId))->toBe(2)
        ->and(relayDeferredRowExists($rowId))->toBeFalse();
});

// ---------------------------------------------------------------------------
// The current application
// ---------------------------------------------------------------------------

test('a collection rebound after the outbox was built is the one the relay isolates in', function (): void {
    [$runId, $rowId] = relayDeferredStepRow('swarm-deferred');
    $outbox = app(DurableOutbox::class);
    $earlier = relayDeferredCollection();
    $earlierSentinel = defer(static fn () => null);
    $current = new DeferredCallbackCollection;
    app()->instance(DeferredCallbackCollection::class, $current);
    $sentinel = defer(static fn () => null);
    $seen = relayDeferredWatch($runId, $rowId);

    $result = $outbox->drain([], 100);

    expect($result->dispatched)->toBe(1)
        ->and($seen->events)->toHaveCount(1)
        ->and(relayDeferredRowExists($rowId))->toBeFalse()
        ->and(relayDeferredPending($earlierSentinel, $earlier))->toBeTrue()
        ->and(relayDeferredPending($sentinel, $current))->toBeTrue();
});

test('an outbox built under one application validates and delivers through the current one', function (): void {
    [$runId, $rowId] = relayDeferredStepRow('relay-b');
    $outbox = app(DurableOutbox::class);
    $a = Container::getInstance();
    $aCollection = relayDeferredCollection();
    $aSentinel = defer(static fn () => null);

    $b = clone $a;
    $b->instance('config', new Repository(array_replace_recursive(config()->all(), ['queue' => ['connections' => ['relay-b' => ['driver' => 'deferred']]]])));
    $bCollection = new DeferredCallbackCollection;
    $bSentinel = new DeferredCallback(static fn () => null, 'b-sentinel');
    $bCollection[] = $bSentinel;
    $b->instance(DeferredCallbackCollection::class, $bCollection);
    $b->forgetInstance('queue');
    $b->forgetInstance('queue.connection');
    $b->instance(DispatcherContract::class, new Dispatcher($b, static fn ($connection = null) => $b->make('queue')->connection($connection)));
    $seen = relayDeferredWatch($runId, $rowId);

    expect($a->make('config')->get('queue.connections.relay-b'))->toBeNull();

    try {
        Container::setInstance($b);
        $result = $outbox->drain([], 100);
    } finally {
        Container::setInstance($a);
    }

    expect($result->dispatched)->toBe(1)
        ->and($result->skipped)->toBe(0)
        ->and($seen->events)->toHaveCount(1)
        ->and($seen->events[0]['connection'])->toBe('relay-b')
        ->and($seen->events[0]['row'])->not->toBeNull()
        ->and(relayDeferredRowExists($rowId))->toBeFalse()
        ->and(relayDeferredPending($aSentinel, $aCollection))->toBeTrue()
        ->and(relayDeferredPending($bSentinel, $bCollection))->toBeTrue();
});
