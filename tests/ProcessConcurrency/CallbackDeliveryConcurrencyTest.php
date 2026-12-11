<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\CallbackDeliveryOutbox;
use BuiltByBerry\LaravelSwarm\Enums\CallbackSlot;
use BuiltByBerry\LaravelSwarm\Responses\SwarmTerminalContext;
use BuiltByBerry\LaravelSwarm\SwarmServiceProvider;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\Outbox\RelayClaimOverlap;
use Illuminate\Concurrency\ConcurrencyManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\SerializableClosure\SerializableClosure;
use Laravel\SerializableClosure\Serializers\Signed;

pest()->group('process-concurrency', 'skip-locked-real-db');

function callbackConcurrencyDriverSupported(): bool
{
    return in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true);
}

/**
 * Deliver one claimed callback in a child process. Two copies of this worker
 * receive the same id/token to exercise the delivery compare-and-set itself.
 */
function callbackDuplicateDeliveryWorker(int $id, string $claimToken): Closure
{
    return static function () use ($id, $claimToken): bool {
        config()->set('swarm.persistence.driver', 'database');
        config()->set('swarm.persistence.encrypt_at_rest', false);
        config()->set('swarm.callbacks.enabled', true);

        if (! app()->providerIsLoaded(SwarmServiceProvider::class)) {
            app()->register(SwarmServiceProvider::class);
        }

        app()->forgetInstance(CallbackDeliveryOutbox::class);
        app(CallbackDeliveryOutbox::class)->deliver($id, $claimToken);

        return true;
    };
}

/**
 * Build the persisted callback outside Pest's generated test-case scope so a
 * fresh child process can deserialize it without loading Pest's runtime class.
 */
function callbackDuplicateDeliveryCounter(): Closure
{
    return static function (): void {
        DB::table('swarm_callback_concurrency_counters')
            ->where('name', 'duplicate')
            ->increment('value');
    };
}

function seedPendingCallback(string $runId, ?Carbon $reservedAt = null): void
{
    DB::table('swarm_callback_deliveries')->insert([
        'run_id' => $runId,
        'slot' => 'then',
        'callback' => 'x',
        'context' => null,
        'attempts' => 0,
        'status' => 'pending',
        'last_error' => null,
        'last_attempted_at' => null,
        'reserved_at' => $reservedAt,
        'claim_token' => null,
        'available_at' => null,
        'created_at' => Carbon::now('UTC'),
        'updated_at' => Carbon::now('UTC'),
    ]);
}

beforeEach(function (): void {
    $this->previousClosureSigner = Signed::$signer;

    if (! callbackConcurrencyDriverSupported()) {
        $this->markTestSkipped(
            'Callback outbox SKIP LOCKED concurrency test requires a shared database engine that '
            .'honors FOR UPDATE SKIP LOCKED (mysql/pgsql). Current driver: '.DB::connection()->getDriverName().'.'
        );
    }

    config()->set('swarm.persistence.driver', 'database');
    config()->set('swarm.callbacks.enabled', true);
    app()->forgetInstance(CallbackDeliveryOutbox::class);
});

afterEach(function (): void {
    Signed::$signer = $this->previousClosureSigner;
});

test('overlapping callback claims queue each eligible row id once', function (int $count, bool $stale): void {
    $runId = (string) Str::uuid();
    $rows = DB::table('swarm_callback_deliveries')->where('run_id', $runId);

    try {
        for ($i = 0; $i < $count; $i++) {
            seedPendingCallback($runId, $stale ? now('UTC')->subMinutes(5) : null);
        }
        $ids = $rows->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        expect($ids)->toHaveCount($count);
        RelayClaimOverlap::check('swarm_callback_deliveries', $runId, $ids, (int) $stale);
        expect($rows->whereNotNull('claim_token')->count())->toBe($count);
    } finally {
        DB::table('swarm_callback_deliveries')->where('run_id', $runId)->delete();
    }
})->with(['partition' => [8, false], 'one stale reservation' => [1, true]]);

test('duplicate delivery jobs with one claim token execute the callback once', function (): void {
    /** @var ConcurrencyManager $concurrency */
    $concurrency = $this->app->make(ConcurrencyManager::class);

    $appKey = (string) config('app.key');
    $signingKey = str_starts_with($appKey, 'base64:')
        ? base64_decode(substr($appKey, strlen('base64:')), true)
        : $appKey;
    $environment = [
        'APP_KEY' => $appKey,
        'TESTBENCH_WORKING_PATH' => dirname(__DIR__, 2),
    ];
    $previousEnvironment = [];
    $previousClosureSigner = Signed::$signer;

    foreach ($environment as $name => $value) {
        $previousEnvironment[$name] = [
            'process' => getenv($name),
            'env_exists' => array_key_exists($name, $_ENV),
            'env' => $_ENV[$name] ?? null,
            'server_exists' => array_key_exists($name, $_SERVER),
            'server' => $_SERVER[$name] ?? null,
        ];
    }

    try {
        foreach ($environment as $name => $value) {
            putenv($name.'='.$value);
            $_ENV[$name] = $_SERVER[$name] = $value;
        }

        Schema::dropIfExists('swarm_callback_concurrency_counters');
        Schema::create('swarm_callback_concurrency_counters', function ($table): void {
            $table->string('name')->primary();
            $table->unsignedInteger('value')->default(0);
        });

        SerializableClosure::setSecretKey($signingKey);
        DB::table('swarm_callback_concurrency_counters')->insert(['name' => 'duplicate', 'value' => 0]);

        $runId = (string) Str::uuid();
        $outbox = app(CallbackDeliveryOutbox::class);
        $outbox->register($runId, CallbackSlot::Then, callbackDuplicateDeliveryCounter());
        $outbox->settle(
            $runId,
            new SwarmTerminalContext($runId, CallbackSlot::Then, 'App\\Ai\\Swarms\\ConcurrentSwarm'),
        );

        $id = (int) DB::table('swarm_callback_deliveries')
            ->where('run_id', $runId)
            ->value('id');
        $claimToken = bin2hex(random_bytes(32));
        DB::table('swarm_callback_deliveries')->where('id', $id)->update([
            'claim_token' => $claimToken,
            'reserved_at' => Carbon::now('UTC'),
        ]);

        $worker = callbackDuplicateDeliveryWorker($id, $claimToken);
        $concurrency->driver('process')->run([$worker, $worker]);

        expect(DB::table('swarm_callback_concurrency_counters')->where('name', 'duplicate')->value('value'))->toBe(1);
        expect(DB::table('swarm_callback_deliveries')->where('id', $id)->exists())->toBeFalse();
    } finally {
        Schema::dropIfExists('swarm_callback_concurrency_counters');
        Signed::$signer = $previousClosureSigner;

        foreach ($previousEnvironment as $name => $previous) {
            putenv($previous['process'] === false ? $name : $name.'='.$previous['process']);

            if ($previous['env_exists']) {
                $_ENV[$name] = $previous['env'];
            } else {
                unset($_ENV[$name]);
            }

            if ($previous['server_exists']) {
                $_SERVER[$name] = $previous['server'];
            } else {
                unset($_SERVER[$name]);
            }
        }
    }
});
