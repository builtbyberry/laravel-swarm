<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Runners\Durable;

use BuiltByBerry\LaravelSwarm\Exceptions\NestedWaitPublishRefusedException;
use Closure;

/**
 * The runs whose wait outcome is being published in this process (#667).
 *
 * A wait closer (a signal, a wait timeout, a child's outcome) reads the run's context
 * with a locking read, adds its outcome and writes the whole context back. Code that runs
 * inside that window in the same database transaction (a query listener, a hook) and
 * closes another wait of the same run would have its outcome written over by the outer
 * write; row locks do not stop it, because it is one transaction. The three closers
 * publish through {@see around()}, so such a nested publish is refused instead, before it
 * reads the context. It is refused inside its own savepoint, after its store call closed
 * its wait, so that close is undone with it.
 *
 * Static, as ActiveRunContext is: the closers belong to manager graphs that may be built
 * more than once in a process, and the window must be shared by all of them. The hold is
 * released in a finally. A hold stranded by a hard timeout or a fatal error is cleared
 * by {@see flush()}, which the service provider calls at the end of every Octane
 * operation, as it does for ActiveRunContext.
 *
 * @internal
 */
final class DurableWaitPublishGuard
{
    /** @var array<string, true> */
    private static array $publishing = [];

    /**
     * Run $publish while holding $runId, which must be the run row's own run_id: an id
     * spelled differently by a caller can still match the row (MySQL compares
     * case-insensitively).
     *
     * @template T
     *
     * @param  Closure(): T  $publish
     * @return T
     *
     * @throws NestedWaitPublishRefusedException another closer of this run is publishing
     */
    public static function around(string $runId, Closure $publish): mixed
    {
        // Refused before the hold is taken: a refused publish never releases the hold of
        // the publish it is nested in.
        if (isset(self::$publishing[$runId])) {
            throw new NestedWaitPublishRefusedException("Durable run [{$runId}] is publishing another wait's outcome in this database transaction.");
        }

        self::$publishing[$runId] = true;

        try {
            return $publish();
        } finally {
            unset(self::$publishing[$runId]);
        }
    }

    /**
     * Drop every hold. Only for the end of an operation (an Octane reset), never while a
     * publish may be running.
     */
    public static function flush(): void
    {
        self::$publishing = [];
    }
}
