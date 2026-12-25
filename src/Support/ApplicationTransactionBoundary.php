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
 * isOpen() is for work that has no savepoint of its own: it only reads whether the
 * application's transaction is still there.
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
     * Whether the database says a transaction is open on this connection, or null when that
     * cannot be read (and on SQL Server, which is not checked).
     *
     * It changes nothing in an open transaction. In particular it takes no savepoint: on
     * SQLite a SAVEPOINT outside a transaction starts a new one, which would hide that the
     * application's was lost, and Postgres refuses some commands, such as
     * pg_export_snapshot(), while a savepoint is open.
     */
    public static function isOpen(Connection $connection): ?bool
    {
        $driver = $connection->getDriverName();

        if ($driver === 'sqlsrv') {
            return null;
        }

        try {
            $pdo = $connection->getPdo();

            // The MySQL driver learns the server's transaction state only from the next
            // successful reply: straight after a deadlock it still reports the transaction
            // the server has already rolled back.
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $pdo->exec('DO 1');
            }

            return $pdo->inTransaction();
        } catch (Throwable) {
            return null;
        }
    }
}
