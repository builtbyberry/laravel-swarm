<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Runners\Durable;

use BuiltByBerry\LaravelSwarm\Attributes\DurableRetry;
use BuiltByBerry\LaravelSwarm\Contracts\ConfiguresDurableRetries;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\Swarm;
use BuiltByBerry\LaravelSwarm\Enums\Topology;
use BuiltByBerry\LaravelSwarm\Exceptions\LostDurableLeaseException;
use BuiltByBerry\LaravelSwarm\Exceptions\LostSwarmLeaseException;
use BuiltByBerry\LaravelSwarm\Exceptions\UnsupportedNativeApprovalException;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseRunHistoryStore;
use BuiltByBerry\LaravelSwarm\Responses\DurableRetryPolicy;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Support\SwarmCapture;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Laravel\Ai\Exceptions\ApprovalNotResumableException;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Throwable;

/**
 * @internal
 */
class DurableRetryHandler
{
    public function __construct(
        protected DurableRunStore $durableRuns,
        protected DatabaseRunHistoryStore $historyStore,
        protected Connection $connection,
        protected SwarmCapture $capture,
        protected DurableRunContext $runs,
        protected DurableEagerDispatcher $eager,
        protected LoggerInterface $logger,
    ) {}

    /**
     * @param  array<string, mixed>  $run
     * @return array{scheduled: bool}
     */
    public function scheduleRunRetryIfAllowed(array $run, Swarm $swarm, RunContext $context, string $token, int $stepLeaseSeconds, int $stepIndex, Throwable $exception): array
    {
        if ($exception instanceof UnsupportedNativeApprovalException || $exception instanceof ApprovalNotResumableException) {
            return ['scheduled' => false];
        }

        $policy = $this->resolveRetryPolicy($swarm, $this->agentClassForStep($swarm, $run, $stepIndex));

        if ($policy === null || $this->isNonRetryable($policy, $exception)) {
            return ['scheduled' => false];
        }

        $attempt = ((int) ($run['retry_attempt'] ?? 0)) + 1;

        if ($attempt > $policy->maxAttempts) {
            return ['scheduled' => false];
        }

        $nextRetryAt = Carbon::now('UTC')->addSeconds($policy->delayForAttempt($attempt));
        $isZeroDelay = $policy->delayForAttempt($attempt) === 0;

        $this->logger->warning('Durable swarm step failed — scheduling retry.', [
            'run_id' => (string) $run['run_id'],
            'step_index' => $stepIndex,
            'retry_attempt' => $attempt,
            'max_attempts' => $policy->maxAttempts,
            'next_retry_at' => $nextRetryAt->toJSON(),
            'exception' => $exception::class,
            'message' => $exception->getMessage(),
        ]);

        $held = false;

        try {
            $this->connection->transaction(function () use ($run, $token, $policy, $attempt, $nextRetryAt, $context, $stepLeaseSeconds, $isZeroDelay, &$held): void {
                $held = false;
                $this->durableRuns->scheduleRetry($run['run_id'], $token, $policy->toArray(), $attempt, $nextRetryAt);
                $retryMetadata = [
                    'durable_retry_attempt' => $attempt,
                    'durable_next_retry_at' => $nextRetryAt->toJSON(),
                ];

                // The store left the run waiting rather than pending: it holds the retry
                // for an open wait (#653; see DatabaseDurableRunStore::scheduleRetry()). The
                // status is read in this transaction, after the store's own write, so it is
                // the one that write left. History follows the run, and nothing is enqueued
                // here.
                if ($this->retryStatus((string) $run['run_id']) === 'waiting') {
                    $this->historyStore->holdDurableRetryWhileWaiting($run['run_id'], $retryMetadata, $this->runs->ttlSeconds());
                    $held = true;

                    return;
                }

                // A wait may have closed while the step ran; scheduleRetry() holds the run row.
                $this->runs->mergeCloserOutcomes($context);
                $this->historyStore->syncDurableState($run['run_id'], 'pending', $this->capture->context($context), array_merge($context->metadata, $retryMetadata), $this->runs->ttlSeconds(), false, $token, $stepLeaseSeconds);
                // Zero-delay retries are enqueued inside the transaction so the
                // outbox row and the retry state change are always atomic.
                if ($isZeroDelay) {
                    $this->eager->enqueueStep($run['run_id'], (int) $run['next_step_index'], $run['queue_connection'], $run['queue_name']);
                }
            });
        } catch (LostDurableLeaseException|LostSwarmLeaseException) {
            // The execution lease expired before or during the retry transaction.
            // Another process (e.g. swarm:recover) must have taken ownership.
            // Returning 'scheduled: true' prevents the caller from failing the run —
            // recovery will redispatch it when it next polls.
            return ['scheduled' => true];
        }

        if ($held) {
            $this->logger->info('Durable swarm step retry held until the run\'s open wait closes.', [
                'run_id' => (string) $run['run_id'],
                'step_index' => $stepIndex,
                'retry_attempt' => $attempt,
                'next_retry_at' => $nextRetryAt->toJSON(),
            ]);
        }

        return ['scheduled' => true];
    }

    /**
     * The status the store's retry write left on the run, read in that write's
     * transaction. The bundled store reads the status column alone.
     */
    protected function retryStatus(string $runId): ?string
    {
        if ($this->durableRuns instanceof DatabaseDurableRunStore) {
            return $this->durableRuns->statusOf($runId);
        }

        $status = $this->durableRuns->find($runId)['status'] ?? null;

        return is_string($status) ? $status : null;
    }

    /**
     * @param  array<string, mixed>  $run
     * @param  array<string, mixed>  $branch
     * @return array{scheduled: bool}
     */
    public function scheduleBranchRetryIfAllowed(array $run, array $branch, Swarm $swarm, RunContext $context, string $token, Throwable $exception): array
    {
        if ($exception instanceof UnsupportedNativeApprovalException || $exception instanceof ApprovalNotResumableException) {
            return ['scheduled' => false];
        }

        $policy = $this->resolveRetryPolicy($swarm, (string) $branch['agent_class']);

        if ($policy === null || $this->isNonRetryable($policy, $exception)) {
            return ['scheduled' => false];
        }

        $attempt = ((int) ($branch['retry_attempt'] ?? 0)) + 1;

        if ($attempt > $policy->maxAttempts) {
            return ['scheduled' => false];
        }

        $nextRetryAt = Carbon::now('UTC')->addSeconds($policy->delayForAttempt($attempt));
        $isZeroDelay = $policy->delayForAttempt($attempt) === 0;

        $this->logger->warning('Durable swarm branch failed — scheduling retry.', [
            'run_id' => (string) $run['run_id'],
            'branch_id' => (string) $branch['branch_id'],
            'agent_class' => (string) $branch['agent_class'],
            'retry_attempt' => $attempt,
            'max_attempts' => $policy->maxAttempts,
            'next_retry_at' => $nextRetryAt->toJSON(),
            'exception' => $exception::class,
            'message' => $exception->getMessage(),
        ]);

        try {
            $this->connection->transaction(function () use ($run, $branch, $token, $policy, $attempt, $nextRetryAt, $isZeroDelay): void {
                $this->durableRuns->scheduleBranchRetry($run['run_id'], (string) $branch['branch_id'], $token, $policy->toArray(), $attempt, $nextRetryAt);
                if ($isZeroDelay) {
                    $connection = $branch['queue_connection'] ?? $run['queue_connection'];
                    $queue = $branch['queue_name'] ?? $run['queue_name'];
                    $this->eager->enqueueBranch($run['run_id'], (string) $branch['branch_id'], $connection, $queue);
                }
            });
        } catch (LostDurableLeaseException|LostSwarmLeaseException) {
            // Same semantics as the run retry catch above — lease lost, recovery takes over.
            return ['scheduled' => true];
        }

        return ['scheduled' => true];
    }

    public function resolveRetryPolicy(Swarm $swarm, ?string $agentClass = null): ?DurableRetryPolicy
    {
        if ($agentClass !== null && $swarm instanceof ConfiguresDurableRetries) {
            $policy = $swarm->durableAgentRetryPolicy($agentClass);

            if ($policy instanceof DurableRetryPolicy) {
                return $policy;
            }
        }

        if ($agentClass !== null && class_exists($agentClass)) {
            $attributes = (new ReflectionClass($agentClass))->getAttributes(DurableRetry::class);

            if ($attributes !== []) {
                $retry = $attributes[0]->newInstance();

                return new DurableRetryPolicy($retry->maxAttempts, $retry->backoffSeconds, $retry->nonRetryable);
            }
        }

        if ($swarm instanceof ConfiguresDurableRetries) {
            return $swarm->durableRetryPolicy();
        }

        $attributes = (new ReflectionClass($swarm))->getAttributes(DurableRetry::class);

        if ($attributes !== []) {
            $retry = $attributes[0]->newInstance();

            return new DurableRetryPolicy($retry->maxAttempts, $retry->backoffSeconds, $retry->nonRetryable);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $run
     */
    public function agentClassForStep(Swarm $swarm, array $run, int $stepIndex): ?string
    {
        if ($run['topology'] === Topology::Sequential->value) {
            $agents = $swarm->agents();

            return isset($agents[$stepIndex]) ? $agents[$stepIndex]::class : null;
        }

        return null;
    }

    protected function isNonRetryable(DurableRetryPolicy $policy, Throwable $exception): bool
    {
        foreach ($policy->nonRetryable as $class) {
            if (is_a($exception, $class)) {
                return true;
            }
        }

        return false;
    }
}
