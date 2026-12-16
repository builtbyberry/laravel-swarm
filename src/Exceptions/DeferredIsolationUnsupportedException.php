<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Exceptions;

use BuiltByBerry\LaravelSwarm\Responses\DrainResult;
use LogicException;

/**
 * Thrown by the durable outbox drain when it cannot safely identify or isolate a
 * deferred delivery on the installed Laravel. The drain stops: the affected row and
 * every later claimed row keep their reservations and can be reclaimed after the
 * reservation timeout, and earlier successful rows were cleaned up under their
 * reservation fence. $result carries what the drain did before it stopped.
 *
 * @internal
 */
final class DeferredIsolationUnsupportedException extends LogicException
{
    public function __construct(
        public readonly DrainResult $result,
        int|string $entryId,
        string $reason,
        string $laravelVersion,
    ) {
        parent::__construct(sprintf(
            'swarm:relay cannot safely deliver deferred outbox entry [%s] on Laravel [%s]: %s. The relay stopped the batch; the entry and the rest of the batch keep their reservations and can be reclaimed after swarm.durable.relay.reservation_timeout_seconds. It stops again on the next deferred row until the cause is removed: run a laravel/framework version the relay supports (pin or upgrade it) or remove a custom DeferredCallbackCollection binding or subclass; to move rows already written off deferred, point the connection each row actually uses (its stored name, or for a row stored without one the connection Laravel routes the job to: a Queue::route() for its class, a Queue::forward() for its queue, or queue.default, after any queued-resume connection override) at a worker-backed driver, since changing swarm.durable.queue.connection routes only new runs. Meanwhile drain the other lanes with swarm:relay --type=audit --type=callback.',
            $entryId,
            $laravelVersion,
            $reason,
        ));
    }
}
