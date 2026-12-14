<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Feature\Citations\Fixtures;

use BuiltByBerry\LaravelSwarm\Attributes\Topology;
use BuiltByBerry\LaravelSwarm\Enums\Topology as TopologyEnum;

/**
 * CitationStaticSwarm with no finish node: the plan ends on its second worker.
 */
#[Topology(TopologyEnum::StaticHierarchical)]
class CitationWorkerEndedSwarm extends CitationStaticSwarm
{
    public function plan(): array
    {
        $plan = parent::plan();
        unset($plan['nodes']['second']['next'], $plan['nodes']['finish']);

        return $plan;
    }
}
