<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Support;

final class QueuedRunAcquisition
{
    private function __construct(
        public readonly string $outcome,
        public readonly ?string $executionToken = null,
        /**
         * The continuation may replay a first parallel group that was never saved (#756).
         * Only the store can know: it decided this from the durable row it locked.
         */
        public readonly bool $replaysFirstFanOut = false,
    ) {}

    public static function fresh(string $executionToken): self
    {
        return new self('fresh', $executionToken);
    }

    public static function reclaimed(string $executionToken, bool $replaysFirstFanOut = false): self
    {
        return new self('reclaimed', $executionToken, $replaysFirstFanOut);
    }

    public static function duplicateRunning(): self
    {
        return new self('duplicate_running');
    }

    /**
     * A queued-hierarchical continuation that may not start: its durable row is still
     * waiting at a boundary, paused or finished, or is at step index 0 under a live
     * durable lease. Nothing was taken and the history row was left as it was.
     */
    public static function notReleased(): self
    {
        return new self('not_released');
    }

    public static function duplicateCompleted(): self
    {
        return new self('duplicate_completed');
    }

    public static function duplicateFailed(): self
    {
        return new self('duplicate_failed');
    }

    public function acquired(): bool
    {
        return $this->outcome === 'fresh' || $this->outcome === 'reclaimed';
    }
}
