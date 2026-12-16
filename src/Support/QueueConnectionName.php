<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Support;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Queue\QueueManager;

/**
 * Reads a stored queue connection name as Laravel's QueueManager does, for the
 * relay and swarm:health alike.
 *
 * @internal
 */
final class QueueConnectionName
{
    /**
     * The connection name a stored value selects: a falsy name ('' or '0') means
     * queue.default, as QueueManager::connection() reads it, and is returned as null.
     */
    public static function normalize(?string $stored): ?string
    {
        return $stored ?: null;
    }

    /**
     * Whether QueueManager::connection() would refuse this stored name as not
     * configured. A falsy name ('' or '0') means queue.default and is not checked
     * here: the job is built with no connection, so the bus applies the routes and
     * the default. The reserved name `null` is the null driver. A connection the
     * manager has already resolved is used as it is, even when its config has since
     * gone. Otherwise the name is refused when queue.connections has no entry for it,
     * read with Laravel's dot-notation lookup. A name containing a dot that leads to
     * something other than a connection's config array (such as `redis.driver`, the
     * driver string inside the `redis` entry) is refused too: Laravel would fail on it
     * on every push. A dotted name that leads to a config array (`tenant.fast` under
     * a `tenant` group) is a connection Laravel resolves, and is kept. A malformed
     * entry under an undotted name is still left to the push, which throws there too.
     */
    public static function unresolvable(?string $stored, ConfigRepository $config, ?QueueManager $queues): bool
    {
        $name = self::normalize($stored);

        if ($name === null || $name === 'null') {
            return false;
        }

        if ($queues !== null && $queues->connected($name)) {
            return false;
        }

        $entry = $config->get("queue.connections.{$name}");

        if (str_contains($name, '.')) {
            return ! is_array($entry);
        }

        return $entry === null;
    }
}
