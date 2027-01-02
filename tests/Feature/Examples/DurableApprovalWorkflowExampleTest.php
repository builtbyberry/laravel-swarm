<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Audit\Actor;
use BuiltByBerry\LaravelSwarm\Audit\CaptureDecision;
use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\CapturePolicy;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Support\SwarmCapture;
use BuiltByBerry\LaravelSwarm\Support\SwarmHistory;
use BuiltByBerry\LaravelSwarm\Tests\Feature\Examples\StarterExampleRenderer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config()->set('swarm.persistence.driver', 'database');
    config()->set('queue.connections.durable-test', ['driver' => 'null']);
    config()->set('swarm.durable.queue.connection', 'durable-test');
    config()->set('swarm.durable.queue.name', 'swarm-durable');

    app()->forgetInstance(ContextStore::class);
    app()->forgetInstance(ArtifactRepository::class);
    app()->forgetInstance(RunHistoryStore::class);
    app()->forgetInstance(DurableRunStore::class);
    app()->forgetInstance(SwarmRunner::class);
    app()->forgetInstance(DurableSwarmManager::class);

    Artisan::call('migrate:fresh', ['--database' => 'testing']);

    $this->namespace = StarterExampleRenderer::render('durable-approval-workflow');
});

test('durable-approval-workflow starter parks at the policy_decision wait after step 1', function () {
    $swarmClass = $this->namespace.'\\Ai\\Swarms\\DurableApprovalWorkflow\\PolicyApprovalSwarm';

    expect(class_exists($swarmClass))->toBeTrue();

    $response = $swarmClass::make()->dispatchDurable('Enable two-factor auth for all admins');
    $manager = app(DurableSwarmManager::class);

    // Drain the first job manually (no queue worker in the smoke test).
    (new AdvanceDurableSwarm($response->runId, 0))->handle($manager);

    $run = $manager->find($response->runId);
    $detail = $manager->inspect($response->runId);

    expect($run['status'])->toBe('waiting')
        ->and($detail->waits)->toHaveCount(1)
        ->and($detail->waits[0]['name'])->toBe('policy_decision')
        ->and($detail->waits[0]['reason'])
        ->toContain('approver');
});

test('durable-approval-workflow starter completes after a policy_decision signal', function () {
    $swarmClass = $this->namespace.'\\Ai\\Swarms\\DurableApprovalWorkflow\\PolicyApprovalSwarm';

    $response = $swarmClass::make()->dispatchDurable('Enable two-factor auth for all admins');
    $manager = app(DurableSwarmManager::class);

    // Step 1 → park at the wait.
    (new AdvanceDurableSwarm($response->runId, 0))->handle($manager);
    expect($manager->find($response->runId)['status'])->toBe('waiting');

    // Approver signals.
    $result = $response->signal('policy_decision', ['approved' => true, 'decision' => 'approve'], 'approval-1');

    expect($result->accepted)->toBeTrue()
        ->and($manager->find($response->runId)['status'])->toBe('pending');

    // Step 2 → finalize and complete.
    (new AdvanceDurableSwarm($response->runId, 1))->handle($manager);

    $run = $manager->find($response->runId);
    $history = app(SwarmHistory::class)->find($response->runId);

    expect($run['status'])->toBe('completed')
        ->and($history['output'])
        ->toContain('Final policy')
        ->toContain('approved and published');
});

test('durable-approval-workflow runner command surfaces the run id from start action', function () {
    $commandClass = $this->namespace.'\\Console\\Commands\\SwarmExampleApprovalWorkflowCommand';

    expect(class_exists($commandClass))->toBeTrue();

    Artisan::registerCommand(new $commandClass);

    $exit = Artisan::call('swarm:example:approval-workflow', [
        'action' => 'start',
        'arg1' => 'Pilot new analytics policy',
    ]);
    $output = Artisan::output();

    expect($exit)->toBe(0)
        ->and($output)
        ->toContain('Durable run dispatched')
        ->toContain('Run ID');
});

test('durable-approval-workflow starter does not publish unless approved is exactly true', function (array $payload) {
    $swarmClass = $this->namespace.'\\Ai\\Swarms\\DurableApprovalWorkflow\\PolicyApprovalSwarm';

    $response = $swarmClass::make()->dispatchDurable('Enable two-factor auth for all admins');
    $manager = app(DurableSwarmManager::class);

    (new AdvanceDurableSwarm($response->runId, 0))->handle($manager);
    expect($manager->find($response->runId)['status'])->toBe('waiting');

    $result = $response->signal('policy_decision', $payload, 'decision-1');
    expect($result->accepted)->toBeTrue();

    (new AdvanceDurableSwarm($response->runId, 1))->handle($manager);

    $history = app(SwarmHistory::class)->find($response->runId);

    expect($manager->find($response->runId)['status'])->toBe('completed')
        ->and($history['output'])
        ->toContain('rejected and not published')
        ->not->toContain('approved and published');
})->with([
    'rejected' => [['approved' => false, 'decision' => 'reject']],
    'missing value' => [['decision' => 'approve']],
    'string true' => [['approved' => 'true']],
]);

test('durable-approval-workflow runner command refuses to start without both capture settings', function (string $key) {
    config()->set($key, false);

    $commandClass = $this->namespace.'\\Console\\Commands\\SwarmExampleApprovalWorkflowCommand';
    Artisan::registerCommand(new $commandClass);

    $exit = Artisan::call('swarm:example:approval-workflow', ['action' => 'start', 'arg1' => 'Pilot policy']);

    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain('SWARM_CAPTURE_INPUTS')->toContain('SWARM_CAPTURE_OUTPUTS')
        ->and(DB::table('swarm_durable_runs')->count())->toBe(0);
})->with(['swarm.capture.inputs', 'swarm.capture.outputs']);

test('durable-approval-workflow runner command follows the bound capture policy, not the raw settings', function (CaptureDecision $decision, int $expectedExit) {
    config()->set('swarm.capture.inputs', $decision === CaptureDecision::Full);
    config()->set('swarm.capture.outputs', $decision === CaptureDecision::Full);

    app()->instance(CapturePolicy::class, new class($decision === CaptureDecision::Full ? CaptureDecision::Redact : CaptureDecision::Full) implements CapturePolicy
    {
        public function __construct(private CaptureDecision $decision) {}

        public function inputs(?RunContext $context = null, ?Actor $actor = null): CaptureDecision
        {
            return $this->decision;
        }

        public function outputs(?RunContext $context = null, ?Actor $actor = null): CaptureDecision
        {
            return $this->decision;
        }

        public function artifacts(?RunContext $context = null, ?Actor $actor = null): CaptureDecision
        {
            return $this->decision;
        }

        public function activeContext(?RunContext $context = null, ?Actor $actor = null): CaptureDecision
        {
            return $this->decision;
        }
    });
    app()->forgetInstance(SwarmCapture::class);

    $commandClass = $this->namespace.'\\Console\\Commands\\SwarmExampleApprovalWorkflowCommand';
    Artisan::registerCommand(new $commandClass);

    $exit = Artisan::call('swarm:example:approval-workflow', ['action' => 'start', 'arg1' => 'Pilot policy']);

    expect($exit)->toBe($expectedExit);
})->with([
    'settings on, policy redacts' => [CaptureDecision::Full, 1],
    'settings off, policy allows full capture' => [CaptureDecision::Redact, 0],
]);

test('durable-approval-workflow runner command requires an explicit decision to signal', function () {
    $commandClass = $this->namespace.'\\Console\\Commands\\SwarmExampleApprovalWorkflowCommand';
    Artisan::registerCommand(new $commandClass);

    $exit = Artisan::call('swarm:example:approval-workflow', ['action' => 'signal', 'arg1' => 'some-run']);

    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain('approve or reject');
});
