<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\StepCloser;

use BuiltByBerry\LaravelSwarm\Persistence\DatabaseContextStore;
use Closure;

/**
 * The database context store with a one-shot hook at the start of findForUpdate(), the
 * locking read of the row a recorded step writes its usage to (#652, #726). The hook runs
 * inside the step's write transaction, after its ownership step (the guarded run-row write)
 * and before the locking read, so another process can try to take the run over in between.
 */
final class HookedLockingReadContextStore extends DatabaseContextStore
{
    public ?Closure $beforeFindForUpdate = null;

    public function findForUpdate(string $runId): ?array
    {
        if ($this->beforeFindForUpdate !== null) {
            $hook = $this->beforeFindForUpdate;
            $this->beforeFindForUpdate = null;
            $hook($runId);
        }

        return parent::findForUpdate($runId);
    }
}
