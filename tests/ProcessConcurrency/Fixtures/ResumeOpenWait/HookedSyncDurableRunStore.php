<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\ResumeOpenWait;

use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use Closure;
use Illuminate\Support\Carbon;

/**
 * The database store with hooks in a wait release:
 *
 * - beforeAccount: after the wait-row UPDATE and before accountClosedWaits() asks for
 *   the run row — the point at which a release holds the wait row and has not yet
 *   asked for the run row (#656 moved that first run lock out of syncRunWaitSummary());
 * - beforeSync: immediately before syncRunWaitSummary(), with the run row already held.
 */
final class HookedSyncDurableRunStore extends DatabaseDurableRunStore
{
    public ?Closure $beforeSync = null;

    public ?Closure $beforeAccount = null;

    protected function accountClosedWaits(string $runId, int $closed, bool $moved = true): void
    {
        if ($this->beforeAccount !== null) {
            ($this->beforeAccount)($runId);
        }

        parent::accountClosedWaits($runId, $closed, $moved);
    }

    protected function syncRunWaitSummary(string $runId, Carbon $timestamp): void
    {
        if ($this->beforeSync !== null) {
            ($this->beforeSync)($runId);
        }

        parent::syncRunWaitSummary($runId, $timestamp);
    }
}
