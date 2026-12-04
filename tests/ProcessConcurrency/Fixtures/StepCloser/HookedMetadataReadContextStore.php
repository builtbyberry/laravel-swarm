<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\StepCloser;

use BuiltByBerry\LaravelSwarm\Persistence\DatabaseContextStore;
use Closure;

/**
 * The database context store with a one-shot hook at the start of
 * findMetadataForUpdate(), the locking read a durable step merges the wait closers' keys
 * from before it writes its context back (#652). The hook runs inside the step's write
 * transaction, after its ownership step (the guarded run-row write) and before the
 * locking read, so another process can try to take the run over in between.
 */
final class HookedMetadataReadContextStore extends DatabaseContextStore
{
    public ?Closure $beforeMetadataForUpdate = null;

    public function findMetadataForUpdate(string $runId): ?array
    {
        if ($this->beforeMetadataForUpdate !== null) {
            $hook = $this->beforeMetadataForUpdate;
            $this->beforeMetadataForUpdate = null;
            $hook($runId);
        }

        return parent::findMetadataForUpdate($runId);
    }
}
