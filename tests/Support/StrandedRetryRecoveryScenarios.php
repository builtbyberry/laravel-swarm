<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Support;

use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableBranch;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableBranchAdmission;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FlakyDurableAgent;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\RetryableParallelDurableSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\ZeroDelayRetryParallelDurableSwarm;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

final class StrandedRetryRecoveryScenarios
{
    public const TOPOLOGIES = ['sequential', 'dynamic hierarchical worker node', 'branch'];

    public const CRASH_POSITIONS = ['after acquire' => false, 'after markRunning' => true];

    public static function recover(string $topology, bool $running, int $delay): void
    {
        $start = Carbon::parse('2026-12-11 12:00:00', 'UTC');
        Carbon::setTestNow($start);
        InStepWaitRetryScenarios::setUp(eager: true);
        $store = app(DurableRunStore::class);
        $manager = app(DurableSwarmManager::class);

        if ($topology === 'branch') {
            expect(app(DurableBranchAdmission::class)->supported())->toBeTrue();
            FakeResearcher::fake(['stable sibling']);
            FlakyDurableAgent::reset();
            $swarm = $delay === 0 ? ZeroDelayRetryParallelDurableSwarm::class : RetryableParallelDurableSwarm::class;
            $runId = $swarm::make()->dispatchDurable('stranded branch retry')->runId;
            (new AdvanceDurableSwarm($runId, 0))->handle($manager);
            (new AdvanceDurableBranch($runId, 'parallel:0'))->handle($manager);

            $job = new AdvanceDurableBranch($runId, 'parallel:1');
            $pushes = fn () => Queue::pushed(AdvanceDurableBranch::class, fn ($job) => $job->runId === $runId && $job->branchId === 'parallel:1');
            $row = fn () => $store->findBranch($runId, 'parallel:1');
            $acquire = fn () => $store->acquireBranchLease($runId, 'parallel:1', 10);
            $markRunning = fn (string $token) => $store->markBranchRunning($runId, 'parallel:1', $token);
        } else {
            [$dispatch, $step, $agent] = InStepWaitRetryScenarios::topologies()[$topology];
            InStepWaitRetryScenarios::$backoffSeconds = $delay;
            // Fail the same worker once, with no wait open.
            InStepWaitRetryScenarios::fakeAgents($agent, static function (): void {});
            $runId = $dispatch();
            (new AdvanceDurableSwarm($runId, 0))->handle($manager);

            $job = new AdvanceDurableSwarm($runId, $step);
            $pushes = fn () => Queue::pushed(AdvanceDurableSwarm::class, fn ($job) => $job->runId === $runId && $job->stepIndex === $step);
            $row = fn () => $store->find($runId);
            $acquire = fn () => $store->acquireLease($runId, $step, 10);
            $markRunning = fn (string $token) => $store->markRunning($runId, $token, $step);
        }

        $beforeFailure = $pushes()->count();
        $job->handle($manager);
        $due = $start->copy()->addSeconds($delay);
        expect($pushes()->count() - $beforeFailure)->toBe($delay === 0 ? 1 : 0)
            ->and($row()['next_retry_at'])->toBe($due->toDateTimeString())
            ->and($row()['leased_until'])->toBeNull();

        // Recovery dispatches directly. The original eager jobs own outbox entries.
        $recoveryJobs = fn () => $pushes()->whereNull('outboxEntryId')->values();
        $graceSeconds = 3;
        config()->set('swarm.durable.recovery.grace_seconds', $graceSeconds);
        if ($delay > 0) {
            Carbon::setTestNow($due->copy()->subSecond());
            expect($acquire())->toBeNull();
            $manager->recover(runId: $runId);
            expect($recoveryJobs())->toHaveCount(0)
                ->and($row()['next_retry_at'])->toBe($due->toDateTimeString());
        }

        // Take the lease directly. A due-retry sweep would consume the deadline.
        Carbon::setTestNow($due);
        if ($delay > $graceSeconds) {
            $recoverable = $topology === 'branch'
                ? $store->recoverableBranches(runId: $runId, graceSeconds: $graceSeconds)
                : $store->recoverable(runId: $runId, graceSeconds: $graceSeconds);
            expect($recoverable)->toBeEmpty('unleased due retry belongs to the due-retry sweep');
        }

        $token = $acquire();
        expect($token)->toBeString();
        $lastUpdate = $due->copy();
        if ($running) {
            Carbon::setTestNow($lastUpdate->addSeconds(2));
            $markRunning($token);
        }
        expect($row()['status'])->toBe($running ? 'running' : 'pending')
            ->and($row()['next_retry_at'])->toBe($due->toDateTimeString());

        foreach ([9, 10] as $elapsed) {
            Carbon::setTestNow($due->copy()->addSeconds($elapsed));
            $manager->recover(runId: $runId);
            expect($recoveryJobs())->toHaveCount(0, 'lease still live');
        }

        config()->set('swarm.durable.recovery.grace_seconds', 20);
        Carbon::setTestNow($lastUpdate->copy()->addSeconds(19));
        $manager->recover(runId: $runId);
        expect($recoveryJobs())->toHaveCount(0, 'grace still active');

        Carbon::setTestNow($lastUpdate->copy()->addSeconds(20));
        $manager->recover(runId: $runId);
        expect($recoveryJobs())->toHaveCount(1, 'first recovery push');
        $manager->recover(runId: $runId);
        expect($recoveryJobs())->toHaveCount(1, 'no duplicate before consumption');

        $recoveryJobs()->sole()->handle($manager);
        if ($topology === 'branch') {
            expect($row()['status'])->toBe('completed')
                ->and(FlakyDurableAgent::$attempts)->toBe(2);
        } else {
            expect((int) $row()['next_step_index'])->toBe($step + 1)
                ->and(InStepWaitRetryScenarios::calls($agent))->toBe(2);
        }
    }
}
