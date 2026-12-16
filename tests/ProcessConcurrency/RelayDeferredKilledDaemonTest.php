<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Commands\SwarmRelayCommand;
use BuiltByBerry\LaravelSwarm\Contracts\DurableOutbox;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableOutbox;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableJobDispatcher;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\SwarmServiceProvider;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\Outbox\ScopesOutboxRun;
use BuiltByBerry\LaravelSwarm\Tests\Support\DurableRelayReclaim;
use Illuminate\Bus\BusServiceProvider;
use Illuminate\Bus\Dispatcher;
use Illuminate\Concurrency\ConcurrencyManager;
use Illuminate\Console\Signals;
use Illuminate\Contracts\Bus\Dispatcher as DispatcherContract;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Ai\AiServiceProvider;
use Symfony\Component\Process\Exception\ProcessSignaledException;

/**
 * #705 test 17: a relay daemon killed while a deferred continuation runs inside its
 * drain leaves the row reserved, and a later supported drain reclaims and delivers it.
 */
// Tagged `skip-locked-real-db`: the child processes need a shared MySQL or Postgres database.
pest()->group('process-concurrency', 'skip-locked-real-db');

function relayDeferredKilledConfigure(): void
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

/**
 * The relay daemon. Its durable outbox only sees $runId's rows. The continuation's
 * JobProcessing listener announces itself and then blocks before the handler runs,
 * until the controller kills this process.
 */
function relayDeferredKilledDaemon(string $root, string $runId): Closure
{
    return static function () use ($root, $runId): array {
        foreach ([BusServiceProvider::class, AiServiceProvider::class, SwarmServiceProvider::class] as $provider) {
            if (! app()->providerIsLoaded($provider)) {
                app()->register($provider);
            }
        }

        // The child process does not load this file's functions: configure inline.
        config()->set('swarm.persistence.driver', 'database');
        config()->set('swarm.persistence.encrypt_at_rest', false);
        config()->set('queue.connections.durable-test', ['driver' => 'null']);
        config()->set('queue.connections.swarm-deferred', ['driver' => 'deferred']);
        config()->set('swarm.durable.queue.connection', 'durable-test');
        config()->set('swarm.durable.eager_dispatch', false);
        app()->instance(DispatcherContract::class, new Dispatcher(app(), static fn ($connection = null) => app('queue')->connection($connection)));
        config()->set('cache.stores.relay-deferred-killed', ['driver' => 'file', 'path' => $root.'/cache']);
        config()->set('cache.default', 'relay-deferred-killed');
        config()->set('swarm.commands.overlap.store', 'relay-deferred-killed');

        // The provider registers late in this worker, after Artisan booted.
        app(ConsoleKernel::class)->registerCommand(app(SwarmRelayCommand::class));
        // Workers boot as a unit-test environment, where Laravel disables traps.
        Signals::resolveAvailabilityUsing(static fn (): bool => true);

        $outbox = new class(DB::connection(), config(), app(DurableJobDispatcher::class)) extends DatabaseDurableOutbox
        {
            use ScopesOutboxRun;
        };
        $outbox->runId = $runId;
        app()->instance(DurableOutbox::class, $outbox);

        Event::listen(JobProcessing::class, static function (JobProcessing $event) use ($root, $runId): void {
            $command = unserialize($event->job->payload()['data']['command']);

            if (! $command instanceof AdvanceDurableSwarm || $command->runId !== $runId) {
                return;
            }

            file_put_contents($root.'/in-job', json_encode(['pid' => getmypid(), 'connection' => $event->connectionName]));
            $deadline = microtime(true) + 25.0;

            while (microtime(true) < $deadline) {
                usleep(10_000);
            }

            throw new RuntimeException('The relay daemon was not killed inside the deferred job.');
        });

        Artisan::call('swarm:relay', ['--daemon' => true, '--type' => ['step'], '--max-time' => 30, '--memory' => 0]);

        return ['exited' => true];
    };
}

/**
 * Waits for the daemon to block inside the continuation, records what an
 * independent connection sees, then kills the daemon.
 */
function relayDeferredKilledController(string $root, int $rowId, string $runId): Closure
{
    return static function () use ($root, $rowId, $runId): array {
        $deadline = microtime(true) + 25.0;

        while (! is_file($root.'/in-job')) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException("Timed out waiting for the deferred job barrier [{$root}].");
            }

            usleep(10_000);
        }

        $seen = json_decode((string) file_get_contents($root.'/in-job'), true);
        $row = DB::table('swarm_durable_outbox')->where('id', $rowId)->first();
        $run = DB::table('swarm_durable_runs')->where('run_id', $runId)->first(['execution_token', 'leased_until', 'next_step_index']);

        $observed = [
            'row_reserved_at' => $row?->reserved_at,
            'run' => (array) $run,
        ];
        // The killed daemon fails the pool, so the parent reads this from the file.
        file_put_contents($root.'/observed', json_encode($observed));
        posix_kill((int) $seen['pid'], SIGKILL);

        return $observed;
    };
}

beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('Requires a shared MySQL or PostgreSQL database.');
    }

    if (! extension_loaded('pcntl') || ! extension_loaded('posix')) {
        $this->markTestSkipped('swarm:relay --daemon process tests require pcntl and posix.');
    }

    $this->relayDeferredRoot = sys_get_temp_dir().'/laravel-swarm-relay-deferred-'.bin2hex(random_bytes(8));
    mkdir($this->relayDeferredRoot.'/cache', 0777, true);
});

afterEach(function (): void {
    if (isset($this->relayDeferredRoot)) {
        (new Filesystem)->deleteDirectory($this->relayDeferredRoot);
    }
});

test('a relay daemon killed inside a deferred continuation leaves its row reserved, and a later drain reclaims and delivers it once', function (): void {
    relayDeferredKilledConfigure();
    config()->set('swarm.durable.relay.reservation_timeout_seconds', 2);
    // Longer than a second: a step that starts and finishes within one second trips
    // the pre-existing MySQL history-lease bug (release finding MYSQL-LEASE).
    FakeResearcher::fake(static function (): string {
        usleep(1_100_000);

        return 'research-out';
    });
    $writes = 0;
    FakeWriter::fake(static function () use (&$writes): string {
        $writes++;
        usleep(1_100_000);

        return 'writer-out';
    });

    $runId = FakeSequentialSwarm::make()->dispatchDurable('killed-daemon')->runId;

    try {
        (new AdvanceDurableSwarm($runId, 0))->handle(app(DurableSwarmManager::class));
        $rowId = (int) DB::table('swarm_durable_outbox')->where('run_id', $runId)->sole()->id;
        DB::table('swarm_durable_outbox')->where('id', $rowId)->update(['queue_connection' => 'swarm-deferred']);
        $before = (array) DB::table('swarm_durable_runs')->where('run_id', $runId)->first(['execution_token', 'leased_until', 'next_step_index']);
        $root = $this->relayDeferredRoot;

        try {
            app(ConcurrencyManager::class)->driver('process')->run([
                relayDeferredKilledDaemon($root, $runId),
                relayDeferredKilledController($root, $rowId, $runId),
            ], 60);
            $this->fail('The killed daemon should have failed its process.');
        } catch (ProcessSignaledException $exception) {
            // The pool reports the killed daemon; the controller's observations are read from its file.
            expect($exception->getSignal())->toBe(SIGKILL);
        }

        $seen = json_decode((string) file_get_contents($root.'/in-job'), true);
        $observed = json_decode((string) file_get_contents($root.'/observed'), true);
        $reservedAt = DB::table('swarm_durable_outbox')->where('id', $rowId)->value('reserved_at');

        // While the daemon sat inside the job: a committed reservation, and no step lease taken.
        expect($seen['connection'])->toBe('swarm-deferred')
            ->and($observed['row_reserved_at'])->not->toBeNull()
            ->and($observed['run'])->toEqual($before)
            // After the kill and reap: the same row, with the same reservation.
            ->and($reservedAt)->toBe($observed['row_reserved_at'])
            ->and((array) DB::table('swarm_durable_runs')->where('run_id', $runId)->first(['execution_token', 'leased_until', 'next_step_index']))->toEqual($before)
            ->and((int) $before['next_step_index'])->toBe(1);

        // After the stale threshold, a fresh supported drain in this process reclaims it.
        $processing = [];
        Event::listen(JobProcessing::class, static function (JobProcessing $event) use (&$processing, $runId): void {
            $command = unserialize($event->job->payload()['data']['command']);

            if ($command instanceof AdvanceDurableSwarm && $command->runId === $runId) {
                $processing[] = $event->connectionName;
            }
        });
        $this->travel(5)->seconds();
        $outbox = new class(DB::connection(), config(), app(DurableJobDispatcher::class)) extends DatabaseDurableOutbox
        {
            use ScopesOutboxRun;
        };
        $outbox->runId = $runId;

        $result = $outbox->drain([], 100);

        expect($result->reclaimed)->toBe(1)
            ->and($result->dispatched)->toBe(1)
            ->and($processing)->toBe(['swarm-deferred'])
            ->and($writes)->toBe(1)
            ->and((int) DB::table('swarm_durable_runs')->where('run_id', $runId)->value('next_step_index'))->toBe(2)
            ->and(DB::table('swarm_durable_outbox')->where('id', $rowId)->exists())->toBeFalse();
    } finally {
        DurableRelayReclaim::cleanRuns($runId);
    }
});
