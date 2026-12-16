<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Commands\Concerns\CommandOverlapGuard;
use BuiltByBerry\LaravelSwarm\Commands\SwarmHealthCommand;
use BuiltByBerry\LaravelSwarm\Commands\SwarmRelayCommand;
use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\CallbackDeliveryOutbox;
use BuiltByBerry\LaravelSwarm\Contracts\CapturePolicy;
use BuiltByBerry\LaravelSwarm\Contracts\ChecksNativeStepResultStorage;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\ReadableCallbackDeliveryOutbox;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Contracts\StreamEventStore;
use BuiltByBerry\LaravelSwarm\Contracts\StreamStepCheckpointStore;
use BuiltByBerry\LaravelSwarm\Contracts\SwarmAuditSink;
use BuiltByBerry\LaravelSwarm\Enums\NativeToolFailurePolicy;
use BuiltByBerry\LaravelSwarm\Enums\RelayLane;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Memory\StreamStepCheckpoint;
use BuiltByBerry\LaravelSwarm\Persistence\CacheArtifactRepository;
use BuiltByBerry\LaravelSwarm\Persistence\CacheContextStore;
use BuiltByBerry\LaravelSwarm\Persistence\CacheRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Persistence\CacheStreamEventStore;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseStreamEventStore;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableEagerDispatcher;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Console\OutputStyle;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Connection;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class SwarmHealthRecordingCacheStore extends ArrayStore
{
    /** @var array<string, bool> */
    public static array $keys = [];

    public function put($key, $value, $seconds): bool
    {
        self::$keys[(string) $key] = true;

        return parent::put($key, $value, $seconds);
    }

    public function forget($key): bool
    {
        unset(self::$keys[(string) $key]);

        return parent::forget($key);
    }
}

class SwarmHealthFailingCacheStore extends ArrayStore
{
    public function put($key, $value, $seconds): bool
    {
        return false;
    }
}

class SwarmHealthRecordingAuditSink implements SwarmAuditSink
{
    public function emit(string $category, array $payload): void
    {
        // no-op: presence of the binding is what the health check verifies.
    }
}

class SwarmHealthNativeFailingCheckpointStore implements ChecksNativeStepResultStorage, StreamStepCheckpointStore
{
    public function record(string $runId, int $stepIndex, string $output, array $usage): void {}

    public function find(string $runId, int $stepIndex): ?StreamStepCheckpoint
    {
        return null;
    }

    public function assertNativeStepResultStorageReady(): void
    {
        throw new SwarmException('native-result readiness was checked');
    }
}

beforeEach(function (): void {
    Cache::extend('swarm-health-recording', fn (): Repository => new Repository(new SwarmHealthRecordingCacheStore));
    Cache::extend('swarm-health-failing', fn (): Repository => new Repository(new SwarmHealthFailingCacheStore));

    config()->set('cache.stores.swarm-health-recording', ['driver' => 'swarm-health-recording']);
    config()->set('cache.stores.swarm-health-failing', ['driver' => 'swarm-health-failing']);

    SwarmHealthRecordingCacheStore::$keys = [];
});

test('cache backed persistence stores assert readiness and remove probe keys', function (): void {
    config()->set('swarm.context.store', 'swarm-health-recording');
    config()->set('swarm.artifacts.store', 'swarm-health-recording');
    config()->set('swarm.history.store', 'swarm-health-recording');
    config()->set('swarm.streaming.replay.store', 'swarm-health-recording');

    app(CacheContextStore::class)->assertReady();
    app(CacheArtifactRepository::class)->assertReady();
    app(CacheRunHistoryStore::class)->assertReady();
    app(CacheStreamEventStore::class)->assertReady();

    expect(SwarmHealthRecordingCacheStore::$keys)->toBe([]);
});

test('cache backed persistence readiness fails clearly when a cache write fails', function (): void {
    config()->set('swarm.context.store', 'swarm-health-failing');

    expect(fn () => app(CacheContextStore::class)->assertReady())
        ->toThrow(SwarmException::class, 'Laravel Swarm [context] cache store [swarm-health-failing] failed to write readiness probe.');
});

test('database stream event store asserts readiness', function (): void {
    app(DatabaseStreamEventStore::class)->assertReady();

    config()->set('swarm.tables.stream_events', 'missing_swarm_stream_events');

    expect(fn () => app(DatabaseStreamEventStore::class)->assertReady())
        ->toThrow(SwarmException::class, 'Database-backed stream replay requires the [missing_swarm_stream_events] table.');
});

test('swarm health passes for cache stores without durable readiness', function (): void {
    config()->set('swarm.tables.durable', 'missing_swarm_durable_runs');

    expect(Artisan::call('swarm:health'))->toBe(0);
    expect(Artisan::output())->toContain('Context');
    expect(Artisan::output())->not->toContain('Durable runtime');
});

test('swarm health durable option verifies durable database readiness', function (): void {
    expect(Artisan::call('swarm:health', ['--durable' => true]))->toBe(0);
    expect(Artisan::output())->toContain('Durable runtime');

    config()->set('swarm.tables.durable', 'missing_swarm_durable_runs');

    expect(Artisan::call('swarm:health', ['--durable' => true]))->toBe(1);
    expect(Artisan::output())->toContain('missing_swarm_durable_runs');
});

test('swarm health parallel streaming option exercises the real provider-free process transport', function (): void {
    config()->set('concurrency.default', 'process');

    $status = Artisan::call('swarm:health', ['--parallel-streaming' => true]);
    $output = Artisan::output();
    expect($status)->toBe(0, $output);
    expect($output)
        ->toContain('Parallel live streaming')
        ->toContain('provider-free child bootstrap and authenticated loopback handshake passed');
});

test('swarm health keeps its four argument direct invocation contract', function (): void {
    $command = app(SwarmHealthCommand::class);
    $input = new ArrayInput(['--json' => true], $command->getDefinition());
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, new BufferedOutput));

    expect($command->handle(
        app(),
        app(ConfigRepository::class),
        app(Connection::class),
        app(CommandOverlapGuard::class),
    ))->toBe(0);
});

test('enabled parallel live streaming fails health when the process driver is unavailable', function (): void {
    config()->set('swarm.streaming.parallel.enabled', true);
    config()->set('concurrency.default', 'sync');

    expect(Artisan::call('swarm:health'))->toBe(1);
    expect(Artisan::output())
        ->toContain('Parallel live streaming')
        ->toContain('must resolve to the process driver');
});

test('parallel streaming health validates the effective runtime limits', function (string $key, int $value): void {
    config()->set('concurrency.default', 'process');
    config()->set($key, $value);

    expect(Artisan::call('swarm:health', ['--parallel-streaming' => true]))->toBe(1);
    expect(Artisan::output())
        ->toContain('Parallel live streaming')
        ->toContain("Invalid [{$key}] value [{$value}]");
})->with([
    ['swarm.streaming.parallel.max_branches', 0],
    ['swarm.streaming.parallel.max_frame_bytes', 1],
    ['swarm.streaming.parallel.cancel_grace_milliseconds', 20_000],
]);

test('parallel streaming readiness cannot be silently combined with audit-only mode', function (): void {
    expect(Artisan::call('swarm:health', [
        '--parallel-streaming' => true,
        '--audit' => true,
        '--json' => true,
    ]))->toBe(1);

    $payload = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($payload['ok'])->toBeFalse()
        ->and(collect($payload['checks'])->firstWhere('component', 'Command options')['details'])
        ->toContain('cannot be combined');
});

test('custom checkpoint citation notes do not bypass native-result readiness failures', function (): void {
    app()->instance(StreamStepCheckpointStore::class, new SwarmHealthNativeFailingCheckpointStore);

    expect(Artisan::call('swarm:health', ['--json' => true]))->toBe(1);
    $checkpoint = collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['checks'])
        ->firstWhere('component', 'Stream checkpoints');

    expect($checkpoint['status'])->toBe('failed')
        ->and($checkpoint['details'])->toContain('native-result readiness was checked');
});

test('swarm health reports the effective native tool-failure policy', function (): void {
    expect(Artisan::call('swarm:health'))->toBe(0);

    expect(Artisan::output())
        ->toContain('Native tool failures')
        ->toContain('effective policy=[propagate]');
});

test('swarm health warns for every value the policy cannot be read from', function (mixed $configured, string $because): void {
    // The per-failure read defaults silently on purpose -- throwing inside the
    // failure path would mask the tool's own exception -- so this row is the
    // only place an operator finds out their value was never in effect. A
    // non-string is the likelier mistake of the two:
    // SWARM_NATIVE_TOOL_FAILURE_POLICY=false arrives as a real bool.
    config()->set('swarm.native_tool_failure_policy', $configured);

    Artisan::call('swarm:health');

    expect(Artisan::output())
        ->toContain($because)
        ->toContain('effective policy=[propagate]');
})->with([
    'a typo' => ['recovery', 'is not a recognised policy'],
    'bool false, as SWARM_NATIVE_TOOL_FAILURE_POLICY=false arrives' => [false, 'is a [bool], not a policy string'],
    'bool true' => [true, 'is a [bool], not a policy string'],
    'an int' => [1, 'is a [int], not a policy string'],
    'the enum itself, not its value' => [NativeToolFailurePolicy::Recover, 'is a [BuiltByBerry\\LaravelSwarm\\Enums\\NativeToolFailurePolicy], not a policy string'],
]);

test('swarm health json output is structured', function (): void {
    expect(Artisan::call('swarm:health', ['--json' => true]))->toBe(0);

    $payload = json_decode(Artisan::output(), true);

    // 5 persistence checks + native-input readiness + 4 governed-by-default checks
    // (guardrails, audit sink, capture policy, native tool-failure policy)
    // + terminal callback delivery (a note while disabled).
    expect($payload)
        ->toBeArray()
        ->and($payload['ok'])->toBeTrue()
        ->and($payload['checks'])->toHaveCount(11)
        ->and($payload['checks'][0])->toHaveKeys(['component', 'driver', 'store', 'status', 'details']);

    // Every check — including the new governance checks — carries the same shape.
    foreach ($payload['checks'] as $check) {
        expect($check)->toHaveKeys(['component', 'driver', 'store', 'status', 'details']);
    }
});

test('disabled native-input health reports an absent table as unverifiable instead of an empty drain', function (): void {
    config()->set('swarm.persistence.driver', 'database');
    config()->set('swarm.native_inputs.enabled', false);
    config()->set('swarm.tables.native_inputs', 'missing_native_input_envelopes');

    Artisan::call('swarm:health', ['--json' => true]);
    $checks = collect(json_decode(Artisan::output(), true)['checks']);
    $native = $checks->firstWhere('component', 'Native inputs');

    expect($native['details'])->toContain('drain cannot be verified because the table is absent')
        ->and($native['details'])->toContain('pre-enable readiness');
});

test('disabled native inputs on cache persistence do not probe an unreachable database', function (): void {
    config()->set('swarm.persistence.driver', 'cache');
    config()->set('swarm.native_inputs.enabled', false);
    config()->set('swarm.native_agent_settings.enabled', false);
    config()->set('database.connections.native-health-unreachable', [
        'driver' => 'sqlite',
        'database' => base_path('missing-native-health/database.sqlite'),
        'prefix' => '',
    ]);
    config()->set('database.default', 'native-health-unreachable');
    DB::purge('native-health-unreachable');

    expect(Artisan::call('swarm:health'))->toBe(0);
    expect(Artisan::output())
        ->toContain('Native inputs')
        ->toContain('writer disabled');
});

test('configured pre-enable native-input rollout fails health when migrations are not ready', function (): void {
    config()->set('swarm.native_inputs.enabled', false);
    config()->set('swarm.native_inputs.disk', 'local');
    config()->set('swarm.persistence.driver', 'database');
    config()->set('swarm.persistence.encrypt_at_rest', true);
    config()->set('swarm.tables.native_inputs', 'missing_native_input_envelopes');

    expect(Artisan::call('swarm:health'))->toBe(1);
    expect(Artisan::output())
        ->toContain('Native inputs')
        ->toContain('pre-enable readiness')
        ->toContain('missing required columns');
});

test('native-input health reports v2 writer and drain state independently', function (): void {
    config()->set('swarm.native_inputs.enabled', true);
    config()->set('swarm.native_agent_settings.enabled', false);
    config()->set('swarm.native_inputs.disk', 'local');
    config()->set('swarm.persistence.driver', 'database');
    config()->set('swarm.persistence.encrypt_at_rest', true);

    foreach (['active', 'revoked'] as $index => $state) {
        DB::table('swarm_native_inputs')->insert([
            'id' => 'health-v2-'.$index,
            'run_id' => 'health-v2-run-'.$index,
            'format_version' => 2,
            'state' => $state,
            'payload' => 'sealed-placeholder',
            'payload_hash' => hash('sha256', 'sealed-placeholder'),
            'expires_at' => now()->addHour(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    Artisan::call('swarm:health', ['--json' => true]);
    $native = collect(json_decode(Artisan::output(), true)['checks'])->firstWhere('component', 'Native inputs');

    expect($native['details'])->toContain('v2 writer disabled')
        ->and($native['details'])->toContain('1 active and 2 total v2 envelope(s) remain')
        ->and($native['details'])->toContain('prune to zero before removing v2 readers');

    config()->set('swarm.native_inputs.enabled', false);
    config()->set('swarm.native_agent_settings.enabled', true);
    expect(Artisan::call('swarm:health'))->toBe(1);
    expect(Artisan::output())->toContain('native_agent_settings.enabled requires swarm.native_inputs.enabled');
});

test('native-input health warns about expired envelopes retained for cleanup recovery', function (): void {
    config()->set('swarm.native_inputs.enabled', true);
    config()->set('swarm.native_inputs.disk', 'local');
    config()->set('swarm.persistence.driver', 'database');
    config()->set('swarm.persistence.encrypt_at_rest', true);

    DB::table('swarm_native_inputs')->insert([
        'id' => 'health-expired-retained',
        'run_id' => 'health-expired-retained-run',
        'format_version' => 1,
        'state' => 'revoked',
        'payload' => 'undecryptable',
        'payload_hash' => hash('sha256', 'undecryptable'),
        'expires_at' => now()->subMinute(),
        'created_at' => now()->subHour(),
        'updated_at' => now()->subHour(),
    ]);

    Artisan::call('swarm:health', ['--json' => true]);
    $native = collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['checks'])
        ->firstWhere('component', 'Native inputs');

    expect($native['status'])->toBe('warning')
        ->and($native['details'])->toContain('1 expired native input envelope(s) remain unpruned');
});

test('swarm health identifies failing cache component', function (): void {
    config()->set('swarm.context.store', 'swarm-health-failing');
    app()->forgetInstance(ContextStore::class);
    app()->forgetInstance(ArtifactRepository::class);
    app()->forgetInstance(RunHistoryStore::class);
    app()->forgetInstance(StreamEventStore::class);

    expect(Artisan::call('swarm:health'))->toBe(1);
    expect(Artisan::output())
        ->toContain('Context')
        ->toContain('swarm-health-failing')
        ->toContain('failed to write readiness probe');
});

test('callback health warns about aged and stale work and reports paused counts', function (): void {
    config()->set('swarm.persistence.driver', 'database');
    config()->set('swarm.callbacks.enabled', true);
    config()->set('swarm.callbacks.reservation_timeout_seconds', 60);
    config()->set('swarm.callbacks.stale_warning_threshold_seconds', 120);
    app()->forgetInstance(CallbackDeliveryOutbox::class);
    app()->forgetInstance(ReadableCallbackDeliveryOutbox::class);

    $now = Carbon::now('UTC');
    $rows = [
        ['run_id' => 'health-registered', 'status' => 'registered', 'reserved_at' => null, 'available_at' => null],
        ['run_id' => 'health-aged', 'status' => 'pending', 'reserved_at' => null, 'available_at' => $now->copy()->subMinutes(5)],
        ['run_id' => 'health-stale-pending', 'status' => 'pending', 'reserved_at' => $now->copy()->subMinutes(5), 'available_at' => null],
        ['run_id' => 'health-stale-delivering', 'status' => 'delivering', 'reserved_at' => $now->copy()->subMinutes(5), 'available_at' => null],
        ['run_id' => 'health-dead', 'status' => 'dead_letter', 'reserved_at' => null, 'available_at' => null],
    ];

    foreach ($rows as $row) {
        DB::table('swarm_callback_deliveries')->insert($row + [
            'slot' => 'then',
            'callback' => 'x',
            'context' => null,
            'attempts' => 1,
            'last_error' => null,
            'last_attempted_at' => null,
            'claim_token' => str_contains($row['run_id'], 'stale') ? 'stale-token' : null,
            'created_at' => $now->copy()->subMinutes(5),
            'updated_at' => $now->copy()->subMinutes(5),
        ]);
    }

    Artisan::call('swarm:health', ['--json' => true]);
    $enabled = collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['checks'])
        ->firstWhere('component', 'Callback delivery');

    expect($enabled['status'])->toBe('warning')
        ->and($enabled['details'])->toContain('1 registered', '2 pending', '1 delivering', '1 dead-lettered')
        ->and($enabled['details'])->toContain('1 stale pending', '1 stale delivering', '1 aged eligible')
        ->and($enabled['details'])->toContain(SwarmRelayCommand::NOT_RUNNING_HINT)
        ->and($enabled['details'])->toContain('a worker must consume the callback queue/connection');

    config()->set('swarm.callbacks.enabled', false);
    Artisan::call('swarm:health', ['--json' => true]);
    $disabled = collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['checks'])
        ->firstWhere('component', 'Callback delivery');

    expect($disabled['details'])->toContain('delivery paused by kill switch')
        ->and($disabled['details'])->toContain('1 registered', '2 pending', '1 delivering', '1 dead-lettered');
});

test('callback health reports an undefined configured queue connection', function (bool $enabled, string $expectedStatus): void {
    config()->set('swarm.persistence.driver', 'database');
    config()->set('swarm.callbacks.enabled', $enabled);
    config()->set('swarm.callbacks.queue.connection', 'missing-callback-connection');
    config()->set('queue.connections', [
        'sync' => ['driver' => 'sync'],
    ]);
    app()->forgetInstance(CallbackDeliveryOutbox::class);
    app()->forgetInstance(ReadableCallbackDeliveryOutbox::class);

    expect(Artisan::call('swarm:health', ['--json' => true]))->toBe($enabled ? 1 : 0);
    $callback = collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['checks'])
        ->firstWhere('component', 'Callback delivery');

    expect($callback['status'])->toBe($expectedStatus)
        ->and($callback['details'])->toContain('swarm.callbacks.queue.connection')
        ->and($callback['details'])->toContain('missing-callback-connection');
})->with([
    'enabled' => [true, 'failed'],
    'disabled' => [false, 'note'],
]);

test('callback health accepts queue connections Laravel can resolve', function (string $connection, array $connections): void {
    config()->set('swarm.persistence.driver', 'database');
    config()->set('swarm.callbacks.enabled', true);
    config()->set('swarm.callbacks.queue.connection', $connection);
    config()->set('queue.connections', $connections);
    app()->forgetInstance(CallbackDeliveryOutbox::class);
    app()->forgetInstance(ReadableCallbackDeliveryOutbox::class);

    Artisan::call('swarm:health', ['--json' => true]);
    $callback = collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['checks'])
        ->firstWhere('component', 'Callback delivery');

    expect($callback['details'])->not->toContain('is not defined under queue.connections');
})->with([
    'the built-in null driver' => ['null', ['sync' => ['driver' => 'sync']]],
    'a dotted connection name' => ['tenants.callbacks', ['tenants' => ['callbacks' => ['driver' => 'sync']]]],
]);

test('callback health treats unreadable schema as informational only while callbacks are disabled', function (string $schemaState): void {
    $originalTable = config('swarm.tables.callback_deliveries');
    $table = 'callback_health_'.$schemaState;

    if ($schemaState === 'old') {
        Schema::create($table, function ($blueprint): void {
            $blueprint->id();
            $blueprint->string('run_id')->index();
            $blueprint->string('slot');
            $blueprint->text('callback');
            $blueprint->text('context')->nullable();
            $blueprint->unsignedInteger('attempts')->default(0);
            $blueprint->string('status');
            $blueprint->text('last_error')->nullable();
            $blueprint->timestamp('last_attempted_at')->nullable();
            $blueprint->timestamp('reserved_at')->nullable();
            $blueprint->timestamps();
        });
    }

    try {
        config()->set('swarm.persistence.driver', 'database');
        config()->set('swarm.tables.callback_deliveries', $table);
        config()->set('swarm.callbacks.enabled', false);
        app()->forgetInstance(CallbackDeliveryOutbox::class);
        app()->forgetInstance(ReadableCallbackDeliveryOutbox::class);

        expect(Artisan::call('swarm:health', ['--json' => true]))->toBe(0);
        $disabled = collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['checks'])
            ->firstWhere('component', 'Callback delivery');

        expect($disabled['status'])->toBe('note')
            ->and($disabled['details'])->toContain('terminal workflow callbacks disabled')
            ->and($disabled['details'])->toContain('schema not ready for callbacks');

        config()->set('swarm.callbacks.enabled', true);
        app()->forgetInstance(CallbackDeliveryOutbox::class);
        app()->forgetInstance(ReadableCallbackDeliveryOutbox::class);

        expect(Artisan::call('swarm:health', ['--json' => true]))->toBe(1);
        $enabled = collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['checks'])
            ->firstWhere('component', 'Callback delivery');

        expect($enabled['status'])->toBe('failed');
    } finally {
        config()->set('swarm.tables.callback_deliveries', $originalTable);
        Schema::dropIfExists($table);
        app()->forgetInstance(CallbackDeliveryOutbox::class);
        app()->forgetInstance(ReadableCallbackDeliveryOutbox::class);
    }
})->with(['missing', 'old']);

// ---------------------------------------------------------------------------
// swarm:health --durable active context capture check (issue #11)
// ---------------------------------------------------------------------------

describe('active context capture check', function (): void {
    test('reports ok when swarm.capture.active_context is enabled', function (): void {
        config()->set('swarm.capture.active_context', true);

        $exitCode = Artisan::call('swarm:health', ['--durable' => true]);

        expect($exitCode)->toBe(0);
        expect(Artisan::output())
            ->toContain('Active context capture')
            ->toContain('swarm.capture.active_context is enabled');
    });

    test('reports failed when swarm.capture.active_context is disabled under --durable', function (): void {
        config()->set('swarm.capture.active_context', false);

        $exitCode = Artisan::call('swarm:health', ['--durable' => true]);

        expect($exitCode)->toBe(1);
        expect(Artisan::output())
            ->toContain('Active context capture')
            ->toContain('SWARM_CAPTURE_ACTIVE_CONTEXT=true');
    });

    test('does not run without --durable', function (): void {
        config()->set('swarm.capture.active_context', false);

        $exitCode = Artisan::call('swarm:health');

        expect($exitCode)->toBe(0);
        expect(Artisan::output())->not->toContain('Active context capture');
    });
});

// ---------------------------------------------------------------------------
// swarm:health --durable outbox staleness checks (Plan 1 — graduated states)
// ---------------------------------------------------------------------------

describe('outbox staleness check', function (): void {
    beforeEach(function (): void {
        config()->set('swarm.persistence.driver', 'database');
        // Disable FK checks for the duration of these tests so we can insert
        // outbox rows with arbitrary run_ids without needing a parent run row.
        DB::statement('PRAGMA foreign_keys = OFF');
    });

    afterEach(function (): void {
        DB::statement('PRAGMA foreign_keys = ON');
    });

    test('missing outbox table returns failed status and exits 1', function (): void {
        config()->set('swarm.tables.durable_outbox', 'nonexistent_outbox_xyz');

        $exitCode = Artisan::call('swarm:health', ['--durable' => true]);

        expect($exitCode)->toBe(1);
        expect(Artisan::output())->toContain('does not exist');
    });

    test('empty outbox returns ok with "no pending rows"', function (): void {
        $exitCode = Artisan::call('swarm:health', ['--durable' => true]);

        expect($exitCode)->toBe(0);
        expect(Artisan::output())->toContain('no pending rows');
    });

    test('young unclaimed rows return ok with relay-active message', function (): void {
        // Row created just 5 seconds ago — well within the 120 s default threshold.
        DB::table('swarm_durable_outbox')->insert([
            'run_id' => (string) Str::uuid(),
            'dispatch_type' => 'step',
            'payload' => '{}',
            'queue_connection' => null,
            'queue_name' => null,
            'available_at' => now()->subSeconds(5),
            'reserved_at' => null,
            'created_at' => now()->subSeconds(5),
        ]);

        $exitCode = Artisan::call('swarm:health', ['--durable' => true]);

        expect($exitCode)->toBe(0);
        expect(Artisan::output())
            ->toContain('pending row(s), relay appears active')
            ->not->toContain('warning');
    });

    test('stale unclaimed rows produce a warning status', function (): void {
        // Insert a row with reserved_at = null and created_at well past the
        // default 2 × 60 s = 120 s staleness threshold.
        DB::table('swarm_durable_outbox')->insert([
            'run_id' => (string) Str::uuid(),
            'dispatch_type' => 'step',
            'payload' => '{}',
            'queue_connection' => null,
            'queue_name' => null,
            'available_at' => now()->subMinutes(3),
            'reserved_at' => null,
            'created_at' => now()->subMinutes(3),
        ]);

        $exitCode = Artisan::call('swarm:health', ['--durable' => true]);

        expect($exitCode)->toBe(0);
        expect(Artisan::output())->toContain('warning');
    });

    test('stale reserved rows produce a warning status (F2 regression guard)', function (): void {
        // Insert a row whose reserved_at is itself stale (relay worker died
        // between claim and dispatch). This branch is covered by the
        // orWhere('reserved_at', '<', $staleThreshold) condition introduced in
        // the F2 fix; the test would fail if that clause were reverted.
        DB::table('swarm_durable_outbox')->insert([
            'run_id' => (string) Str::uuid(),
            'dispatch_type' => 'step',
            'payload' => '{}',
            'queue_connection' => null,
            'queue_name' => null,
            'available_at' => now()->subMinutes(3),
            'reserved_at' => now()->subMinutes(3),
            'created_at' => now()->subMinutes(3),
        ]);

        $exitCode = Artisan::call('swarm:health', ['--durable' => true]);

        expect($exitCode)->toBe(0);
        expect(Artisan::output())->toContain('warning');
    });

    test('custom stale_warning_threshold_seconds overrides the default 2x formula', function (): void {
        // Set a very short threshold (10 s) so a 30 s old row triggers a warning.
        config()->set('swarm.durable.relay.stale_warning_threshold_seconds', 10);

        DB::table('swarm_durable_outbox')->insert([
            'run_id' => (string) Str::uuid(),
            'dispatch_type' => 'step',
            'payload' => '{}',
            'queue_connection' => null,
            'queue_name' => null,
            'available_at' => now()->subSeconds(30),
            'reserved_at' => null,
            'created_at' => now()->subSeconds(30),
        ]);

        $exitCode = Artisan::call('swarm:health', ['--durable' => true]);

        expect($exitCode)->toBe(0);
        expect(Artisan::output())->toContain('warning')->toContain('10s');
    });
});

// ---------------------------------------------------------------------------
// Plan 2 — Relay scheduling note
// ---------------------------------------------------------------------------

describe('relay scheduling note', function (): void {
    test('--durable output includes a Relay scheduling row with status note', function (): void {
        Artisan::call('swarm:health', ['--durable' => true]);

        expect(Artisan::output())
            ->toContain('Relay scheduling')
            ->toContain('note');
    });

    test('the relay hint names a scheduled relay and a daemon relay (#674)', function (): void {
        expect(SwarmRelayCommand::NOT_RUNNING_HINT)
            ->toContain('swarm:relay')
            ->toContain('schedule')
            ->toContain('--daemon');
    });

    test('with eager dispatch off, health reports it and says durable work advances only through the relay (#674)', function (): void {
        config()->set('swarm.durable.eager_dispatch', false);

        $exitCode = Artisan::call('swarm:health', ['--durable' => true, '--json' => true]);
        $checks = collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['checks']);
        $eager = $checks->firstWhere('component', 'Eager dispatch');
        $relay = $checks->firstWhere('component', 'Relay scheduling');

        expect($exitCode)->toBe(0)
            ->and($eager['status'])->toBe('note')
            ->and($eager['details'])->toStartWith('off')
            ->and($relay['status'])->toBe('note')
            ->and($relay['details'])->toContain('only through swarm:relay')
            ->and($relay['details'])->toContain('every minute', 'withoutOverlapping()', 'swarm:relay --daemon')
            ->and($relay['details'])->not->toContain('reclaim');
    });

    test('with eager dispatch on, health reports it and says the relay is still the recovery sweep (#674)', function (): void {
        config()->set('queue.connections.eager-health', ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default']);
        config()->set('swarm.durable.queue.connection', 'eager-health');
        config()->set('swarm.durable.eager_dispatch', true);

        $exitCode = Artisan::call('swarm:health', ['--durable' => true, '--json' => true]);
        $checks = collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['checks']);
        $eager = $checks->firstWhere('component', 'Eager dispatch');
        $relay = $checks->firstWhere('component', 'Relay scheduling');

        expect($exitCode)->toBe(0)
            ->and($eager['status'])->toBe('note')
            ->and($eager['details'])->toStartWith('on')
            ->and($eager['details'])->toContain('eager-health')
            ->and($relay['details'])->toContain('still required')
            ->and($relay['details'])->toContain('lost pushes', 'queued hierarchical resume')
            ->and($relay['details'])->toContain('every minute', 'swarm:relay --daemon')
            ->and($relay['details'])->not->toContain('only through swarm:relay');
    });

    test('with eager dispatch on over the sync driver, health says nothing is pushed eagerly (#674)', function (): void {
        config()->set('queue.connections.eager-health-sync', ['driver' => 'sync']);
        config()->set('swarm.durable.queue.connection', 'eager-health-sync');
        config()->set('swarm.durable.eager_dispatch', true);

        Artisan::call('swarm:health', ['--durable' => true, '--json' => true]);
        $checks = collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['checks']);
        $eager = $checks->firstWhere('component', 'Eager dispatch');
        $relay = $checks->firstWhere('component', 'Relay scheduling');

        expect($eager['status'])->toBe('note')
            ->and($eager['details'])->toStartWith('inactive')
            ->and($eager['details'])->toContain('sync', 'eager-health-sync')
            ->and($relay['details'])->toContain('only through swarm:relay');
    });

    test('with eager dispatch on over a failover chain that falls back to sync, health says nothing is pushed eagerly (#700)', function (): void {
        config()->set('queue.connections.eager-health-sync', ['driver' => 'sync']);
        config()->set('queue.connections.eager-health-failover', ['driver' => 'failover', 'connections' => ['eager-health-db', 'eager-health-sync']]);
        config()->set('queue.connections.eager-health-db', ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default']);
        config()->set('swarm.durable.queue.connection', 'eager-health-failover');
        config()->set('swarm.durable.eager_dispatch', true);

        Artisan::call('swarm:health', ['--durable' => true, '--json' => true]);
        $checks = collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['checks']);
        $eager = $checks->firstWhere('component', 'Eager dispatch');
        $relay = $checks->firstWhere('component', 'Relay scheduling');

        expect($eager['status'])->toBe('note')
            ->and($eager['details'])->toStartWith('inactive')
            ->and($eager['details'])->toContain('queue connection [eager-health-failover] can run a job in the pushing process, directly or through failover', 'Steps and branches using this connection wait for swarm:relay')
            ->and($relay['details'])->toContain('[eager-health-failover] advance only through swarm:relay', 'queued hierarchical resume');
    });

    test('with eager dispatch on and an empty durable connection name, health classifies and shows it as queue.default, as the runtime reads it (#700, #705)', function (string $configured): void {
        config()->set('queue.connections.eager-health-sync', ['driver' => 'sync']);
        config()->set('queue.connections.eager-health-db', ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default']);
        config()->set('queue.connections.eager-health-failover', ['driver' => 'failover', 'connections' => ['eager-health-db', 'eager-health-sync']]);
        config()->set('queue.default', 'eager-health-failover');
        config()->set('swarm.durable.queue.connection', $configured);
        config()->set('swarm.durable.eager_dispatch', true);

        Artisan::call('swarm:health', ['--durable' => true, '--json' => true]);
        $eager = collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['checks'])->firstWhere('component', 'Eager dispatch');

        expect(app(DurableEagerDispatcher::class)->directFor($configured))->toBeFalse()
            ->and($eager['details'])->toStartWith('inactive')
            ->and($eager['details'])->toContain('queue connection [eager-health-failover]');
    })->with(['an empty name' => [''], 'the name 0' => ['0']]);

    test('with eager dispatch on and an empty durable connection name over a worker default, health shows it on for queue.default (#705)', function (string $configured): void {
        config()->set('queue.connections.eager-health-db', ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default']);
        config()->set('queue.default', 'eager-health-db');
        config()->set('swarm.durable.queue.connection', $configured);
        config()->set('swarm.durable.eager_dispatch', true);

        Artisan::call('swarm:health', ['--durable' => true, '--json' => true]);
        $eager = collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['checks'])->firstWhere('component', 'Eager dispatch');

        expect(app(DurableEagerDispatcher::class)->directFor($configured))->toBeTrue()
            ->and($eager['details'])->toStartWith('on')
            ->and($eager['details'])->toContain('queue connection [eager-health-db]');
    })->with(['an empty name' => [''], 'the name 0' => ['0']]);

    test('with eager dispatch on over a deferred durable connection, health describes only that connection, not a separately routed branch connection (#705)', function (): void {
        config()->set('queue.connections.eager-health-deferred', ['driver' => 'deferred']);
        config()->set('queue.connections.eager-health-redis', ['driver' => 'redis', 'connection' => 'default', 'queue' => 'default']);
        config()->set('swarm.durable.queue.connection', 'eager-health-deferred');
        config()->set('swarm.durable.parallel.queue.connection', 'eager-health-redis');
        config()->set('swarm.durable.eager_dispatch', true);

        Artisan::call('swarm:health', ['--durable' => true, '--json' => true]);
        $checks = collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['checks']);
        $eager = $checks->firstWhere('component', 'Eager dispatch');
        $relay = $checks->firstWhere('component', 'Relay scheduling');

        expect($eager['details'])->toBe('inactive — queue connection [eager-health-deferred] can run a job in the pushing process, directly or through failover. Steps and branches using this connection wait for swarm:relay. See docs/configuration.md#durable-eager-dispatch')
            ->and($relay['details'])->toStartWith('Steps and branches routed through queue connection [eager-health-deferred] advance only through swarm:relay, which also drives queued hierarchical resume jobs')
            ->and($eager['details'].$relay['details'])->not->toContain('eager-health-redis', 'every step and branch', 'nothing is pushed eagerly');
    });

    test('exit code is 0 when only the note row is present alongside clean checks', function (): void {
        // Outbox is empty; all stores are healthy — only note rows, no failures.
        $exitCode = Artisan::call('swarm:health', ['--durable' => true]);

        expect($exitCode)->toBe(0);
    });

    test('--durable validates and reports the command overlap lease', function (): void {
        $exitCode = Artisan::call('swarm:health', ['--durable' => true, '--json' => true]);
        $payload = json_decode(Artisan::output(), true);
        $check = collect($payload['checks'])->firstWhere('component', 'Command overlap lease');

        expect($exitCode)->toBe(0)
            ->and($check['status'])->toBe('ok')
            ->and($check['details'])->toContain('3600 seconds');
    });

    test('--durable fails when the command overlap lease is unsafe', function (): void {
        config()->set('swarm.commands.overlap.store', 'array');

        $exitCode = Artisan::call('swarm:health', ['--durable' => true, '--json' => true]);
        $payload = json_decode(Artisan::output(), true);
        $check = collect($payload['checks'])->firstWhere('component', 'Command overlap lease');

        expect($exitCode)->toBe(1)
            ->and($check['status'])->toBe('failed')
            ->and($check['details'])->toContain('cannot provide the required command-level cross-process lock');
    });
});

// ---------------------------------------------------------------------------
// Plan 4 — Queue-routing mismatch detection
// ---------------------------------------------------------------------------

describe('queue routing check', function (): void {
    beforeEach(function (): void {
        config()->set('swarm.persistence.driver', 'database');
        DB::statement('PRAGMA foreign_keys = OFF');
    });

    afterEach(function (): void {
        DB::statement('PRAGMA foreign_keys = ON');
    });

    test('missing outbox table returns failed status for queue routing', function (): void {
        config()->set('swarm.tables.durable_outbox', 'nonexistent_outbox_xyz');

        $exitCode = Artisan::call('swarm:health', ['--durable' => true]);

        expect($exitCode)->toBe(1);
        // Both the staleness check and routing check report failed for a missing table.
        expect(Artisan::output())->toContain('does not exist');
    });

    test('outbox rows with known queue_connection return ok', function (): void {
        // Use the sync connection which is always present in Laravel's default config.
        DB::table('swarm_durable_outbox')->insert([
            'run_id' => (string) Str::uuid(),
            'dispatch_type' => 'step',
            'payload' => '{}',
            'queue_connection' => 'sync',
            'queue_name' => null,
            'available_at' => now()->subSeconds(5),
            'reserved_at' => null,
            'created_at' => now()->subSeconds(5),
        ]);

        Artisan::call('swarm:health', ['--durable' => true]);

        expect(Artisan::output())->toContain('all connections known');
    });

    test('outbox rows with unknown queue_connection return warning', function (): void {
        DB::table('swarm_durable_outbox')->insert([
            'run_id' => (string) Str::uuid(),
            'dispatch_type' => 'step',
            'payload' => '{}',
            'queue_connection' => 'nonexistent_queue_driver_xyz',
            'queue_name' => null,
            'available_at' => now()->subSeconds(5),
            'reserved_at' => null,
            'created_at' => now()->subSeconds(5),
        ]);

        $exitCode = Artisan::call('swarm:health', ['--durable' => true]);

        expect($exitCode)->toBe(0);
        expect(Artisan::output())
            ->toContain('Outbox queue routing')
            ->toContain('warning')
            ->toContain('unknown queue_connection');
    });

    test('outbox routing reads each stored name as the relay does and counts rows, not names, case-sensitively (#705)', function (): void {
        config()->set('queue.connections.worker', ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default']);
        config()->set('queue.connections.1', ['driver' => 'sync']);
        config()->set('queue.connections.relay-health-group', ['fast' => ['driver' => 'sync']]);
        config()->set('queue.connections.relay-health-failover', ['driver' => 'failover', 'connections' => ['worker']]);
        config()->set('queue.connections.relay-health-warm', ['driver' => 'sync']);
        app('queue')->connection('relay-health-warm');
        // Warmed, then gone from queue.connections: the manager still uses it.
        config()->set('queue.connections', Arr::except(config('queue.connections'), ['relay-health-warm', 'null', 'Worker']));

        $insert = static fn (string $connection): int => (int) DB::table('swarm_durable_outbox')->insertGetId([
            'run_id' => (string) Str::uuid(),
            'dispatch_type' => 'step',
            'payload' => '{}',
            'queue_connection' => $connection,
            'queue_name' => null,
            'available_at' => now()->subSeconds(5),
            'reserved_at' => null,
            'created_at' => now()->subSeconds(5),
        ]);

        foreach (['', '0', '1', 'null', 'relay-health-warm', 'worker', 'relay-health-group.fast'] as $resolvable) {
            $insert($resolvable);
        }

        // A dotted name that does not lead to a connection config is not a
        // connection ('worker.driver' finds the string 'database', and
        // 'relay-health-failover.connections' a list of names), so it counts.
        $unknown = [$insert('Worker'), $insert('Worker'), $insert('worker.driver'), $insert('relay-health-failover.connections')];

        Artisan::call('swarm:health', ['--durable' => true, '--json' => true]);
        $routing = collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['checks'])->firstWhere('component', 'Outbox queue routing');

        expect($routing['status'])->toBe('warning')
            ->and($routing['details'])->toStartWith('4 row(s) reference an unknown queue_connection in this process.');

        DB::table('swarm_durable_outbox')->whereIn('id', $unknown)->delete();

        Artisan::call('swarm:health', ['--durable' => true, '--json' => true]);
        $routing = collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['checks'])->firstWhere('component', 'Outbox queue routing');

        expect(DB::table('swarm_durable_outbox')->where('queue_connection', 'worker')->count())->toBe(1)
            ->and($routing['status'])->toBe('ok');
    });
});

// Runs on every database (no SQLite pragma): the grouping must keep names that
// differ only in case apart under MySQL's case-insensitive default collation.
test('outbox routing counts stored names that differ only in case separately on every database (#705)', function (): void {
    config()->set('swarm.persistence.driver', 'database');
    Artisan::call('migrate:fresh', ['--database' => 'testing']);
    config()->set('queue.connections.worker', ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default']);
    config()->set('queue.connections', Arr::except(config('queue.connections'), ['Worker']));

    // One parent run satisfies the outbox's run foreign key on every driver.
    $runId = (string) Str::uuid();
    DB::table('swarm_durable_runs')->insert([
        'run_id' => $runId,
        'swarm_class' => 'ExampleSwarm',
        'topology' => 'sequential',
        'execution_mode' => 'durable',
        'status' => 'pending',
        'next_step_index' => 0,
        'total_steps' => 1,
        'timeout_at' => now()->addHour(),
        'step_timeout_seconds' => 300,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    foreach (['Worker', 'Worker', 'worker'] as $stored) {
        DB::table('swarm_durable_outbox')->insert([
            'run_id' => $runId,
            'dispatch_type' => 'step',
            'payload' => '{}',
            'queue_connection' => $stored,
            'queue_name' => null,
            'available_at' => now()->subSeconds(5),
            'reserved_at' => null,
            'created_at' => now()->subSeconds(5),
        ]);
    }

    Artisan::call('swarm:health', ['--durable' => true, '--json' => true]);
    $routing = collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['checks'])->firstWhere('component', 'Outbox queue routing');

    expect($routing['status'])->toBe('warning')
        ->and($routing['details'])->toStartWith('2 row(s) reference an unknown queue_connection in this process.');
});

// ---------------------------------------------------------------------------
// swarm:health audit outbox checks (review F4)
// ---------------------------------------------------------------------------

describe('audit outbox checks', function (): void {
    beforeEach(function (): void {
        config()->set('swarm.persistence.driver', 'database');
    });

    test('audit outbox checks run on bare swarm:health (default-on)', function (): void {
        $exitCode = Artisan::call('swarm:health');

        expect($exitCode)->toBe(0);
        expect(Artisan::output())->toContain('Audit outbox');
    });

    test('--audit flag runs only audit checks, skips persistence and durable', function (): void {
        $exitCode = Artisan::call('swarm:health', ['--audit' => true]);

        expect($exitCode)->toBe(0);
        $output = Artisan::output();
        expect($output)->toContain('Audit outbox');
        expect($output)->not->toContain('Context');
        expect($output)->not->toContain('Stream replay');
    });

    test('audit checks skip silently on the cache driver', function (): void {
        config()->set('swarm.persistence.driver', 'cache');

        $exitCode = Artisan::call('swarm:health');

        expect($exitCode)->toBe(0);
        expect(Artisan::output())->not->toContain('Audit outbox');
    });

    test('missing audit outbox table returns failed status', function (): void {
        config()->set('swarm.tables.audit_outbox', 'nonexistent_audit_outbox_xyz');

        $exitCode = Artisan::call('swarm:health');

        expect($exitCode)->toBe(1);
        expect(Artisan::output())->toContain('Audit outbox')->toContain('does not exist');
    });

    test('stale pending audit rows produce a warning status', function (): void {
        DB::table('swarm_audit_outbox')->insert([
            'category' => 'run.failed',
            'run_id' => 'r-stale',
            'payload' => '{}',
            'attempts' => 1,
            'status' => 'pending',
            'last_error' => null,
            'last_attempted_at' => now()->subMinutes(5),
            'reserved_at' => now()->subMinutes(5),
            'created_at' => now()->subMinutes(5),
            'updated_at' => now()->subMinutes(5),
        ]);

        $exitCode = Artisan::call('swarm:health');

        expect($exitCode)->toBe(0);
        expect(Artisan::output())->toContain('staleness')->toContain('warning');
    });

    test('aged unclaimed audit rows produce a warning status (F1 — relay down before claim)', function (): void {
        // Never reserved (relay never claimed it), but old: the relay is unscheduled,
        // misrouted, or starved. Must not report "relay appears active".
        DB::table('swarm_audit_outbox')->insert([
            'category' => 'run.failed',
            'run_id' => 'r-unclaimed',
            'payload' => '{}',
            'attempts' => 0,
            'status' => 'pending',
            'last_error' => null,
            'last_attempted_at' => null,
            'reserved_at' => null,
            'created_at' => now()->subMinutes(10),
            'updated_at' => now()->subMinutes(10),
        ]);

        $exitCode = Artisan::call('swarm:health');

        expect($exitCode)->toBe(0);
        expect(Artisan::output())
            ->toContain('Audit outbox staleness')
            ->toContain('warning')
            ->toContain(SwarmRelayCommand::NOT_RUNNING_HINT)
            ->toContain('unclaimed pending row(s) aging')
            ->not->toContain('relay appears active');
    });

    test('aged unclaimed audit rows warn under a non-UTC app timezone (F1 — UTC-stored columns)', function (): void {
        // Production stores created_at via Carbon::now('UTC'); the health check must read it
        // in the same frame. Under a non-UTC default timezone a bare now() compares app-local
        // wall-clock against the UTC column and skews the boundary by the offset, hiding a
        // genuinely-aged row. This test fails if any health threshold reverts to bare now().
        $originalTz = date_default_timezone_get();
        date_default_timezone_set('America/New_York');

        try {
            DB::table('swarm_audit_outbox')->insert([
                'category' => 'run.failed',
                'run_id' => 'r-tz',
                'payload' => '{}',
                'attempts' => 0,
                'status' => 'pending',
                'last_error' => null,
                'last_attempted_at' => null,
                'reserved_at' => null,
                // UTC, exactly as DatabaseAuditOutbox stores it — well past the default 120s threshold.
                'created_at' => Carbon::now('UTC')->subMinutes(10),
                'updated_at' => Carbon::now('UTC')->subMinutes(10),
            ]);

            $exitCode = Artisan::call('swarm:health');

            expect($exitCode)->toBe(0);
            expect(Artisan::output())
                ->toContain('Audit outbox staleness')
                ->toContain('warning')
                ->toContain('unclaimed pending row(s) aging')
                ->not->toContain('relay appears active');
        } finally {
            date_default_timezone_set($originalTz);
        }
    });

    test('recent unclaimed audit rows stay ok (relay running normally)', function (): void {
        // Freshly enqueued, not yet claimed — normal between relay runs.
        DB::table('swarm_audit_outbox')->insert([
            'category' => 'run.failed',
            'run_id' => 'r-fresh',
            'payload' => '{}',
            'attempts' => 0,
            'status' => 'pending',
            'last_error' => null,
            'last_attempted_at' => null,
            'reserved_at' => null,
            'created_at' => now()->subSeconds(5),
            'updated_at' => now()->subSeconds(5),
        ]);

        $exitCode = Artisan::call('swarm:health');

        expect($exitCode)->toBe(0);
        expect(Artisan::output())
            ->toContain('Audit outbox staleness')
            ->toContain('relay appears active');
    });

    test('staleness warning reports stale-reserved and aged-unclaimed signals together (F4)', function (): void {
        // One row the relay claimed then abandoned (reservation expired)...
        DB::table('swarm_audit_outbox')->insert([
            'category' => 'run.failed',
            'run_id' => 'r-stale-reserved',
            'payload' => '{}',
            'attempts' => 1,
            'status' => 'pending',
            'last_error' => null,
            'last_attempted_at' => now()->subMinutes(5),
            'reserved_at' => now()->subMinutes(5),
            'created_at' => now()->subMinutes(5),
            'updated_at' => now()->subMinutes(5),
        ]);
        // ...and one the relay never claimed, aged past the warning threshold.
        DB::table('swarm_audit_outbox')->insert([
            'category' => 'run.failed',
            'run_id' => 'r-aged-unclaimed',
            'payload' => '{}',
            'attempts' => 0,
            'status' => 'pending',
            'last_error' => null,
            'last_attempted_at' => null,
            'reserved_at' => null,
            'created_at' => now()->subMinutes(10),
            'updated_at' => now()->subMinutes(10),
        ]);

        $exitCode = Artisan::call('swarm:health');

        expect($exitCode)->toBe(0);
        // Both signals must appear in the single joined warning detail.
        expect(Artisan::output())
            ->toContain('Audit outbox staleness')
            ->toContain('warning')
            ->toContain('stale reservations')
            ->toContain('unclaimed pending row(s) aging')
            ->toContain(SwarmRelayCommand::NOT_RUNNING_HINT);
    });

    test('dead-letter audit rows produce a warning status (Part 11 compliance signal)', function (): void {
        DB::table('swarm_audit_outbox')->insert([
            'category' => 'run.failed',
            'run_id' => 'r-dead',
            'payload' => '{}',
            'attempts' => 5,
            'status' => 'dead_letter',
            'last_error' => 'permanent failure',
            'last_attempted_at' => now()->subMinutes(1),
            'reserved_at' => null,
            'created_at' => now()->subMinutes(1),
            'updated_at' => now()->subMinutes(1),
        ]);

        $exitCode = Artisan::call('swarm:health');

        expect($exitCode)->toBe(0);
        expect(Artisan::output())
            ->toContain('dead-letter')
            ->toContain('warning')
            ->toContain('1 dead-letter row');
    });

    test('healthy audit outbox returns ok statuses', function (): void {
        $exitCode = Artisan::call('swarm:health');

        expect($exitCode)->toBe(0);
        $output = Artisan::output();
        expect($output)
            ->toContain('Audit outbox staleness')
            ->toContain('no pending rows')
            ->toContain('Audit outbox dead-letter')
            ->toContain('no dead-letter rows');
    });
});

// ---------------------------------------------------------------------------
// Fix 1 — ok/exit-code consistency (#247)
// ---------------------------------------------------------------------------

describe('json ok mirrors exit code (fix #247)', function (): void {
    beforeEach(function (): void {
        config()->set('swarm.persistence.driver', 'database');
        config()->set('swarm.capture.active_context', true);
    });

    test('healthy --durable --json run emits ok:true and exits 0', function (): void {
        $exitCode = Artisan::call('swarm:health', ['--durable' => true, '--json' => true]);

        $payload = json_decode(Artisan::output(), true);

        expect($exitCode)->toBe(0)
            ->and($payload['ok'])->toBeTrue();
    });

    test('run with only warning rows emits ok:true and exits 0', function (): void {
        // Insert a stale durable outbox row so the staleness check returns 'warning'.
        DB::statement('PRAGMA foreign_keys = OFF');
        DB::table('swarm_durable_outbox')->insert([
            'run_id' => (string) Str::uuid(),
            'dispatch_type' => 'step',
            'payload' => '{}',
            'queue_connection' => null,
            'queue_name' => null,
            'available_at' => now()->subMinutes(3),
            'reserved_at' => null,
            'created_at' => now()->subMinutes(3),
        ]);
        DB::statement('PRAGMA foreign_keys = ON');

        $exitCode = Artisan::call('swarm:health', ['--durable' => true, '--json' => true]);

        $payload = json_decode(Artisan::output(), true);

        expect($exitCode)->toBe(0)
            ->and($payload['ok'])->toBeTrue();
    });

    test('run with a failed row emits ok:false and exits 1', function (): void {
        config()->set('swarm.capture.active_context', false);

        $exitCode = Artisan::call('swarm:health', ['--durable' => true, '--json' => true]);

        $payload = json_decode(Artisan::output(), true);

        expect($exitCode)->toBe(1)
            ->and($payload['ok'])->toBeFalse();
    });
});

// ---------------------------------------------------------------------------
// Fix 2 — policy-aware audit outbox scoping (#247)
// ---------------------------------------------------------------------------

describe('policy-aware audit outbox scoping (fix #247)', function (): void {
    beforeEach(function (): void {
        config()->set('swarm.persistence.driver', 'database');
    });

    test('swallow policy with missing outbox table emits note and exits 0', function (): void {
        config()->set('swarm.audit.failure_policy', 'swallow');
        config()->set('swarm.tables.audit_outbox', 'nonexistent_audit_outbox_xyz');

        $exitCode = Artisan::call('swarm:health');

        expect($exitCode)->toBe(0);
        $output = Artisan::output();
        expect($output)
            ->toContain('Audit outbox')
            ->toContain('note')
            ->not->toContain('failed');
    });

    test('log policy with missing outbox table emits note and exits 0', function (): void {
        config()->set('swarm.audit.failure_policy', 'log');
        config()->set('swarm.tables.audit_outbox', 'nonexistent_audit_outbox_xyz');

        $exitCode = Artisan::call('swarm:health');

        expect($exitCode)->toBe(0);
        $output = Artisan::output();
        expect($output)
            ->toContain('Audit outbox')
            ->toContain('note')
            ->not->toContain('failed');
    });

    test('halt policy with missing outbox table emits note and exits 0', function (): void {
        config()->set('swarm.audit.failure_policy', 'halt');
        config()->set('swarm.tables.audit_outbox', 'nonexistent_audit_outbox_xyz');

        $exitCode = Artisan::call('swarm:health');

        expect($exitCode)->toBe(0);
        $output = Artisan::output();
        expect($output)
            ->toContain('Audit outbox')
            ->toContain('note')
            ->not->toContain('failed');
    });

    test('queue policy (default) with missing outbox table emits failed and exits 1', function (): void {
        config()->set('swarm.audit.failure_policy', 'queue');
        config()->set('swarm.tables.audit_outbox', 'nonexistent_audit_outbox_xyz');

        $exitCode = Artisan::call('swarm:health');

        expect($exitCode)->toBe(1);
        expect(Artisan::output())
            ->toContain('Audit outbox')
            ->toContain('failed');
    });

    test('dead_letter policy with missing outbox table emits failed and exits 1', function (): void {
        config()->set('swarm.audit.failure_policy', 'dead_letter');
        config()->set('swarm.tables.audit_outbox', 'nonexistent_audit_outbox_xyz');

        $exitCode = Artisan::call('swarm:health');

        expect($exitCode)->toBe(1);
        expect(Artisan::output())
            ->toContain('Audit outbox')
            ->toContain('failed');
    });

    test('note row from non-outbox policy does not flip ok to false in --json output', function (): void {
        config()->set('swarm.audit.failure_policy', 'swallow');

        $exitCode = Artisan::call('swarm:health', ['--json' => true]);

        $payload = json_decode(Artisan::output(), true);

        expect($exitCode)->toBe(0)
            ->and($payload['ok'])->toBeTrue();
    });
});

// ---------------------------------------------------------------------------
// v0.22.0 — governed-by-default checks (guardrails / audit sink / capture policy)
// ---------------------------------------------------------------------------

describe('guardrail resolution check', function (): void {
    test('reports ok with an empty-config message when no guardrails are configured', function (): void {
        $exitCode = Artisan::call('swarm:health');

        expect($exitCode)->toBe(0);
        expect(Artisan::output())
            ->toContain('Guardrails')
            ->toContain('no global guardrails configured');
    });

    test('reports ok when a configured guardrail ref resolves from the container', function (): void {
        config()->set('swarm.guardrails.input', [stdClass::class]);

        $exitCode = Artisan::call('swarm:health');

        expect($exitCode)->toBe(0);
        expect(Artisan::output())
            ->toContain('Guardrails')
            ->toContain('global guardrail ref(s) resolve');
    });

    test('reports failed and exits 1 when a configured guardrail ref is not resolvable', function (): void {
        config()->set('swarm.guardrails.step', ['Not\\A\\Real\\GuardrailClass']);

        $exitCode = Artisan::call('swarm:health');

        expect($exitCode)->toBe(1);
        expect(Artisan::output())
            ->toContain('Guardrails')
            ->toContain('failed')
            ->toContain('not resolvable');
    });
});

describe('audit sink check', function (): void {
    test('reports a note (not a failure) when the sink is the default NoOp', function (): void {
        $exitCode = Artisan::call('swarm:health');

        expect($exitCode)->toBe(0);
        expect(Artisan::output())
            ->toContain('Audit sink')
            ->toContain('NoOpSwarmAuditSink')
            ->toContain('swarm:install:audit');
    });

    test('reports ok when a real SwarmAuditSink is bound', function (): void {
        app()->singleton(SwarmAuditSink::class, SwarmHealthRecordingAuditSink::class);

        $exitCode = Artisan::call('swarm:health');

        expect($exitCode)->toBe(0);
        expect(Artisan::output())
            ->toContain('Audit sink')
            ->toContain('SwarmHealthRecordingAuditSink');
    });

    test('reports failed and exits 1 when the SwarmAuditSink binding cannot be resolved', function (): void {
        app()->bind(SwarmAuditSink::class, function (): SwarmAuditSink {
            throw new RuntimeException('audit sink binding is broken');
        });

        $exitCode = Artisan::call('swarm:health');

        expect($exitCode)->toBe(1);
        expect(Artisan::output())
            ->toContain('Audit sink')
            ->toContain('could not be resolved');
    });
});

describe('capture policy check', function (): void {
    test('reports ok when the default CapturePolicy resolves', function (): void {
        $exitCode = Artisan::call('swarm:health');

        expect($exitCode)->toBe(0);
        expect(Artisan::output())
            ->toContain('Capture policy')
            ->toContain('CapturePolicy resolves');
    });

    test('reports failed and exits 1 when the CapturePolicy binding cannot be resolved', function (): void {
        app()->bind(CapturePolicy::class, function (): CapturePolicy {
            throw new RuntimeException('capture policy binding is broken');
        });

        $exitCode = Artisan::call('swarm:health');

        expect($exitCode)->toBe(1);
        expect(Artisan::output())
            ->toContain('Capture policy')
            ->toContain('could not be resolved');
    });
});

describe('governance checks in --json output', function (): void {
    test('the governance checks appear with the standard shape in --json', function (): void {
        $exitCode = Artisan::call('swarm:health', ['--json' => true]);

        $payload = json_decode(Artisan::output(), true);

        $components = array_column($payload['checks'], 'component');

        expect($exitCode)->toBe(0)
            ->and($payload['ok'])->toBeTrue()
            ->and($components)->toContain('Guardrails')
            ->and($components)->toContain('Audit sink')
            ->and($components)->toContain('Capture policy')
            ->and($components)->toContain('Native tool failures');
    });

    test('the governance checks are skipped under --audit (audit-outbox scope only)', function (): void {
        $output = Artisan::call('swarm:health', ['--audit' => true]);

        expect($output)->toBe(0);
        expect(Artisan::output())
            ->not->toContain('Guardrails')
            ->not->toContain('Capture policy')
            ->not->toContain('Native tool failures');
    });
});

// ---------------------------------------------------------------------------
// Relay staleness is reported per lane while relay lane leases are held
// ---------------------------------------------------------------------------

test('relay staleness is reported for the stale lane only while that lane lease is held', function (RelayLane $staleLane): void {
    config()->set('swarm.persistence.driver', 'database');
    config()->set('swarm.callbacks.enabled', true);
    config()->set('swarm.callbacks.reservation_timeout_seconds', 60);
    config()->set('swarm.callbacks.stale_warning_threshold_seconds', 120);
    app()->forgetInstance(CallbackDeliveryOutbox::class);
    app()->forgetInstance(ReadableCallbackDeliveryOutbox::class);
    DB::statement('PRAGMA foreign_keys = OFF');

    $aged = Carbon::now('UTC')->subMinutes(5);

    match ($staleLane) {
        RelayLane::Durable => DB::table('swarm_durable_outbox')->insert([
            'run_id' => (string) Str::uuid(),
            'dispatch_type' => 'step',
            'payload' => '{}',
            'queue_connection' => null,
            'queue_name' => null,
            'available_at' => $aged,
            'reserved_at' => null,
            'created_at' => $aged,
        ]),
        RelayLane::Audit => DB::table('swarm_audit_outbox')->insert([
            'category' => 'run.failed',
            'run_id' => 'lane-stale-audit',
            'payload' => '{}',
            'attempts' => 1,
            'status' => 'pending',
            'last_error' => null,
            'last_attempted_at' => $aged,
            'reserved_at' => $aged,
            'created_at' => $aged,
            'updated_at' => $aged,
        ]),
        RelayLane::Callback => DB::table('swarm_callback_deliveries')->insert([
            'run_id' => 'lane-stale-callback',
            'slot' => 'then',
            'callback' => 'x',
            'context' => null,
            'status' => 'pending',
            'attempts' => 1,
            'last_error' => null,
            'last_attempted_at' => null,
            'claim_token' => null,
            'reserved_at' => null,
            'available_at' => $aged,
            'created_at' => $aged,
            'updated_at' => $aged,
        ]),
    };

    $store = Cache::store((string) config('swarm.commands.overlap.store'))->getStore();
    $lock = $store->lock($staleLane->leaseKey(), 60);
    expect($lock->get())->toBeTrue();

    try {
        Artisan::call('swarm:health', ['--durable' => true, '--json' => true]);
    } finally {
        $lock->release();
        DB::statement('PRAGMA foreign_keys = ON');
    }

    $checks = collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['checks']);
    $laneComponents = [
        RelayLane::Durable->value => 'Outbox relay',
        RelayLane::Audit->value => 'Audit outbox staleness',
        RelayLane::Callback->value => 'Callback delivery',
    ];

    foreach ($laneComponents as $lane => $component) {
        expect($checks->firstWhere('component', $component)['status'])
            ->toBe($lane === $staleLane->value ? 'warning' : 'ok', "{$component} status");
    }

    expect($checks->firstWhere('component', 'Command overlap lease')['status'])->toBe('ok');
})->with([
    'durable' => [RelayLane::Durable],
    'audit' => [RelayLane::Audit],
    'callback' => [RelayLane::Callback],
]);
