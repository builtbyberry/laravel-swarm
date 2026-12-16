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
     * Whether QueueManager::connection() would refuse this stored name as not
     * configured. A falsy name ('' or '0') means queue.default and is not checked
     * here: the job is built with no connection, so the bus applies the routes and
     * the default. The reserved name `null` is the null driver. A connection the
     * manager has already resolved is used as it is, even when its config has since
     * gone. Otherwise the name is refused only when queue.connections has no entry for
     * it; a malformed entry is left to the push, which throws there too.
     */
    public static function unresolvable(?string $stored, ConfigRepository $config, ?QueueManager $queues): bool
    {
        $name = $stored ?: null;

        if ($name === null || $name === 'null') {
            return false;
        }

        if ($queues !== null && $queues->connected($name)) {
            return false;
        }

        return $config->get("queue.connections.{$name}") === null;
    }
}
