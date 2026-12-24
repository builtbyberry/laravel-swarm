<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Audit\Actor;
use BuiltByBerry\LaravelSwarm\Audit\CaptureDecision;
use BuiltByBerry\LaravelSwarm\Contracts\CapturePolicy;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmChildFailed;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Exceptions\UnrecoverableChildIntentException;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseContextStore;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Persistence\SwarmPersistenceCipher;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableChildSwarmCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Support\SwarmCapture;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Illuminate\Database\QueryException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Psr\Log\LoggerInterface;

/**
 * What swarm:recover may start a child with when its parent committed the intent and died
 * before starting it (#455): the input the parent gave it, or nothing at all.
 */
beforeEach(function (): void {
    config()->set('swarm.persistence.driver', 'database');
    config()->set('swarm.durable.queue.connection', 'durable-test');
    Queue::fake();
    $this->artisan('migrate:fresh', ['--database' => 'testing'])->run();
    childInputFreshServices();
});

/** Every service that caches the key, the decrypt policy or the capture policy. */
function childInputFreshServices(): void
{
    foreach ([
        SwarmPersistenceCipher::class, SwarmCapture::class, ContextStore::class, RunHistoryStore::class, DurableRunStore::class,
        DatabaseContextStore::class, DatabaseRunHistoryStore::class, DatabaseDurableRunStore::class,
        SwarmRunner::class, DurableSwarmManager::class,
    ] as $abstract) {
        app()->forgetInstance($abstract);
    }
}

function childInputUseKey(string $key): void
{
    app()->instance('encrypter', new Encrypter($key, 'AES-256-CBC'));
    childInputFreshServices();
}

function childInputContext(string $id, string $input = 'operational-secret'): RunContext
{
    $context = new RunContext($id, $input, ['input' => $input, 'ratio' => 1.0, 'nested' => ['note' => 'data-secret']], ['ticket' => 'T-1']);

    return $context->withLabels(['tier' => 'gold']);
}

/** Commit a child's intent, then die before starting it. */
function childInputStrand(RunContext $child, ?string $parentRunId = null): string
{
    $parentRunId ??= FakeSequentialSwarm::make()->dispatchDurable('parent')->runId;
    $manager = app(DurableSwarmManager::class);
    $manager->afterChildIntentForTesting(fn () => throw new RuntimeException('worker died'));

    try {
        $manager->dispatchChildSwarm($parentRunId, FakeSequentialSwarm::class, $child);
        test()->fail('The child was started.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('worker died');
    } finally {
        $manager->afterChildIntentForTesting(null);
    }

    return $parentRunId;
}

function childInputRow(string $childRunId): object
{
    return DB::table('swarm_durable_child_runs')->where('child_run_id', $childRunId)->first();
}

/** @return array<int, string> */
function childInputRecover(): array
{
    return app(DurableSwarmManager::class)->recover();
}

function childInputPastGrace(): void
{
    test()->travel((int) config('swarm.durable.recovery.grace_seconds') + 1)->seconds();
}

function childInputExpectFailed(string $parentRunId, string $childRunId): void
{
    $row = childInputRow($childRunId);
    $store = app(DurableRunStore::class);

    expect($row->status)->toBe('failed')
        ->and(json_decode($row->failure, true)['class'])->toBe(UnrecoverableChildIntentException::class)
        ->and($row->recovery_input)->toBeNull()
        ->and($store->find($childRunId))->toBeNull()
        ->and($store->waits($parentRunId)[0]['status'])->toBe('child_failed')
        ->and($store->find($parentRunId)['status'])->toBe('pending');
}

test('recovery starts the child with the input its parent gave it while capture is off', function (bool $sealed): void {
    config()->set('swarm.capture.inputs', false);
    config()->set('swarm.persistence.encrypt_at_rest', $sealed);
    $parentRunId = childInputStrand(childInputContext('child-a'));

    $row = childInputRow('child-a');
    expect(str_contains((string) $row->recovery_input, 'operational-secret'))->toBe(! $sealed)
        ->and($row->context_payload)->not->toContain('operational-secret')->not->toContain('data-secret');

    // Every evidence view keeps its shape and what capture allows.
    $store = app(DurableRunStore::class);
    $inspected = app(DurableSwarmManager::class)->inspect($parentRunId)->children[0];
    foreach ([$store->childRunForChild('child-a'), $store->childRuns($parentRunId)[0], $store->undispatchedChildRuns($parentRunId)[0], $inspected] as $view) {
        expect($view)->not->toHaveKey('recovery_input')
            ->and($view['context_payload']['input'])->toBe('[redacted]')
            ->and(json_encode($view))->not->toContain('secret')->not->toContain('v1:');
    }

    // The exact value, types included, before the child's own start touches it.
    $kept = $store->childRecoveryInput('child-a')->context;
    expect($kept)->toBe(childInputContext('child-a')->mergeMetadata(['parent_run_id' => $parentRunId])->toArray());

    expect(childInputRecover())->toContain($parentRunId);

    $started = app(ContextStore::class)->find('child-a');
    expect($started['input'])->toBe('operational-secret')
        ->and($started['data']['nested'])->toBe(['note' => 'data-secret'])
        ->and($started['metadata']['ticket'])->toBe('T-1')
        ->and($started['metadata']['parent_run_id'])->toBe($parentRunId)
        ->and($store->find('child-a'))->not->toBeNull()
        ->and(childInputRow('child-a')->dispatched_at)->not->toBeNull()
        ->and($store->childRunForChild('child-a')['context_payload']['input'])->toBe('[redacted]');
})->with(['sealed' => true, 'not sealed' => false]);

test('a child whose key is wrong waits for it, and stops no other child', function (string $policy): void {
    config()->set('swarm.persistence.encrypt_at_rest', true);
    config()->set('swarm.persistence.decrypt_failure_policy', $policy);
    [$oldKey, $newKey] = [random_bytes(32), random_bytes(32)];

    childInputUseKey($oldKey);
    childInputStrand(childInputContext('child-old', 'old-input'));
    $this->travel(1)->seconds();
    childInputUseKey($newKey);
    childInputStrand(childInputContext('child-new', 'new-input'));
    childInputPastGrace();

    childInputRecover();
    expect(childInputRow('child-old')->status)->toBe('pending')
        ->and(childInputRow('child-old')->dispatched_at)->toBeNull()
        ->and(app(DurableRunStore::class)->find('child-old'))->toBeNull()
        ->and(app(ContextStore::class)->find('child-new')['input'])->toBe('new-input');

    childInputUseKey($oldKey);
    childInputRecover();
    expect(app(ContextStore::class)->find('child-old')['input'])->toBe('old-input');
})->with(['null_with_log', 'legacy', 'throw']);

test('damaged evidence does not stop a child whose kept input is intact', function (string $evidence): void {
    config()->set('swarm.persistence.encrypt_at_rest', true);
    config()->set('swarm.persistence.decrypt_failure_policy', 'throw');
    childInputFreshServices();
    $parentRunId = childInputStrand(childInputContext('child-a'));
    DB::table('swarm_durable_child_runs')->update(['context_payload' => $evidence]);

    childInputRecover();

    expect(app(ContextStore::class)->find('child-a')['input'])->toBe('operational-secret');

    // Nor does it stop the child from reporting its outcome.
    app(DurableChildSwarmCoordinator::class)->markChildTerminalIfNeeded('child-a', 'completed', 'done', null);
    expect(childInputRow('child-a')->status)->toBe('completed')
        ->and(app(DurableRunStore::class)->waits($parentRunId)[0]['status'])->toBe('child_completed');
})->with(['undecryptable' => '{"input":"sw0:bm90LXJlYWw="}', 'not an object' => '7']);

test('an unreadable kept input does not stop a started child from completing', function (): void {
    config()->set('swarm.persistence.encrypt_at_rest', true);
    $parentRunId = childInputStrand(childInputContext('child-a'));
    childInputRecover();
    DB::table('swarm_durable_child_runs')->update(['recovery_input' => 'v1:retained:sw0:bm90LXJlYWw=']);

    app(DurableChildSwarmCoordinator::class)->markChildTerminalIfNeeded('child-a', 'completed', 'done', null);

    expect(childInputRow('child-a')->status)->toBe('completed')
        ->and(app(DurableRunStore::class)->waits($parentRunId)[0]['status'])->toBe('child_completed');
});

test('turning retention off is obeyed from the moment the child is dispatched', function (): void {
    Event::fake([SwarmChildFailed::class]);
    config()->set('swarm.durable.child_swarms.retain_input', false);
    $parentRunId = childInputStrand(childInputContext('child-a'));

    // Evidence capture is on, so the evidence view holds the input. It is still not used.
    expect(childInputRow('child-a')->recovery_input)->toBe('v1:withheld')
        ->and(childInputRow('child-a')->context_payload)->toContain('operational-secret');
    config()->set('swarm.durable.child_swarms.retain_input', true);

    // The parent may still be starting it inline: untouched, and not reported as recovered.
    expect(childInputRecover())->toBe([])
        ->and(childInputRow('child-a')->status)->toBe('pending')
        ->and(childInputRow('child-a')->dispatched_at)->toBeNull();

    childInputPastGrace();
    childInputRecover();
    childInputRecover();
    childInputExpectFailed($parentRunId, 'child-a');
    Event::assertDispatchedTimes(SwarmChildFailed::class, 1);
});

test('turning retention off later does not affect a child already recorded', function (): void {
    config()->set('swarm.capture.inputs', false);
    childInputStrand(childInputContext('child-a'));
    config()->set('swarm.durable.child_swarms.retain_input', false);

    childInputRecover();

    expect(app(ContextStore::class)->find('child-a')['input'])->toBe('operational-secret');
});

test('retention is on for a published config that predates the setting', function (): void {
    config()->set('swarm.durable', array_diff_key(config('swarm.durable'), ['child_swarms' => true]));
    childInputStrand(childInputContext('child-a'));

    expect(childInputRow('child-a')->recovery_input)->toStartWith('v1:retained:');
});

test('a refused active context keeps no copy', function (Closure $allows): void {
    $parentRunId = FakeSequentialSwarm::make()->dispatchDurable('parent')->runId;
    $original = app(CapturePolicy::class);
    app()->instance(CapturePolicy::class, new class($allows) implements CapturePolicy
    {
        public function __construct(private Closure $allows) {}

        public function inputs(?RunContext $context = null, ?Actor $actor = null): CaptureDecision
        {
            return CaptureDecision::Full;
        }

        public function outputs(?RunContext $context = null, ?Actor $actor = null): CaptureDecision
        {
            return CaptureDecision::Full;
        }

        public function artifacts(?RunContext $context = null, ?Actor $actor = null): CaptureDecision
        {
            return CaptureDecision::Full;
        }

        public function activeContext(?RunContext $context = null, ?Actor $actor = null): CaptureDecision
        {
            return ($this->allows)($context, $actor) ? CaptureDecision::Full : CaptureDecision::Skip;
        }
    });
    childInputFreshServices();
    childInputStrand(childInputContext('child-a')->withActor('user:42'), $parentRunId);
    expect(childInputRow('child-a')->recovery_input)->toBe('v1:withheld');

    app()->instance(CapturePolicy::class, $original);
    childInputFreshServices();
    childInputPastGrace();
    childInputRecover();

    expect(json_decode(childInputRow('child-a')->failure, true)['class'])->toBe(UnrecoverableChildIntentException::class)
        ->and(app(DurableRunStore::class)->find('child-a'))->toBeNull();
})->with([
    'for every run' => [fn (?RunContext $context, ?Actor $actor): bool => false],
    'without a run' => [fn (?RunContext $context, ?Actor $actor): bool => $context !== null],
    'for this run' => [fn (?RunContext $context, ?Actor $actor): bool => $context?->runId !== 'child-a'],
    'for its actor' => [fn (?RunContext $context, ?Actor $actor): bool => $actor === null],
]);

test('children waiting out the grace period do not hold back one that can be started', function (): void {
    config()->set('swarm.durable.child_swarms.retain_input', false);
    childInputStrand(childInputContext('child-withheld'));
    config()->set('swarm.durable.child_swarms.retain_input', true);
    $this->travel(1)->seconds();
    childInputStrand(childInputContext('child-kept'));

    app(DurableSwarmManager::class)->recover(limit: 1);

    expect(app(DurableRunStore::class)->find('child-kept'))->not->toBeNull()
        ->and(childInputRow('child-withheld')->status)->toBe('pending');
});

test('text outside ASCII is kept at its own size', function (): void {
    childInputStrand(childInputContext('child-a', '日本語/テキスト'));

    expect(childInputRow('child-a')->recovery_input)->toContain('日本語/テキスト');
});

test('a child recorded by an earlier version is started only on an input that was not redacted', function (bool $captured): void {
    config()->set('swarm.capture.inputs', $captured);
    $parentRunId = childInputStrand(childInputContext('child-a'));
    DB::table('swarm_durable_child_runs')->update(['recovery_input' => null]);

    $swept = childInputRecover();

    if ($captured) {
        expect(app(ContextStore::class)->find('child-a')['input'])->toBe('operational-secret');

        return;
    }

    // Still within the grace period: untouched, and not reported as recovered.
    expect($swept)->toBe([])
        ->and(childInputRow('child-a')->status)->toBe('pending');
    childInputPastGrace();
    childInputRecover();
    childInputExpectFailed($parentRunId, 'child-a');
})->with(['captured' => true, 'redacted' => false]);

test('a literal [redacted] input is started when the child recorded its own decision', function (): void {
    childInputStrand(childInputContext('child-a', '[redacted]'));

    childInputRecover();

    expect(app(DurableRunStore::class)->find('child-a'))->not->toBeNull();
});

test('an input that cannot be kept does not cost the parent its checkpoint', function (): void {
    config()->set('swarm.capture.inputs', false);
    $parentRunId = FakeSequentialSwarm::make()->dispatchDurable('parent')->runId;
    config()->set('swarm.limits.max_input_bytes', 500);
    $child = new RunContext('child-a', 'x', ['blob' => str_repeat('b', 1000)]);

    childInputStrand($child, $parentRunId);

    expect(childInputRow('child-a')->recovery_input)->toBe('v1:unavailable')
        ->and(app(DurableRunStore::class)->find($parentRunId)['status'])->toBe('waiting');
    childInputPastGrace();
    childInputRecover();
    childInputExpectFailed($parentRunId, 'child-a');
});

test('a damaged or foreign kept input fails the child instead of falling back to evidence', function (string $stored): void {
    $parentRunId = childInputStrand(childInputContext('child-a'));
    DB::table('swarm_durable_child_runs')->update(['recovery_input' => $stored]);
    childInputPastGrace();

    childInputRecover();

    childInputExpectFailed($parentRunId, 'child-a');
})->with([
    'not json' => 'v1:retained:{',
    'not a context' => 'v1:retained:{"input":"x"}',
    'another child' => fn (): string => 'v1:retained:'.json_encode(childInputContext('child-b')->toArray()),
    'unknown format' => fn (): string => 'v9:retained:'.json_encode(childInputContext('child-a')->toArray()),
]);

test('a repeated dispatch under the same run id replaces the kept input', function (): void {
    $parentRunId = childInputStrand(childInputContext('child-a', 'first'));
    config()->set('swarm.durable.child_swarms.retain_input', false);
    childInputStrand(childInputContext('child-a', 'second'), $parentRunId);
    expect(childInputRow('child-a')->recovery_input)->toBe('v1:withheld');

    // A store that only writes the evidence leaves no earlier copy behind either.
    DB::table('swarm_durable_child_runs')->update(['recovery_input' => 'v1:retained:stale']);
    app(DurableRunStore::class)->createChildRun($parentRunId, 'child-a', FakeSequentialSwarm::class, 'child:child-a', childInputContext('child-a')->toArray());
    expect(childInputRow('child-a')->recovery_input)->toBeNull();
});

test('the decision and the claim come from the same stored intent', function (): void {
    childInputStrand(childInputContext('child-a', 'first'));

    // Another dispatch under the same id lands after the sweep selected the child and
    // before it locks the row.
    $swapped = false;
    DB::connection()->beforeExecuting(function (string $sql) use (&$swapped): void {
        if (! $swapped && str_contains($sql, '"dispatched_at" is null') && str_contains($sql, 'limit 1')) {
            $swapped = true;
            DB::table('swarm_durable_child_runs')->update(['recovery_input' => 'v1:withheld']);
        }
    });
    childInputRecover();

    expect($swapped)->toBeTrue()
        ->and(childInputRow('child-a')->dispatched_at)->toBeNull()
        ->and(app(DurableRunStore::class)->find('child-a'))->toBeNull();
});

test('a worker that dies while failing a child leaves it for the next sweep', function (): void {
    config()->set('swarm.durable.child_swarms.retain_input', false);
    $parentRunId = childInputStrand(childInputContext('child-a'));
    childInputPastGrace();
    $die = true;
    DB::listen(function ($query) use (&$die): void {
        if ($die && str_starts_with($query->sql, 'update "swarm_durable_child_runs"')) {
            $die = false;
            throw new RuntimeException('worker died');
        }
    });

    // The application catches the failure and commits its own transaction.
    DB::transaction(function (): void {
        expect(fn () => childInputRecover())->toThrow(RuntimeException::class, 'worker died');
    });
    expect(childInputRow('child-a')->status)->toBe('pending')
        ->and(childInputRow('child-a')->dispatched_at)->toBeNull();

    childInputRecover();
    childInputExpectFailed($parentRunId, 'child-a');
});

test('a child whose run already exists is claimed, never failed', function (): void {
    config()->set('swarm.durable.child_swarms.retain_input', false);
    childInputStrand(childInputContext('child-a'));
    FakeSequentialSwarm::make()->dispatchDurable(childInputContext('child-a'));
    childInputPastGrace();

    childInputRecover();

    expect(childInputRow('child-a')->status)->toBe('pending')
        ->and(childInputRow('child-a')->dispatched_at)->not->toBeNull();
});

test('a sibling that cannot be decrypted does not stop a failed child reaching its parent', function (): void {
    config()->set('swarm.persistence.encrypt_at_rest', true);
    config()->set('swarm.persistence.decrypt_failure_policy', 'throw');
    config()->set('swarm.durable.child_swarms.retain_input', false);
    childInputFreshServices();
    $parentRunId = childInputStrand(childInputContext('child-a'));
    childInputStrand(childInputContext('child-b'), $parentRunId);
    DB::table('swarm_durable_child_runs')->where('child_run_id', 'child-b')->update(['context_payload' => '{"input":"sw0:bm90LXJlYWw="}', 'updated_at' => now()->addDay()]);
    childInputPastGrace();

    childInputRecover();

    expect(collect(app(DurableRunStore::class)->waits($parentRunId))->pluck('status', 'name')->all())
        ->toBe(['child:child-a' => 'child_failed', 'child:child-b' => 'waiting']);
});

test('the kept input is erased when the child finishes, and the evidence stays', function (string $status): void {
    childInputStrand(childInputContext('child-a'));
    $evidence = childInputRow('child-a')->context_payload;

    app(DurableRunStore::class)->updateChildRun('child-a', 'running');
    expect(childInputRow('child-a')->recovery_input)->not->toBeNull();

    app(DurableRunStore::class)->updateChildRun('child-a', $status);
    expect(childInputRow('child-a')->recovery_input)->toBeNull()
        ->and(childInputRow('child-a')->context_payload)->toBe($evidence);
})->with(['completed', 'failed', 'cancelled']);

test('the failure says what happened without the input', function (): void {
    config()->set('swarm.durable.child_swarms.retain_input', false);
    $logger = Mockery::spy(LoggerInterface::class);
    app()->instance(LoggerInterface::class, $logger);
    childInputFreshServices();
    childInputStrand(childInputContext('child-a'));
    childInputPastGrace();
    childInputRecover();

    expect(childInputRow('child-a')->failure)->toContain('retain_input')->not->toContain('secret');
    $logger->shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, 'recovery cannot start')
        && $context['child_run_id'] === 'child-a'
        && ! str_contains($message.json_encode($context), 'secret'));
});

test('a failed write of the kept input does not print it, and a deadlock is still retried', function (): void {
    $parentRunId = FakeSequentialSwarm::make()->dispatchDurable('parent')->runId;
    $store = app(DurableRunStore::class);
    DB::statement("create trigger refuse_input before update of recovery_input on swarm_durable_child_runs begin select raise(abort, 'deadlock detected'); end");
    $attempts = 0;
    DB::connection()->beforeExecuting(function (string $sql) use (&$attempts): void {
        $attempts += (int) str_starts_with($sql, 'update "swarm_durable_child_runs"');
    });

    try {
        app(DurableSwarmManager::class)->dispatchChildSwarm($parentRunId, FakeSequentialSwarm::class, childInputContext('child-a'));
        $this->fail('The write was accepted.');
    } catch (QueryException $exception) {
        for ($rendered = '', $link = $exception; $link !== null; $link = $link->getPrevious()) {
            $rendered .= $link->getMessage();
        }
        expect($rendered)->toContain('deadlock detected')->not->toContain('secret')
            ->and($exception->getBindings())->toBe([]);
    }

    expect($attempts)->toBe(3)->and($store->childRuns($parentRunId))->toBe([]);
});

test('the migration is additive, repeatable and reversible, and its absence is reported', function (): void {
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_12_000001_add_recovery_input_to_swarm_durable_child_runs.php';
    childInputStrand(childInputContext('child-a'));

    $migration->down();
    $migration->down();
    expect(Schema::hasColumn('swarm_durable_child_runs', 'recovery_input'))->toBeFalse()
        ->and(fn () => app(DatabaseDurableRunStore::class)->assertReady())->toThrow(SwarmException::class);

    $migration->up();
    $migration->up();
    expect(childInputRow('child-a')->recovery_input)->toBeNull();
    app(DatabaseDurableRunStore::class)->assertReady();

    config()->set('swarm.tables.durable_child_runs', 'custom_children');
    Schema::create('custom_children', fn ($table) => $table->id());
    $migration->up();
    expect(Schema::hasColumn('custom_children', 'recovery_input'))->toBeTrue();
});

/** A parent whose last step records child-a, which never starts, and which then completes. */
function childInputStrandFromLastStep(): string
{
    $parentRunId = 'parent-last-step';
    FakeResearcher::fake(['research']);
    FakeWriter::fake(['draft']);
    FakeEditor::fake(function () use ($parentRunId): string {
        childInputStrand(childInputContext('child-a'), $parentRunId);

        return 'final';
    });
    FakeSequentialSwarm::make()->dispatchDurable(new RunContext($parentRunId, 'parent'));

    foreach ([0, 1, 2] as $step) {
        (new AdvanceDurableSwarm($parentRunId, $step))->handle(app(DurableSwarmManager::class));
    }

    expect(app(DurableRunStore::class)->find($parentRunId)['status'])->toBe('completed')
        ->and(childInputRow('child-a')->dispatched_at)->toBeNull();

    return $parentRunId;
}

test('a child recorded by a last step is kept from prune and started after its parent completed', function (): void {
    $parentRunId = childInputStrandFromLastStep();
    DB::table('swarm_run_histories')->where('run_id', $parentRunId)->update(['expires_at' => now()->subDay()]);

    $this->artisan('swarm:prune')->assertSuccessful();
    expect(childInputRow('child-a')->status)->toBe('pending');

    expect(childInputRecover())->toContain($parentRunId);

    $store = app(DurableRunStore::class);
    expect($store->find('child-a')['status'])->toBe('pending')
        ->and(app(ContextStore::class)->find('child-a')['input'])->toBe('operational-secret')
        ->and($store->find($parentRunId)['status'])->toBe('completed');

    // Started, and past the time a claim keeps the parent: nothing holds it any longer.
    childInputPastGrace();
    $this->artisan('swarm:prune')->assertSuccessful();
    expect($store->find($parentRunId))->toBeNull()
        ->and($store->find('child-a')['status'])->toBe('pending');
});

test('a child of a completed parent that cannot be started is failed and leaves the parent completed', function (): void {
    config()->set('swarm.durable.child_swarms.retain_input', false);
    $parentRunId = childInputStrandFromLastStep();

    childInputPastGrace();
    childInputRecover();

    $store = app(DurableRunStore::class);
    expect(childInputRow('child-a')->status)->toBe('failed')
        ->and($store->waits($parentRunId)[0]['status'])->toBe('child_failed')
        ->and($store->find($parentRunId)['status'])->toBe('completed');
});

test('a child an earlier version left behind a completed parent is neither started nor kept', function (): void {
    $parentRunId = childInputStrandFromLastStep();
    DB::table('swarm_durable_child_runs')->update(['recovery_input' => null]);
    DB::table('swarm_run_histories')->where('run_id', $parentRunId)->update(['expires_at' => now()->subDay()]);

    childInputPastGrace();
    childInputRecover();
    expect(app(DurableRunStore::class)->find('child-a'))->toBeNull()
        ->and(childInputRow('child-a')->status)->toBe('pending');

    $this->artisan('swarm:prune')->assertSuccessful();
    expect(app(DurableRunStore::class)->find($parentRunId))->toBeNull();
});

test('prune during the start of a child, or on a parent that completed after it began, loses nothing', function (string $when): void {
    config()->set('swarm.context.ttl', 1);
    $prune = fn () => $this->artisan('swarm:prune')->assertSuccessful();

    if ($when === 'child is being started') {
        $parentRunId = childInputStrandFromLastStep();
        $this->travel(3)->seconds();
        // Recovery holds the claim here, and the child has no run yet.
        app()->beforeResolving(FakeSequentialSwarm::class, function () use ($prune): void {
            static $pruned = false;
            $pruned || ($pruned = true) && $prune();
        });
    } else {
        // The first table prune looks at is read after it chose which runs to keep.
        $parentRunId = null;
        DB::listen(function ($query) use (&$parentRunId): void {
            if ($parentRunId === null && str_contains($query->sql, 'distinct "children"."parent_run_id"')) {
                $parentRunId = '';
                $parentRunId = childInputStrandFromLastStep();
                $this->travel(3)->seconds();
            }
        });
        $prune();
    }

    expect($parentRunId)->toBe('parent-last-step')
        ->and(childInputRecover())->toContain($parentRunId)
        ->and(app(DurableRunStore::class)->find('child-a')['status'])->toBe('pending');
})->with(['child is being started', 'parent completes meanwhile']);

test('prune runs before the migration that adds the kept input', function (): void {
    Schema::table('swarm_durable_child_runs', fn ($table) => $table->dropColumn('recovery_input'));

    $this->artisan('swarm:prune')->assertSuccessful();
});
