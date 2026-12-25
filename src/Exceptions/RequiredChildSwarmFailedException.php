<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Exceptions;

/**
 * Fails a durable run whose required child swarm failed or was cancelled. The child's run id
 * and class are recorded as their own fields on the run's failure, so they are kept when
 * failure messages are redacted or omitted.
 */
class RequiredChildSwarmFailedException extends SwarmException
{
    /**
     * @param  'failed'|'cancelled'  $childStatus
     */
    public function __construct(
        public readonly string $childRunId,
        public readonly string $childSwarmClass,
        public readonly string $childStatus,
    ) {
        parent::__construct("Required child swarm [{$childSwarmClass}] run [{$childRunId}] ".($childStatus === 'cancelled' ? 'was cancelled.' : 'failed.'));
    }

    /**
     * @return array{child_run_id: string, child_swarm_class: string}
     */
    public function failureFields(): array
    {
        return ['child_run_id' => $this->childRunId, 'child_swarm_class' => $this->childSwarmClass];
    }
}
