<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence;

use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Responses\SwarmStep;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use Closure;

/**
 * The database history store with a one-shot hook that runs just after a step's
 * history is recorded, outside any transaction: the step recorder has published the
 * step's history and not yet written its context, so the hook can close a wait (or
 * move the lease on) in between (#652).
 */
final class HookedStepRecordRunHistoryStore extends DatabaseRunHistoryStore
{
    public ?Closure $afterRecordStep = null;

    public function recordStepWithContext(string $runId, SwarmStep $step, int $ttlSeconds, ?string $executionToken, ?int $leaseSeconds, RunContext $context): void
    {
        parent::recordStepWithContext($runId, $step, $ttlSeconds, $executionToken, $leaseSeconds, $context);

        if ($this->afterRecordStep !== null) {
            $hook = $this->afterRecordStep;
            $this->afterRecordStep = null;
            $hook($runId, $executionToken);
        }
    }
}
