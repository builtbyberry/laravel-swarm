<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseContextStore;
use BuiltByBerry\LaravelSwarm\Persistence\SwarmPersistenceCipher;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence\LegacyKeyContextStore;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeParallelSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * The durable writers read the context through the reads a DatabaseContextStore
 * subclass was told to override in v0.29.0 (findForUpdate(), findMetadataForUpdate()),
 * so such a subclass keeps working after #733 moved the writes to conditional updates.
 */
beforeEach(function (): void {
    config()->set('swarm.persistence.driver', 'database');
    config()->set('queue.connections.durable-test', ['driver' => 'null']);
    config()->set('swarm.durable.queue.connection', 'durable-test');
    config()->set('swarm.durable.queue.name', 'swarm-durable');

    foreach ([ContextStore::class, ArtifactRepository::class, RunHistoryStore::class, DurableRunStore::class, SwarmRunner::class, DurableSwarmManager::class] as $abstract) {
        app()->forgetInstance($abstract);
    }

    // Bound before anything resolves the manager: its collaborators capture the store.
    app()->instance(ContextStore::class, app(LegacyKeyContextStore::class));

    Artisan::call('migrate:fresh', ['--database' => 'testing']);

    FakeResearcher::fake(static fn (): string => 'researcher-out');
    FakeWriter::fake(static fn (): string => 'writer-out');
    FakeEditor::fake(static fn (): string => 'editor-out');
});

function readOverrideSeedLegacySignal(string $runId): void
{
    $metadata = json_decode((string) DB::table('swarm_contexts')->where('run_id', $runId)->value('metadata'), true);
    $metadata['legacy_signals'] = ['z' => ['payload' => ['approved_by' => 'legacy-733']]];
    DB::table('swarm_contexts')->where('run_id', $runId)->update(['metadata' => json_encode($metadata)]);
}

/**
 * @return array<string, mixed>
 */
function readOverrideStoredSignals(string $runId): array
{
    return (array) (json_decode((string) DB::table('swarm_contexts')->where('run_id', $runId)->value('metadata'), true)['durable_signals'] ?? []);
}

test('a wait closer reads the context through a subclass\'s findForUpdate() (#733)', function (): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable('read-override-closer-733')->runId;
    $manager = app(DurableSwarmManager::class);
    $manager->wait($runId, 'approval');
    readOverrideSeedLegacySignal($runId);

    expect($manager->signal($runId, 'approval', ['approved_by' => 'reviewer-733'])->accepted)->toBeTrue()
        ->and(app(ContextStore::class)->overrideReads['findForUpdate'] ?? 0)->toBeGreaterThan(0)
        ->and(readOverrideStoredSignals($runId)['z']['payload'] ?? null)->toBe(['approved_by' => 'legacy-733'])
        ->and(readOverrideStoredSignals($runId)['approval']['payload'] ?? null)->toBe(['approved_by' => 'reviewer-733']);
});

test('a step checkpoint merges what a subclass\'s findMetadataForUpdate() returns (#733)', function (): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable('read-override-step-733')->runId;
    readOverrideSeedLegacySignal($runId);

    (new AdvanceDurableSwarm($runId, 0))->handle(app(DurableSwarmManager::class));

    expect(app(DurableSwarmManager::class)->find($runId)['next_step_index'])->toBe(1)
        ->and(app(ContextStore::class)->overrideReads['findMetadataForUpdate'] ?? 0)->toBeGreaterThan(0)
        ->and(readOverrideStoredSignals($runId)['z']['payload'] ?? null)->toBe(['approved_by' => 'legacy-733']);
});

test('a fan-out reads the context\'s metadata through a subclass\'s findMetadataForUpdate() (#733)', function (): void {
    $runId = FakeParallelSwarm::make()->dispatchDurable('read-override-fan-out-733')->runId;
    readOverrideSeedLegacySignal($runId);

    (new AdvanceDurableSwarm($runId, 0))->handle(app(DurableSwarmManager::class));

    expect(app(ContextStore::class)->runStoreReads)->toContain('waitForBranches')
        ->and(readOverrideStoredSignals($runId)['z']['payload'] ?? null)->toBe(['approved_by' => 'legacy-733']);
});

test('a subclass\'s locking read that returns null for an existing row is named in the error (#733)', function (): void {
    foreach ([ContextStore::class, DurableRunStore::class, SwarmRunner::class, DurableSwarmManager::class] as $abstract) {
        app()->forgetInstance($abstract);
    }

    app()->instance(ContextStore::class, new class(DB::connection(), config(), app(SwarmPersistenceCipher::class)) extends DatabaseContextStore
    {
        public function findForUpdate(string $runId): ?array
        {
            return null;
        }
    });

    $runId = FakeSequentialSwarm::make()->dispatchDurable('read-override-null-733')->runId;

    // Opening the wait is the run's first locking read of its context.
    expect(static fn () => app(DurableSwarmManager::class)->wait($runId, 'approval'))
        ->toThrow(SwarmException::class, '::findForUpdate() returned null for it');
});

test('a subclass\'s metadata locking read that returns null for an existing row is named in the error (#733)', function (): void {
    foreach ([ContextStore::class, DurableRunStore::class, SwarmRunner::class, DurableSwarmManager::class] as $abstract) {
        app()->forgetInstance($abstract);
    }

    app()->instance(ContextStore::class, new class(DB::connection(), config(), app(SwarmPersistenceCipher::class)) extends DatabaseContextStore
    {
        public function findMetadataForUpdate(string $runId): ?array
        {
            return null;
        }
    });

    $runId = FakeParallelSwarm::make()->dispatchDurable('read-override-null-meta-733')->runId;

    // The fan-out's context write is the first metadata read of the run.
    expect(static fn () => (new AdvanceDurableSwarm($runId, 0))->handle(app(DurableSwarmManager::class)))
        ->toThrow(SwarmException::class, '::findMetadataForUpdate() returned null for it');
});
