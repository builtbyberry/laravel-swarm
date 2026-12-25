<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms;

use BuiltByBerry\LaravelSwarm\Attributes\Topology;
use BuiltByBerry\LaravelSwarm\Contracts\RoutesDurableBranches;
use BuiltByBerry\LaravelSwarm\Enums\Topology as TopologyEnum;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use Closure;

/**
 * The full hierarchical swarm with application code that routes each branch.
 */
#[Topology(TopologyEnum::Hierarchical)]
class FakeRoutedHierarchicalSwarm extends FakeHierarchicalFullSwarm implements RoutesDurableBranches
{
    public static ?Closure $onRoute = null;

    public function durableBranchQueue(RunContext $context, array $branch): array
    {
        if (self::$onRoute !== null) {
            (self::$onRoute)();
        }

        return [];
    }
}
