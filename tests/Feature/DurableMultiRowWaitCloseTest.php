<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmChildCompleted;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableSignalHandler;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence\DecoratingDurableRunStore;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\ChildDispatchingSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/**
 * #664: a wait close that closes several open waits of one name is a real close. Its
 * publisher records the outcome and continues the run, so a run whose last waits those
 * were is not left waiting with nothing open. A child wait opened again after its child's
 * outcome was delivered continues its parent when it closes, without a second event.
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
});

/**
 * @return array<int, int>
 */
function multiRowCloseIntents(string $runId): array
{
    return DB::table('swarm_durable_outbox')->where('run_id', $runId)->where('dispatch_type', 'step')->orderBy('id')->pluck('payload')
        ->map(fn (string $payload): int => (int) json_decode($payload, true)['step_index'])->all();
}

/**
 * @return array<string, mixed>
 */
function multiRowCloseMetadata(string $runId): array
{
    $context = app(ContextStore::class)->find($runId);

    return is_array($context['metadata'] ?? null) ? $context['metadata'] : [];
}

function multiRowCloseStatus(string $runId): string
{
    return (string) DB::table('swarm_durable_runs')->where('run_id', $runId)->value('status');
}

function multiRowCloseNextStep(string $runId): int
{
    return (int) DB::table('swarm_durable_runs')->where('run_id', $runId)->value('next_step_index');
}

/**
 * @return array<int, object>
 */
function multiRowCloseWaits(string $runId, string $name): array
{
    return DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', $name)->orderBy('id')->get()->all();
}

test('a signal recorded first and closing two open waits of its name publishes it and continues the run', function (): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable('multi-row-close-task')->runId;
    $manager = app(DurableSwarmManager::class);
    $manager->wait($runId, 'twin');
    $manager->wait($runId, 'twin');
    $before = multiRowCloseIntents($runId);

    // Not an AcceptsDurableSignals store: the signal is recorded, then the wait is closed
    // with releaseWaitWithSignal().
    $handler = app()->makeWith(DurableSignalHandler::class, ['durableRuns' => new DecoratingDurableRunStore(app(DurableRunStore::class))]);
    $result = $handler->signal($runId, 'twin', ['approved_by' => 'reviewer-664']);

    $signalId = (int) $result->signal['id'];
    $metadata = multiRowCloseMetadata($runId);

    expect($result->accepted)->toBeTrue()
        ->and(array_map(fn (object $wait): array => [$wait->status, (int) $wait->signal_id], multiRowCloseWaits($runId, 'twin')))->toBe([['signalled', $signalId], ['signalled', $signalId]])
        ->and(DB::table('swarm_durable_signals')->where('id', $signalId)->value('status'))->toBe('consumed')
        ->and($metadata['durable_wait_outcomes']['twin'] ?? null)->toBe(['status' => 'signalled', 'payload' => ['approved_by' => 'reviewer-664'], 'timed_out' => false])
        ->and(multiRowCloseStatus($runId))->toBe('pending')
        ->and(multiRowCloseIntents($runId))->toBe([...$before, multiRowCloseNextStep($runId)]);
});

test('a timeout closing two expired waits of one name publishes the outcome and pushes the next step once', function (): void {
    $runId = FakeSequentialSwarm::make()->dispatchDurable('multi-row-close-task')->runId;
    $manager = app(DurableSwarmManager::class);
    $manager->wait($runId, 'twin', 'Timed wait', 60);
    $manager->wait($runId, 'twin', 'Timed wait', 60);
    $before = multiRowCloseIntents($runId);
    Queue::fake();
    $this->travel(61)->seconds();

    $manager->recover(runId: $runId);

    $step = multiRowCloseNextStep($runId);

    expect(array_map(fn (object $wait): string => $wait->status, multiRowCloseWaits($runId, 'twin')))->toBe(['timed_out', 'timed_out'])
        ->and(multiRowCloseMetadata($runId)['durable_wait_outcomes']['twin'] ?? null)->toBe(['status' => 'timed_out', 'payload' => null, 'timed_out' => true])
        ->and(multiRowCloseStatus($runId))->toBe('pending')
        // Timeout recovery pushes the step itself, with no outbox entry.
        ->and(multiRowCloseIntents($runId))->toBe($before);

    Queue::assertPushed(AdvanceDurableSwarm::class, fn (AdvanceDurableSwarm $job): bool => $job->runId === $runId && $job->stepIndex === $step);
    Queue::assertPushed(AdvanceDurableSwarm::class, 1);
});

/**
 * A parent waiting on its child, its child's wait name open twice.
 *
 * @return array{0: string, 1: string}
 */
function multiRowCloseChildParent(): array
{
    FakeResearcher::fake(['parent-step', 'child-research']);
    FakeWriter::fake(['parent-final', 'child-writer']);
    FakeEditor::fake(['child-output']);

    $runId = ChildDispatchingSwarm::make()->dispatchDurable('parent-task')->runId;
    $manager = app(DurableSwarmManager::class);
    (new AdvanceDurableSwarm($runId, 0))->handle($manager);
    $childRunId = (string) $manager->inspect($runId)->children[0]['child_run_id'];

    expect(multiRowCloseStatus($runId))->toBe('waiting');

    return [$runId, $childRunId];
}

function multiRowCloseFinishChild(string $childRunId): void
{
    foreach ([0, 1, 2] as $step) {
        (new AdvanceDurableSwarm($childRunId, $step))->handle(app(DurableSwarmManager::class));
    }
}

test('a child outcome closing two open waits of the child publishes it and continues the parent', function (): void {
    Queue::fake();
    Event::fake([SwarmChildCompleted::class]);
    [$runId, $childRunId] = multiRowCloseChildParent();
    $waitName = 'child:'.$childRunId;
    app(DurableSwarmManager::class)->wait($runId, $waitName);
    $before = multiRowCloseIntents($runId);

    multiRowCloseFinishChild($childRunId);

    expect(array_map(fn (object $wait): string => $wait->status, multiRowCloseWaits($runId, $waitName)))->toBe(['child_completed', 'child_completed'])
        ->and(multiRowCloseMetadata($runId)['durable_child_runs'][$childRunId]['status'] ?? null)->toBe('completed')
        ->and(multiRowCloseStatus($runId))->toBe('pending')
        ->and(multiRowCloseIntents($runId))->toBe([...$before, multiRowCloseNextStep($runId)]);

    Event::assertDispatchedTimes(SwarmChildCompleted::class, 1);
});

test('a child wait opened again after its outcome was delivered continues the parent when it closes, with no second event', function (): void {
    Queue::fake();
    Event::fake([SwarmChildCompleted::class]);
    [$runId, $childRunId] = multiRowCloseChildParent();
    $waitName = 'child:'.$childRunId;
    $manager = app(DurableSwarmManager::class);

    multiRowCloseFinishChild($childRunId);

    expect(multiRowCloseStatus($runId))->toBe('pending');
    Event::assertDispatchedTimes(SwarmChildCompleted::class, 1);

    // The wait is opened again; the child is already terminal, so recovery delivers it.
    $manager->wait($runId, $waitName);
    expect(multiRowCloseStatus($runId))->toBe('waiting');
    $before = multiRowCloseIntents($runId);

    $manager->recover(runId: $runId);

    expect(array_map(fn (object $wait): string => $wait->status, multiRowCloseWaits($runId, $waitName)))->toBe(['child_completed', 'child_completed'])
        ->and(multiRowCloseStatus($runId))->toBe('pending')
        ->and(multiRowCloseIntents($runId))->toBe([...$before, multiRowCloseNextStep($runId)]);

    Event::assertDispatchedTimes(SwarmChildCompleted::class, 1);
});
