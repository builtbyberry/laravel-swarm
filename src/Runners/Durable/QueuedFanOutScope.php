<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Runners\Durable;

use Closure;

/**
 * Which queued-hierarchical runs are being fanned out right now, by this process.
 *
 * QueuedHierarchicalDurableCoordinator::enter() runs its transaction's callback inside
 * during(). A wait published while it runs is part of that fan-out, and
 * DurableRunContext::waitPublishLease() then leaves the history lease alone.
 *
 * DurableManagerCollaboratorFactory builds one per manager graph. A graph has one
 * database connection, so a scope never speaks for a run on another connection. The mark
 * ends with the callback, however it ends: a queue worker reuses the process.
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
