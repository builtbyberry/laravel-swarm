<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence;

use BuiltByBerry\LaravelSwarm\Persistence\DatabaseContextStore;
use Closure;

/**
 * The database context store with a one-shot hook on find() for one run: the armed
 * find() reads the row, disarms, runs the hook, and returns the row it read first. A
 * durable step's advance loads its context with find(); a hook that closes a wait
 * through the real manager then commits after the step took its copy and before the
 * step's builder starts it (#652). The hook's own reads find the store disarmed.
 */
final class ArmedFindContextStore extends DatabaseContextStore
{
    private ?string $armedRunId = null;

    private ?Closure $hook = null;

    public function arm(string $runId, Closure $hook): void
    {
        $this->armedRunId = $runId;
        $this->hook = $hook;
    }

    public function armed(): bool
    {
        return $this->hook !== null;
    }

    public function find(string $runId): ?array
    {
        if ($this->hook === null || $this->armedRunId !== $runId) {
            return parent::find($runId);
        }

        $row = parent::find($runId);
        $hook = $this->hook;
        $this->hook = null;
        $this->armedRunId = null;
        $hook($runId);

        return $row;
    }
}
