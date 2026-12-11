<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableOutbox;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableBranch;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableSignalHandler;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\OpenWaitCount\StaleScanDurableRunStore;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeParallelSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * #656: each durable run counts its open waits under its own row lock, and the close of
 * its last wait releases it even when the closer's scan still shows an already-closed
 * wait open.
 *
 * SQLite cannot hold an older snapshot across another writer's commit. These tests stand
 * that stale scan in through StaleScanDurableRunStore, which hands the summary scan a
 * row that has already closed; the count and the decision are the store's own. The real
 * MySQL REPEATABLE READ schedules are in tests/ProcessConcurrency/DurableJoinOpenWaitTest.php.
 */
beforeEach(function (): void {
    config()->set('swarm.persistence.driver', 'database');
    config()->set('queue.connections.durable-test', ['driver' => 'null']);
    config()->set('swarm.durable.queue.connection', 'durable-test');
    config()->set('swarm.durable.queue.name', 'swarm-durable');

    foreach ([ContextStore::class, ArtifactRepository::class, RunHistoryStore::class, DurableRunStore::class, SwarmRunner::class, DurableSwarmManager::class] as $abstract) {
        app()->forgetInstance($abstract);
    }

    Artisan::call('migrate:fresh', ['--database' => 'testing']);
    app()->instance(DurableRunStore::class, app(StaleScanDurableRunStore::class));
});

function openWaitCountStore(): StaleScanDurableRunStore
{
    $store = app(DurableRunStore::class);
    assert($store instanceof StaleScanDurableRunStore);

    return $store;
}

/**
 * @param  array<int, string>  $waits
 */
function openWaitCountRun(array $waits, ?int $timeoutSeconds = null): string
{
    $runId = FakeSequentialSwarm::make()->dispatchDurable('open-wait-count-task')->runId;

    foreach ($waits as $wait) {
        app(DurableSwarmManager::class)->wait($runId, $wait, timeoutSeconds: $timeoutSeconds);
    }

    return $runId;
}

function openWaitCount(string $runId): ?int
{
    $count = DB::table('swarm_durable_runs')->where('run_id', $runId)->value('open_wait_count');

    return $count === null ? null : (int) $count;
}

function openWaitCountReal(string $runId): int
{
    return DB::table('swarm_durable_waits')->where('run_id', $runId)->where('status', 'waiting')->count();
}

function openWaitCountStatus(string $runId): string
{
    return (string) DB::table('swarm_durable_runs')->where('run_id', $runId)->value('status');
}

/**
 * @return array<int, int>
 */
function openWaitCountIntents(string $runId): array
{
    return DB::table('swarm_durable_outbox')->where('run_id', $runId)->where('dispatch_type', 'step')->orderBy('id')->pluck('payload')
        ->map(fn (string $payload): int => (int) json_decode($payload, true)['step_index'])->all();
}

/**
 * The scan stands in for an older snapshot: it shows $name's row as it was while open.
 */
function openWaitCountStaleScan(string $runId, string $name): void
{
    $row = DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', $name)->first();
    $stale = (object) array_merge((array) $row, ['status' => 'waiting', 'signal_id' => null, 'outcome' => null, 'finished_at' => null]);
    openWaitCountStore()->staleScan = fn (string $id): ?object => $id === $runId ? $stale : null;
}

test('a run starts with no open waits and every wait the store creates is counted', function (): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable('open-wait-count-task')->runId;

    expect(openWaitCount($runId))->toBe(0);

    app(DurableSwarmManager::class)->wait($runId, 'first');
    app(DurableSwarmManager::class)->wait($runId, 'second');

    expect(openWaitCount($runId))->toBe(2)->and(openWaitCountReal($runId))->toBe(2);
});

test('a rolled-back wait creation leaves the count as it was', function (): void {
    $runId = openWaitCountRun(['first']);

    try {
        DB::transaction(function () use ($runId): void {
            openWaitCountStore()->createWait($runId, 'rolled-back');

            throw new RuntimeException('application rolls back');
        });
    } catch (RuntimeException) {
    }

    expect(openWaitCount($runId))->toBe(1)->and(openWaitCountReal($runId))->toBe(1);
});

test('each close path subtracts the wait it closed while another stays open', function (string $closer): void {
    $runId = openWaitCountRun(['closing', 'open'], timeoutSeconds: 60);
    $store = openWaitCountStore();

    match ($closer) {
        'signal' => app(DurableSwarmManager::class)->signal($runId, 'closing', ['ok' => true]),
        'recorded signal' => $store->releaseWaitWithSignal($runId, 'closing', (int) $store->recordSignal($runId, 'closing', ['ok' => true])['id']),
        'child outcome' => $store->releaseWaitWithOutcome($runId, 'closing', 'child_completed', ['status' => 'child_completed']),
        'timeout' => (function () use ($runId, $store): void {
            DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'closing')->update(['timeout_at' => Carbon::now('UTC')->subMinute()]);
            $store->releaseTimedOutWait($runId, 'closing');
        })(),
    };

    expect(openWaitCount($runId))->toBe(1)
        ->and(openWaitCountReal($runId))->toBe(1)
        ->and(openWaitCountStatus($runId))->toBe('waiting');
})->with(['signal', 'recorded signal', 'child outcome', 'timeout']);

test('each child outcome status leaves the count by the waits it closed', function (string $status): void {
    $runId = openWaitCountRun(['child', 'open']);

    expect(openWaitCountStore()->releaseWaitWithOutcome($runId, 'child', $status, ['status' => $status]))->toBeTrue()
        ->and(openWaitCount($runId))->toBe(1)
        ->and(openWaitCountReal($runId))->toBe(1);
})->with(['child_completed', 'child_failed', 'child_cancelled']);

test('an outcome that is not a child outcome stops counting the run and keeps today\'s decision', function (): void {
    // `waiting` leaves the wait open: the run is not released past it.
    $runId = openWaitCountRun(['only']);

    expect(openWaitCountStore()->releaseWaitWithOutcome($runId, 'only', 'waiting', ['status' => 'waiting']))->toBeTrue()
        ->and(openWaitCount($runId))->toBeNull()
        ->and(openWaitCountReal($runId))->toBe(1)
        ->and(openWaitCountStatus($runId))->toBe('waiting')
        ->and(openWaitCountIntents($runId))->toBe([]);
});

test('closing several open waits of one name closes all of them and moves the run like any close (#664)', function (string $closer, array $waits, int $count, string $status): void {
    $runId = openWaitCountRun($waits, timeoutSeconds: 60);
    $store = openWaitCountStore();
    $before = openWaitCountIntents($runId);

    $result = match ($closer) {
        'recorded signal' => $store->releaseWaitWithSignal($runId, 'twin', (int) $store->recordSignal($runId, 'twin', ['ok' => true])['id']),
        'child outcome' => $store->releaseWaitWithOutcome($runId, 'twin', 'child_completed', ['status' => 'child_completed']),
        'timeout' => (function () use ($runId, $store): bool {
            DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'twin')->update(['timeout_at' => Carbon::now('UTC')->subMinute()]);

            return $store->releaseTimedOutWait($runId, 'twin');
        })(),
    };

    // The store moves the run; queueing the step is its publisher's job, so a direct
    // close queues nothing (as the single-wait close below).
    expect($result)->toBeTrue()
        ->and(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'twin')->where('status', 'waiting')->count())->toBe(0)
        ->and(openWaitCountReal($runId))->toBe($count)
        ->and(openWaitCount($runId))->toBe($count)
        ->and(openWaitCountStatus($runId))->toBe($status)
        ->and(openWaitCountIntents($runId))->toBe($before);
})->with(['recorded signal', 'child outcome', 'timeout'])->with([
    'the last waits' => [['twin', 'twin'], 0, 'pending'],
    'with another wait open' => [['twin', 'twin', 'other'], 1, 'waiting'],
]);

test('a timeout closes only the expired waits of the name and reports the close (#664)', function (): void {
    $runId = openWaitCountRun(['timer', 'timer', 'timer'], timeoutSeconds: 60);
    $ids = DB::table('swarm_durable_waits')->where('run_id', $runId)->orderBy('id')->pluck('id')->all();
    DB::table('swarm_durable_waits')->whereIn('id', [$ids[0], $ids[1]])->update(['timeout_at' => Carbon::now('UTC')->subMinute()]);

    expect(openWaitCountStore()->releaseTimedOutWait($runId, 'timer'))->toBeTrue()
        ->and(DB::table('swarm_durable_waits')->where('id', $ids[2])->value('status'))->toBe('waiting')
        ->and(openWaitCountReal($runId))->toBe(1)
        ->and(openWaitCount($runId))->toBe(1)
        ->and(openWaitCountStatus($runId))->toBe('waiting');
});

test('a signal that is not accepted leaves the count as it was', function (string $case): void {
    $runId = openWaitCountRun($case === 'same name twice' ? ['twin', 'twin'] : ['approval', 'other']);
    $manager = app(DurableSwarmManager::class);

    match ($case) {
        'duplicate key' => (function () use ($manager, $runId): void {
            $manager->signal($runId, 'approval', ['ok' => true], 'key-1');
            $manager->signal($runId, 'approval', ['ok' => true], 'key-1');
        })(),
        'no such wait' => $manager->signal($runId, 'missing', ['ok' => true]),
        'same name twice' => $manager->signal($runId, 'twin', ['ok' => true]),
    };

    expect(openWaitCount($runId))->toBe(openWaitCountReal($runId));
})->with(['duplicate key', 'no such wait', 'same name twice']);

test('the last close releases the run and queues its step once while the scan still shows a closed wait open', function (bool $unstamped): void {
    $runId = openWaitCountRun(['first', 'second']);
    $manager = app(DurableSwarmManager::class);

    if ($unstamped) {
        // A wait from before the creation stamp, as a migrated database has it.
        DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'first')->update(['creation_generation' => null]);
    }

    $manager->signal($runId, 'first', ['from' => 'first']);
    $next = (int) DB::table('swarm_durable_runs')->where('run_id', $runId)->value('next_step_index');
    $before = openWaitCountIntents($runId);
    openWaitCountStaleScan($runId, 'first');

    expect($manager->signal($runId, 'second', ['from' => 'second'])->accepted)->toBeTrue();

    expect(openWaitCountStatus($runId))->toBe('pending')
        ->and(openWaitCount($runId))->toBe(0)
        ->and(openWaitCountReal($runId))->toBe(0)
        ->and(array_slice(openWaitCountIntents($runId), count($before)))->toBe([$next]);
})->with(['stamped' => false, 'unstamped' => true]);

test('a paused run whose last wait closes behind a stale scan stays paused with its wait summary cleared', function (): void {
    $runId = openWaitCountRun(['first', 'second']);
    $manager = app(DurableSwarmManager::class);
    $manager->signal($runId, 'first');
    $manager->pause($runId);
    $before = openWaitCountIntents($runId);
    openWaitCountStaleScan($runId, 'first');

    $manager->signal($runId, 'second');

    $run = DB::table('swarm_durable_runs')->where('run_id', $runId)->first();
    expect($run->status)->toBe('paused')
        ->and($run->wait_reason)->toBeNull()
        ->and($run->waiting_since)->toBeNull()
        ->and((int) $run->open_wait_count)->toBe(0)
        ->and(openWaitCountIntents($runId))->toBe($before);
});

test('a wait created after an earlier close keeps the run waiting behind a stale scan until it closes', function (): void {
    $runId = openWaitCountRun(['first', 'second']);
    $manager = app(DurableSwarmManager::class);
    $manager->signal($runId, 'first');
    $manager->wait($runId, 'third');
    $before = openWaitCountIntents($runId);
    openWaitCountStaleScan($runId, 'first');

    $manager->signal($runId, 'second');

    expect(openWaitCountStatus($runId))->toBe('waiting')
        ->and(openWaitCount($runId))->toBe(1)
        ->and(openWaitCountIntents($runId))->toBe($before);

    openWaitCountStore()->staleScan = null;
    $next = (int) DB::table('swarm_durable_runs')->where('run_id', $runId)->value('next_step_index');
    $manager->signal($runId, 'third');

    expect(openWaitCountStatus($runId))->toBe('pending')
        ->and(array_slice(openWaitCountIntents($runId), count($before)))->toBe([$next]);
});

test('a run that is not counted keeps deciding from its scan', function (): void {
    // NULL is "not counted": a stale scan keeps it waiting, exactly as before the count.
    $runId = openWaitCountRun(['first', 'second']);
    $manager = app(DurableSwarmManager::class);
    $manager->signal($runId, 'first');
    DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['open_wait_count' => null]);
    $before = openWaitCountIntents($runId);
    openWaitCountStaleScan($runId, 'first');

    $manager->signal($runId, 'second');

    expect(openWaitCountStatus($runId))->toBe('waiting')
        ->and(openWaitCount($runId))->toBeNull()
        ->and(openWaitCountIntents($runId))->toBe($before);
});

test('a count that would go below zero is no longer trusted', function (): void {
    $runId = openWaitCountRun(['only']);
    DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['open_wait_count' => 0]);

    app(DurableSwarmManager::class)->signal($runId, 'only');

    expect(DB::table('swarm_durable_runs')->where('run_id', $runId)->whereNull('open_wait_count')->exists())->toBeTrue()
        ->and(openWaitCountStatus($runId))->toBe('pending');
});

test('a hidden creation is still refused on a counted run whose scan is empty', function (): void {
    // #635's fence is unchanged: the count is not consulted when the scan finds nothing.
    $runId = openWaitCountRun(['approval']);
    // The hidden creation is counted, as the new version counts it.
    DB::table('swarm_durable_runs')->where('run_id', $runId)->update([
        'wait_generation' => DB::raw('wait_generation + 1'),
        'open_wait_count' => DB::raw('open_wait_count + 1'),
    ]);

    expect(fn () => openWaitCountStore()->releaseWaitWithOutcome($runId, 'approval', 'child_completed', ['status' => 'child_completed']))
        ->toThrow(SwarmException::class);

    expect(openWaitCount($runId))->toBe(2)
        ->and(openWaitCountReal($runId))->toBe(1)
        ->and(openWaitCountStatus($runId))->toBe('waiting');
});

test('the store is not ready without the run open_wait_count column', function (): void {
    Schema::table('swarm_durable_runs', function ($table): void {
        $table->dropColumn('open_wait_count');
    });

    expect(fn () => openWaitCountStore()->assertReady())
        ->toThrow(SwarmException::class, 'Run php artisan migrate before starting workers.');
});

test('the migration counts the open waits of existing runs, and a retry recounts them', function (): void {
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_11_27_000001_add_open_wait_count_to_swarm_durable_runs.php';
    $none = FakeSequentialSwarm::make()->dispatchDurable('none')->runId;
    $one = openWaitCountRun(['a']);
    $several = openWaitCountRun(['a', 'b', 'c']);
    $closed = openWaitCountRun(['a', 'b']);
    app(DurableSwarmManager::class)->signal($closed, 'a');
    DB::table('swarm_durable_waits')->where('run_id', $several)->where('name', 'b')->update(['creation_generation' => null]);

    try {
        $migration->down();
        expect(Schema::hasColumn('swarm_durable_runs', 'open_wait_count'))->toBeFalse();

        $migration->up();
        expect([openWaitCount($none), openWaitCount($one), openWaitCount($several), openWaitCount($closed)])->toBe([0, 1, 3, 1]);

        // The column already exists (a retry after a failed backfill): the counts are redone.
        DB::table('swarm_durable_runs')->update(['open_wait_count' => null]);
        DB::table('swarm_durable_runs')->where('run_id', $several)->update(['open_wait_count' => 7]);
        $migration->up();
        expect([openWaitCount($none), openWaitCount($one), openWaitCount($several), openWaitCount($closed)])->toBe([0, 1, 3, 1]);
    } finally {
        if (! Schema::hasColumn('swarm_durable_runs', 'open_wait_count')) {
            $migration->up();
        }
    }
});

/*
 * Characterization of release finding CHECKPOINT-PAST-OPEN-WAIT, fixed by #658
 * (checkpoint-respects-open-wait), not by #656: a step checkpoint can move a run to
 * pending past one of its open waits. These record what the store does today so #658's
 * change is visible; they are not this part's guarantee.
 */
test('characterization (#658): a signal for a wait a checkpoint moved past is recorded, not accepted', function (): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable('checkpoint-past-wait-task')->runId;
    $store = openWaitCountStore();
    $token = (string) $store->acquireLease($runId, 0, 300);
    $store->createWait($runId, 'gate');
    DB::transaction(function () use ($store, $runId, $token): void {
        $store->releaseForNextStep($runId, $token, 1);
        app(DurableOutbox::class)->enqueueStep($runId, 1, null, null);
    });
    $before = openWaitCountIntents($runId);

    $result = app(DurableSwarmManager::class)->signal($runId, 'gate', ['ok' => true]);

    expect($result->accepted)->toBeFalse()
        ->and(DB::table('swarm_durable_signals')->where('run_id', $runId)->count())->toBe(1)
        ->and(DB::table('swarm_durable_waits')->where('run_id', $runId)->value('status'))->toBe('waiting')
        ->and(openWaitCountIntents($runId))->toBe($before);
});

test('characterization (#658): a checkpoint landing between the signal\'s status read and its acceptance queues its step a second time', function (): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable('checkpoint-past-wait-task')->runId;
    $store = openWaitCountStore();
    $token = (string) $store->acquireLease($runId, 0, 300);
    $store->createWait($runId, 'gate');
    // The row the signal handler read before the checkpoint committed.
    $read = $store->find($runId);
    expect($read['status'])->toBe('waiting');
    DB::transaction(function () use ($store, $runId, $token): void {
        $store->releaseForNextStep($runId, $token, 1);
        app(DurableOutbox::class)->enqueueStep($runId, 1, null, null);
    });
    $before = count(openWaitCountIntents($runId));

    $handler = app(DurableSignalHandler::class);
    (new ReflectionMethod($handler, 'acceptAtomically'))->invoke($handler, $store, $read, $runId, 'gate', ['ok' => true], null);

    expect(DB::table('swarm_durable_signals')->where('run_id', $runId)->value('status'))->toBe('consumed')
        ->and(DB::table('swarm_durable_waits')->where('run_id', $runId)->value('status'))->toBe('signalled')
        ->and(array_slice(openWaitCountIntents($runId), $before - 1))->toBe([1, 1]);
});

test('a wait created on a run that is not counted leaves it not counted', function (): void {
    $runId = openWaitCountRun(['first']);
    DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['open_wait_count' => null]);

    app(DurableSwarmManager::class)->wait($runId, 'second');

    expect(openWaitCount($runId))->toBeNull();
});

test('a duplicate key refused inside the acceptance savepoint leaves the reopened wait and its count', function (): void {
    $runId = openWaitCountRun(['approval', 'other']);
    $manager = app(DurableSwarmManager::class);
    $manager->signal($runId, 'approval', ['ok' => true], 'key-1');
    $manager->wait($runId, 'approval');

    // The store's acceptance closes the reopened wait and subtracts it, then finds the
    // key already recorded: the savepoint undoes both, and the outer transaction commits.
    $result = DB::transaction(fn () => openWaitCountStore()->acceptSignal($runId, 'approval', ['ok' => true], 'key-1'));

    expect($result['duplicate'] ?? null)->toBeTrue()
        ->and(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'approval')->orderByDesc('id')->value('status'))->toBe('waiting')
        ->and(openWaitCount($runId))->toBe(2)
        ->and(openWaitCountReal($runId))->toBe(2);
});

test('the last close through each closer releases the run behind a stale scan', function (string $closer): void {
    $runId = openWaitCountRun(['first', 'last'], timeoutSeconds: 60);
    $store = openWaitCountStore();
    app(DurableSwarmManager::class)->signal($runId, 'first');
    $before = openWaitCountIntents($runId);
    openWaitCountStaleScan($runId, 'first');

    $closed = match ($closer) {
        'recorded signal' => $store->releaseWaitWithSignal($runId, 'last', (int) $store->recordSignal($runId, 'last', ['ok' => true])['id']),
        'child outcome' => $store->releaseWaitWithOutcome($runId, 'last', 'child_completed', ['status' => 'child_completed']),
        'timeout' => (function () use ($runId, $store): bool {
            DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'last')->update(['timeout_at' => Carbon::now('UTC')->subMinute()]);

            return $store->releaseTimedOutWait($runId, 'last');
        })(),
    };

    // The store moves the run; these closers' callers queue the step on `pending`.
    expect($closed)->toBeTrue()
        ->and(openWaitCountStatus($runId))->toBe('pending')
        ->and(openWaitCount($runId))->toBe(0)
        ->and(openWaitCountIntents($runId))->toBe($before);
})->with(['recorded signal', 'child outcome', 'timeout']);

test('a run at a branch boundary whose last wait closes behind a stale scan stays waiting for its join', function (): void {
    FakeResearcher::fake(['research-out']);
    FakeWriter::fake(['writer-out']);
    FakeEditor::fake(['editor-out']);
    $runId = FakeParallelSwarm::make()->dispatchDurable('boundary-count-task')->runId;
    $manager = app(DurableSwarmManager::class);
    (new AdvanceDurableSwarm($runId, 0))->handle($manager);
    $manager->wait($runId, 'first');
    $manager->wait($runId, 'second');
    $manager->signal($runId, 'first');
    $before = openWaitCountIntents($runId);
    openWaitCountStaleScan($runId, 'first');

    $manager->signal($runId, 'second');

    // The count-zero branch cleared the wait summary; the stale-scan branch would have
    // described the stale wait instead.
    expect(openWaitCountStatus($runId))->toBe('waiting')
        ->and(openWaitCount($runId))->toBe(0)
        ->and(DB::table('swarm_durable_runs')->where('run_id', $runId)->value('waiting_since'))->toBeNull()
        ->and(openWaitCountIntents($runId))->toBe($before);

    openWaitCountStore()->staleScan = null;
    foreach (openWaitCountStore()->branchesFor($runId, 'parallel') as $branch) {
        (new AdvanceDurableBranch($runId, $branch['branch_id']))->handle($manager);
    }

    expect(openWaitCountStatus($runId))->toBe('pending')
        ->and(count(openWaitCountIntents($runId)))->toBe(count($before) + 1);
});

test('the migration reads the configured runs table', function (): void {
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_11_27_000001_add_open_wait_count_to_swarm_durable_runs.php';
    $runId = openWaitCountRun(['a', 'b']);
    $migration->down();
    Schema::rename('swarm_durable_runs', 'custom_durable_runs');
    config()->set('swarm.tables.durable', 'custom_durable_runs');

    try {
        $migration->up();

        expect(Schema::hasColumn('custom_durable_runs', 'open_wait_count'))->toBeTrue()
            ->and((int) DB::table('custom_durable_runs')->where('run_id', $runId)->value('open_wait_count'))->toBe(2);
    } finally {
        config()->set('swarm.tables.durable', 'swarm_durable_runs');
        Schema::rename('custom_durable_runs', 'swarm_durable_runs');
    }
});

test('the migration leaves finished runs not counted', function (): void {
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_11_27_000001_add_open_wait_count_to_swarm_durable_runs.php';
    $runId = openWaitCountRun(['a']);
    DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['finished_at' => Carbon::now('UTC')]);

    $migration->down();
    $migration->up();

    expect(openWaitCount($runId))->toBeNull();
});
