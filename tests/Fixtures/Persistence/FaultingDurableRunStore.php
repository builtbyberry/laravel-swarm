<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence;

use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use Closure;

/**
 * The bundled store with a fault injected at one step of recovery's join phases, once,
 * for one run (#739). Where a step writes, the fault comes after the write, as a deadlock
 * on a later statement of the same step does.
 */
final class FaultingDurableRunStore extends DatabaseDurableRunStore
{
    /** One of: select, select-waiting, restore, find-restored, read, fail, mark, find-marked, release. */
    public ?string $faultAt = null;

    public ?string $faultFor = null;

    /** Runs in place of the step's normal continuation; it may throw. */
    public ?Closure $fault = null;

    private ?string $previous = null;

    private function reach(string $step, ?string $runId): void
    {
        if ($this->fault === null || $step !== $this->faultAt || ($runId !== null && $runId !== $this->faultFor)) {
            return;
        }

        $fault = $this->fault;
        $this->fault = null;
        $fault();
    }

    public function strandedQueuedHierarchicalJoins(?string $runId = null, ?string $swarmClass = null, int $limit = 50, int $graceSeconds = 300): array
    {
        $this->reach('select', null);

        return parent::strandedQueuedHierarchicalJoins($runId, $swarmClass, $limit, $graceSeconds);
    }

    public function recoverableWaitingJoins(?string $runId = null, ?string $swarmClass = null, int $limit = 50, int $graceSeconds = 300): array
    {
        $joins = parent::recoverableWaitingJoins($runId, $swarmClass, $limit, $graceSeconds);
        $this->reach('select-waiting', null);

        return $joins;
    }

    public function restoreStrandedQueuedHierarchicalJoin(string $runId, int $graceSeconds, callable $restoreHistory): bool
    {
        $restored = parent::restoreStrandedQueuedHierarchicalJoin($runId, $graceSeconds, function () use ($runId, $restoreHistory): bool {
            $restored = $restoreHistory();
            $this->reach('restore', $runId);

            return $restored;
        });
        $this->previous = 'restored';

        return $restored;
    }

    public function find(string $runId): ?array
    {
        $previous = $this->previous;
        $this->previous = null;

        if ($previous !== null) {
            $this->reach('find-'.$previous, $runId);
        }

        return parent::find($runId);
    }

    public function branchesFor(string $runId, ?string $parentNodeId = null): array
    {
        $this->reach('read', $runId);

        return parent::branchesFor($runId, $parentNodeId);
    }

    public function releaseWaitingRunForFailure(string $runId, int $nextStepIndex): bool
    {
        $released = parent::releaseWaitingRunForFailure($runId, $nextStepIndex);
        $this->reach('fail', $runId);

        return $released;
    }

    public function releaseWaitingRunForJoin(string $runId, int $nextStepIndex): bool
    {
        $released = parent::releaseWaitingRunForJoin($runId, $nextStepIndex);
        $this->reach('release', $runId);

        return $released;
    }

    public function markRecoveryDispatched(string $runId): void
    {
        parent::markRecoveryDispatched($runId);
        $this->reach('mark', $runId);
        $this->previous = 'marked';
    }
}
