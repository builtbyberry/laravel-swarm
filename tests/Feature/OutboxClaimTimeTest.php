<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\AuditOutbox;
use BuiltByBerry\LaravelSwarm\Contracts\CallbackDeliveryOutbox;
use BuiltByBerry\LaravelSwarm\Contracts\DurableOutbox;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

function seedClaimTimeRow(string $table): Closure
{
    config(['swarm.persistence.driver' => 'database', 'swarm.callbacks.enabled' => true]);
    Bus::fake();

    if ($table === 'swarm_durable_outbox') {
        $run = FakeSequentialSwarm::make()->dispatchDurable(RunContext::from('task', 'claim-time'));
        $outbox = app(DurableOutbox::class);
        $outbox->enqueueStep($run->runId, 1, null, null);

        return fn () => $outbox->drain();
    }

    if ($table === 'swarm_audit_outbox') {
        $outbox = app(AuditOutbox::class);
        $outbox->enqueue('run.failed', ['run_id' => 'claim-time']);

        return fn () => $outbox->drain();
    }

    DB::table($table)->insert([
        'run_id' => 'claim-time', 'slot' => 'then', 'status' => 'pending', 'callback' => '',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    return fn () => app(CallbackDeliveryOutbox::class)->drain();
}

test('a delayed claim stamps the row after selection', function (string $table): void {
    $this->travelTo(Carbon::parse('2026-01-10 12:00:00 UTC'));
    $drain = seedClaimTimeRow($table);
    $stamp = null;
    DB::listen(function (QueryExecuted $query) use ($table, &$stamp): void {
        if (! str_contains($query->sql, $table)) {
            return;
        }
        if (str_starts_with($query->sql, 'select *') && str_contains($query->sql, 'order by')) {
            $this->travel(5)->seconds();
        }
        if (str_starts_with($query->sql, 'update') && $stamp === null) {
            $stamp = DB::table($table)->where('run_id', 'claim-time')->value('reserved_at');
        }
    });

    expect($drain()->claimed)->toBe(1);
    expect($stamp)->toBe('2026-01-10 12:00:05');
})->with(['swarm_durable_outbox', 'swarm_audit_outbox', 'swarm_callback_deliveries']);

test('a nonpositive relay timeout protects a reservation through its claim second', function (string $table, int $timeout): void {
    $this->freezeSecond();
    $drain = seedClaimTimeRow($table);
    config(['swarm.durable.relay.reservation_timeout_seconds' => $timeout]);
    DB::table($table)->where('run_id', 'claim-time')->update(['reserved_at' => now('UTC')]);

    expect($drain()->claimed)->toBe(0);
    $this->travel(1)->second();
    expect($drain()->reclaimed)->toBe(1);
})->with(['swarm_durable_outbox', 'swarm_audit_outbox'])->with([-1, 0]);
