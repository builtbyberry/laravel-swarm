<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Runners\Durable;

use Closure;

/**
 * Which queued-hierarchical runs are being fanned out right now, by this process.
 *
 * A run is marked for the duration of its fan-out callback, and during() removes the mark
 * in finally. See DurableRunContext::waitPublishLease() for the lease decision.
 *
 * DurableManagerCollaboratorFactory builds one per manager graph. A graph has one
 * database connection, so a scope never speaks for a run on another connection.
 *
 * @internal
 */
class QueuedFanOutScope
{
    /**
     * @var array<string, true>
     */
    private array $runs = [];

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function during(string $runId, Closure $callback): mixed
    {
        $this->runs[$runId] = true;

        try {
            return $callback();
        } finally {
            unset($this->runs[$runId]);
        }
    }

    public function contains(string $runId): bool
    {
        return isset($this->runs[$runId]);
    }
}
