<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Exceptions\RequiredChildSwarmFailedException;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\SwarmServiceProvider;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Illuminate\Concurrency\ConcurrencyManager;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\AiServiceProvider;

/**
 * A parent whose required child is cancelled while its other wait closes and a new one opens
 * (#716), on a real engine: whichever commits first, the parent fails, and no agent of it runs.
 * Everything is scoped to its own runs: the database is shared and not refreshed.
 */
pest()->group('process-concurrency', 'skip-locked-real-db');

const REQUIRED_CHILD_RACES = 25;

beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('#716 real-engine cases require a shared mysql/pgsql connection; current driver: '.DB::connection()->getDriverName().'.');
    }

    config()->set('swarm.persistence.driver', 'database');
    config()->set('swarm.durable.queue.connection', 'durable-test');
    $this->races = [];

    foreach (range(1, REQUIRED_CHILD_RACES) as $ignored) {
        $parentRunId = FakeSequentialSwarm::make()->dispatchDurable('parent')->runId;
        $childRunId = RunContext::newRunId();
        app(DurableSwarmManager::class)->dispatchChildSwarm($parentRunId, FakeSequentialSwarm::class, new RunContext($childRunId, 'child task'), required: true);
        app(DurableSwarmManager::class)->wait($parentRunId, 'approval');
        $this->races[$parentRunId] = $childRunId;
    }
});

afterEach(function (): void {
    foreach (array_keys($this->races ?? []) as $parentRunId) {
        if (app(DurableRunStore::class)->find($parentRunId)['finished_at'] === null) {
            app(DurableSwarmManager::class)->cancel($parentRunId);
        }
    }
});

/**
 * @param  array<string, string>  $races
 * @return Closure(): array{prompts: int, errors: array<int, string>}
 */
function requiredChildRace(string $role, array $races, float $startAt): Closure
{
    return static function () use ($role, $races, $startAt): array {
        config()->set('swarm.persistence.driver', 'database');
        config()->set('queue.connections.durable-test', ['driver' => 'null']);
        config()->set('swarm.durable.queue.connection', 'durable-test');

        foreach ([AiServiceProvider::class, SwarmServiceProvider::class] as $provider) {
            if (! app()->providerIsLoaded($provider)) {
                app()->register($provider);
            }
        }

        $seen = (object) ['prompts' => 0];
        FakeResearcher::fake(function () use ($seen): string {
            $seen->prompts++;

            return 'research-out';
        });
        $manager = app(DurableSwarmManager::class);
        DB::select('select 1');
        $errors = [];
        $race = 0;

        foreach ($races as $parentRunId => $childRunId) {
            usleep((int) max(0, ($startAt + 0.2 * $race++ - microtime(true)) * 1_000_000));

            try {
                match ($role) {
                    'child' => $manager->cancel($childRunId),
                    'closer' => $manager->signal($parentRunId, 'approval'),
                    'opener' => $manager->wait($parentRunId, 'late'),
                };
            } catch (Throwable $exception) {
                $errors[] = $role.' '.$exception::class.' '.mb_substr($exception->getMessage(), 0, 120);
            }

            try {
                // The step job each close queues.
                (new AdvanceDurableSwarm($parentRunId, 0))->handle($manager);
            } catch (Throwable $exception) {
                $errors[] = $role.' job '.$exception::class.' '.mb_substr($exception->getMessage(), 0, 120);
            }
        }

        return ['prompts' => $seen->prompts, 'errors' => $errors];
    };
}

test('a parent fails whatever its other waits do while its required child ends (#716)', function (): void {
    $startAt = microtime(true) + 3;
    $results = app(ConcurrencyManager::class)->driver('process')->run(array_map(
        fn (string $role): Closure => requiredChildRace($role, $this->races, $startAt),
        ['child', 'closer', 'opener'],
    ));
    $store = app(DurableRunStore::class);
    $ended = array_map(fn (string $parentRunId): string => $store->find($parentRunId)['status'].' '.($store->find($parentRunId)['failure']['class'] ?? ''), array_keys($this->races));

    expect(array_unique($ended))->toBe(['failed '.RequiredChildSwarmFailedException::class])
        ->and(array_column($results, 'prompts'))->toBe([0, 0, 0]);

    // The other two really took part: a signal closes nothing once the parent has failed.
    $waits = DB::table('swarm_durable_waits')->whereIn('run_id', array_keys($this->races));
    expect((clone $waits)->where('name', 'approval')->where('status', 'signalled')->count())->toBeGreaterThan(0, json_encode($results))
        ->and((clone $waits)->where('name', 'late')->count())->toBeGreaterThan(0, json_encode($results));
});

test('recovery fails a parent whose failing job was lost while it waits on something else (#716)', function (): void {
    [$parentRunId, $leftAlone] = array_keys($this->races);
    $manager = app(DurableSwarmManager::class);
    $manager->cancel($this->races[$parentRunId]);
    $this->travel((int) config('swarm.durable.recovery.grace_seconds') + 1)->seconds();

    expect($manager->recover(runId: $parentRunId))->toContain($parentRunId)
        ->and($manager->recover(runId: $leftAlone))->not->toContain($leftAlone);
    (new AdvanceDurableSwarm($parentRunId, 0))->handle($manager);

    expect(app(DurableRunStore::class)->find($parentRunId)['status'])->toBe('failed')
        ->and(app(DurableRunStore::class)->find($leftAlone)['status'])->toBe('waiting');
});
