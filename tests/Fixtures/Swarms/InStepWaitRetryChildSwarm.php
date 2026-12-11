<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms;

use BuiltByBerry\LaravelSwarm\Attributes\Topology;
use BuiltByBerry\LaravelSwarm\Concerns\Runnable;
use BuiltByBerry\LaravelSwarm\Contracts\Swarm;
use BuiltByBerry\LaravelSwarm\Enums\Topology as TopologyEnum;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeReviewer;

/**
 * #653 — the one-step child a failing durable step dispatches. Its agent is not one the
 * parent's steps use, so the parent's agent call counts stay its own.
 */
#[Topology(TopologyEnum::Sequential)]
class InStepWaitRetryChildSwarm implements Swarm
{
    use Runnable;

    public function agents(): array
    {
        return [new FakeReviewer];
    }
}
