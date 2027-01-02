<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\Outbox;

use BuiltByBerry\LaravelSwarm\Audit\SwarmAuditDispatcher;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\DeliverSwarmCallback;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseAuditOutbox;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseCallbackDeliveryOutbox;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableOutbox;
use BuiltByBerry\LaravelSwarm\Persistence\SwarmPersistenceCipher;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableJobDispatcher;
use BuiltByBerry\LaravelSwarm\Support\SwarmCapture;
use BuiltByBerry\LaravelSwarm\SwarmServiceProvider;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\RecordingSwarmAuditSink;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\ResumeOpenWait\LockBarrier;
use Closure;
use Illuminate\Concurrency\ConcurrencyManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

final class RelayClaimOverlap
{
    /** @param list<int> $ids Outbox ids in enqueue order, indexed by fixture step or audit sequence. */
    public static function check(string $table, string $runId, array $ids, int $stale = 0): void
    {
        $dir = sys_get_temp_dir().'/swarm-claim-'.bin2hex(random_bytes(12));
        mkdir($dir, 0700);

        try {
            [$a, $b] = app(ConcurrencyManager::class)->driver('process')->run([
                self::worker($table, $runId, $ids, $dir, true),
                self::worker($table, $runId, $ids, $dir, false),
            ]);

            expect(array_intersect($a['ids'], $b['ids']))->toBe([]);
            expect($a['ids'])->toBe(array_slice($ids, 0, 4));
            expect($b['ids'])->toBe(array_slice($ids, 4));
            expect([...$a['ids'], ...$b['ids']])->toBe($ids);
            expect($a['claimed'])->toBe(count($a['ids']));
            expect($b['claimed'])->toBe(count($b['ids']));
            expect($a['reclaimed'] + $b['reclaimed'])->toBe($stale);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    private static function worker(string $table, string $runId, array $ids, string $dir, bool $first): Closure
    {
        return static function () use ($table, $runId, $ids, $dir, $first): array {
            if (! app()->providerIsLoaded(SwarmServiceProvider::class)) {
                app()->register(SwarmServiceProvider::class);
            }
            config([
                'app.key' => 'base64:'.base64_encode(random_bytes(32)),
                'swarm.persistence.driver' => 'database',
                'swarm.persistence.encrypt_at_rest' => false,
                'swarm.callbacks.enabled' => true,
            ]);

            if ($first) {
                // QueryExecuted fires after the SELECT returns, before the drain stamps any rows.
                // Match the ordered claim query even when the lock clause is removed for mutation testing.
                DB::listen(static function (QueryExecuted $query) use ($table, $dir): void {
                    if (str_starts_with($query->sql, 'select * from') && str_contains($query->sql, $table)
                        && str_contains($query->sql, 'order by')) {
                        if ($query->connection->transactionLevel() < 1) {
                            throw new RuntimeException('The claim SELECT ran outside a transaction.');
                        }
                        LockBarrier::signal($dir, 'selected');
                        LockBarrier::await($dir, 'second-finished');
                    }
                });
            } else {
                LockBarrier::await($dir, 'selected');
            }

            try {
                return self::drain($table, $runId, $ids);
            } finally {
                if (! $first) {
                    LockBarrier::signal($dir, 'second-finished');
                }
            }
        };
    }

    private static function drain(string $table, string $runId, array $ids): array
    {
        $connection = DB::connection();
        if ($table === 'swarm_audit_outbox') {
            $sink = new RecordingSwarmAuditSink;
            $outbox = new class($connection, config(), $sink, app(SwarmPersistenceCipher::class), app(SwarmCapture::class)) extends DatabaseAuditOutbox
            {
                use ScopesOutboxRun;
            };
            $outbox->runId = $runId;
            $result = $outbox->drain(4);
            $dispatched = array_map(static fn (array $record): int => $ids[$record['sequence']], $sink->allRecords());
        } elseif ($table === 'swarm_callback_deliveries') {
            $bus = Bus::fake();
            $outbox = new class($connection, config(), app(SwarmPersistenceCipher::class), $bus, app(SwarmAuditDispatcher::class)) extends DatabaseCallbackDeliveryOutbox
            {
                use ScopesOutboxRun;
            };
            $outbox->runId = $runId;
            $result = $outbox->drain(4);
            $dispatched = $bus->dispatched(DeliverSwarmCallback::class)->pluck('id')->all();
        } else {
            $bus = Bus::fake();
            $outbox = new class($connection, config(), app(DurableJobDispatcher::class)) extends DatabaseDurableOutbox
            {
                use ScopesOutboxRun;
            };
            $outbox->runId = $runId;
            $result = $outbox->drain(limit: 4);
            $dispatched = $bus->dispatched(AdvanceDurableSwarm::class)
                ->map(static fn (AdvanceDurableSwarm $job): int => $ids[$job->stepIndex])->all();
        }

        return ['ids' => $dispatched, 'claimed' => $result->claimed, 'reclaimed' => $result->reclaimed];
    }
}
