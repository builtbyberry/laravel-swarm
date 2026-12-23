<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Support;

use Closure;
use Illuminate\Database\Connection;
use Throwable;

/**
 * Runs package work that may be called inside an application's own database transaction
 * so that, when it fails, its writes are undone and the application's transaction stays
 * usable.
 *
 * Laravel rolls a nested transaction back to its savepoint on most errors. On a
 * concurrency error (a deadlock, a MySQL lock-wait timeout) Laravel before 13.40
 * rethrew without rolling back, on the premise that the database had aborted the whole
 * transaction; a lock-wait timeout aborts only the statement, so an application that
 * caught the exception and committed committed half of the package's work. Laravel 13.40
 * and later attempt that rollback too, but discard its failure. A savepoint taken here,
 * outside Laravel's transaction counter, is rolled back on any failure whatever the
 * framework does, and a failure of that rollback is not lost: after a real deadlock
 * MySQL has already rolled the whole transaction back and the savepoint is gone, so
 * that rollback's own failure is reported to $onRollbackFailure and the original error
 * is rethrown.
 *
 * Outside a transaction it only runs the work: the work's own transaction is then the
 * outermost one, and Laravel rolls that back whole.
 *
 * @internal
 */
final class ApplicationTransactionBoundary
{
    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @param  (Closure(Throwable): void)|null  $onRollbackFailure
     * @return TResult
     */
    public static function run(Connection $connection, Closure $work, ?Closure $onRollbackFailure = null): mixed
    {
        if ($connection->transactionLevel() === 0) {
            return $work();
        }

        // Issued on the PDO, as Laravel issues its own savepoints. The name is generated,
        // never user input.
        $grammar = $connection->getQueryGrammar();
        $savepoint = 'swarm_boundary_'.bin2hex(random_bytes(6));
        $connection->getPdo()->exec($grammar->compileSavepoint($savepoint));

        try {
            $result = $work();
        } catch (Throwable $exception) {
            try {
                $connection->getPdo()->exec($grammar->compileSavepointRollBack($savepoint));
            } catch (Throwable $rollbackFailure) {
                if ($onRollbackFailure !== null) {
                    $onRollbackFailure($rollbackFailure);
                }
            }

            throw $exception;
        }

        // Released so an application transaction that runs this many times does not
        // accumulate savepoints (on Postgres, subtransactions) until it commits. SQL
        // Server has no savepoint release; its savepoints end with the transaction.
        if ($connection->getDriverName() !== 'sqlsrv') {
            $connection->getPdo()->exec('RELEASE SAVEPOINT '.$savepoint);
        }

        return $result;
    }

    /**
     * Takes a savepoint that endedSince() later uses to tell whether the application's
     * transaction is still the one that was open here. It is never released: it ends with
     * the application's transaction.
     *
     * Returns null when there is nothing to watch or the savepoint cannot be taken:
     * outside a transaction, on SQL Server, in a Postgres transaction that is already
     * aborted, on SQLite while a write statement is still open, and when the driver
     * already knows the transaction is gone. That last check must come before the
     * savepoint: on SQLite a SAVEPOINT outside a transaction starts a new one, and the
     * application's commit would then succeed without its earlier writes.
     */
    public static function mark(Connection $connection): ?string
    {
        if ($connection->transactionLevel() === 0 || $connection->getDriverName() === 'sqlsrv') {
            return null;
        }

        $savepoint = 'swarm_mark_'.bin2hex(random_bytes(6));

        try {
            $pdo = $connection->getPdo();

            if (! $pdo->inTransaction()) {
                return null;
            }

            $pdo->exec($connection->getQueryGrammar()->compileSavepoint($savepoint));
        } catch (Throwable) {
            return null;
        }

        return $savepoint;
    }

    /**
     * Whether the database has ended the transaction $mark was taken in: the failure of
     * rolling back to that savepoint, which is the proof, or null.
     *
     * A transaction that is still open is never changed: nothing is rolled back or released
     * in it, so work and savepoints made since the mark are kept. That is also why null is
     * the answer whenever the state cannot be read.
     */
    public static function endedSince(Connection $connection, ?string $mark): ?Throwable
    {
        if ($mark === null) {
            return null;
        }

        try {
            $pdo = $connection->getPdo();

            // The MySQL driver learns the server's transaction state only from the next
            // successful reply: straight after a deadlock it still reports the transaction
            // the server has already rolled back.
            if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
                $pdo->exec('DO 1');
            }

            if ($pdo->inTransaction()) {
                return null;
            }
        } catch (Throwable) {
            return null;
        }

        try {
            $pdo->exec($connection->getQueryGrammar()->compileSavepointRollBack($mark));
        } catch (Throwable $rollbackFailure) {
            return $rollbackFailure;
        }

        return null;
    }
}
