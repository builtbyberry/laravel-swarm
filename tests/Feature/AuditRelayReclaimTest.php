<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\AuditOutbox;
use BuiltByBerry\LaravelSwarm\Contracts\SwarmAuditSink;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\CountingThrowingSink;
use BuiltByBerry\LaravelSwarm\Tests\Support\AuditRelayReclaim;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

test('an expired audit claim leaves the reclaiming drain outcome intact', function (int $maxAttempts, bool $secondFails): void {
    AuditRelayReclaim::check($maxAttempts, $secondFails);
})->with([
    'late retry after deletion' => [2, false],
    'late dead letter after deletion' => [1, false],
    'late success after a transient failure' => [2, true],
]);

test('alternating audit failures preserve live reservations and advance attempts', function (): void {
    AuditRelayReclaim::alternatingFailures();
});

test('the relay reports an audit failure that lost its claim at the cap', function (): void {
    config(['swarm.persistence.driver' => 'database', 'swarm.audit.outbox.max_attempts' => 1]);
    $this->freezeSecond();
    $sink = Mockery::mock(SwarmAuditSink::class);
    app()->instance(SwarmAuditSink::class, $sink);
    $relay = app(AuditOutbox::class);
    $relay->enqueue('run.failed', ['run_id' => 'relay-count']);
    $sink->shouldReceive('emit')->with('run.failed', Mockery::any())->andReturnUsing(function () use ($relay): void {
        static $reclaiming = false;
        if (! $reclaiming) {
            $reclaiming = true;
            $this->travel(61)->seconds();
            $relay->drain(1);

            throw new RuntimeException('first emit failed at cap');
        }
    });
    $sink->shouldReceive('emit')->with('command.relay', Mockery::any())->andReturnNull();

    $exit = Artisan::call('swarm:relay --type=audit');

    $output = Artisan::output();
    expect($output)->not->toContain('No pending outbox entries')
        ->and($output)->toContain('1 outbox entry could not be dispatched')
        ->and($exit)->toBe(1);
});

test('a transient audit outcome write error leaves the remaining outcomes writable', function (): void {
    config(['swarm.persistence.driver' => 'database', 'swarm.audit.outbox.max_attempts' => 1]);
    Exceptions::fake();
    app()->instance(SwarmAuditSink::class, new CountingThrowingSink);
    $relay = app(AuditOutbox::class);
    $relay->enqueue('run.failed', ['run_id' => 'first']);
    $relay->enqueue('run.failed', ['run_id' => 'second']);
    DB::connection()->beforeExecuting(static function (string $sql): void {
        static $failed = false;
        if (! $failed && str_starts_with($sql, 'update') && str_contains($sql, 'swarm_audit_outbox') && str_contains($sql, 'last_error')) {
            $failed = true;

            throw new RuntimeException('transient audit outcome write error');
        }
    });

    $result = $relay->drain(2);

    expect($result->failed)->toBe(1)->and($result->deadLettered)->toBe(1);
    expect(DB::table('swarm_audit_outbox')->where('run_id', 'first')->value('reserved_at'))->not->toBeNull();
    expect(DB::table('swarm_audit_outbox')->where('run_id', 'second')->value('status'))->toBe('dead_letter');
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'transient audit outcome write error');
});
