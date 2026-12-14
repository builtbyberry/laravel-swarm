<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence;

use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use Closure;

/**
 * #638 — runs a hook once, just after the step advancer's $afterCheck-th look for a failed
 * required child found none: the first is before the step runs, the second after it, so the
 * hook commits between that look and what the advancer does next.
 */
final class HookedRequiredChildDurableRunStore extends DatabaseDurableRunStore
{
    public ?Closure $hook = null;

    public int $afterCheck = 1;

    public function failedRequiredChild(string $runId, ?string $waitName = null): ?array
    {
        $child = parent::failedRequiredChild($runId, $waitName);

        if ($this->hook !== null && --$this->afterCheck === 0) {
            $hook = $this->hook;
            $this->hook = null;
            $hook($runId);
        }

        return $child;
    }
}
