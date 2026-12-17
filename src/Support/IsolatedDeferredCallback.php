<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Support;

use Illuminate\Support\Defer\DeferredCallback;
use Illuminate\Support\Defer\DeferredCallbackCollection;

/**
 * Runs one deferred callback the relay pushed, apart from the application's other
 * defer() callbacks. Never instantiated or bound: it extends Laravel's collection
 * only so its static methods may read and write the protected `$callbacks` of the
 * application's collection. Load it only once DeferredIsolationProbe has accepted
 * the installed collection and the object in hand.
 *
 * The collection is never replaced in the container and never read through a
 * method that deduplicates or reindexes it (count(), offsetExists(), forget(), ...).
 *
 * @internal
 */
final class IsolatedDeferredCallback extends DeferredCallbackCollection
{
    private function __construct() {}

    /**
     * Run the pushed callback with every other pending callback parked, then put
     * them back. Returns false, touching nothing, when the collection does not hold
     * the callback.
     *
     * While the callback runs, the collection holds only what the job registers, so
     * a JobAttempted listener sees only the job's own callbacks. Afterwards the
     * parked callbacks keep their keys, order and names, and the job's surviving
     * callbacks follow them, as they would have without isolation.
     */
    public static function run(DeferredCallbackCollection $collection, DeferredCallback $pushed): bool
    {
        $parked = [];
        $found = false;

        foreach ($collection->callbacks as $key => $callback) {
            if ($callback === $pushed) {
                $found = true;

                continue;
            }

            $parked[$key] = $callback;
        }

        if (! $found) {
            return false;
        }

        $collection->callbacks = [];

        try {
            $pushed();
        } finally {
            $collection->callbacks = self::restored($parked, $collection->callbacks);
        }

        return true;
    }

    /**
     * The parked callbacks under their own keys, then the callbacks the job left
     * pending: a string key is written as offsetSet() writes it (replacing an
     * existing entry in place), an int key is appended. Built as a fresh array so its
     * next append index follows the largest parked int key; nothing here throws.
     *
     * @param  array<array-key, mixed>  $parked
     * @param  array<array-key, mixed>  $survivors
     * @return array<array-key, mixed>
     */
    private static function restored(array $parked, array $survivors): array
    {
        $restored = [];

        foreach ($parked as $key => $callback) {
            $restored[$key] = $callback;
        }

        foreach ($survivors as $key => $callback) {
            if (is_string($key)) {
                $restored[$key] = $callback;

                continue;
            }

            if (! array_key_exists(PHP_INT_MAX, $restored)) {
                $restored[] = $callback;

                continue;
            }

            // The next append index is taken: use the lowest unused one. Insertion
            // order still places it after the parked callbacks.
            $slot = 0;

            while (array_key_exists($slot, $restored)) {
                $slot++;
            }

            $restored[$slot] = $callback;
        }

        return $restored;
    }
}
