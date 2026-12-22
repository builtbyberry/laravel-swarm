<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Runners\Durable;

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\Swarm;
use BuiltByBerry\LaravelSwarm\Enums\ExecutionMode;
use BuiltByBerry\LaravelSwarm\Enums\Topology;
use BuiltByBerry\LaravelSwarm\Events\SwarmStarted;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Support\SwarmCapture;
use BuiltByBerry\LaravelSwarm\Support\SwarmExecutionState;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;

/**
 * @internal
 */
class DurableStepExecutionBuilder
{
    public function __construct(
        protected DurableRunStore $durableRuns,
        protected DatabaseRunHistoryStore $historyStore,
        protected ContextStore $contextStore,
        protected ArtifactRepository $artifactRepository,
        protected Dispatcher $events,
        protected Connection $connection,
        protected SwarmCapture $capture,
        protected Application $application,
        protected DurableRunContext $runs,
        protected DurablePayloadCapture $payloads,
    ) {}

    /**
     * @param  array<string, mixed>  $run
     * @return array{0: Swarm, 1: SwarmExecutionState}
     */
    public function build(array $run, string $token, RunContext $context, int $expectedStepIndex, int $stepLeaseSeconds): array
    {
        $runId = (string) $run['run_id'];
        $swarm = $this->application->make($run['swarm_class']);

        if (! $swarm instanceof Swarm) {
            throw new SwarmException("Unable to resolve durable swarm [{$run['swarm_class']}] from the container.");
        }

        $this->connection->transaction(function () use ($runId, $token, $expectedStepIndex, $context, $stepLeaseSeconds): void {
            $this->durableRuns->markRunning($runId, $token, $expectedStepIndex);
            // The context was loaded before the lease's step started. A signal, wait
            // timeout or child outcome committed since is merged in now, under the run
            // row markRunning() holds, so the step starts from it, the history below
            // publishes it, and every write and boundary decision of this step keeps it
            // (#652).
            $this->runs->mergeCloserOutcomes($context);
            $this->historyStore->syncDurableState($runId, 'running', $this->capture->context($context), $context->metadata, $this->runs->ttlSeconds(), false, $token, $stepLeaseSeconds);
            $this->historyStore->keepNestedCloses($runId, followRun: true);
        });

        if ($expectedStepIndex === 0 && $run['current_step_index'] === null) {
            $this->events->dispatch(new SwarmStarted(
                runId: $runId,
                swarmClass: $run['swarm_class'],
                topology: $run['topology'],
                input: $this->capture->applyInput($context->input, $context),
                metadata: $this->payloads->eventMetadata($context),
                executionMode: ExecutionMode::Durable->value,
            ));
        }

        $timeoutSeconds = max((int) ceil((Carbon::parse($run['timeout_at'], 'UTC')->diffInSeconds(now('UTC'), false)) * -1), 1);

        return [$swarm, new SwarmExecutionState(
            swarm: $swarm,
            topology: Topology::from($run['topology']),
            executionMode: ExecutionMode::Durable,
            deadlineMonotonic: hrtime(true) + ($timeoutSeconds * 1_000_000_000),
            maxAgentExecutions: (int) $run['total_steps'],
            ttlSeconds: $this->runs->ttlSeconds(),
            leaseSeconds: $stepLeaseSeconds,
            executionToken: $token,
            verifyOwnership: fn (): null => $this->durableRuns->assertOwned($runId, $token),
            context: $context,
            contextStore: $this->contextStore,
            artifactRepository: $this->artifactRepository,
            historyStore: $this->historyStore,
            events: $this->events,
            queueHierarchicalParallelCoordination: null,
            persistContext: fn (RunContext $context): null => $this->persistStepContext($runId, $token, $context),
        )];
    }

    /**
     * Save what a recorded step spent, and nothing else of it, before its checkpoint. The
     * step's output becomes the next input only with the checkpoint that moves the run past
     * the step (DurableRunRecorder::checkpointSequential()): until then the context row
     * holds the input the step would need to run again (#726). Its usage is kept now
     * because a discarded attempt was still paid for.
     *
     * One short transaction: a guarded write of the run row under the step's lease (it
     * fences a lost lease, holds the run row before the context row, the wait closers'
     * order, and takes SQLite's write lock before the read), then a locking read of the
     * context row, so what a closer committed while the step ran stays in it (#652), then
     * a write of the metadata alone, made only if the row's metadata is still what was
     * read: a close of the run nested in this transaction is kept (#733). Sequential steps
     * only: a hierarchical step saves its context at its checkpoint.
     */
    protected function persistStepContext(string $runId, string $token, RunContext $context): null
    {
        $this->connection->transaction(function () use ($runId, $token, $context): void {
            if ($this->durableRuns instanceof DatabaseDurableRunStore) {
                $this->durableRuns->lockOwnedRun($runId, $token);
            } else {
                // Not reached by a durable run: durable dispatch requires a
                // DatabaseDurableRunStore (DispatchValidator::ensureDatabaseDurableInfrastructure()).
                $this->durableRuns->assertOwned($runId, $token);
            }

            $metadata = $context->metadata;

            $this->runs->writeContextMetadata(
                $runId,
                $this->contextStore,
                static function (RunContext $stored) use ($metadata): void {
                    if (array_key_exists('usage', $metadata)) {
                        $stored->mergeMetadata(['usage' => $metadata['usage']]);
                    }
                },
                fn (RunContext $stored) => $this->contextStore->put($this->capture->activeContext($stored), $this->runs->ttlSeconds()),
            );
        });

        return null;
    }
}
