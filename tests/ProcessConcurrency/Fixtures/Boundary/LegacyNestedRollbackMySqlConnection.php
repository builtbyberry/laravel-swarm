<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\Boundary;

use Illuminate\Database\Connection;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\MySqlConnection;
use Throwable;

/**
 * A MySQL connection that handles a concurrency error inside a nested transaction as
 * Laravel did before 13.40 (laravel/framework v13.35.0's handleTransactionException):
 * it decrements the transaction counter and rethrows WITHOUT rolling the nested
 * transaction back to its savepoint, on the premise that the database aborted the whole
 * transaction. A MySQL lock-wait timeout aborts only the statement, so an application
 * that catches the error and commits would commit the nested work's earlier writes.
 *
 * Laravel 13.40+ (this package's floor is 13.44.1) rolls the savepoint back itself, so the package's
 * own ApplicationTransactionBoundary cannot be proven on a stock connection; this
 * emulation is what makes removing the boundary observable. Every other path is
 * Laravel's own. Installed only in a worker process, before any connection is made.
 */
final class LegacyNestedRollbackMySqlConnection extends MySqlConnection
{
    /**
     * The transaction level each emulated rethrow handled — evidence the emulation fired.
     *
     * @var list<int>
     */
    public static array $handledAtLevel = [];

    public static function install(): void
    {
        Connection::resolverFor('mysql', static fn ($pdo, string $database, string $prefix, array $config): self => new self($pdo, $database, $prefix, $config));
    }

    /**
     * @param  int  $currentAttempt
     * @param  int  $maxAttempts
     */
    protected function handleTransactionException(Throwable $e, $currentAttempt, $maxAttempts)
    {
        if ($this->causedByConcurrencyError($e) && $this->transactions > 1) {
            self::$handledAtLevel[] = $this->transactions;

            $this->transactions--;

            $this->transactionsManager?->rollback(
                $this->getName(), $this->transactions
            );

            throw new DeadlockException($e->getMessage(), is_int($e->getCode()) ? $e->getCode() : 0, $e);
        }

        parent::handleTransactionException($e, $currentAttempt, $maxAttempts);
    }
}
