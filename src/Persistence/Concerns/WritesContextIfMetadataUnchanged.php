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
 * its input text, which `::text` returns as it was read. SQLite, MariaDB (whose JSON is
 * LONGTEXT) and SQL Server compare the text itself. CI runs SQLite, MySQL 8 and Postgres;
 * the MariaDB and SQL Server branches are not run there.
 *
 * @property Connection $connection
 *
 * @internal
 */
trait WritesContextIfMetadataUnchanged
{
    protected function whereContextMetadataIs(Builder $query, string $metadataText): Builder
    {
        if ($this->connection instanceof MySqlConnection && ! $this->connection->isMaria()) {
            return $query->whereRaw('`metadata` = cast(? as json)', [$metadataText]);
        }

        if ($this->connection->getDriverName() === 'pgsql') {
            return $query->whereRaw('"metadata"::text = ?', [$metadataText]);
        }

        return $query->where('metadata', $metadataText);
    }
}
