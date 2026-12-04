<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms;

use BuiltByBerry\LaravelSwarm\Attributes\Topology;
use BuiltByBerry\LaravelSwarm\Contracts\ConfiguresDurableRetries;
use BuiltByBerry\LaravelSwarm\Enums\Topology as TopologyEnum;
use BuiltByBerry\LaravelSwarm\Responses\DurableRetryPolicy;
use BuiltByBerry\LaravelSwarm\Tests\Support\InStepWaitRetryScenarios;

/**
 * #653 — FakeStaticHierarchicalChainSwarm with the swarm-level retry policy
 * InStepWaitRetryScenarios sets.
 */
#[Topology(TopologyEnum::StaticHierarchical)]
class InStepWaitRetryStaticHierarchicalSwarm extends FakeStaticHierarchicalChainSwarm implements ConfiguresDurableRetries
{
    public function durableRetryPolicy(): DurableRetryPolicy
    {
        return InStepWaitRetryScenarios::policy();
    }

    public function durableAgentRetryPolicy(string $agentClass): ?DurableRetryPolicy
    {
        return null;
    }
}
