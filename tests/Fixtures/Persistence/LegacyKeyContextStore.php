<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence;

use BuiltByBerry\LaravelSwarm\Persistence\DatabaseContextStore;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;

/**
 * A subclass written to the v0.29.0 upgrade notes: it maps an older metadata key
 * (legacy_signals) to durable_signals in both of its locking reads, findForUpdate() and
 * findMetadataForUpdate(), and calls the parent's locking read in each.
 */
final class LegacyKeyContextStore extends DatabaseContextStore
{
    /** @var array<string, int> */
    public array $overrideReads = [];

    /** @var list<string> the DatabaseDurableRunStore methods findMetadataForUpdate() was read from */
    public array $runStoreReads = [];

    public function findForUpdate(string $runId): ?array
    {
        $this->overrideReads['findForUpdate'] = ($this->overrideReads['findForUpdate'] ?? 0) + 1;
        $row = parent::findForUpdate($runId);

        if ($row !== null) {
            $row['metadata'] = self::mapLegacy((array) ($row['metadata'] ?? []));
        }

        return $row;
    }

    public function findMetadataForUpdate(string $runId): ?array
    {
        $this->overrideReads['findMetadataForUpdate'] = ($this->overrideReads['findMetadataForUpdate'] ?? 0) + 1;

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['class'] ?? null) === DatabaseDurableRunStore::class) {
                $this->runStoreReads[] = $frame['function'];
            }
        }
        $metadata = parent::findMetadataForUpdate($runId);

        return $metadata !== null ? self::mapLegacy($metadata) : null;
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private static function mapLegacy(array $metadata): array
    {
        if (is_array($metadata['legacy_signals'] ?? null)) {
            $metadata['durable_signals'] = array_merge($metadata['legacy_signals'], (array) ($metadata['durable_signals'] ?? []));
            unset($metadata['legacy_signals']);
        }

        return $metadata;
    }
}
