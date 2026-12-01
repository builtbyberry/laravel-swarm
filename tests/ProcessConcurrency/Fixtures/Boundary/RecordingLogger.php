<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\Boundary;

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * Records every log entry a worker process makes, so the test can read what recovery
 * reported about a failure it caught.
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public array $entries = [];

    /**
     * @param  array<string, mixed>  $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->entries[] = [
            'level' => is_string($level) ? $level : 'unknown',
            'message' => (string) $message,
            'context' => array_map(static fn (mixed $value): mixed => is_scalar($value) || $value === null ? $value : get_debug_type($value), $context),
        ];
    }

    /**
     * @return list<array{level: string, message: string, context: array<string, mixed>}>
     */
    public function containing(string $text): array
    {
        return array_values(array_filter($this->entries, static fn (array $entry): bool => str_contains($entry['message'], $text)));
    }
}
