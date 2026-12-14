<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\LastStep;

use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Persistence\HookedRequiredChildDurableRunStore;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\ResumeOpenWait\LockBarrier;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\ResumeOpenWait\ResumeOpenWaitWorker;
use BuiltByBerry\LaravelSwarm\Tests\Support\LastStepRequiredChildScenarios;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Worker entry points for DurableLastStepRequiredChildTest (#638). */
final class LastStepWorker
{
    /**
     * Run the last step. Once its completion has looked for a required child, and before it
     * writes anything, report whether the opener is blocked on this transaction.
     *
     * @return array{blocked: bool, status: mixed}
     */
    public static function complete(string $runId, int $step, string $dir): array
    {
        self::boot();
        FakeEditor::fake(['last-out']);
        $store = app(HookedRequiredChildDurableRunStore::class);
        app()->instance(DurableRunStore::class, $store);
        app()->forgetInstance(DurableSwarmManager::class);
        $blocked = false;
        // Before the step, after the step, then inside the completion.
        $store->afterCheck = 3;
        $store->hook = static function () use ($dir, &$blocked): void {
            LockBarrier::signal($dir, 'checked');
            $opener = (int) LockBarrier::await($dir, 'opener', 30.0);
            $blocked = LockBarrier::awaitBlockedBy($opener, LockBarrier::connectionId());
        };
        (new AdvanceDurableSwarm($runId, $step))->handle(app(DurableSwarmManager::class));

        return ['blocked' => $blocked, 'status' => DB::table('swarm_durable_runs')->where('run_id', $runId)->value('status')];
    }

    /** Start a required child on the run while its completion is in progress. */
    public static function open(string $runId, string $dir): string
    {
        self::boot();
        LockBarrier::await($dir, 'checked', 30.0);
        LockBarrier::signal($dir, 'opener', (string) LockBarrier::connectionId());

        try {
            LastStepRequiredChildScenarios::openChild($runId);
        } catch (Throwable $e) {
            return $e::class;
        }

        return 'opened';
    }

    private static function boot(): void
    {
        ResumeOpenWaitWorker::boot();
        config()->set('queue.default', 'null');
    }
}
