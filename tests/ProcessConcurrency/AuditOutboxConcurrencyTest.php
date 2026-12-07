<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\AuditOutbox;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\Outbox\RelayClaimOverlap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

pest()->group('process-concurrency', 'skip-locked-real-db');

test('overlapping audit claims replay each eligible row id once', function (int $count, bool $stale): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('Requires a shared MySQL or PostgreSQL database.');
    }

    config(['swarm.persistence.driver' => 'database']);
    app()->forgetInstance(AuditOutbox::class);
    $runId = (string) Str::uuid();
    $rows = DB::table('swarm_audit_outbox')->where('run_id', $runId);

    try {
        $outbox = app(AuditOutbox::class);
        for ($i = 0; $i < $count; $i++) {
            $outbox->enqueue('run.failed', ['run_id' => $runId, 'sequence' => $i]);
        }
        if ($stale) {
            $rows->update(['reserved_at' => now('UTC')->subMinutes(5)]);
        }
        $ids = $rows->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        expect($ids)->toHaveCount($count);
        RelayClaimOverlap::check('swarm_audit_outbox', $runId, $ids, (int) $stale);
        expect($rows->exists())->toBeFalse();
    } finally {
        $rows->delete();
    }
})->with(['partition' => [8, false], 'one stale reservation' => [1, true]]);
