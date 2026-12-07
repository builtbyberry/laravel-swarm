<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\DurableOutbox;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\Outbox\RelayClaimOverlap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

pest()->group('process-concurrency', 'skip-locked-real-db');

test('overlapping durable claims dispatch disjoint sets of outbox row ids', function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('Requires a shared MySQL or PostgreSQL database.');
    }

    config(['swarm.persistence.driver' => 'database']);
    $runId = (string) Str::uuid();
    app(DurableRunStore::class)->create([
        'run_id' => $runId,
        'swarm_class' => FakeSequentialSwarm::class,
        'topology' => 'sequential',
        'status' => 'pending',
        'total_steps' => 8,
        'timeout_at' => now('UTC')->addHour(),
        'step_timeout_seconds' => 60,
    ]);
    $rows = DB::table('swarm_durable_outbox')->where('run_id', $runId);
    try {
        $outbox = app(DurableOutbox::class);
        $ids = [];
        for ($i = 0; $i < 8; $i++) {
            $ids[] = $outbox->enqueueStep($runId, $i, null, null);
        }
        RelayClaimOverlap::check('swarm_durable_outbox', $runId, $ids);
        expect($rows->exists())->toBeFalse();
    } finally {
        DB::table('swarm_durable_runs')->where('run_id', $runId)->delete();
    }
});
