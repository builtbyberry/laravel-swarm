<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Support;

use BuiltByBerry\LaravelSwarm\Enums\DurableDispatchType;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableOutbox;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableJobDispatcher;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;

final class DurableRelayReclaim
{
    public static function check(): void
    {
        config([
            'swarm.persistence.driver' => 'database',
            'swarm.durable.queue.connection' => 'sync',
            'swarm.durable.eager_dispatch' => false,
            'swarm.durable.step_timeout' => 10,
            'swarm.durable.relay.reservation_timeout_seconds' => 2,
        ]);
        FakeResearcher::fake(function (): string {
            // Give the initial checkpoint a distinct second on changed-row-count drivers.
            Carbon::setTestNow(Carbon::now('UTC')->addSecond());

            return 'research';
        });
        $previous = Carbon::getTestNow();
        $context = RunContext::from('task');
        $runId = $context->runId;

        try {
            Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
            // The initial job runs on the sync queue and checkpoints a normal outbox row for step 1.
            FakeSequentialSwarm::make()->dispatchDurable($context);
            $first = self::outbox($runId);
            $second = self::outbox($runId);
            $calls = 0;
            $reclaim = null;
            FakeWriter::fake(function () use (&$calls, &$reclaim, $second): string {
                if (++$calls === 1) {
                    // The first writer is still executing when the second relay pushes the duplicate.
                    Carbon::setTestNow(Carbon::now('UTC')->addSeconds(3));
                    $reclaim = $second->drain([DurableDispatchType::Step], 1);
                }

                return 'writer output';
            });

            $result = $first->drain([DurableDispatchType::Step], 1);
            expect($result->dispatched)->toBe(1)
                ->and($reclaim?->dispatched)->toBe(1)
                ->and($reclaim->reclaimed)->toBe(1);
            expect($calls)->toBe(1);
        } finally {
            Carbon::setTestNow($previous);
            self::cleanRuns($runId);
        }
    }

    public static function checkDeleteFence(bool $invalid): void
    {
        config(['swarm.persistence.driver' => 'database', 'swarm.durable.relay.reservation_timeout_seconds' => 2]);
        Bus::fake();
        $context = RunContext::from('task');
        $runId = $context->runId;
        $previous = Carbon::getTestNow();
        try {
            Carbon::setTestNow(Carbon::parse('2026-01-10 12:00:00 UTC'));
            FakeSequentialSwarm::make()->dispatchDurable($context);
            $first = self::outbox($runId);
            $id = $first->enqueueStep($runId, 1, null, null);
            $row = DB::table('swarm_durable_outbox')->where('run_id', $runId)->where('id', $id);
            if ($invalid) {
                $row->update(['dispatch_type' => 'invalid']);
            }
            $second = self::outbox($runId, new class(config()) extends DurableJobDispatcher
            {
                public function dispatchStep(string $runId, int $stepIndex, ?string $connection = null, ?string $queue = null): PendingDispatch
                {
                    throw new RuntimeException('second queue unavailable');
                }
            });
            $reclaim = null;
            Event::listen(TransactionCommitted::class, static function () use ($row, $second, &$reclaim): void {
                static $started = false;
                if ($started) {
                    return;
                }
                $started = true;
                // A holds its selected snapshot. B sees the repaired type and attempts a push.
                Carbon::setTestNow(Carbon::now('UTC')->addSeconds(3));
                $row->update(['dispatch_type' => 'step']);
                $reclaim = $second->drain(limit: 1);
            });

            $result = $first->drain(limit: 1);
            expect($reclaim?->reclaimed)->toBe(1)->and($reclaim->failed)->toBe(1)
                ->and($result->skipped)->toBe((int) $invalid)
                ->and($result->dispatched)->toBe((int) ! $invalid)
                ->and($row->value('reserved_at'))->toBe('2026-01-10 12:00:03');
        } finally {
            Carbon::setTestNow($previous);
            self::cleanRuns($runId);
        }
    }

    public static function cleanRuns(string ...$runIds): void
    {
        // The parent deletes cascade to outbox, durable state, contexts, artifacts and steps.
        DB::transaction(static function () use ($runIds): void {
            foreach (['swarm_audit_outbox', 'swarm_native_inputs', 'swarm_callback_deliveries', 'swarm_durable_runs', 'swarm_run_histories'] as $table) {
                DB::table($table)->whereIn('run_id', $runIds)->delete();
            }
        });
    }

    private static function outbox(string $runId, ?DurableJobDispatcher $jobs = null): DatabaseDurableOutbox
    {
        return new class($runId, $jobs ?? app(DurableJobDispatcher::class)) extends DatabaseDurableOutbox
        {
            public function __construct(private string $runId, DurableJobDispatcher $jobs)
            {
                parent::__construct(DB::connection(), app('config'), $jobs);
            }

            protected function table(): Builder
            {
                return parent::table()->where('run_id', $this->runId);
            }
        };
    }
}
