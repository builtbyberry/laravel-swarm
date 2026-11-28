<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Fixtures\OpenWaitCount;

use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use Closure;

/**
 * SQLite stand-in for an older MySQL REPEATABLE READ snapshot (#656): while $staleScan is
 * set, the summary scan returns the row it gives instead of reading the wait table, so a
 * test can show the scan a wait that has already closed. The run's locked count and the
 * decision stay real.
 */
class StaleScanDurableRunStore extends DatabaseDurableRunStore
{
    /** @var (Closure(string): ?object)|null */
    public ?Closure $staleScan = null;

    protected function latestOpenWait(string $runId): ?object
    {
        if ($this->staleScan !== null) {
            return ($this->staleScan)($runId);
        }

        return parent::latestOpenWait($runId);
    }
}
