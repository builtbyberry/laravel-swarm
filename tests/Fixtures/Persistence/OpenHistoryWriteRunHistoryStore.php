<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence;

use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;

/**
 * #744 — exposes the protected updateOpenHistory() so its own contract can be tested
 * directly, apart from the update() path that already supplies updated_at.
 */
final class OpenHistoryWriteRunHistoryStore extends DatabaseRunHistoryStore
{
    /**
     * @param  array<string, mixed>  $values
     */
    public function writeOpenHistory(string $runId, array $values): int
    {
        return $this->updateOpenHistory($runId, $values);
    }
}
