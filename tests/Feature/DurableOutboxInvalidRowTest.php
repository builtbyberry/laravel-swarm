<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Audit\SwarmAuditDispatcher;
use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableOutbox;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Contracts\SwarmAuditSink;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Persistence\Exceptions\InvalidOutboxEntryException;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\QueuedHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\RecordingSwarmAuditSink;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Illuminate\Bus\Dispatcher;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Bus\Dispatcher as DispatcherContract;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Queue;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;

/**
 * #741: the relay deletes an outbox row only when the row itself is invalid. An
 * UnexpectedValueException from the job, a queue listener, a payload hook or the
 * queue driver leaves the row to be reclaimed. Real bus and queue manager; agents faked.
 */

/** Throws UnexpectedValueException a set number of times. */
final class InvalidRowBomb
{
    public int $left = 0;

    public int $thrown = 0;

    public function go(): void
    {
        if ($this->left > 0) {
            $this->left--;
            $this->thrown++;

            throw new UnexpectedValueException('not the row\'s fault');
        }
    }
}

/** A queue whose push runs the bomb, then accepts the job without running it. */
final class InvalidRowDriverQueue extends SyncQueue
{
    public function __construct(private readonly InvalidRowBomb $bomb)
    {
        parent::__construct();
    }

    public function push($job, $data = '', $queue = null)
    {
        $this->bomb->go();

        return 1;
    }
}

beforeEach(function (): void {
    config()->set('swarm.persistence.driver', 'database');
    config()->set('queue.connections.durable-test', ['driver' => 'null']);
    config()->set('swarm.durable.queue.connection', 'durable-test');
    config()->set('swarm.durable.relay.reservation_timeout_seconds', 60);

    foreach ([ContextStore::class, ArtifactRepository::class, RunHistoryStore::class, DurableRunStore::class, SwarmRunner::class, DurableSwarmManager::class, DurableOutbox::class] as $abstract) {
        app()->forgetInstance($abstract);
    }

    // The bus a Laravel application has: it queues through the queue manager.
    app()->instance(DispatcherContract::class, new Dispatcher(app(), static fn ($connection = null) => app('queue')->connection($connection)));

    Artisan::call('migrate:fresh', ['--database' => 'testing']);
    Exceptions::fake();

    FakeResearcher::fake(['research']);
    FakeWriter::fake(['draft']);
    FakeEditor::fake(['edited']);
});

afterEach(function (): void {
    Queue::createPayloadUsing(null);
});

/**
 * A run whose second step waits in the outbox, on the given connection.
 *
 * @return array{string, int}
 */
function invalidRowValidStep(string $connection = 'sync'): array
{
    $runId = FakeSequentialSwarm::make()->dispatchDurable('task')->runId;
    (new AdvanceDurableSwarm($runId, 0))->handle(app(DurableSwarmManager::class));

    $id = (int) DB::table('swarm_durable_outbox')->where('run_id', $runId)->sole()->id;
    DB::table('swarm_durable_outbox')->where('id', $id)->update(['queue_connection' => $connection]);

    return [$runId, $id];
}

/** Make the named part of a delivery run the bomb. */
function invalidRowArm(string $point, InvalidRowBomb $bomb, int $rowId): void
{
    if ($point === 'the queue driver') {
        config()->set('queue.connections.invalid-row-driver', ['driver' => 'invalid-row-driver']);
        app('queue')->extend('invalid-row-driver', static fn () => new class($bomb) implements ConnectorInterface
        {
            public function __construct(private readonly InvalidRowBomb $bomb) {}

            public function connect(array $config)
            {
                return new InvalidRowDriverQueue($this->bomb);
            }
        });
        DB::table('swarm_durable_outbox')->where('id', $rowId)->update(['queue_connection' => 'invalid-row-driver']);
    }

    if ($point === 'a queued resume job before its lease') {
        $coordinator = app(QueuedHierarchicalCoordinator::class);
        app()->bind(QueuedHierarchicalCoordinator::class, static function () use ($bomb, $coordinator) {
            $bomb->go();

            return $coordinator;
        });
        DB::table('swarm_durable_outbox')->where('id', $rowId)->update(['dispatch_type' => 'queued_resume', 'payload' => '[]']);
    }

    match ($point) {
        'a JobProcessing listener' => Event::listen(JobProcessing::class, static fn () => $bomb->go()),
        'a JobProcessed listener' => Event::listen(JobProcessed::class, static fn () => $bomb->go()),
        'a payload hook' => Queue::createPayloadUsing(static function () use ($bomb): array {
            $bomb->go();

            return [];
        }),
        default => null,
    };
}

test('a valid row is kept and reclaimed when something other than the row throws UnexpectedValueException', function (string $point): void {
    [, $id] = invalidRowValidStep();
    $bomb = new InvalidRowBomb;
    invalidRowArm($point, $bomb, $id);
    $bomb->left = 1;

    $first = app(DurableOutbox::class)->drain([], 1);

    expect($bomb->thrown)->toBe(1)
        ->and([$first->dispatched, $first->skipped, $first->failed])->toBe([0, 0, 1])
        ->and($reservedAt = DB::table('swarm_durable_outbox')->where('id', $id)->sole()->reserved_at)->not->toBeNull();

    Exceptions::assertReported(fn (UnexpectedValueException $e): bool => $e->getMessage() === 'not the row\'s fault');

    // Not delivered again before the reservation timeout. A JobProcessed throw comes after
    // the step committed, so the drain may claim the next step's own row instead.
    $this->travel(5)->seconds();
    app(DurableOutbox::class)->drain([], 1);
    expect(DB::table('swarm_durable_outbox')->where('id', $id)->sole()->reserved_at)->toBe($reservedAt);

    $this->travel(61)->seconds();
    $again = app(DurableOutbox::class)->drain([], 1);

    expect([$again->dispatched, $again->skipped, $again->failed, $again->reclaimed])->toBe([1, 0, 0, 1])
        ->and(DB::table('swarm_durable_outbox')->where('id', $id)->exists())->toBeFalse();
})->with([
    'a JobProcessing listener',
    'a JobProcessed listener',
    'a payload hook',
    'the queue driver',
    'a queued resume job before its lease',
]);

test('a step job that always throws UnexpectedValueException runs once, fails its run and leaves no row', function (): void {
    [$runId, $id] = invalidRowValidStep();
    $bomb = new InvalidRowBomb;
    $bomb->left = 99;
    FakeWriter::fake(static function () use ($bomb): string {
        $bomb->go();

        return 'draft';
    });

    $first = app(DurableOutbox::class)->drain([], 1);

    expect([$first->dispatched, $first->skipped, $first->failed])->toBe([0, 0, 1])
        ->and(DB::table('swarm_durable_runs')->where('run_id', $runId)->value('status'))->toBe('failed')
        ->and(DB::table('swarm_durable_outbox')->where('id', $id)->exists())->toBeTrue();

    foreach ([1, 2, 3] as $cycle) {
        $this->travel(61)->seconds();
        app(DurableOutbox::class)->drain([], 1);
    }

    expect($bomb->thrown)->toBe(1)
        ->and(DB::table('swarm_durable_outbox')->where('id', $id)->exists())->toBeFalse();
});

test('something that always throws UnexpectedValueException is retried once per reservation timeout', function (string $point): void {
    [, $id] = invalidRowValidStep();
    $bomb = new InvalidRowBomb;
    invalidRowArm($point, $bomb, $id);
    $bomb->left = 99;

    app(DurableOutbox::class)->drain([], 1);
    app(DurableOutbox::class)->drain([], 1);
    expect($bomb->thrown)->toBe(1);

    $this->travel(61)->seconds();
    app(DurableOutbox::class)->drain([], 1);
    app(DurableOutbox::class)->drain([], 1);
    expect($bomb->thrown)->toBe(2)
        ->and(DB::table('swarm_durable_outbox')->where('id', $id)->exists())->toBeTrue();
})->with(['a JobProcessing listener', 'a queued resume job before its lease']);

test('an invalid row is still reported, skipped and deleted', function (array $columns, string $message): void {
    [, $id] = invalidRowValidStep();
    DB::table('swarm_durable_outbox')->where('id', $id)->update($columns);

    $result = app(DurableOutbox::class)->drain([], 1);

    expect([$result->dispatched, $result->skipped, $result->failed])->toBe([0, 1, 0])
        ->and(DB::table('swarm_durable_outbox')->where('id', $id)->exists())->toBeFalse();

    Exceptions::assertReported(fn (InvalidOutboxEntryException $e): bool => str_contains($e->getMessage(), $message));
})->with([
    'audit row' => [['dispatch_type' => 'audit'], 'was routed to the durable outbox'],
    'unknown dispatch_type' => [['dispatch_type' => 'nope'], 'Unknown outbox dispatch_type [nope]'],
    'malformed JSON' => [['payload' => '{"step_index":'], 'Invalid JSON payload'],
    'JSON that is not an array' => [['payload' => 'null'], 'Invalid JSON payload'],
    'unknown queue_connection' => [['queue_connection' => 'gone'], 'Unknown queue_connection [gone]'],
    'missing step_index' => [['payload' => '{}'], 'Missing required payload field [step_index]'],
    'non-integer step_index' => [['payload' => '{"step_index":"1"}'], 'Invalid payload field [step_index]'],
    'missing branch_id' => [['dispatch_type' => 'branch', 'payload' => '{}'], 'Missing required payload field [branch_id]'],
    'non-string branch_id' => [['dispatch_type' => 'branch', 'payload' => '{"branch_id":7}'], 'Invalid payload field [branch_id]'],
]);

test('a config read that throws while the row is validated keeps the row', function (): void {
    [, $id] = invalidRowValidStep('unread');
    app()->instance('config', new class(config()->all()) extends Repository
    {
        public function get($key, $default = null)
        {
            if ($key === 'queue.connections.unread') {
                throw new UnexpectedValueException('config cannot be read');
            }

            return parent::get($key, $default);
        }
    });

    $result = app(DurableOutbox::class)->drain([], 1);

    expect([$result->dispatched, $result->skipped, $result->failed])->toBe([0, 0, 1])
        ->and(DB::table('swarm_durable_outbox')->where('id', $id)->exists())->toBeTrue();
});

test('swarm:relay exits 1 and keeps the row when a queue listener throws UnexpectedValueException', function (): void {
    [, $id] = invalidRowValidStep();
    $bomb = new InvalidRowBomb;
    invalidRowArm('a JobProcessing listener', $bomb, $id);
    $bomb->left = 1;
    $sink = new RecordingSwarmAuditSink;
    app()->instance(SwarmAuditSink::class, $sink);
    app()->forgetInstance(SwarmAuditDispatcher::class);

    expect(Artisan::call('swarm:relay'))->toBe(1)
        ->and(Artisan::output())->toContain('transient error')
        ->and($sink->recordsForCategory('command.relay')[0]['status'])->toBe('transient_failure')
        ->and(DB::table('swarm_durable_outbox')->where('id', $id)->exists())->toBeTrue();
});
