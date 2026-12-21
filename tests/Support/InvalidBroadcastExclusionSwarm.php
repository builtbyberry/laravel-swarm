<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Support;

use BuiltByBerry\LaravelSwarm\Events\SwarmFailed;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use Laravel\Ai\Attributes\WithoutBroadcasting;

/**
 * Excludes a class that is not a stream event, so resolving its broadcast exclusions
 * throws InvalidArgumentException (#748). The declaration is wrong on purpose, which
 * is why this class lives with the test support code and not in tests/Fixtures.
 */
#[WithoutBroadcasting(SwarmFailed::class)]
class InvalidBroadcastExclusionSwarm extends FakeSequentialSwarm {}
