<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Exceptions;

use BuiltByBerry\LaravelSwarm\Responses\DrainResult;
use LogicException;

/**
 * Thrown by DurableOutbox::drain() when it cannot safely identify or isolate a
 * deferred delivery on the installed Laravel. The drain stops without running the
 * job's deferred callback, which it disarms: the affected row and every later claimed row keep their reservations and can
 * be reclaimed after the reservation timeout, and earlier successful rows were
 * cleaned up under their reservation fence.
 *
 * $result carries what the drain did before it stopped, $entryId the outbox entry it
 * stopped at, and $connection the queue connection Laravel sent that entry's job to,
 * read from the queue that accepted the push (null when the push does not show it).
 * Construct it only in the outbox; the constructor is not part of the public surface.
 */
final class DeferredIsolationUnsupportedException extends LogicException
{
    public function __construct(
        public readonly DrainResult $result,
        public readonly int|string $entryId,
        string $reason,
        string $laravelVersion,
        public readonly ?string $connection = null,
    ) {
        $route = $connection === null
            ? 'The queue connection Laravel sent this job to could not be read from the push; find it as described under "When the relay stops on a deferred row" in docs/maintenance.md, and point it at a worker-backed driver.'
            : "Laravel sent this job to queue connection [{$connection}] (driver deferred); point [{$connection}] at a worker-backed driver.";

        parent::__construct(sprintf(
            'swarm:relay cannot safely deliver deferred outbox entry [%s] on Laravel [%s]: %s. The relay did not run the deferred callback of the job, disarmed it and stopped the batch; the entry and the rest of the batch keep their reservations and can be reclaimed after swarm.durable.relay.reservation_timeout_seconds. %s Or remove the cause: run a laravel/framework version the relay supports, or remove a custom DeferredCallbackCollection binding or subclass. Until then the relay stops at every deferred row. Changing swarm.durable.queue.connection routes only new runs.',
            $entryId,
            $laravelVersion,
            $reason,
            $route,
        ));
    }
}
