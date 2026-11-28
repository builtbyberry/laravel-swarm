<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\StepCloser;

use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use Closure;

/**
 * The database store with one-shot hooks at the start of the writes a durable step makes
 * under the run row before it merges what a wait closer committed (#652): markRunning()
 * (the builder), markFailed() and markCancelled() (the recorder's terminal writes). Each
 * hook runs inside the caller's transaction, before the store's own statements, so a hook
 * that reads the context row takes the transaction's MySQL snapshot there.
 */
final class HookedStepCloserDurableRunStore extends DatabaseDurableRunStore
{
    public ?Closure $beforeMarkRunning = null;

    public ?Closure $beforeMarkFailed = null;

    public ?Closure $beforeMarkCancelled = null;

    public function markRunning(string $runId, string $executionToken, int $currentStepIndex): void
    {
        if ($this->beforeMarkRunning !== null) {
            $hook = $this->beforeMarkRunning;
            $this->beforeMarkRunning = null;
            $hook($runId);
        }

        parent::markRunning($runId, $executionToken, $currentStepIndex);
    }

    public function markFailed(string $runId, string $executionToken, ?array $failure = null): void
    {
        if ($this->beforeMarkFailed !== null) {
            $hook = $this->beforeMarkFailed;
            $this->beforeMarkFailed = null;
            $hook($runId);
        }

        parent::markFailed($runId, $executionToken, $failure);
    }

    public function markCancelled(string $runId, string $executionToken): void
    {
        if ($this->beforeMarkCancelled !== null) {
            $hook = $this->beforeMarkCancelled;
            $this->beforeMarkCancelled = null;
            $hook($runId);
        }

        parent::markCancelled($runId, $executionToken);
    }
}
