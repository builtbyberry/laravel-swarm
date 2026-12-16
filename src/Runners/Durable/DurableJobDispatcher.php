<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Runners\Durable;

use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\NativeInputStore;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableBranch;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceNativeAgentSettingsDurableBranch;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceNativeAgentSettingsDurableSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceNativeInputDurableBranch;
use BuiltByBerry\LaravelSwarm\Jobs\AdvanceNativeInputDurableSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\ResumeNativeAgentSettingsQueuedHierarchicalSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\ResumeNativeInputQueuedHierarchicalSwarm;
use BuiltByBerry\LaravelSwarm\Jobs\ResumeQueuedHierarchicalSwarm;
use BuiltByBerry\LaravelSwarm\Support\NativeInputManifest;
use Illuminate\Container\Container;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Foundation\Bus\PendingDispatch;

/**
 * @internal
 */
class DurableJobDispatcher
{
    /**
     * Native-input versions already read, keyed by run id. Null means this
     * instance does not memoize: every container-resolved dispatcher stays that
     * way, and only a copy made by forDrain() fills the array.
     *
     * @var array<string, int|null>|null
     */
    protected ?array $nativeInputVersions = null;

    public function __construct(
        protected ConfigRepository $config,
        protected ?ContextStore $contexts = null,
        protected ?NativeInputStore $nativeInputs = null,
    ) {}

    /**
     * A copy that reads each run's native-input version once and reuses it for
     * every later job it builds for that run. Hold it for one outbox drain and
     * then drop it: the next drain takes a new copy and reads the versions fresh.
     * Within the drain a run's first result is reused, a null one (no context row)
     * included. The copy shares this instance's stores; only the memo is its own.
     * This instance is left as it was, so it never memoizes.
     */
    public function forDrain(): static
    {
        $dispatcher = clone $this;
        $dispatcher->nativeInputVersions = [];

        return $dispatcher;
    }

    public function dispatchStep(string $runId, int $stepIndex, ?string $connection = null, ?string $queue = null): PendingDispatch
    {
        return new PendingDispatch($this->makeStepJob($runId, $stepIndex, $connection, $queue));
    }

    public function dispatchBranch(string $runId, string $branchId, ?string $connection = null, ?string $queue = null): PendingDispatch
    {
        return new PendingDispatch($this->makeBranchJob($runId, $branchId, $connection, $queue));
    }

    /**
     * @param  array<string, mixed>  $run
     */
    public function dispatchQueuedHierarchicalResume(array $run): void
    {
        $this->dispatchQueuedResumeById(
            (string) $run['run_id'],
            $run['queue_connection'] ?? null,
            $run['queue_name'] ?? null,
        );
    }

    public function dispatchQueuedResumeById(string $runId, ?string $connection = null, ?string $queue = null): void
    {
        [$connection, $queue] = $this->queuedResumeRoute($connection, $queue);
        $dispatch = new PendingDispatch($this->makeQueuedResumeJob($runId, $connection, $queue));
        unset($dispatch);
    }

    /**
     * Push a step job for the database relay and return what the accepting queue's
     * push() returned: the job is built exactly as dispatchStep() builds it. On the
     * deferred driver that result is the DeferredCallback Laravel registered, which
     * the relay runs inside its own cycle before it deletes the row. Ordinary direct
     * recovery still uses dispatchStep().
     */
    public function pushStep(string $runId, int $stepIndex, ?string $connection = null, ?string $queue = null): mixed
    {
        return $this->push($this->makeStepJob($runId, $stepIndex, $connection, $queue));
    }

    /**
     * Push a branch job for the database relay and return the accepting queue's push
     * result; see pushStep().
     */
    public function pushBranch(string $runId, string $branchId, ?string $connection = null, ?string $queue = null): mixed
    {
        return $this->push($this->makeBranchJob($runId, $branchId, $connection, $queue));
    }

    /**
     * Push a queued hierarchical resume job for the database relay, routed as
     * dispatchQueuedResumeById() routes it, and return the accepting queue's push
     * result; see pushStep().
     */
    public function pushQueuedResumeById(string $runId, ?string $connection = null, ?string $queue = null): mixed
    {
        [$connection, $queue] = $this->queuedResumeRoute($connection, $queue);

        return $this->push($this->makeQueuedResumeJob($runId, $connection, $queue));
    }

    /**
     * The connection and queue a queued resume job is pushed on: the configured
     * resume override when there is one, otherwise the run's own.
     *
     * @return array{0: mixed, 1: mixed}
     */
    private function queuedResumeRoute(?string $connection, ?string $queue): array
    {
        return [
            $this->config->get('swarm.queue.hierarchical_parallel.resume.connection') ?? $connection,
            $this->config->get('swarm.queue.hierarchical_parallel.resume.name') ?? $queue,
        ];
    }

    /**
     * Dispatch the job through the bus resolved at call time, as PendingDispatch's
     * destructor does, and return its result: the accepting queue's push() result
     * when the bus queues it. It does not go through PendingDispatch, so it skips
     * PendingDispatch's ShouldBeUnique lock, after-response, PreparesForDispatch and
     * debounce handling. That is
     * equivalent only while the jobs pushed here (AdvanceDurableSwarm,
     * AdvanceDurableBranch, ResumeQueuedHierarchicalSwarm and their native-input
     * subclasses) are plain ShouldQueue jobs; a test pins that they are not
     * ShouldBeUnique.
     */
    private function push(object $job): mixed
    {
        return Container::getInstance()->make(BusDispatcher::class)->dispatch($job);
    }

    public function makeStepJob(string $runId, int $stepIndex, ?string $connection = null, ?string $queue = null, ?int $outboxEntryId = null): AdvanceDurableSwarm
    {
        $job = match ($this->nativeInputVersion($runId)) {
            NativeInputManifest::SETTINGS_VERSION => new AdvanceNativeAgentSettingsDurableSwarm($runId, $stepIndex, outboxEntryId: $outboxEntryId),
            NativeInputManifest::VERSION => new AdvanceNativeInputDurableSwarm($runId, $stepIndex, outboxEntryId: $outboxEntryId),
            default => new AdvanceDurableSwarm($runId, $stepIndex, outboxEntryId: $outboxEntryId),
        };

        if ($job instanceof AdvanceNativeInputDurableSwarm || $job instanceof AdvanceNativeAgentSettingsDurableSwarm) {
            $job->afterCommit();
        }

        if ($connection) {
            $job->onConnection($connection);
        }

        if ($queue) {
            $job->onQueue($queue);
        }

        return $job;
    }

    public function makeBranchJob(string $runId, string $branchId, ?string $connection = null, ?string $queue = null, ?int $outboxEntryId = null): AdvanceDurableBranch
    {
        $job = match ($this->nativeInputVersion($runId)) {
            NativeInputManifest::SETTINGS_VERSION => new AdvanceNativeAgentSettingsDurableBranch($runId, $branchId, outboxEntryId: $outboxEntryId),
            NativeInputManifest::VERSION => new AdvanceNativeInputDurableBranch($runId, $branchId, outboxEntryId: $outboxEntryId),
            default => new AdvanceDurableBranch($runId, $branchId, outboxEntryId: $outboxEntryId),
        };

        if ($job instanceof AdvanceNativeInputDurableBranch || $job instanceof AdvanceNativeAgentSettingsDurableBranch) {
            $job->afterCommit();
        }

        if ($connection) {
            $job->onConnection($connection);
        }

        if ($queue) {
            $job->onQueue($queue);
        }

        return $job;
    }

    public function makeQueuedResumeJob(string $runId, ?string $connection = null, ?string $queue = null): ResumeQueuedHierarchicalSwarm
    {
        $job = match ($this->nativeInputVersion($runId)) {
            NativeInputManifest::SETTINGS_VERSION => new ResumeNativeAgentSettingsQueuedHierarchicalSwarm($runId),
            NativeInputManifest::VERSION => new ResumeNativeInputQueuedHierarchicalSwarm($runId),
            default => new ResumeQueuedHierarchicalSwarm($runId),
        };

        if ($job instanceof ResumeNativeInputQueuedHierarchicalSwarm || $job instanceof ResumeNativeAgentSettingsQueuedHierarchicalSwarm) {
            $job->afterCommit();
        }

        if ($connection) {
            $job->onConnection($connection);
        }

        if ($queue) {
            $job->onQueue($queue);
        }

        return $job;
    }

    protected function nativeInputVersion(string $runId): ?int
    {
        if ($this->nativeInputVersions === null) {
            return $this->readNativeInputVersion($runId);
        }

        if (array_key_exists($runId, $this->nativeInputVersions)) {
            return $this->nativeInputVersions[$runId];
        }

        // A read that throws stores nothing, so the next job for the run reads again.
        return $this->nativeInputVersions[$runId] = $this->readNativeInputVersion($runId);
    }

    /**
     * Read the run's context and, when it names one, its native-input row: no memo.
     */
    protected function readNativeInputVersion(string $runId): ?int
    {
        $context = ($this->contexts ?? Container::getInstance()->make(ContextStore::class))->find($runId);

        $reference = $context['native_input_ref'] ?? null;
        if (! is_string($reference)) {
            return null;
        }

        $row = ($this->nativeInputs ?? Container::getInstance()->make(NativeInputStore::class))->find($reference);

        if (! is_array($row)) {
            return NativeInputManifest::VERSION;
        }

        return (int) ($row['format_version'] ?? ($row['payload']['version'] ?? NativeInputManifest::VERSION));
    }
}
