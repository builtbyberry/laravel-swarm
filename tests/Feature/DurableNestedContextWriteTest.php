<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmStarted;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableBranch;
use BuiltByBerry\LaravelSwarm\Jobs\InvokeSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\ResumeQueuedHierarchicalSwarm;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableChildSwarmCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableLifecycleController;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableRecoveryCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableRunContext;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableSignalHandler;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableStepExecutionBuilder;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableTopLevelParallelAdvancer;
use BuiltByBerry\LaravelSwarm\Runners\Durable\QueuedHierarchicalDurableCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\DurableRunRecorder;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\QueuedHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\ActiveRunContext;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeReviewer;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeHierarchicalFullSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeParallelSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\InStepWaitRetryChildSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Support\InStepWaitRetryScenarios;
use BuiltByBerry\LaravelSwarm\Tests\Support\NestedStepWriterScenarios;
use BuiltByBerry\LaravelSwarm\Tests\Support\StepCloserOutcomes;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * #733: every writer of a durable run's context reads the row with a locking read, changes
 * it and writes it back. A close of the same run made in between, in the same transaction
 * (here a signal sent from a query listener at the writer's locking read, or from a
 * `beforeExecuting` hook on the writer's own UPDATE of the row), used to be written over.
 * The write now lands only while the row's metadata is as the writer read it; otherwise it
 * reads the row again and writes only its own change over it.
 *
 * Each case: a step opens wait `b` on its own run, and a probe gated to one writer (its
 * class::method on the stack) signals `b`. The signal is accepted, and its outcome is in
 * the context and the history the writer leaves. Every agent is faked.
 */
beforeEach(function (): void {
    InStepWaitRetryScenarios::setUp();

    foreach ([ContextStore::class, ArtifactRepository::class, SwarmRunner::class] as $abstract) {
        app()->forgetInstance($abstract);
    }
});

/**
 * Fake the agents; $openingAgent runs $open (with the active run id) on its first call
 * only, and every agent returns normally.
 */
function nestedWriteFakeAgents(string $openingAgent, Closure $open): void
{
    $opened = false;

    foreach ([FakeResearcher::class, FakeWriter::class, FakeEditor::class] as $agent) {
        $agent::fake(static function () use ($agent, $openingAgent, $open, &$opened): string {
            if ($agent === $openingAgent && ! $opened) {
                $opened = true;
                $open(ActiveRunContext::current()->runId);
            }

            return class_basename($agent).'-out';
        });
    }

    FakeReviewer::fake(['child-out']);
}

function nestedWriteOpenB(string $runId): void
{
    app(DurableSwarmManager::class)->wait($runId, 'b', 'step opened b');
}

/**
 * @return array<string, mixed>
 */
function nestedWriteContextMetadata(string $runId): array
{
    return (array) (app(ContextStore::class)->find($runId)['metadata'] ?? []);
}

/**
 * @return array<string, mixed>
 */
function nestedWriteHistoryMetadata(string $runId): array
{
    return (array) (app(RunHistoryStore::class)->find($runId)['metadata'] ?? []);
}

/**
 * Whether the backtrace holds every class::method in $gates.
 *
 * @param  list<array{0: class-string, 1: string}>  $gates
 */
function nestedWriteGated(array $gates): bool
{
    $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);

    foreach ($gates as [$class, $method]) {
        foreach ($frames as $frame) {
            if (($frame['class'] ?? null) === $class && $frame['function'] === $method) {
                continue 2;
            }
        }

        return false;
    }

    return true;
}

/**
 * Run each of $nested once, in order, at the next matching query for $runId inside a
 * transaction while every class::method in $gates is on the stack: at the locking read
 * of the context row (`read`, after it ran), or just before the UPDATE of the row runs
 * (`write`). Returns a probe whose `fired` counts the closures that ran.
 *
 * @param  list<array{0: class-string, 1: string}>  $gates
 * @param  list<Closure(): void>  $nested
 */
function nestedWriteProbe(string $runId, string $at, array $gates, array $nested): stdClass
{
    $probe = new stdClass;
    $probe->fired = 0;
    $probe->running = false;

    $fire = static function (string $sql, array $bindings) use ($runId, $at, $gates, $nested, $probe): void {
        $pattern = $at === 'read'
            ? '/^select (\*|[`"]?metadata[`"]?) from [`"]?swarm_contexts[`"]?/i'
            : '/^update [`"]?swarm_contexts[`"]?/i';

        if ($probe->running
            || $probe->fired >= count($nested)
            || DB::transactionLevel() === 0
            || ! in_array($runId, $bindings, true)
            || preg_match($pattern, $sql) !== 1
            || ! nestedWriteGated($gates)) {
            return;
        }

        $probe->running = true;

        try {
            $nested[$probe->fired++]();
        } finally {
            $probe->running = false;
        }
    };

    $at === 'read'
        ? DB::listen(static fn (QueryExecuted $query) => $fire($query->sql, $query->bindings))
        : DB::connection()->beforeExecuting(static fn (string $query, array $bindings) => $fire($query, $bindings));

    return $probe;
}

/**
 * A nested signal for $name: what it returned, or the exception it threw.
 */
function nestedWriteSignal(string $runId, string $name, stdClass $results): Closure
{
    return static function () use ($runId, $name, $results): void {
        try {
            $results->{$name} = app(DurableSwarmManager::class)->signal($runId, $name, ['approved_by' => 'nested-733'])->accepted ? 'accepted' : 'recorded';
        } catch (Throwable $exception) {
            $results->{$name} = $exception;
        }
    };
}

/**
 * The nested signal for `b` was accepted, and its outcome is in the context and history.
 */
function nestedWriteExpectBKept(string $runId, stdClass $results): void
{
    expect($results->b ?? null)->toBe('accepted')
        ->and(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'b')->value('status'))->toBe('signalled');

    foreach (['context' => nestedWriteContextMetadata($runId), 'history' => nestedWriteHistoryMetadata($runId)] as $where => $metadata) {
        expect($metadata['durable_wait_outcomes']['b']['status'] ?? null)->toBe('signalled', $where)
            ->and($metadata['durable_signals']['b']['payload'] ?? null)->toBe(['approved_by' => 'nested-733'], $where);
    }
}

/**
 * Advance the run's $step with a probe that signals `b` inside $gates.
 *
 * @param  list<array{0: class-string, 1: string}>  $gates
 */
function nestedWriteAdvance(string $runId, int $step, string $at, array $gates): stdClass
{
    $results = new stdClass;
    $probe = nestedWriteProbe($runId, $at, $gates, [nestedWriteSignal($runId, 'b', $results)]);

    InStepWaitRetryScenarios::advance($runId, $step);

    expect($probe->fired)->toBe(1);

    return $results;
}

dataset('nested write points', ['at the locking read' => 'read', 'before the UPDATE' => 'write']);

test('a step\'s usage write keeps a signal nested in it (#733)', function (string $at): void {
    nestedWriteFakeAgents(FakeWriter::class, nestedWriteOpenB(...));
    $runId = FakeSequentialSwarm::make()->dispatchDurable('nested-write-733')->runId;
    InStepWaitRetryScenarios::advance($runId, 0);

    nestedWriteExpectBKept($runId, nestedWriteAdvance($runId, 1, $at, [[DurableStepExecutionBuilder::class, 'persistStepContext']]));
})->with('nested write points');

test('a sequential checkpoint keeps a signal nested in it (#733)', function (string $at): void {
    nestedWriteFakeAgents(FakeWriter::class, nestedWriteOpenB(...));
    $runId = FakeSequentialSwarm::make()->dispatchDurable('nested-write-733')->runId;
    InStepWaitRetryScenarios::advance($runId, 0);

    $results = nestedWriteAdvance($runId, 1, $at, [[DurableRunRecorder::class, 'checkpointSequential']]);

    nestedWriteExpectBKept($runId, $results);
    expect(app(DurableSwarmManager::class)->find($runId)['status'])->toBe('pending');
})->with('nested write points');

test('a run\'s completion keeps a signal nested in it (#733)', function (): void {
    nestedWriteFakeAgents(FakeEditor::class, nestedWriteOpenB(...));
    $runId = FakeSequentialSwarm::make()->dispatchDurable('nested-write-733')->runId;
    InStepWaitRetryScenarios::advance($runId, 0);
    InStepWaitRetryScenarios::advance($runId, 1);

    // At the locking read only: by the context's UPDATE the run is already marked
    // completed in this transaction, and a signal then closes no wait.
    nestedWriteExpectBKept($runId, nestedWriteAdvance($runId, 2, 'read', [[DurableRunRecorder::class, 'complete']]));
    expect(app(DurableSwarmManager::class)->find($runId)['status'])->toBe('completed');
});

// With active-context capture turned off mid-run (a durable run cannot be dispatched
// with it off), the stored context is a separate, redacted copy: the retry must build it
// again from the merged context, or the copy it writes misses the nested signal.
test('a sequential checkpoint whose stored context is a redacted copy keeps a signal nested in it (#733)', function (): void {
    nestedWriteFakeAgents(FakeWriter::class, nestedWriteOpenB(...));
    $runId = FakeSequentialSwarm::make()->dispatchDurable('nested-write-733')->runId;
    InStepWaitRetryScenarios::advance($runId, 0);
    config()->set('swarm.capture.active_context', false);

    nestedWriteExpectBKept($runId, nestedWriteAdvance($runId, 1, 'read', [[DurableRunRecorder::class, 'checkpointSequential']]));
});

test('a run\'s completion whose stored context is a redacted copy keeps a signal nested in it (#733)', function (): void {
    nestedWriteFakeAgents(FakeEditor::class, nestedWriteOpenB(...));
    $runId = FakeSequentialSwarm::make()->dispatchDurable('nested-write-733')->runId;
    InStepWaitRetryScenarios::advance($runId, 0);
    InStepWaitRetryScenarios::advance($runId, 1);
    config()->set('swarm.capture.active_context', false);

    nestedWriteExpectBKept($runId, nestedWriteAdvance($runId, 2, 'read', [[DurableRunRecorder::class, 'complete']]));
});

test('a child\'s dispatch record keeps a signal nested in it, and the child is dispatched once (#733)', function (string $at): void {
    $childRunId = null;
    nestedWriteFakeAgents(FakeWriter::class, static function (string $runId) use (&$childRunId): void {
        nestedWriteOpenB($runId);
        $childRunId = app(DurableSwarmManager::class)->dispatchChildSwarm($runId, InStepWaitRetryChildSwarm::class, 'nested-write-child-733')->childRunId;
    });
    $runId = FakeSequentialSwarm::make()->dispatchDurable('nested-write-733')->runId;
    InStepWaitRetryScenarios::advance($runId, 0);

    nestedWriteExpectBKept($runId, nestedWriteAdvance($runId, 1, $at, [[DurableChildSwarmCoordinator::class, 'persistChildIntent']]));
    expect(array_keys((array) (nestedWriteContextMetadata($runId)['durable_dispatched_child_swarms'] ?? [])))->toBe([$childRunId])
        ->and(DB::table('swarm_durable_runs')->where('parent_run_id', $runId)->count())->toBe(1);
})->with('nested write points');

test('a hierarchical checkpoint keeps a signal nested in it (#733)', function (string $topology, string $at): void {
    [$dispatch, $step, $stepAgent] = StepCloserOutcomes::topologies()[$topology];
    nestedWriteFakeAgents($stepAgent, nestedWriteOpenB(...));
    $runId = $dispatch();

    for ($before = 0; $before < $step; $before++) {
        InStepWaitRetryScenarios::advance($runId, $before);
    }

    nestedWriteExpectBKept($runId, nestedWriteAdvance($runId, $step, $at, [[DurableRunRecorder::class, 'checkpointHierarchical']]));
})->with(['dynamic hierarchical worker node (G3)', 'static hierarchical worker node (G4)'])
    ->with('nested write points');

test('a hierarchical fan-out keeps a signal nested in its context write (#733)', function (string $at): void {
    // The fan-out step runs no worker agent: `b` is opened from the checkpoint hook, which
    // runs under the step's lease just before checkpointBranchWait().
    nestedWriteFakeAgents(FakeResearcher::class, static fn (): null => null);
    StepCloserOutcomes::fakeHierarchicalFanOut();
    $runId = FakeHierarchicalFullSwarm::make()->dispatchDurable('nested-write-733')->runId;
    $manager = app(DurableSwarmManager::class);
    InStepWaitRetryScenarios::advance($runId, 0);

    $manager->beforeStepCheckpointForTesting(static function (string $hookRunId) use ($runId): void {
        if ($hookRunId === $runId && DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'b')->doesntExist()) {
            nestedWriteOpenB($runId);
        }
    });

    try {
        $results = nestedWriteAdvance($runId, 1, $at, [
            [DatabaseDurableRunStore::class, 'waitForBranches'],
            [DurableHierarchicalCoordinator::class, 'checkpointBranchWait'],
        ]);
    } finally {
        $manager->beforeStepCheckpointForTesting(null);
    }

    nestedWriteExpectBKept($runId, $results);
})->with('nested write points');

test('a top-level parallel fan-out keeps a signal nested in its context write (#733)', function (string $at): void {
    // The branches run the agents: `b` is opened from a SwarmStarted listener, after the
    // builder and before the fan-out.
    nestedWriteFakeAgents(FakeResearcher::class, static fn (): null => null);
    $runId = FakeParallelSwarm::make()->dispatchDurable('nested-write-733')->runId;
    Event::listen(SwarmStarted::class, static function (SwarmStarted $event) use ($runId): void {
        if ($event->runId === $runId && DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'b')->doesntExist()) {
            nestedWriteOpenB($runId);
        }
    });

    nestedWriteExpectBKept($runId, nestedWriteAdvance($runId, 0, $at, [
        [DatabaseDurableRunStore::class, 'waitForBranches'],
        [DurableTopLevelParallelAdvancer::class, 'startBranches'],
    ]));
})->with('nested write points');

test('a wait closer keeps a signal nested before its UPDATE (#733)', function (string $outer): void {
    nestedWriteFakeAgents(FakeResearcher::class, static fn (): null => null);
    $manager = app(DurableSwarmManager::class);
    $runId = FakeSequentialSwarm::make()->dispatchDurable('nested-write-733')->runId;
    $childRunId = null;

    if ($outer === 'child') {
        $childRunId = $manager->dispatchChildSwarm($runId, FakeSequentialSwarm::class, 'nested-write-child-733')->childRunId;
        app(DurableRunStore::class)->updateChildRun($childRunId, 'completed', 'child-out');
    } else {
        $manager->wait($runId, 'a', timeoutSeconds: $outer === 'timeout' ? 3600 : null);
    }

    $manager->wait($runId, 'b');
    $manager->wait($runId, 'c');

    if ($outer === 'timeout') {
        $past = now('UTC')->subMinute();
        DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'a')->update(['timeout_at' => $past]);
        DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['wait_timeout_at' => $past]);
    }

    $results = new stdClass;
    $gate = match ($outer) {
        'signal' => [DurableSignalHandler::class, 'publishAcceptance'],
        'timeout' => [DurableRecoveryCoordinator::class, 'closeTimedOutWait'],
        default => [DurableChildSwarmCoordinator::class, 'reconcileTerminalChild'],
    };
    $probe = nestedWriteProbe($runId, 'write', [$gate], [nestedWriteSignal($runId, 'b', $results)]);

    $outer === 'signal'
        ? expect($manager->signal($runId, 'a', ['approved_by' => 'outer-733'])->accepted)->toBeTrue()
        : $manager->recover(runId: $runId);

    expect($probe->fired)->toBe(1);
    nestedWriteExpectBKept($runId, $results);

    foreach (['context' => nestedWriteContextMetadata($runId), 'history' => nestedWriteHistoryMetadata($runId)] as $where => $metadata) {
        match ($outer) {
            'signal' => expect($metadata['durable_wait_outcomes']['a']['status'] ?? null)->toBe('signalled', $where),
            'timeout' => expect($metadata['durable_wait_outcomes']['a']['status'] ?? null)->toBe('timed_out', $where),
            default => expect($metadata['durable_child_runs'][$childRunId]['status'] ?? null)->toBe('completed', $where),
        };
    }
})->with(['signal' => 'signal', 'wait timeout' => 'timeout', 'child outcome' => 'child']);

test('a write that retries keeps a close nested in its re-read too (#733)', function (string $writer): void {
    nestedWriteFakeAgents(FakeWriter::class, static function (string $runId): void {
        nestedWriteOpenB($runId);
        app(DurableSwarmManager::class)->wait($runId, 'c', 'step opened c');
    });
    $runId = FakeSequentialSwarm::make()->dispatchDurable('nested-write-733')->runId;
    InStepWaitRetryScenarios::advance($runId, 0);

    $gate = $writer === 'usage'
        ? [DurableStepExecutionBuilder::class, 'persistStepContext']
        : [DurableRunRecorder::class, 'checkpointSequential'];
    $results = new stdClass;
    // `b` before the first UPDATE, which then matches no row; `c` at the locking read
    // that follows, before the write is made again.
    $write = nestedWriteProbe($runId, 'write', [$gate], [nestedWriteSignal($runId, 'b', $results)]);
    $retry = new stdClass;
    $retry->armed = false;
    DB::listen(static function (QueryExecuted $query) use ($runId, $gate, $results, $write, $retry): void {
        if ($write->fired !== 1
            || $retry->armed
            || DB::transactionLevel() === 0
            || ! in_array($runId, $query->bindings, true)
            || preg_match('/^select (\*|[`"]?metadata[`"]?) from [`"]?swarm_contexts[`"]?/i', $query->sql) !== 1
            || ! nestedWriteGated([$gate])) {
            return;
        }

        $retry->armed = true;
        (nestedWriteSignal($runId, 'c', $results))();
    });

    InStepWaitRetryScenarios::advance($runId, 1);

    expect($write->fired)->toBe(1)
        ->and($retry->armed)->toBeTrue()
        ->and($results->c ?? null)->toBe('accepted');
    nestedWriteExpectBKept($runId, $results);

    foreach (['context' => nestedWriteContextMetadata($runId), 'history' => nestedWriteHistoryMetadata($runId)] as $where => $metadata) {
        expect($metadata['durable_wait_outcomes']['c']['status'] ?? null)->toBe('signalled', $where);
    }
})->with(['a step\'s usage' => 'usage', 'a sequential checkpoint' => 'checkpoint']);

test('a nested close rolled back to its savepoint is not written back (#733)', function (): void {
    nestedWriteFakeAgents(FakeWriter::class, nestedWriteOpenB(...));
    $runId = FakeSequentialSwarm::make()->dispatchDurable('nested-write-733')->runId;
    InStepWaitRetryScenarios::advance($runId, 0);

    $results = new stdClass;
    $probe = nestedWriteProbe($runId, 'read', [[DurableRunRecorder::class, 'checkpointSequential']], [static function () use ($runId, $results): void {
        try {
            DB::transaction(static function () use ($runId, $results): void {
                (nestedWriteSignal($runId, 'b', $results))();

                throw new RuntimeException('rolled back (#733)');
            });
        } catch (RuntimeException) {
        }
    }]);

    InStepWaitRetryScenarios::advance($runId, 1);

    expect($probe->fired)->toBe(1)
        ->and($results->b ?? null)->toBe('accepted')
        ->and(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'b')->value('status'))->toBe('waiting')
        ->and(nestedWriteContextMetadata($runId)['durable_wait_outcomes'] ?? [])->not->toHaveKey('b')
        ->and(nestedWriteHistoryMetadata($runId)['durable_wait_outcomes'] ?? [])->not->toHaveKey('b')
        ->and(app(DurableSwarmManager::class)->find($runId)['status'])->toBe('waiting');
});

test('a hierarchical checkpoint with active-context capture off keeps a nested signal in the history (#733)', function (): void {
    [$dispatch, $step, $stepAgent] = StepCloserOutcomes::topologies()['dynamic hierarchical worker node (G3)'];
    nestedWriteFakeAgents($stepAgent, nestedWriteOpenB(...));
    $runId = $dispatch();
    InStepWaitRetryScenarios::advance($runId, 0);
    config()->set('swarm.capture.active_context', false);

    nestedWriteExpectBKept($runId, nestedWriteAdvance($runId, $step, 'write', [[DurableRunRecorder::class, 'checkpointHierarchical']]));
});

test('a hierarchical checkpoint writes a context row that is missing, as before (#733)', function (): void {
    [$dispatch, $step, $stepAgent] = StepCloserOutcomes::topologies()['dynamic hierarchical worker node (G3)'];
    nestedWriteFakeAgents($stepAgent, static function (string $runId): void {
        DB::table('swarm_contexts')->where('run_id', $runId)->delete();
    });
    $runId = $dispatch();
    InStepWaitRetryScenarios::advance($runId, 0);
    InStepWaitRetryScenarios::advance($runId, $step);

    expect(DB::table('swarm_contexts')->where('run_id', $runId)->count())->toBe(1)
        ->and(app(DurableSwarmManager::class)->find($runId)['next_step_index'])->toBe($step + 1);
});

test('a child dispatched inside a signal\'s publish keeps its dispatch record and is dispatched once (#733)', function (string $at): void {
    nestedWriteFakeAgents(FakeResearcher::class, static fn (): null => null);
    $manager = app(DurableSwarmManager::class);
    $runId = FakeSequentialSwarm::make()->dispatchDurable('nested-write-733')->runId;
    $manager->wait($runId, 'a');
    $manager->wait($runId, 'b');

    $child = new stdClass;
    $child->runId = null;
    $probe = nestedWriteProbe($runId, $at, [[DurableSignalHandler::class, 'publishAcceptance']], [static function () use ($runId, $child): void {
        $child->runId = app(DurableSwarmManager::class)->dispatchChildSwarm($runId, FakeSequentialSwarm::class, 'nested-child-733')->childRunId;
    }]);

    expect($manager->signal($runId, 'a', ['approved_by' => 'outer-733'])->accepted)->toBeTrue()
        ->and($probe->fired)->toBe(1)
        ->and($child->runId)->toBeString()
        ->and(DB::table('swarm_durable_runs')->where('parent_run_id', $runId)->count())->toBe(1)
        ->and(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'child:'.$child->runId)->value('status'))->toBe('waiting');

    foreach (['context' => nestedWriteContextMetadata($runId), 'history' => nestedWriteHistoryMetadata($runId)] as $where => $metadata) {
        expect(array_keys((array) ($metadata['durable_dispatched_child_swarms'] ?? [])))->toBe([$child->runId], $where)
            ->and($metadata['durable_wait_outcomes']['a']['status'] ?? null)->toBe('signalled', $where);
    }
})->with('nested write points');

// The queued fan-out's own context writes (#733): a join released past its waits opens
// no new wait, so a signal nested in the fan-out is only recorded (#730).
test('a queued hierarchical join that passed its waits opens no wait for a signal nested in its fan-out (#733)', function (): void {
    config()->set('queue.default', 'null');
    config()->set('swarm.queue.hierarchical_parallel.coordination', 'multi_worker');
    foreach ([ContextStore::class, ArtifactRepository::class, RunHistoryStore::class, DurableRunStore::class, SwarmRunner::class, QueuedHierarchicalCoordinator::class, DurableSwarmManager::class] as $abstract) {
        app()->forgetInstance($abstract);
    }

    // On pass 2 the gather agent (the third researcher call) tries to open `b`: the join
    // has released the run past its waits, so the wait is refused and the nested signal at
    // enter()'s fan-out is only recorded.
    FakeHierarchicalCoordinator::fake([[
        'start_at' => 'gather_node',
        'nodes' => [
            'gather_node' => ['type' => 'worker', 'agent' => FakeResearcher::class, 'prompt' => 'gather', 'next' => 'parallel_node'],
            'parallel_node' => ['type' => 'parallel', 'branches' => ['writer_node', 'editor_node'], 'next' => 'join_node'],
            'writer_node' => ['type' => 'worker', 'agent' => FakeWriter::class, 'prompt' => 'write-branch'],
            'editor_node' => ['type' => 'worker', 'agent' => FakeEditor::class, 'prompt' => 'edit-branch'],
            'join_node' => ['type' => 'worker', 'agent' => FakeResearcher::class, 'prompt' => 'join', 'next' => 'finish_node', 'loop' => ['to' => 'gather_node', 'max_iterations' => 2]],
            'finish_node' => ['type' => 'finish', 'output_from' => 'join_node'],
        ],
    ]]);
    $researcherCalls = 0;
    $openError = null;
    $runId = 'nested-write-queued-733';
    FakeResearcher::fake(static function () use (&$researcherCalls, &$openError, $runId): string {
        if (++$researcherCalls === 3) {
            try {
                nestedWriteOpenB($runId);
            } catch (Throwable $exception) {
                $openError = $exception;
            }
        }

        return 'researcher-out';
    });
    FakeWriter::fake(static fn (): string => 'writer-out');
    FakeEditor::fake(static fn (): string => 'editor-out');

    (new InvokeSwarm(FakeHierarchicalFullSwarm::class, RunContext::from('queued-nested-write-733', $runId)->toQueuePayload()))->handle(app(SwarmRunner::class));

    $manager = app(DurableSwarmManager::class);

    foreach (DB::table('swarm_durable_branches')->where('run_id', $runId)->get() as $branch) {
        (new AdvanceDurableBranch($runId, (string) $branch->branch_id))->handle($manager);
    }

    $results = new stdClass;
    $probe = nestedWriteProbe($runId, 'read', [
        [DatabaseDurableRunStore::class, 'waitForBranches'],
        [QueuedHierarchicalDurableCoordinator::class, 'enter'],
    ], [nestedWriteSignal($runId, 'b', $results)]);

    (new ResumeQueuedHierarchicalSwarm($runId))->handle(app(QueuedHierarchicalCoordinator::class));

    expect($probe->fired)->toBe(1)
        ->and($openError)->toBeInstanceOf(Throwable::class)
        ->and($results->b ?? null)->toBe('recorded')
        ->and(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'b')->exists())->toBeFalse();
});

test('a queued hierarchical fan-out with active-context capture off keeps a close that waitForBranches() merged (#733)', function (): void {
    config()->set('queue.default', 'null');
    config()->set('swarm.queue.hierarchical_parallel.coordination', 'multi_worker');
    foreach ([ContextStore::class, ArtifactRepository::class, RunHistoryStore::class, DurableRunStore::class, SwarmRunner::class, QueuedHierarchicalCoordinator::class, DurableSwarmManager::class] as $abstract) {
        app()->forgetInstance($abstract);
    }

    FakeHierarchicalCoordinator::fake([[
        'start_at' => 'gather_node',
        'nodes' => [
            'gather_node' => ['type' => 'worker', 'agent' => FakeResearcher::class, 'prompt' => 'gather', 'next' => 'parallel_node'],
            'parallel_node' => ['type' => 'parallel', 'branches' => ['writer_node', 'editor_node'], 'next' => 'join_node'],
            'writer_node' => ['type' => 'worker', 'agent' => FakeWriter::class, 'prompt' => 'write-branch'],
            'editor_node' => ['type' => 'worker', 'agent' => FakeEditor::class, 'prompt' => 'edit-branch'],
            'join_node' => ['type' => 'worker', 'agent' => FakeResearcher::class, 'prompt' => 'join', 'next' => 'finish_node', 'loop' => ['to' => 'gather_node', 'max_iterations' => 2]],
            'finish_node' => ['type' => 'finish', 'output_from' => 'join_node'],
        ],
    ]]);
    FakeResearcher::fake(static fn (): string => 'researcher-out');
    FakeWriter::fake(static fn (): string => 'writer-out');
    FakeEditor::fake(static fn (): string => 'editor-out');
    $runId = 'queued-capture-off-733';

    (new InvokeSwarm(FakeHierarchicalFullSwarm::class, RunContext::from('queued-capture-off-733', $runId)->toQueuePayload()))->handle(app(SwarmRunner::class));

    $manager = app(DurableSwarmManager::class);

    foreach (DB::table('swarm_durable_branches')->where('run_id', $runId)->get() as $branch) {
        (new AdvanceDurableBranch($runId, (string) $branch->branch_id))->handle($manager);
    }

    // Turned off mid-run: a durable run cannot be dispatched with it off.
    config()->set('swarm.capture.active_context', false);

    // A close committed to the row after waitForBranches()' read: its write misses, it
    // re-reads the row and merges the close into the captured copy, which (capture off)
    // is a separate object from the coordinator's context.
    $probe = nestedWriteProbe($runId, 'read', [
        [DatabaseDurableRunStore::class, 'waitForBranches'],
        [QueuedHierarchicalDurableCoordinator::class, 'enter'],
    ], [static function () use ($runId): void {
        $metadata = nestedWriteContextMetadata($runId);
        $metadata['durable_wait_outcomes']['z'] = ['status' => 'signalled'];
        $metadata['durable_signals']['z'] = ['payload' => ['approved_by' => 'committed-733']];
        DB::table('swarm_contexts')->where('run_id', $runId)->update(['metadata' => json_encode($metadata)]);
    }]);

    (new ResumeQueuedHierarchicalSwarm($runId))->handle(app(QueuedHierarchicalCoordinator::class));

    expect($probe->fired)->toBe(1);

    foreach (['context' => nestedWriteContextMetadata($runId), 'history' => nestedWriteHistoryMetadata($runId)] as $where => $metadata) {
        expect($metadata['durable_wait_outcomes']['z']['status'] ?? null)->toBe('signalled', $where)
            ->and($metadata['durable_signals']['z']['payload'] ?? null)->toBe(['approved_by' => 'committed-733'], $where);
    }
});

test('a run\'s failure or cancellation keeps a child outcome delivered inside its context write (#733)', function (string $settle): void {
    $manager = app(DurableSwarmManager::class);
    $runId = FakeSequentialSwarm::make()->dispatchDurable('nested-terminal-733')->runId;
    // The step that fails or is cancelled holds the lease; taken before the child's wait
    // opens.
    $token = $settle === 'immediate cancel' ? null : app(DurableRunStore::class)->acquireLease($runId, 0, 300);
    $childRunId = $manager->dispatchChildSwarm($runId, FakeSequentialSwarm::class, 'child-task-733')->childRunId;
    // No run status gates a child's outcome, so one can be delivered inside the
    // transaction that fails or cancels its parent.
    $deliver = static fn () => app(DurableChildSwarmCoordinator::class)->markChildTerminalIfNeeded($childRunId, 'completed', 'child-out', null);

    if ($settle === 'immediate cancel') {
        // At the read of the conditional write, not at loadContextForUpdate()'s read
        // before it, so the write must retry to keep the outcome.
        $probe = nestedWriteProbe($runId, 'read', [[DurableLifecycleController::class, 'cancel'], [DurableRunContext::class, 'mergeCloserOutcomes']], [$deliver]);
        $manager->cancel($runId);
    } else {
        $context = RunContext::fromPayload((array) app(ContextStore::class)->find($runId), $runId);
        $probe = nestedWriteProbe($runId, 'read', [[DurableRunRecorder::class, $settle]], [$deliver]);

        expect($token)->toBeString();

        $settle === 'fail'
            ? app(DurableRunRecorder::class)->fail($runId, $token, new RuntimeException('step failed'), $context, 300)
            : app(DurableRunRecorder::class)->cancel($runId, $token, $context);
    }

    expect($probe->fired)->toBe(1)
        ->and($manager->find($runId)['status'])->toBe($settle === 'fail' ? 'failed' : 'cancelled')
        ->and(DB::table('swarm_durable_waits')->where('run_id', $runId)->where('name', 'child:'.$childRunId)->value('status'))->toBe('child_completed')
        ->and(nestedWriteContextMetadata($runId)['durable_child_runs'][$childRunId]['status'] ?? null)->toBe('completed');
})->with(['fail' => 'fail', 'cancel' => 'cancel', 'immediate cancel' => 'immediate cancel']);

// #730: the per-writer matrix, shared with the real-DB suite (NestedStepWriterScenarios).
test('a step writer keeps a close nested in its own context write (#730)', function (string $writer, string $point, string $target): void {
    NestedStepWriterScenarios::setUp();

    NestedStepWriterScenarios::run($writer, $point, $target);
})->with(NestedStepWriterScenarios::cases());

test('a queued fan-out past its waits only records a signal nested in it (#730)', function (): void {
    NestedStepWriterScenarios::setUp();

    NestedStepWriterScenarios::queuedSignalOnlyRecorded();
});
