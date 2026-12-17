<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Support;

/**
 * What recovery may start an undispatched durable child with: the context its parent gave
 * it, or the reason there is none.
 *
 * @internal
 */
final readonly class DurableChildRecoveryInput
{
    /**
     * @param  array<string, mixed>|null  $context
     */
    private function __construct(
        public ?array $context,
        public ?string $reason,
    ) {}

    /**
     * @param  array<string, mixed>  $context
     */
    public static function usable(array $context): self
    {
        return new self($context, null);
    }

    public static function unusable(string $reason): self
    {
        return new self(null, $reason);
    }
}
