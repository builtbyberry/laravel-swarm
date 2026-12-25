<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Support;

use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Contracts\Swarm;
use BuiltByBerry\LaravelSwarm\Enums\ExecutionMode;
use BuiltByBerry\LaravelSwarm\Enums\Topology;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * @internal
 */
class SwarmExecutionState
{
    public readonly NativeAgentSettingsAttempt $nativeSettingsAttempt;

    public function __construct(
        public readonly Swarm $swarm,
        public readonly Topology $topology,
        public readonly ExecutionMode $executionMode,
        public readonly float $deadlineMonotonic,
        public readonly int $maxAgentExecutions,
        public readonly int $ttlSeconds,
        public readonly ?int $leaseSeconds,
        public readonly ?string $executionToken,
        public readonly ?Closure $verifyOwnership,
        public readonly RunContext $context,
        public readonly ContextStore $contextStore,
        public readonly ArtifactRepository $artifactRepository,
        public readonly RunHistoryStore $historyStore,
        public readonly Dispatcher $events,
        /**
         * When set to `multi_worker` for hierarchical `queue()`, parallel route nodes use
         * coordinated branch jobs instead of in-process execution.
         */
        public readonly ?string $queueHierarchicalParallelCoordination = null,
        ?NativeAgentSettingsAttempt $nativeSettingsAttempt = null,
        /**
         * When set, a step's context is written back through this instead of
         * `$contextStore->put()`. A durable step sets it so the write keeps what a wait
         * closer committed while the step ran (#652).
         *
         * @var (Closure(RunContext): mixed)|null
         */
        public readonly ?Closure $persistContext = null,
        /**
         * When set, called before a hierarchical worker's memory snapshot is written and
         * again directly before its agent is prompted, after everything of the step that can
         * run application code. It throws to stop a worker that lost its run.
         *
         * @var (Closure(): mixed)|null
         */
        public readonly ?Closure $beforeInvocation = null,
    ) {
        $this->nativeSettingsAttempt = $nativeSettingsAttempt ?? new NativeAgentSettingsAttempt;
    }
}
