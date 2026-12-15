<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Persistence;

use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Persistence\Concerns\InteractsWithJsonColumns;
use BuiltByBerry\LaravelSwarm\Persistence\Concerns\WritesContextIfMetadataUnchanged;
use BuiltByBerry\LaravelSwarm\Support\DatabaseTtl;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

/**
 * @internal
 */
class DatabaseContextStore implements ContextStore
{
    use InteractsWithJsonColumns;
    use WritesContextIfMetadataUnchanged;

    public function __construct(
        protected Connection $connection,
        protected ConfigRepository $config,
        protected SwarmPersistenceCipher $cipher,
    ) {}

    /**
     * The connection the store writes through, for Support\DurableContextWrite.
     */
    public function connection(): Connection
    {
        return $this->connection;
    }

    public function put(RunContext $context, int $ttlSeconds): void
    {
        // The active-context store is operational runtime state: it is the only
        // persisted source of the top-level input for durable resume, so it
        // always retains the true (sealed) input. CaptureDecision::Skip is
        // honored on the *evidence* surfaces (run history, events, audit), not
        // here. RunContext::input is a non-null string.
        $contextPayload = $context->toArray();
        $payload = [
            'run_id' => $contextPayload['run_id'],
            'input' => $this->cipher->seal($contextPayload['input']),
            'data' => $this->encodeJson($contextPayload['data']),
            'metadata' => $this->encodeJson($contextPayload['metadata']),
            'artifacts' => $this->encodeJson($contextPayload['artifacts']),
            'updated_at' => now(),
            'expires_at' => DatabaseTtl::expiresAt($ttlSeconds),
        ];

        $updateColumns = ['input', 'data', 'metadata', 'artifacts', 'updated_at', 'expires_at'];
        if (isset($contextPayload['native_input_ref'])) {
            if (! $this->hasNativeInputReferenceColumn()) {
                throw new SwarmException('Native input persistence requires the [native_input_ref] context column. Run migrations before enabling native inputs.');
            }

            $payload['native_input_ref'] = $contextPayload['native_input_ref'];
            $updateColumns[] = 'native_input_ref';
        }

        $this->table()->upsert(
            [array_merge($payload, ['created_at' => $payload['updated_at']])],
            ['run_id'],
            $updateColumns,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $runId): ?array
    {
        /** @var object|null $record */
        $record = $this->table()->where('run_id', $runId)->first();

        return $record !== null ? $this->hydrateContextRow($record, $runId) : null;
    }

    /**
     * Read the context row with a locking read, which holds the row until the caller's
     * transaction ends. Call it inside a transaction that already holds the run row, so
     * the context is read and then written back in the fan-out's lock order: run row,
     * then context.
     *
     * A caller reads the context this way before it writes the row back with put(), or
     * publishes history from it. A plain find() inside an application transaction on MySQL
     * (REPEATABLE READ) reads that transaction's snapshot, which can predate a fan-out
     * committed since; writing it back would erase the fan-out's data, metadata and
     * artifacts. A locking read returns the latest committed row instead. Postgres
     * (READ COMMITTED) reads each statement fresh. SQLite drops the lock clause, so
     * there the caller's transaction must already hold the database's write lock: it
     * has written before this read.
     *
     * The row is decoded exactly as find() decodes it, through hydrateContextRow().
     *
     * @return array<string, mixed>|null
     */
    public function findForUpdate(string $runId): ?array
    {
        $record = $this->lockedRow($runId);

        return $record !== null ? $this->hydrateContextRow($record, $runId) : null;
    }

    /**
     * findForUpdate(), with the row's metadata exactly as the database returned it: the
     * text a durable write made from this read lands under (putMetadataIfUnchanged(),
     * putIfMetadataUnchanged(), #733). Same locking read, same decoding.
     *
     * @return array{payload: array<string, mixed>, metadata_text: string}|null
     */
    public function findForWrite(string $runId): ?array
    {
        $record = $this->lockedRow($runId);

        return $record !== null
            ? ['payload' => $this->hydrateContextRow($record, $runId), 'metadata_text' => (string) $record->metadata]
            : null;
    }

    /**
     * Read only the context row's metadata, with the same locking read as
     * findForUpdate(), and decode it exactly as hydrateContextRow() decodes it. A durable
     * step merges what others committed meanwhile (DurableCloserOutcomes::KEYS) from it
     * before writing its own context back (#652). It reads nothing
     * else: no input decrypt, no data or artifacts decode, so a row whose input cannot
     * be decrypted does not stop a terminal write that only needs the metadata.
     *
     * @return array<string, mixed>|null null when the run has no context row
     */
    public function findMetadataForUpdate(string $runId): ?array
    {
        return $this->findMetadataForWrite($runId)['metadata'] ?? null;
    }

    /**
     * findMetadataForUpdate(), with the metadata exactly as the database returned it (see
     * findForWrite()).
     *
     * @return array{metadata: array<string, mixed>, metadata_text: string}|null null when the run has no context row
     */
    public function findMetadataForWrite(string $runId): ?array
    {
        $record = $this->lockedRow($runId, ['metadata']);

        if ($record === null) {
            return null;
        }

        $metadata = $this->decodeJson($record->metadata, []);

        return ['metadata' => is_array($metadata) ? $metadata : [], 'metadata_text' => (string) $record->metadata];
    }

    /**
     * Write only the row's metadata (and its updated_at and expires_at), while the metadata
     * is still $expectedMetadata, the text a locking read returned (#733). A wait closer,
     * a child's dispatch record and a step's usage change nothing else of the row. Returns
     * the rows the database reports changed: 0 when the row was written since it was read,
     * and on MySQL and MariaDB also when every value equals the stored one (see
     * Support\DurableContextWrite).
     *
     * @param  array<string, mixed>  $metadata
     */
    public function putMetadataIfUnchanged(string $runId, array $metadata, int $ttlSeconds, string $expectedMetadata): int
    {
        return $this->whereContextMetadataIs($this->table()->where('run_id', $runId), $expectedMetadata)->update([
            'metadata' => $this->encodeJson($metadata),
            'updated_at' => now(),
            'expires_at' => DatabaseTtl::expiresAt($ttlSeconds),
        ]);
    }

    /**
     * put(), as an update of the existing row that lands only while its metadata is still
     * $expectedMetadata, the text a locking read returned (#733). A durable step writes its
     * context this way: the columns and their encoding are put()'s. Returns the rows the
     * database reports changed, as putMetadataIfUnchanged() does. A subclass that changes how
     * put() writes a row changes this the same way.
     */
    public function putIfMetadataUnchanged(RunContext $context, int $ttlSeconds, string $expectedMetadata): int
    {
        $contextPayload = $context->toArray();
        $values = [
            'input' => $this->cipher->seal($contextPayload['input']),
            'data' => $this->encodeJson($contextPayload['data']),
            'metadata' => $this->encodeJson($contextPayload['metadata']),
            'artifacts' => $this->encodeJson($contextPayload['artifacts']),
            'updated_at' => now(),
            'expires_at' => DatabaseTtl::expiresAt($ttlSeconds),
        ];

        if (isset($contextPayload['native_input_ref'])) {
            if (! $this->hasNativeInputReferenceColumn()) {
                throw new SwarmException('Native input persistence requires the [native_input_ref] context column. Run migrations before enabling native inputs.');
            }

            $values['native_input_ref'] = $contextPayload['native_input_ref'];
        }

        return $this->whereContextMetadataIs($this->table()->where('run_id', $contextPayload['run_id']), $expectedMetadata)->update($values);
    }

    /**
     * The locking read behind findForUpdate(), findMetadataForUpdate() and their ForWrite
     * twins: it holds the row until the caller's transaction ends.
     *
     * @param  list<string>  $columns
     */
    protected function lockedRow(string $runId, array $columns = ['*']): ?object
    {
        /** @var object|null $record */
        $record = $this->table()->where('run_id', $runId)->lockForUpdate()->first($columns);

        return $record;
    }

    /**
     * Decode one context row for find() and findForUpdate(). A subclass that changes how
     * a row is decoded overrides this, so both reads keep the same shape.
     *
     * @return array<string, mixed>
     */
    protected function hydrateContextRow(object $record, string $runId): array
    {
        return [
            'run_id' => $record->run_id,
            // swarm_contexts.input is the run's top-level resume prompt — operational
            // resume state, not an evidence surface (find() feeds RunContext::fromPayload
            // on every durable/queued resume; there is no display reader). So it decrypts
            // STRICTLY (#212): a wrong/rotated APP_KEY fails the resume loud with a
            // SwarmException rather than silently feeding a null/ciphertext prompt into the
            // resumed step under the display decrypt_failure_policy. Defensive null-tolerance
            // is kept for a stale row from an interim nullable schema.
            'input' => $record->input !== null ? $this->openInputStrict((string) $record->input, $runId) : null,
            'data' => $this->decodeJson($record->data, []),
            'metadata' => $this->decodeJson($record->metadata, []),
            'artifacts' => $this->decodeJson($record->artifacts, []),
            ...(property_exists($record, 'native_input_ref') && $record->native_input_ref !== null ? ['native_input_ref' => (string) $record->native_input_ref] : []),
        ];
    }

    /**
     * Strictly decrypt the operational resume input, failing loud on a wrong/rotated
     * APP_KEY (#212). Mirrors the durable runtime's operational reads: an undecryptable
     * resume prompt throws a clear SwarmException so the run fails visibly and is
     * re-dispatchable, rather than silently resuming from null/ciphertext.
     */
    private function openInputStrict(string $value, string $runId): ?string
    {
        try {
            return $this->cipher->openStrict($value);
        } catch (DecryptException $e) {
            throw new SwarmException(
                "Cannot decrypt durable resume input for run [{$runId}]; verify APP_KEY matches the key used to encrypt stored rows.",
                previous: $e,
            );
        }
    }

    public function assertReady(): void
    {
        $table = (string) $this->config->get('swarm.tables.contexts', 'swarm_contexts');
        $schema = $this->connection->getSchemaBuilder();

        if (! $schema->hasTable($table)) {
            throw new SwarmException("Database-backed durable swarms require the [{$table}] table.");
        }

        $required = ['run_id', 'input', 'data', 'metadata', 'artifacts', 'created_at', 'updated_at', 'expires_at'];
        if ((bool) $this->config->get('swarm.native_inputs.enabled', false)) {
            $required[] = 'native_input_ref';
        }

        if (! $schema->hasColumns($table, $required)) {
            throw new SwarmException("Database-backed durable swarms require runtime columns on [{$table}] for persisted context state.");
        }
    }

    protected function table(): Builder
    {
        return $this->connection->table((string) $this->config->get('swarm.tables.contexts', 'swarm_contexts'));
    }

    protected function hasNativeInputReferenceColumn(): bool
    {
        return $this->connection->getSchemaBuilder()->hasColumn(
            (string) $this->config->get('swarm.tables.contexts', 'swarm_contexts'),
            'native_input_ref',
        );
    }
}
