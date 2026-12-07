<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms;

use BuiltByBerry\LaravelSwarm\Attributes\Topology;
use BuiltByBerry\LaravelSwarm\Concerns\Runnable;
use BuiltByBerry\LaravelSwarm\Contracts\Swarm;
use BuiltByBerry\LaravelSwarm\Enums\Topology as TopologyEnum;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\PlainStreamEditor;

/**
 * The same two steps as {@see FinalNodeBatchingStreamingSwarm} without
 * #[DurableStreaming]: a run that never pinned streaming writes no seal (#678).
 */
#[Topology(TopologyEnum::Sequential)]
class FinalNodeUnpinnedSequentialSwarm implements Swarm
{
    use Runnable;

    public function agents(): array
    {
        return [
            new PlainStreamEditor('first'),
            new PlainStreamEditor('final'),
        ];
    }
}
