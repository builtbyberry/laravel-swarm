<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms;

use BuiltByBerry\LaravelSwarm\Attributes\DurableStreaming;
use BuiltByBerry\LaravelSwarm\Attributes\Topology;
use BuiltByBerry\LaravelSwarm\Concerns\Runnable;
use BuiltByBerry\LaravelSwarm\Contracts\Swarm;
use BuiltByBerry\LaravelSwarm\Enums\Topology as TopologyEnum;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\BatchingStreamEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\PlainStreamEditor;

/**
 * A two-step sequential durable streaming swarm whose LAST step is scripted by
 * {@see BatchingStreamEditor}, so the terminal step's held deltas and its seal
 * can be observed (#678).
 */
#[Topology(TopologyEnum::Sequential)]
#[DurableStreaming]
class FinalNodeBatchingStreamingSwarm implements Swarm
{
    use Runnable;

    public function agents(): array
    {
        return [
            new PlainStreamEditor('first'),
            new BatchingStreamEditor('final'),
        ];
    }
}
