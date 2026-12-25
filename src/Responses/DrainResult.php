<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Responses;

/**
 * Result of a single DurableOutbox::drain() invocation.
 *
 * - dispatched: entries successfully dispatched to a queue driver.
 * - skipped:    entries permanently invalid (unknown dispatch_type, unknown queue_connection,
 *               or malformed payload) skipped without dispatch. Each is reported via
 *               report() so it appears in the application error tracker.
 * - failed:     valid entries whose dispatch threw: a transient error (queue driver
 *               unavailable, network blip, etc.), or a job, queue listener or payload hook
 *               that threw while the push ran the job inline. These are NOT deleted — they retain their
 *               reserved_at timestamp and become re-claimable after the configured reservation
 *               timeout. Each is reported via report() so the outage appears in the error tracker.
 * - claimed:    total rows atomically reserved in phase 1 of this drain call.
 * - reclaimed:  subset of claimed rows whose reserved_at was already set (non-null) before being
 *               overwritten — either the relay previously claimed but did not complete these
 *               entries (e.g. the relay process was killed or timed out mid-run), or the entries
 *               were written for direct dispatch and the pushed job did not settle them before
 *               the reservation went stale.
 * - reclaimedDirect: the part of reclaimed that are direct-dispatch entries reclaimed for the
 *               first time (their reservation is still the one written with the row). A pushed
 *               job settles its entry only once it holds the lease, so this counts lost pushes,
 *               queue waits longer than the reservation timeout, and jobs that found nothing to
 *               do (a cancelled, paused or already-advanced run, a duplicate). reclaimed minus
 *               reclaimedDirect is the relay-health signal.
 *
 * total() returns dispatched + skipped. Cleanup leaves any newer reservation intact. It does not include
 * failed, because failed entries remain in the outbox and are not "done".
 */
final readonly class DrainResult
{
    public function __construct(
        public int $dispatched,
        public int $skipped,
        public int $failed = 0,
        public int $claimed = 0,
        public int $reclaimed = 0,
        public int $reclaimedDirect = 0,
    ) {}

    /**
     * Total entries dispatched or skipped in this drain.
     *
     * Does not include transient failures — those entries remain in the outbox and
     * will be re-claimed after the reservation timeout. Use $failed to detect them.
     */
    public function total(): int
    {
        return $this->dispatched + $this->skipped;
    }
}
