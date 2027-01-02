<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Attributes\MaxAgentSteps;
use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Enums\Topology;
use BuiltByBerry\LaravelSwarm\Events\SwarmFailed;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\BroadcastSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\InvokeSwarm;
use BuiltByBerry\LaravelSwarm\Runners\DispatchValidator;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmAttributeResolver;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Support\SwarmHistory;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeParallelSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Illuminate\Broadcasting\Channel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config()->set('swarm.persistence.driver', 'database');
    config()->set('database.default', 'testing');
    config()->set('queue.connections.durable-test', ['driver' => 'null']);
    config()->set('swarm.durable.queue.connection', 'durable-test');
    config()->set('swarm.durable.queue.name', 'swarm-durable');
    config()->set('swarm.max_agent_steps', 2);

    app()->forgetInstance(ContextStore::class);
    app()->forgetInstance(ArtifactRepository::class);
    app()->forgetInstance(RunHistoryStore::class);
    app()->forgetInstance(DurableRunStore::class);
    app()->forgetInstance(SwarmRunner::class);

    Artisan::call('migrate:fresh', ['--database' => 'testing']);

    FakeResearcher::fake(['research-out']);
    FakeWriter::fake(['writer-out']);
    FakeEditor::fake(['editor-out']);
});

$limitMessage = static fn (string $swarm): string => "{$swarm}: swarm has 3 agents but its step limit allows 2. Increase #[MaxAgentSteps] or [swarm.max_agent_steps], or remove agents.";

$swarms = [
    'sequential' => [FakeSequentialSwarm::class],
    'parallel' => [FakeParallelSwarm::class],
];

dataset('over-limit swarms', $swarms);

test('prompt fails before any agent runs and records the failed run', function (string $swarm) use ($limitMessage) {
    Event::fake([SwarmFailed::class]);

    expect(fn () => $swarm::make()->prompt('task'))
        ->toThrow(SwarmException::class, $limitMessage(class_basename($swarm)));

    FakeResearcher::assertNeverPrompted();
    FakeWriter::assertNeverPrompted();
    FakeEditor::assertNeverPrompted();
    Event::assertDispatched(SwarmFailed::class);
    expect(DB::table('swarm_run_histories')->where('status', 'failed')->count())->toBe(1);
})->with('over-limit swarms');

test('queue and broadcastOnQueue refuse before anything is dispatched', function (string $swarm) use ($limitMessage) {
    Queue::fake();

    expect(fn () => $swarm::make()->queue('task'))
        ->toThrow(SwarmException::class, $limitMessage(class_basename($swarm)));

    if ($swarm === FakeSequentialSwarm::class) {
        expect(fn () => $swarm::make()->broadcastOnQueue('task', new Channel('c')))
            ->toThrow(SwarmException::class, $limitMessage(class_basename($swarm)));
    }

    Queue::assertNothingPushed();
    expect(DB::table('swarm_run_histories')->count())->toBe(0);
})->with('over-limit swarms');

test('a queued job that was pushed before the limit applied fails in the worker and records the run', function (string $swarm) {
    $context = RunContext::from('task', 'over-limit-queued');
    $job = new InvokeSwarm($swarm, $context->toQueuePayload());

    expect(fn () => $job->handle(app(SwarmRunner::class)))->toThrow(SwarmException::class, 'step limit allows 2');

    FakeResearcher::assertNeverPrompted();
    expect(DB::table('swarm_run_histories')->where('run_id', 'over-limit-queued')->value('status'))->toBe('failed');
})->with('over-limit swarms');

test('a redelivered job for a completed run stays completed after the limit is lowered', function () {
    config()->set('swarm.max_agent_steps', 3);
    $context = RunContext::from('task', 'redelivered-run');
    $job = new InvokeSwarm(FakeSequentialSwarm::class, $context->toQueuePayload());
    $job->handle(app(SwarmRunner::class));

    config()->set('swarm.max_agent_steps', 2);
    $job->handle(app(SwarmRunner::class));

    expect(DB::table('swarm_run_histories')->where('run_id', 'redelivered-run')->value('status'))->toBe('completed');
});

test('stream throws from the call itself, before iteration, and records the failed run', function (string $swarm) use ($limitMessage) {
    config()->set('concurrency.default', 'process');
    config()->set('swarm.streaming.parallel.enabled', true);

    expect(fn () => $swarm::make()->stream('task'))
        ->toThrow(SwarmException::class, $limitMessage(class_basename($swarm)));

    FakeResearcher::assertNeverPrompted();
    expect(DB::table('swarm_run_histories')->where('status', 'failed')->count())->toBe(1);
})->with('over-limit swarms');

test('a broadcast job over the limit records the failed run', function () {
    $context = RunContext::from('task', 'over-limit-broadcast');
    $job = new BroadcastSwarm(FakeSequentialSwarm::class, $context->toQueuePayload(), [new Channel('c')]);

    expect(fn () => $job->handle(app(SwarmRunner::class), app(SwarmAttributeResolver::class)))->toThrow(SwarmException::class, 'step limit allows 2');
    expect(DB::table('swarm_run_histories')->where('run_id', 'over-limit-broadcast')->value('status'))->toBe('failed');
});

test('dispatchDurable throws before any durable or history row is written', function (string $swarm) use ($limitMessage) {
    expect(fn () => $swarm::make()->dispatchDurable('task'))
        ->toThrow(SwarmException::class, $limitMessage(class_basename($swarm)));

    expect(DB::table('swarm_durable_runs')->count())->toBe(0)
        ->and(DB::table('swarm_run_histories')->count())->toBe(0);
})->with('over-limit swarms');

test('a swarm exactly at its limit runs every agent', function (string $swarm) {
    config()->set('swarm.max_agent_steps', 3);

    $response = $swarm::make()->prompt('task');

    expect($response->steps)->toHaveCount(3);

    $durable = $swarm::make()->dispatchDurable('task');
    expect(app(DurableSwarmManager::class)->find($durable->runId)['total_steps'])->toBe(3);
})->with('over-limit swarms');

test('the attribute limit wins over config', function () {
    config()->set('swarm.max_agent_steps', 1);

    $swarm = new #[MaxAgentSteps(3)] class extends FakeSequentialSwarm {};

    expect($swarm->prompt('task')->steps)->toHaveCount(3);
});

test('a durable run that started before the check finishes on its stored step count', function () {
    $context = RunContext::fromTask('task');
    $manager = app(DurableSwarmManager::class);

    // Started as if by an older version: two stored steps, in the row and the context metadata.
    $manager->start(FakeSequentialSwarm::make(), $context, Topology::Sequential, 300, 2);

    foreach ([0, 1, 2] as $index) {
        (new AdvanceDurableSwarm($context->runId, $index))->handle($manager);
    }

    expect($manager->find($context->runId)['status'])->toBe('completed')
        ->and(app(SwarmHistory::class)->find($context->runId)['steps'])->toHaveCount(2);
    FakeEditor::assertNeverPrompted();
});

// The agent list a swarm reports to the dispatch check (two agents) differs from the
// one the run later executes (three), as a list read from a database or flag can.
function growingAgentCount(): int
{
    foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6) as $frame) {
        if (($frame['class'] ?? null) === DispatchValidator::class) {
            return 2;
        }
    }

    return 3;
}

class GrowingAgentListSequentialSwarm extends FakeSequentialSwarm
{
    public function agents(): array
    {
        return array_slice(parent::agents(), 0, growingAgentCount());
    }
}

class GrowingAgentListParallelSwarm extends FakeParallelSwarm
{
    public function agents(): array
    {
        return array_slice(parent::agents(), 0, growingAgentCount());
    }
}

dataset('growing swarms', [
    'sequential' => [GrowingAgentListSequentialSwarm::class],
    'parallel' => [GrowingAgentListParallelSwarm::class],
]);

test('prompt refuses an agent list that grew after the dispatch check instead of truncating it', function (string $swarm) {
    expect(fn () => $swarm::make()->prompt('task'))
        ->toThrow(SwarmException::class, 'swarm has 3 agents but its step limit allows 2');

    FakeEditor::assertNeverPrompted();
})->with('growing swarms');

test('dispatchDurable never stores a step count above the limit', function (string $swarm) {
    expect(fn () => $swarm::make()->dispatchDurable('task'))
        ->toThrow(SwarmException::class, 'swarm has 3 agents but its step limit allows 2');

    expect(DB::table('swarm_durable_runs')->count())->toBe(0);
})->with('growing swarms');

test('an over-limit stream does not store the prompt when input capture is off', function (string $swarm, string $driver) {
    config()->set('swarm.persistence.driver', $driver);
    config()->set('swarm.capture.inputs', false);
    config()->set('concurrency.default', 'process');
    config()->set('swarm.streaming.parallel.enabled', true);
    app()->forgetInstance(ContextStore::class);
    app()->forgetInstance(RunHistoryStore::class);
    app()->forgetInstance(SwarmRunner::class);

    expect(fn () => $swarm::make()->stream(RunContext::from('secret-prompt-text', 'preflight-redaction-run')))
        ->toThrow(SwarmException::class, 'step limit allows 2');

    $history = app(RunHistoryStore::class)->find('preflight-redaction-run');

    expect($history)->not->toBeNull()
        ->and($history['status'])->toBe('failed')
        ->and(json_encode($history))->not->toContain('secret-prompt-text');
})->with('over-limit swarms')->with(['database', 'cache']);

// An agents() list filtered in place keeps its original integer keys.
class SparseKeyAgentListSequentialSwarm extends FakeSequentialSwarm
{
    public function agents(): array
    {
        $agents = parent::agents();

        return [0 => $agents[0], 2 => $agents[2]];
    }
}

test('prompt runs every agent of a list with gaps in its keys', function () {
    $response = SparseKeyAgentListSequentialSwarm::make()->prompt('task');

    expect((string) $response)->toBe('editor-out')
        ->and($response->steps)->toHaveCount(2);
    FakeWriter::assertNeverPrompted();
});
