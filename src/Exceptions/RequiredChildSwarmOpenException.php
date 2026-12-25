<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Exceptions;

/**
 * A durable run was about to complete while a child swarm it requires is still running.
 * Nothing was written: the caller checkpoints the last step instead, and the run waits.
 *
 * @internal
 */
final class RequiredChildSwarmOpenException extends SwarmException
{
    public function __construct(string $runId)
    {
        parent::__construct("Durable swarm run [{$runId}] still waits for a required child swarm.");
    }
}
