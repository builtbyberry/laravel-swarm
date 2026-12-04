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
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Support\InStepWaitRetryScenarios;

/**
 * #653 — FakeSequentialSwarm with the retry policy InStepWaitRetryScenarios sets.
 */
#[Topology(TopologyEnum::Sequential)]
class InStepWaitRetrySequentialSwarm implements ConfiguresDurableRetries, Swarm
{
    use Runnable;

    public function agents(): array
    {
        return [new FakeResearcher, new FakeWriter, new FakeEditor];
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
