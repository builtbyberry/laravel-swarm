<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Persistence\Concerns;

use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Query\Builder;

/**
 * The condition a durable context write lands under: the row's metadata is still the
 * text the writer read (#733, Support\DurableContextWrite).
 *
 * The text compared is the column as the database returned it. MySQL's JSON type stores
 * a normalised form and returns it, so it is compared as JSON. Postgres' `json` type keeps
 * its input text, which `::text` returns as it was read. SQLite and MariaDB (whose JSON is
 * LONGTEXT with a binary collation) compare the text itself, and SQL Server compares it
 * under a binary collation. CI runs SQLite, MySQL 8 and Postgres; the MariaDB and SQL
 * Server branches are not run there.
 *
 * @property Connection $connection
 *
 * @internal
 */
trait WritesContextIfMetadataUnchanged
{
    protected function whereContextMetadataIs(Builder $query, string $metadataText): Builder
    {
        return $this->whereColumnTextIs($query, 'metadata', $metadataText);
    }

    /**
     * The same condition on any JSON column. $column is a fixed name, never input.
     *
     * @param  literal-string  $column
     */
    protected function whereColumnTextIs(Builder $query, string $column, string $text): Builder
    {
        if ($this->connection instanceof MySqlConnection && ! $this->connection->isMaria()) {
            // The text was read in the connection's charset. utf8 (utf8mb3) has no 4-byte
            // characters and returns `?` for an emoji, so read the column the same way here.
            if (in_array($this->connection->getConfig('charset'), ['utf8', 'utf8mb3'], true)) {
                return $query->whereRaw("cast(convert(cast(`{$column}` as char) using utf8mb3) as json) = cast(? as json)", [$text]);
            }

            return $query->whereRaw("`{$column}` = cast(? as json)", [$text]);
        }

        if ($this->connection->getDriverName() === 'pgsql') {
            return $query->whereRaw("\"{$column}\"::text = ?", [$text]);
        }

        if ($this->connection->getDriverName() === 'sqlsrv') {
            // nvarchar takes the database's collation, case-insensitive by default: compare
            // the text exactly, so a nested write that differs only in case is not matched.
            return $query->whereRaw("[{$column}] COLLATE Latin1_General_100_BIN2 = ?", [$text]);
        }

        return $query->where($column, $text);
    }
}
