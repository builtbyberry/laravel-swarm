<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Support;

use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;

/**
 * A durable context write that lands only on the row it was made from (#733).
 *
 * A writer reads the run's context row with a locking read, applies its own change and
 * writes the row back. Another write of the same run can run inside that window, in the
 * same database transaction: a query listener, a `beforeExecuting` hook or a model hook
 * that sends a signal, times a wait out, delivers a child's outcome or dispatches a child.
 * Row locks do not order writes inside one transaction, so a plain write would put the
 * older row back over that one.
 *
 * Instead the write is conditional on the row's metadata (where every such write lands)
 * still being the text the writer read. When it is not, the writer reads the newer row,
 * applies only its own change to it again, and writes that, until a write lands. A write
 * nested inside the writer's window is kept wherever in the window it ran, and a nested
 * write rolled back to its savepoint is simply not in the newer row.
 *
 * @internal
 */
final class DurableContextWrite
{
    /**
     * Writes after the first that a writer makes before it gives up. Each retry follows a
     * write of the same run that ran inside the window, which happens a bounded number of
     * times (a wait closes once); reaching this means something writes the row on every
     * query.
     */
    public const MAX_RETRIES = 10;

    /**
     * @param  string  $expected  the metadata text the writer read with its locking read
     * @param  array<string, mixed>  $intended  the metadata its first write sets
     * @param  Closure(string): int  $write  writes while the metadata is still the given
     *                                       text; returns the rows the database reports changed
     * @param  Closure(): (array<string, mixed>|null)  $reread  the row again, with the same locking
     *                                                          read, as ['metadata' => decoded, 'metadata_text' => as stored, ...]
     * @param  Closure(array<string, mixed>): array<string, mixed>  $reapply  applies the writer's own change
     *                                                                        to that newer row and returns the metadata its next write sets
     */
    public static function write(Connection $connection, string $runId, string $expected, array $intended, Closure $write, Closure $reread, Closure $reapply): void
    {
        for ($retry = 0; ; $retry++) {
            if ($write($expected) > 0) {
                return;
            }

            $row = $reread();

            if ($row === null) {
                throw new SwarmException("Durable run [{$runId}] lost its persisted context while it was being written: something deleted the run's context row inside the same transaction. Look for code that prunes or deletes swarm contexts from a query listener or model hook.");
            }

            if ($row['metadata_text'] === $expected) {
                // Nothing was written since the read, yet the write changed no row. MySQL and
                // MariaDB report changed rows, not matched ones (Laravel does not set
                // PDO::MYSQL_ATTR_FOUND_ROWS), so there a write whose values all equal the
                // stored ones changes none, and the row already holds it. Anywhere else, or
                // with other metadata, the condition did not match its own row: fail loud
                // rather than report a write that did not land.
                if ($connection instanceof MySqlConnection && $row['metadata'] == $intended) {
                    return;
                }

                throw new SwarmException("Durable run [{$runId}]'s context could not be written: the write matched no row although the row had not changed since it was read. The context table's metadata column does not compare as the package expects (an unsupported database or column type), or a context store subclass writes differently from how it reads. Please report it with your database driver and version.");
            }

            if ($retry >= self::MAX_RETRIES) {
                throw new SwarmException("Durable run [{$runId}]'s context could not be written: it was written again inside each of ".(self::MAX_RETRIES + 1).' attempts. Something in the same transaction (a query listener, a beforeExecuting callback or a model hook) writes this run\'s context on every query; make it write once.');
            }

            $expected = (string) $row['metadata_text'];
            $intended = $reapply($row);
        }
    }
}
