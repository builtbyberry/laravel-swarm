<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Contracts;

/**
 * Optional contract for swarms that declare guardrails.
 *
 * A swarm with a public guardrails() method must implement this interface;
 * running one that does not throws a SwarmException, because its guardrails
 * would otherwise be silently skipped.
 *
 * Return class names (resolved via the container) or pre-built instances.
 *
 * @phpstan-type GuardrailRef object|class-string
 */
interface DefinesGuardrails
{
    /**
     * @return array<int, GuardrailRef>
     */
    public function guardrails(): array;
}
