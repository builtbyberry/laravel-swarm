<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence;

use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use Closure;

/**
 * The database durable run store with a one-shot hook that runs just after the branches
 * of one parent node are read, outside any transaction. A top-level parallel run's join
 * step reads its branches after the builder started the step and before, while they still
 * run, it writes its branch wait: a hook that closes a wait through the real manager then
 * commits between the step's builder and that write (#652).
 */
final class HookedBranchesForDurableRunStore extends DatabaseDurableRunStore
{
    public ?Closure $afterBranchesFor = null;

    public function branchesFor(string $runId, ?string $parentNodeId = null): array
    {
        $branches = parent::branchesFor($runId, $parentNodeId);

        if ($this->afterBranchesFor !== null) {
            $hook = $this->afterBranchesFor;
            $this->afterBranchesFor = null;
            $hook($runId, $parentNodeId);
        }

        return $branches;
    }
}
