<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Audit\SwarmAuditDispatcher;
use BuiltByBerry\LaravelSwarm\Contracts\DurableOutbox;
use BuiltByBerry\LaravelSwarm\Enums\CallbackSlot;
use BuiltByBerry\LaravelSwarm\Jobs\DeliverSwarmCallback;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseCallbackDeliveryOutbox;
use BuiltByBerry\LaravelSwarm\Persistence\SwarmPersistenceCipher;
use BuiltByBerry\LaravelSwarm\Responses\SwarmTerminalContext;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\Outbox\ScopesOutboxRun;
use BuiltByBerry\LaravelSwarm\Tests\Support\AuditRelayReclaim;
use BuiltByBerry\LaravelSwarm\Tests\Support\DurableRelayReclaim;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\SerializableClosure\SerializableClosure;
use Laravel\SerializableClosure\Serializers\Signed;

pest()->group('process-concurrency', 'skip-locked-real-db');

test('an expired audit claim leaves the reclaiming drain outcome intact on the shared database', function (int $maxAttempts, bool $secondFails): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('Requires a shared MySQL or PostgreSQL database.');
    }

    AuditRelayReclaim::check($maxAttempts, $secondFails);
})->with([
    'late retry after deletion' => [2, false],
    'late dead letter after deletion' => [1, false],
    'late success after a transient failure' => [2, true],
]);

test('a step dispatched by both relays prompts its writer once with a live execution lease', function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('Requires a shared MySQL or PostgreSQL database.');
    }

    DurableRelayReclaim::check();
});

test('settle with a run id leaves another run entry on the shared database', function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('Requires a shared MySQL or PostgreSQL database.');
    }

    config([
        'swarm.persistence.driver' => 'database',
        'swarm.durable.queue.connection' => 'sync',
        'swarm.durable.eager_dispatch' => false,
    ]);
    FakeResearcher::fake(['research']);
    $first = RunContext::from('task');
    $other = RunContext::from('task');
    $runId = $first->runId;
    $otherRunId = $other->runId;
    $outbox = app(DurableOutbox::class);

    try {
        FakeSequentialSwarm::make()->dispatchDurable($first);
        FakeSequentialSwarm::make()->dispatchDurable($other);
        $id = $outbox->enqueueStep($runId, 1, null, null, directDispatch: true);
        $row = static fn () => DB::table('swarm_durable_outbox')->where('run_id', $runId)->where('id', $id);

        $outbox->settle($id, $otherRunId);
        expect($row()->exists())->toBeTrue();

        $outbox->settle($id, $runId);
        expect($row()->exists())->toBeFalse();
    } finally {
        DurableRelayReclaim::cleanRuns($runId, $otherRunId);
    }
});

test('a callback push that fails late leaves the reclaiming drain job deliverable on the shared database', function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('Requires a shared MySQL or PostgreSQL database.');
    }

    $previousSigner = Signed::$signer;
    SerializableClosure::setSecretKey('callback-test-signing-key');
    config()->set('swarm.persistence.driver', 'database');
    config()->set('swarm.callbacks.enabled', true);
    config()->set('swarm.callbacks.reservation_timeout_seconds', 2);
    $recordingBus = Bus::fake();

    $runId = (string) Str::uuid();
    $counter = 'cb:late-push:'.$runId;

    try {
        $outbox = static function (BusDispatcher $bus) use ($runId): DatabaseCallbackDeliveryOutbox {
            $relay = new class(DB::connection(), config(), app(SwarmPersistenceCipher::class), $bus, app(SwarmAuditDispatcher::class)) extends DatabaseCallbackDeliveryOutbox
            {
                use ScopesOutboxRun;
            };
            $relay->runId = $runId;

            return $relay;
        };
        $second = $outbox($recordingBus);
        $second->register($runId, CallbackSlot::Then, static function () use ($counter): void {
            cache()->increment($counter);
        });
        $second->settle($runId, new SwarmTerminalContext($runId, CallbackSlot::Then, 'App\\Swarms\\S'));

        $bus = Mockery::mock(BusDispatcher::class);
        $reclaim = null;
        $bus->shouldReceive('dispatch')->once()->andReturnUsing(function () use ($second, &$reclaim): never {
            $this->travel(3)->seconds();
            $reclaim = $second->drain(1);

            throw new RuntimeException('first push failed');
        });
        $first = $outbox($bus);

        $this->freezeSecond();
        $result = $first->drain(1);
        expect($result->failed)->toBe(1)->and($reclaim?->reclaimed)->toBe(1);
        Bus::dispatched(DeliverSwarmCallback::class)->sole()->handle($second);

        expect((int) cache()->get($counter))->toBe(1);
        expect(DB::table('swarm_callback_deliveries')->where('run_id', $runId)->exists())->toBeFalse();
    } finally {
        DB::table('swarm_callback_deliveries')->where('run_id', $runId)->delete();
        Signed::$signer = $previousSigner;
    }
});

test('a late durable delete preserves the failed reclaim reservation on the shared database', function (bool $invalid): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('Requires a shared MySQL or PostgreSQL database.');
    }

    DurableRelayReclaim::checkDeleteFence($invalid);
})->with(['successful dispatch' => false, 'invalid entry' => true]);

test('alternating audit failures preserve live reservations and advance attempts on the shared database', function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('Requires a shared MySQL or PostgreSQL database.');
    }

    AuditRelayReclaim::alternatingFailures();
});
