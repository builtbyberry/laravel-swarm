<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Audit\SwarmAuditDispatcher;
use BuiltByBerry\LaravelSwarm\Contracts\AuditOutbox;
use BuiltByBerry\LaravelSwarm\Contracts\CallbackDeliveryOutbox;
use BuiltByBerry\LaravelSwarm\Contracts\DurableOutbox;
use BuiltByBerry\LaravelSwarm\Contracts\SwarmAuditSink;
use BuiltByBerry\LaravelSwarm\Enums\RelayLane;
use BuiltByBerry\LaravelSwarm\Responses\AuditDrainResult;
use BuiltByBerry\LaravelSwarm\Responses\CallbackDrainResult;
use BuiltByBerry\LaravelSwarm\Responses\DrainResult;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\RecordingSwarmAuditSink;
use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * #675: operating swarm:relay safely — opt-in evidence for idle one-shot runs,
 * a first-class release of an orphaned lane lease, and a warning when a lane's
 * drain batch outlives its lease.
 */
function relayOperabilityLease(RelayLane $lane): Lock
{
    return app(CacheManager::class)
        ->store((string) config('swarm.commands.overlap.store'))
        ->getStore()
        ->lock($lane->leaseKey(), 60);
}

function relayOperabilitySink(): RecordingSwarmAuditSink
{
    $sink = new RecordingSwarmAuditSink;
    app()->instance(SwarmAuditSink::class, $sink);
    app()->forgetInstance(SwarmAuditDispatcher::class);

    return $sink;
}

/**
 * Bind outboxes whose drains return the given results, in order, repeating the last.
 *
 * @param  list<DrainResult>  $durable
 * @param  list<AuditDrainResult>  $audit
 * @param  list<CallbackDrainResult>  $callback
 */
function relayOperabilityOutboxes(array $durable = [], array $audit = [], array $callback = [], ?Closure $onDurableDrain = null): void
{
    $next = static function (array &$queue, object $empty): object {
        return count($queue) > 1 ? array_shift($queue) : ($queue[0] ?? $empty);
    };

    $durableMock = Mockery::mock(DurableOutbox::class);
    $durableMock->shouldReceive('drain')->andReturnUsing(static function () use (&$durable, $next, $onDurableDrain): DrainResult {
        if ($onDurableDrain !== null) {
            $onDurableDrain();
        }

        return $next($durable, new DrainResult(0, 0));
    });
    $auditMock = Mockery::mock(AuditOutbox::class);
    $auditMock->shouldReceive('drain')->andReturnUsing(static fn (): AuditDrainResult => $next($audit, new AuditDrainResult(0)));
    $auditMock->shouldReceive('isAvailable')->andReturnFalse();
    $callbackMock = Mockery::mock(CallbackDeliveryOutbox::class);
    $callbackMock->shouldReceive('drain')->andReturnUsing(static fn (): CallbackDrainResult => $next($callback, new CallbackDrainResult(0)));

    app()->instance(DurableOutbox::class, $durableMock);
    app()->instance(AuditOutbox::class, $auditMock);
    app()->instance(CallbackDeliveryOutbox::class, $callbackMock);
}

afterEach(function (): void {
    foreach (RelayLane::cases() as $lane) {
        relayOperabilityLease($lane)->forceRelease();
    }
});

// ---------------------------------------------------------------------------
// RDM-AUDIT-FEEDBACK — opt-in: no command.relay for a run with no durable or
// callback activity
// ---------------------------------------------------------------------------

/**
 * Run swarm:relay --type=audit $runs times against a sink that always fails
 * under the queue policy, and return the command.relay rows left in the audit outbox.
 */
function relayOperabilityFailingSinkRuns(int $runs): int
{
    config()->set('swarm.persistence.driver', 'database');
    config()->set('swarm.audit.failure_policy', 'queue');
    Artisan::call('migrate:fresh', ['--database' => 'testing']);

    app()->instance(SwarmAuditSink::class, new class implements SwarmAuditSink
    {
        public function emit(string $category, array $payload): void
        {
            throw new RuntimeException('sink down');
        }
    });

    foreach ([SwarmAuditDispatcher::class, AuditOutbox::class] as $abstract) {
        app()->forgetInstance($abstract);
    }

    Carbon::setTestNow(Carbon::parse('2026-01-01 00:00:00'));

    try {
        foreach (range(1, $runs) as $run) {
            Artisan::call('swarm:relay', ['--type' => ['audit']]);
            Carbon::setTestNow(Carbon::now()->addMinutes(10));
        }
    } finally {
        Carbon::setTestNow();
    }

    return DB::table((string) config('swarm.tables.audit_outbox', 'swarm_audit_outbox'))
        ->where('category', 'command.relay')
        ->count();
}

test('by default every one-shot run queues its own command.relay evidence under a failing sink', function (): void {
    expect(relayOperabilityFailingSinkRuns(8))->toBe(8);
});

test('with skip_idle_run_evidence on, a failing sink no longer collects the relay\'s own evidence', function (): void {
    config()->set('swarm.durable.relay.skip_idle_run_evidence', true);

    expect(relayOperabilityFailingSinkRuns(8))->toBe(0);
});

test('with skip_idle_run_evidence on, a run with no durable or callback activity emits no command.relay', function (array $audit): void {
    config()->set('swarm.durable.relay.skip_idle_run_evidence', true);
    $sink = relayOperabilitySink();
    relayOperabilityOutboxes(audit: $audit);

    Artisan::call('swarm:relay');

    expect($sink->recordsForCategory('command.relay'))->toBe([]);
})->with([
    'idle' => [[new AuditDrainResult(0)]],
    'audit replays only' => [[new AuditDrainResult(2, 0, 0, 2)]],
    'audit failures and dead letters only' => [[new AuditDrainResult(0, 1, 3, 4)]],
]);

test('with skip_idle_run_evidence on, durable or callback activity and held lanes are still audited', function (array $durable, array $callback, ?RelayLane $held, string $status): void {
    config()->set('swarm.durable.relay.skip_idle_run_evidence', true);
    $sink = relayOperabilitySink();
    relayOperabilityOutboxes(durable: $durable, callback: $callback);
    $lock = $held === null ? null : relayOperabilityLease($held);
    expect($lock?->get() ?? true)->toBeTrue();

    try {
        Artisan::call('swarm:relay');
    } finally {
        $lock?->release();
    }

    $events = $sink->recordsForCategory('command.relay');

    expect($events)->toHaveCount(1)
        ->and($events[0]['status'])->toBe($status);
})->with([
    'durable dispatch' => [[new DrainResult(1, 0, 0, 1)], [], null, 'dispatched'],
    'durable transient failure' => [[new DrainResult(0, 0, 1, 1)], [], null, 'transient_failure'],
    'callback delivery' => [[], [new CallbackDrainResult(1, 0, 0, 1)], null, 'dispatched'],
    'a held lane' => [[], [], RelayLane::Audit, 'none_found'],
]);

// ---------------------------------------------------------------------------
// RDM-R4 — swarm:relay --release-lease
// ---------------------------------------------------------------------------

test('--release-lease --force releases a lane lease another process left behind, and audits it', function (): void {
    $sink = relayOperabilitySink();
    relayOperabilityOutboxes();
    $orphan = relayOperabilityLease(RelayLane::Durable);
    expect($orphan->get())->toBeTrue();

    expect(Artisan::call('swarm:relay', ['--release-lease' => 'durable', '--force' => true]))->toBe(0);

    $fresh = relayOperabilityLease(RelayLane::Durable);
    $events = $sink->recordsForCategory('command.relay_lease_release');

    expect($fresh->get())->toBeTrue()
        ->and(Artisan::output())->toContain('Released the [durable] lane\'s command overlap lease')
        ->and($events)->toHaveCount(1)
        ->and($events[0])->toMatchArray(['lane' => 'durable', 'lease_key' => 'swarm:commands:relay:durable', 'status' => 'released'])
        ->and($sink->recordsForCategory('command.relay'))->toBe([]);
    $fresh->release();
});

test('--release-lease leaves the other lanes alone and drains nothing', function (): void {
    relayOperabilitySink();
    $durable = Mockery::mock(DurableOutbox::class);
    $durable->shouldNotReceive('drain');
    app()->instance(DurableOutbox::class, $durable);
    $audit = relayOperabilityLease(RelayLane::Audit);
    $callback = relayOperabilityLease(RelayLane::Callback);
    expect($audit->get())->toBeTrue()->and($callback->get())->toBeTrue();

    try {
        expect(Artisan::call('swarm:relay', ['--release-lease' => 'callback', '--force' => true]))->toBe(0)
            ->and(relayOperabilityLease(RelayLane::Audit)->get())->toBeFalse();
    } finally {
        $audit->release();
    }
});

test('--release-lease on a free lane reports that nothing was held', function (): void {
    $sink = relayOperabilitySink();
    relayOperabilityOutboxes();

    expect(Artisan::call('swarm:relay', ['--release-lease' => 'audit', '--force' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('is not held')
        ->and($sink->recordsForCategory('command.relay_lease_release')[0]['status'])->toBe('not_held');
});

test('--release-lease without --force asks first and, when declined, releases nothing', function (): void {
    $sink = relayOperabilitySink();
    relayOperabilityOutboxes();
    $orphan = relayOperabilityLease(RelayLane::Durable);
    expect($orphan->get())->toBeTrue();

    try {
        $this->artisan('swarm:relay', ['--release-lease' => 'durable'])
            ->expectsConfirmation('Release the [durable] lane\'s lease anyway?', 'no')
            ->assertExitCode(1);

        expect(relayOperabilityLease(RelayLane::Durable)->get())->toBeFalse()
            ->and($sink->recordsForCategory('command.relay_lease_release'))->toBe([]);
    } finally {
        $orphan->release();
    }
});

test('--release-lease rejects an unknown lane and options that would drain', function (array $options, string $message): void {
    relayOperabilitySink();
    relayOperabilityOutboxes();

    expect(Artisan::call('swarm:relay', ['--force' => true, ...$options]))->toBe(1)
        ->and(Artisan::output())->toContain($message);
})->with([
    'unknown lane' => [['--release-lease' => 'step'], 'Unknown relay lane [step]. Valid lanes: durable, audit, callback.'],
    'with --daemon' => [['--release-lease' => 'durable', '--daemon' => true], '--release-lease cannot be combined'],
    'with --drain-until-empty' => [['--release-lease' => 'durable', '--drain-until-empty' => true], '--release-lease cannot be combined'],
    'with --type' => [['--release-lease' => 'durable', '--type' => ['step']], '--release-lease cannot be combined'],
]);

// ---------------------------------------------------------------------------
// RDM-LEASE-RENEWAL — a drain batch that outlives its lease is reported
// ---------------------------------------------------------------------------

test('a lane batch that runs longer than the lease warns that another relay could have drained the lane alongside it', function (): void {
    config()->set('swarm.commands.overlap.lease_seconds', 60);
    relayOperabilitySink();
    Carbon::setTestNow(Carbon::parse('2026-01-01 00:00:00'));
    relayOperabilityOutboxes(
        durable: [new DrainResult(1, 0, 0, 1)],
        onDurableDrain: static fn () => Carbon::setTestNow(Carbon::now()->addSeconds(61)),
    );

    try {
        Artisan::call('swarm:relay');
    } finally {
        Carbon::setTestNow();
    }

    expect(Artisan::output())->toContain('The [durable] lane\'s drain batch took 61 s, longer than its 60 s lease (swarm.commands.overlap.lease_seconds)');
});

test('a lane batch that runs past half its lease warns before the lease is outrun', function (): void {
    config()->set('swarm.commands.overlap.lease_seconds', 60);
    relayOperabilitySink();
    Carbon::setTestNow(Carbon::parse('2026-01-01 00:00:00'));
    relayOperabilityOutboxes(
        durable: [new DrainResult(1, 0, 0, 1)],
        onDurableDrain: static fn () => Carbon::setTestNow(Carbon::now()->addSeconds(31)),
    );

    try {
        Artisan::call('swarm:relay');
    } finally {
        Carbon::setTestNow();
    }

    expect(Artisan::output())->toContain('The [durable] lane\'s drain batch took 31 s, more than half its 60 s lease');
});

test('a lane batch well inside its lease prints no lease warning', function (): void {
    config()->set('swarm.commands.overlap.lease_seconds', 60);
    relayOperabilitySink();
    relayOperabilityOutboxes(durable: [new DrainResult(1, 0, 0, 1)]);

    Artisan::call('swarm:relay');

    expect(Artisan::output())->not->toContain('drain batch took');
});
