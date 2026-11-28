<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence;

use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use Closure;

/**
 * The database durable run store with a one-shot hook that runs just after an
 * ownership check passes, outside any transaction: the caller has checked its lease
 * and not yet written, so the hook can expire the lease and hand the run to a new
 * owner in between (#652).
 */
final class HookedOwnershipDurableRunStore extends DatabaseDurableRunStore
{
    public ?Closure $afterAssertOwned = null;

    public function assertOwned(string $runId, string $executionToken): void
    {
        parent::assertOwned($runId, $executionToken);

        if ($this->afterAssertOwned !== null) {
            $hook = $this->afterAssertOwned;
            $this->afterAssertOwned = null;
            $hook($runId, $executionToken);
        }
    }
}
