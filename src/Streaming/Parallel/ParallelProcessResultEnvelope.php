<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Streaming\Parallel;

/** @internal */
final class ParallelProcessResultEnvelope
{
    /**
     * Decode only a result frame authenticated with the branch's key. Every
     * supported Laravel (13.44.1 and later) frames the child's result, so
     * unframed stdout is never a result (#679). A missing or invalid frame, or an
     * empty key, decodes to null.
     *
     * Wire grammar: https://github.com/laravel/framework/blob/c37133b89b30a86eb404537151edd8944e938f0a/src/Illuminate/Concurrency/ProcessDriver.php
     *
     * @return array<string, mixed>|null
     */
    public static function decode(string $output, string $key): ?array
    {
        if ($key === '') {
            return null;
        }

        $marker = '@@LARAVEL-CONCURRENCY-V1@@';
        $length = strlen($output);
        $position = strrpos($output, $marker);

        while ($position !== false) {
            if (preg_match('/\G([A-Za-z0-9+\/=]+)@@([0-9a-f]{64})@@/', $output, $matches, 0, $position + strlen($marker))
                && hash_equals(hash_hmac('sha256', $matches[1], $key), $matches[2])) {
                $payload = base64_decode($matches[1], true);
                $decoded = is_string($payload) ? json_decode($payload, true) : null;

                if (is_array($decoded) && array_key_exists('successful', $decoded)) {
                    return $decoded;
                }
            }

            $position = $position === 0 ? false : strrpos($output, $marker, $position - $length - 1);
        }

        return null;
    }
}
