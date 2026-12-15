<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\SwarmWebhooks;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\DurableWaitAttributeSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/**
 * The signed webhook driver (#484): the timestamp's replay window follows the framework
 * clock, a missing, malformed or out-of-window timestamp is refused, a /signal request with
 * a bad signature changes nothing in durable state, and a replayed signal under the same
 * Idempotency-Key is answered as a duplicate.
 */
beforeEach(function (): void {
    config()->set('swarm.persistence.driver', 'database');
    config()->set('queue.connections.durable-test', ['driver' => 'null']);
    config()->set('swarm.durable.queue.connection', 'durable-test');
    config()->set('swarm.durable.queue.name', 'swarm-durable');

    foreach ([ContextStore::class, ArtifactRepository::class, RunHistoryStore::class, DurableRunStore::class, SwarmRunner::class, DurableSwarmManager::class] as $abstract) {
        app()->forgetInstance($abstract);
    }

    Artisan::call('migrate:fresh', ['--database' => 'testing']);

    config()->set('swarm.durable.webhooks.enabled', true);
    config()->set('swarm.durable.webhooks.auth.driver', 'signed');
    config()->set('swarm.durable.webhooks.auth.secret', 'secret');
    config()->set('swarm.durable.webhooks.auth.tolerance_seconds', 300);

    SwarmWebhooks::routes([FakeSequentialSwarm::class]);
});

/**
 * Server variables for a signed request. The signature is the correct HMAC of
 * `$timestamp.'.'.$body` under `$secret` (or of `$signedTimestamp` when given, for a request
 * sent without the timestamp header), so a refusal can only come from the check under test.
 *
 * @param  array<string, string>  $extra
 * @return array<string, string>
 */
function signedWebhookServer(?string $timestamp, string $body, string $secret = 'secret', ?string $signedTimestamp = null, array $extra = []): array
{
    $server = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_SWARM_SIGNATURE' => hash_hmac('sha256', ($signedTimestamp ?? $timestamp).'.'.$body, $secret),
    ];

    if ($timestamp !== null) {
        $server['HTTP_X_SWARM_TIMESTAMP'] = $timestamp;
    }

    return array_merge($server, $extra);
}

function signedWebhookStartBody(): string
{
    return json_encode(['input' => 'signed-webhook-task'], JSON_THROW_ON_ERROR);
}

function signedWebhookSignalBody(): string
{
    return json_encode(['approved' => true], JSON_THROW_ON_ERROR);
}

/**
 * A run of DurableWaitAttributeSwarm that has run its first step and is waiting on its
 * declared `approval_received` wait.
 */
function signedWebhookWaitingRun(): string
{
    Queue::fake();
    FakeResearcher::fake(['research-out']);
    FakeWriter::fake(['writer-out']);

    $runId = DurableWaitAttributeSwarm::make()->dispatchDurable('wait-task')->runId;
    $manager = app(DurableSwarmManager::class);

    (new AdvanceDurableSwarm($runId, 0))->handle($manager);

    expect($manager->find($runId)['status'])->toBe('waiting');

    return $runId;
}

/**
 * Every durable-state row of the run, in a stable order.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function signedWebhookDurableState(string $runId): array
{
    $state = [];

    foreach (['swarm_durable_runs', 'swarm_durable_waits', 'swarm_durable_signals', 'swarm_durable_outbox', 'swarm_contexts', 'swarm_run_histories', 'swarm_run_steps'] as $table) {
        $rows = DB::table($table)->where('run_id', $runId)->get()
            ->map(fn (object $row): array => (array) $row)
            ->sortBy(fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR))
            ->values()
            ->all();

        $state[$table] = $rows;
    }

    return $state;
}

function signedWebhookPostStart(string $body, array $server): TestResponse
{
    return test()->call('POST', '/swarm/webhooks/start/fake-sequential-swarm', [], [], [], $server, $body);
}

function signedWebhookPostSignal(string $runId, string $body, array $server): TestResponse
{
    return test()->call('POST', "/swarm/webhooks/signal/{$runId}/approval_received", [], [], [], $server, $body);
}

test('the signed timestamp window follows the framework clock, not the system clock', function () {
    $body = signedWebhookStartBody();
    $realNow = time();

    $this->travelTo(CarbonImmutable::createFromTimestamp($realNow)->addDay());

    signedWebhookPostStart($body, signedWebhookServer((string) now()->getTimestamp(), $body))
        ->assertAccepted()
        ->assertJsonStructure(['run_id']);

    $runs = DB::table('swarm_durable_runs')->count();

    signedWebhookPostStart($body, signedWebhookServer((string) $realNow, $body))
        ->assertUnauthorized();

    expect(DB::table('swarm_durable_runs')->count())->toBe($runs);
});

test('a signed timestamp is accepted up to the tolerance in either direction and refused one second past it', function () {
    $this->freezeTime();
    $body = signedWebhookStartBody();
    $now = now()->getTimestamp();

    signedWebhookPostStart($body, signedWebhookServer((string) ($now - 300), $body))->assertAccepted();
    signedWebhookPostStart($body, signedWebhookServer((string) ($now + 300), $body))->assertAccepted();

    $runs = DB::table('swarm_durable_runs')->count();
    signedWebhookPostStart($body, signedWebhookServer((string) ($now - 301), $body))->assertUnauthorized();
    expect(DB::table('swarm_durable_runs')->count())->toBe($runs);

    signedWebhookPostStart($body, signedWebhookServer((string) ($now + 301), $body))->assertUnauthorized();
    expect(DB::table('swarm_durable_runs')->count())->toBe($runs);
});

test('a correctly signed timestamp that is not all digits is refused', function () {
    $this->freezeTime();
    $body = signedWebhookStartBody();

    // Digit-prefixed, so its integer value is inside the window and its HMAC is valid:
    // only the all-digits check refuses it.
    signedWebhookPostStart($body, signedWebhookServer(now()->getTimestamp().'abc', $body))
        ->assertUnauthorized();

    expect(DB::table('swarm_durable_runs')->count())->toBe(0);
});

test('a request without a timestamp is refused even when signed over the current time', function () {
    $this->freezeTime();
    $body = signedWebhookStartBody();

    signedWebhookPostStart($body, signedWebhookServer(null, $body, signedTimestamp: (string) now()->getTimestamp()))
        ->assertUnauthorized();

    expect(DB::table('swarm_durable_runs')->count())->toBe(0);
});

test('a signal posted with a bad signature is refused and changes nothing in durable state', function () {
    $runId = signedWebhookWaitingRun();
    $body = signedWebhookSignalBody();
    $server = fn (string $secret): array => signedWebhookServer((string) now()->getTimestamp(), $body, $secret, extra: [
        'HTTP_IDEMPOTENCY_KEY' => 'approval-bad-signature',
    ]);

    $before = signedWebhookDurableState($runId);

    expect($before['swarm_durable_waits'])->toHaveCount(1)
        ->and($before['swarm_durable_waits'][0]['name'])->toBe('approval_received')
        ->and($before['swarm_durable_waits'][0]['status'])->toBe('waiting')
        ->and($before['swarm_durable_signals'])->toBe([])
        ->and($before['swarm_contexts'])->not->toBe([])
        ->and($before['swarm_run_histories'])->not->toBe([])
        ->and($before['swarm_run_steps'])->not->toBe([]);

    signedWebhookPostSignal($runId, $body, $server('wrong-secret'))->assertUnauthorized();

    expect(signedWebhookDurableState($runId))->toBe($before);

    // The same request correctly signed is accepted, so the refusal above is what kept the
    // state unchanged.
    signedWebhookPostSignal($runId, $body, $server('secret'))
        ->assertAccepted()
        ->assertJson(['accepted' => true, 'status' => 'accepted']);

    expect(signedWebhookDurableState($runId))->not->toBe($before);
});

test('a signal replayed under the same idempotency key is answered as a duplicate and recorded once', function () {
    $runId = signedWebhookWaitingRun();
    $body = signedWebhookSignalBody();
    $server = signedWebhookServer((string) now()->getTimestamp(), $body, extra: [
        'HTTP_IDEMPOTENCY_KEY' => 'approval-1',
    ]);

    signedWebhookPostSignal($runId, $body, $server)
        ->assertStatus(202)
        ->assertJson(['run_id' => $runId, 'signal' => 'approval_received', 'accepted' => true, 'duplicate' => false, 'status' => 'accepted']);

    $signals = DB::table('swarm_durable_signals')->where('run_id', $runId)->get();
    expect($signals)->toHaveCount(1)
        ->and($signals[0]->idempotency_key)->toBe('approval-1');

    $wait = (array) DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'approval_received')->first();
    expect($wait['status'])->toBe('signalled')
        ->and((int) $wait['signal_id'])->toBe((int) $signals[0]->id);

    signedWebhookPostSignal($runId, $body, $server)
        ->assertStatus(200)
        ->assertJson(['run_id' => $runId, 'signal' => 'approval_received', 'accepted' => false, 'duplicate' => true]);

    expect(DB::table('swarm_durable_signals')->where('run_id', $runId)->count())->toBe(1)
        ->and((array) DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'approval_received')->first())->toBe($wait);
});
