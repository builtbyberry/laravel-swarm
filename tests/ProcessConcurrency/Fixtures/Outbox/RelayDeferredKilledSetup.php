<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\Outbox;

use Illuminate\Bus\Dispatcher;
use Illuminate\Contracts\Bus\Dispatcher as DispatcherContract;

/**
 * The queue and persistence setup RelayDeferredKilledDaemonTest shares between the
 * parent and the daemon child. A child process loads autoloaded classes but not the
 * test file's own functions, so both call this one copy.
 */
final class RelayDeferredKilledSetup
{
    public static function configure(): void
    {
        config()->set('swarm.persistence.driver', 'database');
        config()->set('swarm.persistence.encrypt_at_rest', false);
        config()->set('queue.connections.durable-test', ['driver' => 'null']);
        config()->set('queue.connections.swarm-deferred', ['driver' => 'deferred']);
        config()->set('swarm.durable.queue.connection', 'durable-test');
        config()->set('swarm.durable.eager_dispatch', false);

        // The bus a Laravel application has: it queues through the queue manager.
        app()->instance(DispatcherContract::class, new Dispatcher(app(), static fn ($connection = null) => app('queue')->connection($connection)));
    }
}
