<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmCompleted;
use BuiltByBerry\LaravelSwarm\Events\SwarmFailed;
use BuiltByBerry\LaravelSwarm\Events\SwarmStepCompleted;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableBranch;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Tests\Feature\Citations\Fixtures\CitationParallelSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Feature\Citations\Fixtures\CitationSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Feature\Citations\Fixtures\CitationStaticSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Feature\Citations\Fixtures\CitationWorkerEndedSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Feature\Citations\Fixtures\CitingAgent;
use BuiltByBerry\LaravelSwarm\Tests\Feature\Citations\Fixtures\OtherCitingAgent;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence\HookedRequiredChildDurableRunStore;
use BuiltByBerry\LaravelSwarm\Tests\Support\InStepWaitRetryScenarios;
use BuiltByBerry\LaravelSwarm\Tests\Support\LastStepRequiredChildScenarios;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * #638: the cases shared with the real-DB suite (ProcessConcurrency) are in
 * LastStepRequiredChildScenarios.
 */
beforeEach(function (): void {
    LastStepRequiredChildScenarios::setUp();

    Artisan::call('migrate:fresh', ['--database' => 'testing']);
});

/** Run $hook after the advancer's $check-th look for a failed required child. */
function lastStepHook(int $check, Closure $hook): void
{
    $store = app(DurableRunStore::class);
    $store->afterCheck = $check;
    $store->hook = $hook;
}

function bindLastStepHook(): void
{
    app()->instance(DurableRunStore::class, app(HookedRequiredChildDurableRunStore::class));
    app()->forgetInstance(DurableSwarmManager::class);
}

/** Run $hook once, as soon as the run's current job has marked it running. */
function lastStepWhenRunning(string $runId, Closure $hook): void
{
    $armed = true;
    Event::listen(TransactionCommitted::class, function () use ($runId, $hook, &$armed): void {
        if ($armed && DB::transactionLevel() === 0 && InStepWaitRetryScenarios::run($runId)['status'] === 'running') {
            $armed = false;
            $hook($runId);
        }
    });
}

test('a last step that starts a required child waits for it and ends as the child did (#638)', function (string $topology, string $ending): void {
    LastStepRequiredChildScenarios::waitsForRequiredChild($topology, $ending);
})->with(array_keys(InStepWaitRetryScenarios::topologies()))->with(['completed', 'failed', 'cancelled']);

test('a last step that opens an ordinary child or wait completes at once, and its close changes nothing (#638)', function (string $topology, string $opens): void {
    LastStepRequiredChildScenarios::completesAtOnce($topology, $opens);
})->with(array_keys(InStepWaitRetryScenarios::topologies()))->with(['child', 'wait']);

test('a run held for its required child also waits for another open wait (#638)', function (string $topology): void {
    LastStepRequiredChildScenarios::waitsForEveryOpenWait($topology);
})->with(array_keys(InStepWaitRetryScenarios::topologies()));

test('a run whose waits are not counted still waits for the required child of its last step (#638)', function (string $topology): void {
    LastStepRequiredChildScenarios::waitsWhenWaitsAreNotCounted($topology);
})->with(array_keys(InStepWaitRetryScenarios::topologies()));

test('a run held for its required child can be paused and resumed (#638)', function (string $topology, bool $closedWhilePaused): void {
    LastStepRequiredChildScenarios::pausedWhileHeld($topology, $closedWhilePaused);
})->with(array_keys(InStepWaitRetryScenarios::topologies()))->with(['closed while paused' => true, 'closed after resume' => false]);

test('a run held for its required child can be cancelled, and can time out (#638)', function (string $topology, string $how): void {
    LastStepRequiredChildScenarios::endedWhileHeld($topology, $how);
})->with(array_keys(InStepWaitRetryScenarios::topologies()))->with(['cancelled', 'failed']);

test('a required child opened from outside as the last step ends is not missed (#638)', function (string $childStatus, string $runStatus): void {
    bindLastStepHook();
    $child = '';
    $runId = LastStepRequiredChildScenarios::runThroughLastStep('sequential', function () use ($childStatus, $runStatus, &$child): void {
        // One look is behind us (before this step); the next is the one after it.
        lastStepHook(1, function (string $runId) use ($childStatus, $runStatus, &$child): void {
            // First: once the child has ended the run is no longer running, and a cancel
            // would end it on the spot instead of asking its job to.
            if ($runStatus === 'cancelled') {
                app(DurableSwarmManager::class)->cancel($runId);
                expect(InStepWaitRetryScenarios::run($runId)['status'])->toBe('running');
            }

            $child = LastStepRequiredChildScenarios::openChild($runId);

            if ($childStatus !== 'running') {
                LastStepRequiredChildScenarios::endChild($child, $childStatus);
            }
        });
    });

    if ($childStatus === 'running') {
        $next = LastStepRequiredChildScenarios::expectHeld($runId);
        LastStepRequiredChildScenarios::endChild($child, 'completed');
        LastStepRequiredChildScenarios::expectEnds($runId, $next, 'completed');

        return;
    }

    expect(InStepWaitRetryScenarios::run($runId)['status'])->toBe($runStatus)
        ->and(InStepWaitRetryScenarios::history($runId)['status'])->toBe($runStatus)
        ->and(LastStepRequiredChildScenarios::lastStepCalls())->toBe(1)
        ->and(LastStepRequiredChildScenarios::terminalEvents($runId))->toHaveCount(1);
})->with([
    'still running' => ['running', 'completed'],
    'already failed' => ['failed', 'failed'],
    'already failed, with a cancellation requested' => ['failed', 'cancelled'],
]);

test('a cancellation requested while the job that ends a held run works cancels it (#638)', function (): void {
    $child = '';
    $runId = LastStepRequiredChildScenarios::runThroughLastStep('sequential', function (string $runId) use (&$child): void {
        $child = LastStepRequiredChildScenarios::openChild($runId);
    });
    $next = LastStepRequiredChildScenarios::expectHeld($runId);
    LastStepRequiredChildScenarios::endChild($child, 'completed');
    lastStepWhenRunning($runId, fn (string $runId) => app(DurableSwarmManager::class)->cancel($runId));

    LastStepRequiredChildScenarios::expectEnds($runId, $next, 'cancelled');
});

/** A top-level parallel run whose branches have ended and whose join has not run. */
function lastStepParallelRun(): string
{
    CitingAgent::$calls = [];
    $runId = CitationParallelSwarm::make()->dispatchDurable('parallel-638')->runId;
    InStepWaitRetryScenarios::advance($runId, 0);

    foreach (DB::table('swarm_durable_branches')->where('run_id', $runId)->pluck('branch_id') as $branchId) {
        (new AdvanceDurableBranch($runId, $branchId))->handle(app(DurableSwarmManager::class));
    }

    DB::table('swarm_durable_outbox')->where('run_id', $runId)->delete();
    // Branch events of a top-level parallel run stay unsealed, held or not (#678).
    DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['durable_streaming' => true]);

    return $runId;
}

test('a top-level parallel run waits for a required child opened as its branches join (#638)', function (string $ending): void {
    $runId = lastStepParallelRun();
    $calls = CitingAgent::$calls;
    $child = '';
    lastStepWhenRunning($runId, function (string $runId) use (&$child): void {
        $child = LastStepRequiredChildScenarios::openChild($runId);
    });
    $next = (int) InStepWaitRetryScenarios::run($runId)['next_step_index'];
    InStepWaitRetryScenarios::advance($runId, $next);

    expect($child)->not->toBe('')
        ->and(InStepWaitRetryScenarios::run($runId)['status'])->toBe('waiting')
        ->and(InStepWaitRetryScenarios::history($runId)['status'])->toBe('waiting')
        ->and(InStepWaitRetryScenarios::stepEntries($runId, $next))->toBe(0);

    LastStepRequiredChildScenarios::endChild($child, $ending);
    $delivered = 0;
    InStepWaitRetryScenarios::deliver($runId, $next, $delivered);
    $history = app(RunHistoryStore::class)->find($runId);

    expect($delivered)->toBe(1)
        ->and(InStepWaitRetryScenarios::run($runId)['status'])->toBe($ending)
        ->and($history['status'])->toBe($ending)
        ->and(CitingAgent::$calls)->toBe($calls, 'branch agents')
        ->and(DB::table('swarm_stream_events')->where('run_id', $runId)->where('event_type', 'swarm_causal_seal_barrier')->count())->toBe(0, 'seal barriers')
        ->and(LastStepRequiredChildScenarios::terminalEvents($runId))->toHaveCount(1);

    if ($ending === 'completed') {
        expect($history['citations'])->toHaveCount(2);
    }
})->with(['completed', 'failed']);

test('a top-level parallel run whose required child fails as its branches join fails without its job throwing (#638)', function (): void {
    $runId = lastStepParallelRun();
    lastStepWhenRunning($runId, function (string $runId): void {
        LastStepRequiredChildScenarios::endChild(LastStepRequiredChildScenarios::openChild($runId), 'failed');
    });

    InStepWaitRetryScenarios::advance($runId, (int) InStepWaitRetryScenarios::run($runId)['next_step_index']);

    expect(InStepWaitRetryScenarios::run($runId)['status'])->toBe('failed')
        ->and(InStepWaitRetryScenarios::history($runId)['status'])->toBe('failed')
        ->and(LastStepRequiredChildScenarios::terminalEvents($runId))->toHaveCount(1);
});

test('a run that waited for its required child keeps the citations it would have completed with (#638)', function (string $swarm): void {
    $finish = function (bool $required) use ($swarm): array {
        CitingAgent::$calls = [];
        $runId = $swarm::make()->dispatchDurable('citations-638')->runId;
        $child = null;
        Event::listen(SwarmStepCompleted::class, function (SwarmStepCompleted $event) use ($runId, $required, &$child): void {
            if ($event->runId === $runId && $event->agentClass === OtherCitingAgent::class && $child === null) {
                $child = LastStepRequiredChildScenarios::openChild($runId, $required);
            }
        });

        for ($i = 0; $i < 6 && InStepWaitRetryScenarios::run($runId)['status'] !== 'completed'; $i++) {
            if (InStepWaitRetryScenarios::run($runId)['status'] === 'waiting') {
                LastStepRequiredChildScenarios::endChild($child, 'completed');
            }

            InStepWaitRetryScenarios::advance($runId, (int) InStepWaitRetryScenarios::run($runId)['next_step_index']);
        }

        $history = app(RunHistoryStore::class)->find($runId);

        expect(LastStepRequiredChildScenarios::terminalEvents($runId))->toHaveCount(1)
            ->and($history['metadata']['durable_child_runs'] ?? [])->toHaveCount($required ? 1 : 0, 'waited for the child');

        return [$history['status'], $history['output'], $history['citation_status'], array_map(static fn (array $citation): array => [...$citation, 'run_id' => null], $history['citations'])];
    };

    $direct = $finish(false);

    expect($direct[0])->toBe('completed')
        ->and($direct[3])->not->toBe([])
        ->and($finish(true))->toBe($direct);
})->with([
    'sequential' => CitationSequentialSwarm::class,
    'plan that ends on a worker' => CitationWorkerEndedSwarm::class,
    'plan that returns an earlier node' => CitationStaticSwarm::class,
]);

test('with outputs not captured, a run held for its required child still ends as the child did (#638)', function (string $ending): void {
    config()->set('swarm.capture.inputs', false);
    config()->set('swarm.capture.outputs', false);
    $child = '';
    $runId = LastStepRequiredChildScenarios::runThroughLastStep('sequential', function (string $runId) use (&$child): void {
        $child = LastStepRequiredChildScenarios::openChild($runId);
    });
    $next = LastStepRequiredChildScenarios::expectHeld($runId);
    LastStepRequiredChildScenarios::endChild($child, $ending);
    LastStepRequiredChildScenarios::expectEnds($runId, $next, $ending);

    expect(json_encode([app(RunHistoryStore::class)->find($runId), LastStepRequiredChildScenarios::terminalEvents($runId)]))
        ->not->toContain(LastStepRequiredChildScenarios::OUTPUT)
        ->and(LastStepRequiredChildScenarios::terminalEvents($runId)[0])->toBeInstanceOf($ending === 'completed' ? SwarmCompleted::class : SwarmFailed::class);
})->with(['completed', 'failed']);
