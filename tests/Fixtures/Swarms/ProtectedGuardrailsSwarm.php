<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms;

use BuiltByBerry\LaravelSwarm\Attributes\Topology;
use BuiltByBerry\LaravelSwarm\Concerns\Runnable;
use BuiltByBerry\LaravelSwarm\Contracts\Swarm;
use BuiltByBerry\LaravelSwarm\Enums\Topology as TopologyEnum;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;

/**
 * A non-public guardrails() helper is not a guardrails declaration.
 */
#[Topology(TopologyEnum::Sequential)]
class ProtectedGuardrailsSwarm implements Swarm
{
    use Runnable;

    public function agents(): array
    {
        return [new FakeResearcher, new FakeWriter, new FakeEditor];
    }

    /**
     * @return array<int, never>
     */
    protected function guardrails(): array
    {
        return [];
    }
}
