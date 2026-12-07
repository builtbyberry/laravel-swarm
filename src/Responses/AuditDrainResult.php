<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Responses;

/**
 * Result of a single AuditOutbox::drain() invocation.
 *
 * - replayed:    records successfully re-emitted through the bound sink.
 * - dead_lettered: records that hit swarm.audit.outbox.max_attempts during this drain
 *                  and were moved to the dead-letter status.
 * - failed:      unsuccessful records this drain did not move to dead_letter,
 *                including failures after reclaim and failure-write errors.
 * - claimed:     total rows atomically reserved in phase 1 of this drain call.
 * - reclaimed:   subset of claimed rows whose reserved_at was already set before this
 *                drain — indicates a prior relay run claimed but did not complete.
 *
 * total() returns replayed + dead_lettered (successful emits and dead-letter transitions).
 */
final readonly class AuditDrainResult
{
    public function __construct(
        public int $replayed,
        public int $deadLettered = 0,
        public int $failed = 0,
        public int $claimed = 0,
        public int $reclaimed = 0,
    ) {}

    public function total(): int
    {
        return $this->replayed + $this->deadLettered;
    }
}
