<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Runners;

use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Enums\CoordinationProfile;
use BuiltByBerry\LaravelSwarm\Exceptions\LostDurableLeaseException;
use BuiltByBerry\LaravelSwarm\Support\SwarmCapture;
use Throwable;

/**
 * Lease lifecycle helpers for the runner orchestrator.
 *
 * Owns the lease-seconds policy used for queued execution and the
 * coordination-run failure path that runs inside a durable lease. Lease acquisition for non-coordination paths still flows through the
 * RunHistoryStore directly because the early-return shape (race lost → abandon
 * run) is part of orchestrator flow control.
 *
 * @internal
 */
class LeaseManager
{
    public function __construct(
        protected DurableRunStore $durableRuns,
        protected SwarmCapture $capture,
    ) {}

    /**
     * Lease window for queued runs. Doubles the timeout so a worker
     * processing a long-running run has headroom before another worker
     * can reclaim the lease, with a 300s floor for very short timeouts.
     */
    public function resolveQueueLeaseSeconds(int $timeoutSeconds): int
    {
        return max($timeoutSeconds * 2, 300);
    }

    /**
     * Reclaim the durable coordination lease and mark the run failed.
     *
     * No-op when:
     *   - no durable row exists for this runId
     *   - the row is not a QueueHierarchicalParallel coordination run
     *   - the lease is held, except at step index 0, where the caller settles the run
     *     under the token already on the row
     *
     * Call it only after the run's history was failed under the queue lease: that is the
     * proof that the run is the caller's.
     */
    public function failCoordinationRunIfQueueHierarchicalParallel(string $runId, Throwable $exception): void
    {
        $fresh = $this->durableRuns->find($runId);

        if ($fresh === null || (($fresh['coordination_profile'] ?? '') !== CoordinationProfile::QueueHierarchicalParallel->value)) {
            return;
        }

        $failure = null;
        $held = $fresh['execution_token'] ?? null;

        // A replayed first fan-out that failed still has the durable lease taken to save it
        // (#756): it is taken before the transaction that rolled back. The caller has failed
        // the history under its queue lease, so the run is its own to settle. A lease that
        // has ended by now can be taken again below.
        if ((int) $fresh['next_step_index'] === 0 && is_string($held)) {
            $failure = $this->capture->failureArray($exception);

            try {
                $this->durableRuns->markFailed($runId, $held, $failure);

                return;
            } catch (LostDurableLeaseException) {
            }
        }

        $lease = self::acquireCoordinationLease($this->durableRuns, $fresh);

        if ($lease === null) {
            return;
        }

        $this->durableRuns->markFailed($runId, $lease['token'], $failure ?? $this->capture->failureArray($exception));
    }

    /**
     * Take the durable lease on a run's coordination row so a queued-hierarchical
     * continuation can settle it: at its current step, for its step timeout. Null when
     * another holder has the lease or the row cannot be leased.
     *
     * @param  array<string, mixed>  $run  The durable run row, as DurableRunStore::find() returns it.
     * @return array{token: string, step_timeout: int}|null
     */
    public static function acquireCoordinationLease(DurableRunStore $durableRuns, array $run): ?array
    {
        $stepTimeout = max(1, (int) ($run['step_timeout_seconds'] ?? 300));
        $token = $durableRuns->acquireLease((string) $run['run_id'], (int) $run['next_step_index'], $stepTimeout);

        return $token === null ? null : ['token' => $token, 'step_timeout' => $stepTimeout];
    }
}
