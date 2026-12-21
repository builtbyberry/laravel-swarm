<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Exceptions;

/**
 * A non-durable run was started under the run ID of an existing durable run.
 *
 * Thrown by prompt(), run(), stream(), broadcast(), broadcastNow(), queue() and
 * broadcastOnQueue(), and by a queued invoke or broadcast job, before any agent runs
 * or any record is written. The durable run's history, context and callbacks are left
 * exactly as they were.
 */
final class DurableRunIdInUseException extends SwarmException
{
    public static function forRunId(string $runId): self
    {
        return new self("Run ID [{$runId}] belongs to a durable swarm run. Start this run under a new run ID.");
    }
}
