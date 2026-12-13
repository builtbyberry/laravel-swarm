<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Contracts;

use BuiltByBerry\LaravelSwarm\Support\RunContext;

interface DispatchesChildSwarms
{
    /**
     * Keep this fast, deterministic and free of side effects: it can be called
     * more than once for one step checkpoint. For when it is called, see
     * https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-waits-and-signals.md#creating-a-wait-from-application-code
     *
     * A child with `required` set fails the parent if it fails or is cancelled. Without it
     * the parent continues, and its next agent is not told.
     *
     * @return array<int, array{swarm: class-string<Swarm>, task: string|array<string, mixed>|RunContext, required?: bool}>
     */
    public function durableChildSwarms(RunContext $context): array;
}
