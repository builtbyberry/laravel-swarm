<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Support;

use BuiltByBerry\LaravelSwarm\Contracts\SwarmAuditSink;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseAuditOutbox;
use BuiltByBerry\LaravelSwarm\Persistence\SwarmPersistenceCipher;
use BuiltByBerry\LaravelSwarm\Support\SwarmCapture;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\RecordingSwarmAuditSink;
use Closure;
use Fiber;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use RuntimeException;

final class AuditRelayReclaim
{
    public static function check(int $maxAttempts, bool $secondFails): void
    {
        config(['swarm.durable.relay.reservation_timeout_seconds' => 2, 'swarm.audit.outbox.max_attempts' => $maxAttempts]);
        Exceptions::fake();
        $runId = (string) Str::uuid();
        $payload = ['run_id' => $runId];
        $row = DB::table('swarm_audit_outbox')->where('run_id', $runId);
        $recording = new RecordingSwarmAuditSink;
        $second = self::outbox($runId, $secondFails
            ? self::sink(static fn () => throw new RuntimeException('second sink unavailable'))
            : $recording);
        $attempts = [];
        $reclaim = null;
        $first = self::outbox($runId, self::sink(function (array $record) use (&$attempts, &$reclaim, $second, $secondFails): void {
            $attempts[] = $record;
            Carbon::setTestNow(Carbon::now('UTC')->addSeconds(3));
            $reclaim = $second->drain(1);
            if (! $secondFails) {
                throw new RuntimeException('first sink unavailable');
            }
        }));

        $previous = Carbon::getTestNow();
        try {
            Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
            $first->enqueue('run.failed', $payload);
            $id = $row->value('id');
            $first->drain(1);

            expect($attempts)->toBe([$payload])
                ->and($reclaim?->reclaimed)->toBe(1);
            if ($secondFails) {
                expect($reclaim->failed)->toBe(1);
                expect($row->where('id', $id)->value('last_error'))->toBe('second sink unavailable');
            } else {
                expect($recording->allRecords())->toBe([$payload])
                    ->and($row->where('id', $id)->exists())->toBeFalse();
                Exceptions::assertNotReported(QueryException::class);
            }
        } finally {
            Carbon::setTestNow($previous);
            $row->delete();
        }
    }

    public static function alternatingFailures(): void
    {
        config(['swarm.durable.relay.reservation_timeout_seconds' => 2, 'swarm.audit.outbox.max_attempts' => 3]);
        Exceptions::fake();
        $runId = (string) Str::uuid();
        $row = DB::table('swarm_audit_outbox')->where('run_id', $runId);
        $relay = self::outbox($runId, self::sink(static function (): never {
            $error = Fiber::suspend();

            throw new RuntimeException($error);
        }));
        $previous = Carbon::getTestNow();

        try {
            Carbon::setTestNow(Carbon::parse('2026-01-10 12:00:00 UTC'));
            $relay->enqueue('run.failed', ['run_id' => $runId]);
            $drain = static fn () => new Fiber(fn () => $relay->drain(1));
            $active = $drain();
            $active->start();

            // Each new relay is inside its sink when the previous emit fails.
            foreach ([1, 2] as $attempt) {
                $stamp = Carbon::now('UTC')->addSeconds(3);
                Carbon::setTestNow($stamp);
                $next = $drain();
                $next->start();
                Carbon::setTestNow($stamp->copy()->addSecond());
                $active->resume("failure {$attempt}");

                expect($row->value('reserved_at'))->toBe($stamp->toDateTimeString())
                    ->and($row->value('status'))->toBe('pending')
                    ->and((int) $row->value('attempts'))->toBe($attempt)
                    ->and($row->value('last_error'))->toBe("failure {$attempt}")
                    ->and($row->value('last_attempted_at'))->toBe(now('UTC')->toDateTimeString())
                    ->and($row->value('updated_at'))->toBe(now('UTC')->toDateTimeString())
                    ->and($active->getReturn()->failed)->toBe(1);
                $active = $next;
            }

            // This owner read attempts before the preceding failure was recorded.
            $active->resume('third failure');
            expect((int) $row->value('attempts'))->toBe(3)
                ->and($active->getReturn()->failed)->toBe(1);

            $final = $drain();
            $final->start();
            $final->resume('fourth failure');
            expect($row->value('status'))->toBe('dead_letter')
                ->and((int) $row->value('attempts'))->toBe(4)
                ->and($final->getReturn()->deadLettered)->toBe(1);
        } finally {
            Carbon::setTestNow($previous);
            $row->delete();
        }
    }

    private static function sink(Closure $emit): SwarmAuditSink
    {
        return new class($emit) implements SwarmAuditSink
        {
            public function __construct(private Closure $emit) {}

            public function emit(string $category, array $payload): void
            {
                ($this->emit)($payload);
            }
        };
    }

    private static function outbox(string $runId, SwarmAuditSink $sink): DatabaseAuditOutbox
    {
        return new class($runId, $sink) extends DatabaseAuditOutbox
        {
            public function __construct(private string $runId, SwarmAuditSink $sink)
            {
                parent::__construct(DB::connection(), app('config'), $sink, app(SwarmPersistenceCipher::class), app(SwarmCapture::class));
            }

            protected function table(): Builder
            {
                return parent::table()->where('run_id', $this->runId);
            }
        };
    }
}
