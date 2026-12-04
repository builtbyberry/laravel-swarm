<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Support;

/**
 * The run-context metadata a wait closer owns: a signal's payload, a closed wait's
 * outcome and a finished child's status (#652).
 *
 * A durable step loads the run context before it runs and keeps that copy for the whole
 * step. A signal, wait timeout or child outcome can close a wait in between, writing its
 * entry into these keys of the context row (each closer reads the row with a locking read
 * and writes it back). A step that then writes its own older copy back would erase that
 * entry. Before it writes, the step merges these keys from the current row into its copy:
 * the row's entry wins for the same wait or child, an entry only the step holds is kept,
 * and nothing else in the step's context is taken from the row.
 *
 * @internal
 */
final class DurableCloserOutcomes
{
    /**
     * @var list<string>
     */
    public const KEYS = ['durable_signals', 'durable_wait_outcomes', 'durable_child_runs'];

    /**
     * Merge the closer-owned keys of the persisted metadata into the context, in place.
     * Returns whether anything changed.
     *
     * @param  array<string, mixed>  $persistedMetadata
     */
    public static function mergeInto(RunContext $context, array $persistedMetadata): bool
    {
        $merged = [];

        foreach (self::KEYS as $key) {
            $persisted = $persistedMetadata[$key] ?? null;

            if (! is_array($persisted) || $persisted === []) {
                continue;
            }

            $current = is_array($context->metadata[$key] ?? null) ? $context->metadata[$key] : [];
            $value = array_replace($current, $persisted);

            if ($value !== ($context->metadata[$key] ?? null)) {
                $merged[$key] = $value;
            }
        }

        if ($merged === []) {
            return false;
        }

        $context->mergeMetadata($merged);

        return true;
    }
}
