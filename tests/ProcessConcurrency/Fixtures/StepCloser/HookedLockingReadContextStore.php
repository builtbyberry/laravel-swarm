<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\StepCloser;

use BuiltByBerry\LaravelSwarm\Persistence\DatabaseContextStore;
use Closure;

/**
 * The database context store with a one-shot hook at the start of its locking read of the
 * row (lockedRow(), behind findForUpdate() and the reads the durable writers make, #733),
 * the read before a recorded step writes its usage (#652, #726). The hook runs
 * inside the step's write transaction, after its ownership step (the guarded run-row write)
 * and before the locking read, so another process can try to take the run over in between.
 */
final class HookedLockingReadContextStore extends DatabaseContextStore
{
    public ?Closure $beforeFindForUpdate = null;

    protected function lockedRow(string $runId, array $columns = ['*']): ?object
    {
        if ($this->beforeFindForUpdate !== null) {
            $hook = $this->beforeFindForUpdate;
            $this->beforeFindForUpdate = null;
            $hook($runId);
        }

        return parent::lockedRow($runId, $columns);
    }
}
