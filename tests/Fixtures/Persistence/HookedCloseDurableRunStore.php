<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence;

use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use Closure;
use Illuminate\Support\Carbon;

/**
 * #653 — runs a hook once, when a closer has taken its timestamp and reaches the run's
 * wait summary (syncRunWaitSummary()), before the parent decides the release.
 */
final class HookedCloseDurableRunStore extends DatabaseDurableRunStore
{
    public ?Closure $beforeSync = null;

    protected function syncRunWaitSummary(string $runId, Carbon $timestamp): void
    {
        if ($this->beforeSync !== null) {
            $hook = $this->beforeSync;
            $this->beforeSync = null;
            $hook($runId);
        }

        parent::syncRunWaitSummary($runId, $timestamp);
    }
}
