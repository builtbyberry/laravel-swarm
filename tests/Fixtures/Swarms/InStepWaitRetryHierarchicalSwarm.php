<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms;

use BuiltByBerry\LaravelSwarm\Attributes\Topology;
use BuiltByBerry\LaravelSwarm\Concerns\Runnable;
use BuiltByBerry\LaravelSwarm\Contracts\ConfiguresDurableRetries;
use BuiltByBerry\LaravelSwarm\Contracts\Swarm;
use BuiltByBerry\LaravelSwarm\Enums\Topology as TopologyEnum;
use BuiltByBerry\LaravelSwarm\Responses\DurableRetryPolicy;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Support\InStepWaitRetryScenarios;

/**
 * #653 — FakeHierarchicalFullSwarm with the swarm-level retry policy
 * InStepWaitRetryScenarios sets (a hierarchical step resolves no per-agent policy).
 */
#[Topology(TopologyEnum::Hierarchical)]
class InStepWaitRetryHierarchicalSwarm implements ConfiguresDurableRetries, Swarm
{
    use Runnable;

    public function agents(): array
    {
        return [new FakeHierarchicalCoordinator, new FakeWriter, new FakeEditor, new FakeResearcher];
    }

    public function durableRetryPolicy(): DurableRetryPolicy
    {
        return InStepWaitRetryScenarios::policy();
    }

    public function durableAgentRetryPolicy(string $agentClass): ?DurableRetryPolicy
    {
        return null;
    }
}
