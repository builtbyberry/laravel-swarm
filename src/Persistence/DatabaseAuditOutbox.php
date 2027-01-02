<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Persistence;

use BuiltByBerry\LaravelSwarm\Contracts\AuditOutbox;
use BuiltByBerry\LaravelSwarm\Contracts\ReadableAuditOutbox;
use BuiltByBerry\LaravelSwarm\Contracts\SwarmAuditSink;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Responses\AuditDrainResult;
use BuiltByBerry\LaravelSwarm\Support\SafeReporting;
use BuiltByBerry\LaravelSwarm\Support\SwarmCapture;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Database-backed audit outbox. Stores failed evidence records and replays
 * them through the bound SwarmAuditSink when swarm:relay --type=audit runs.
 *
 * Pending records are re-claimable after the reservation timeout (default
 * 60s, controlled by swarm.durable.relay.reservation_timeout_seconds — the
 * audit outbox shares the durable relay timeout). Records that exceed
 * swarm.audit.outbox.max_attempts (default 5) move to the 'dead_letter'
 * status and stop being re-claimed. A record whose payload cannot be
 * decrypted is dead-lettered on its first attempt (last_error
 * 'decrypt_failed', sealed payload unchanged), whatever
 * swarm.persistence.decrypt_failure_policy says.
 *
 * @internal
 */
class DatabaseAuditOutbox implements AuditOutbox, ReadableAuditOutbox
{
    use SafeReporting;

    public function __construct(
        protected Connection $connection,
        protected ConfigRepository $config,
        protected SwarmAuditSink $sink,
        protected SwarmPersistenceCipher $cipher,
        protected SwarmCapture $capture,
        protected ?LoggerInterface $logger = null,
    ) {
        $this->logger ??= new NullLogger;
    }

    public function enqueue(string $category, array $payload, bool $deadLetter = false): void
    {
        $now = Carbon::now('UTC');

        try {
            $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            // We can't queue what we can't serialize. Surface to the application
            // error handler so the broken payload is investigable rather than lost.
            $this->safeReport($exception);

            return;
        }

        $this->table()->insert([
            'category' => $category,
            'run_id' => is_string($payload['run_id'] ?? null) ? $payload['run_id'] : null,
            'payload' => $this->cipher->seal($encoded),
            'attempts' => 0,
            'status' => $deadLetter ? 'dead_letter' : 'pending',
            'last_error' => null,
            'last_attempted_at' => null,
            'reserved_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function drain(int $limit = 100): AuditDrainResult
    {
        if ($limit < 1) {
            return new AuditDrainResult(0, 0, 0, 0, 0);
        }

        $reservationTimeoutSeconds = max(0, (int) $this->config->get('swarm.durable.relay.reservation_timeout_seconds', 60));
        $maxAttempts = max(1, (int) $this->config->get('swarm.audit.outbox.max_attempts', 5));
        $staleThreshold = Carbon::now('UTC')->subSeconds($reservationTimeoutSeconds);

        [$entries, $now] = $this->connection->transaction(function () use ($staleThreshold, $limit): array {
            $query = $this->table()
                ->where('status', 'pending')
                ->where(function ($q) use ($staleThreshold): void {
                    $q->whereNull('reserved_at')
                        ->orWhere('reserved_at', '<', $staleThreshold);
                })
                ->orderBy('id')
                ->limit($limit);

            if ($this->connection->getDriverName() !== 'sqlite') {
                $query->lock('for update skip locked');
            }

            $entries = $query->get();
            // Stamp after the locking read so a delayed claimant cannot reuse an earlier drain's time.
            $now = Carbon::now('UTC');

            if ($entries->isNotEmpty()) {
                $this->table()->whereIn('id', $entries->pluck('id')->all())->update(['reserved_at' => $now]);
            }

            return [$entries, $now];
        });

        if ($entries->isEmpty()) {
            return new AuditDrainResult(0, 0, 0, 0, 0);
        }

        $claimed = $entries->count();
        $reclaimed = $entries->filter(fn (object $e): bool => $e->reserved_at !== null)->count();

        $deadLettered = 0;
        $failed = 0;
        $replayedIds = [];
        $failures = [];

        foreach ($entries as $entry) {
            $attempts = (int) $entry->attempts + 1;

            try {
                // Strict open: a row that cannot be decrypted (e.g. APP_KEY changed)
                // must never reach the sink as sealed text, and must not abort the
                // batch, whatever decrypt_failure_policy says.
                $rawPayload = is_string($entry->payload) ? $this->cipher->openStrict($entry->payload) : null;
            } catch (DecryptException $exception) {
                // The sealed payload is left untouched so the row stays recoverable.
                $this->safeReport($exception);
                $failures[] = [$entry, 'decrypt_failed', true];

                continue;
            }

            try {
                $payload = is_string($rawPayload)
                    ? json_decode($rawPayload, true, 512, JSON_THROW_ON_ERROR)
                    : (array) $entry->payload;
            } catch (\JsonException $exception) {
                // Permanently invalid stored payload; route to dead-letter and
                // surface via the error handler so it's investigable.
                $this->safeReport($exception);
                $failures[] = [$entry, 'invalid_json', true];

                continue;
            }

            if (! is_array($payload)) {
                $failures[] = [$entry, 'payload_not_array', true];

                continue;
            }

            try {
                $this->sink->emit((string) $entry->category, $payload);
                $replayedIds[] = (int) $entry->id;
            } catch (Throwable $exception) {
                $class = $exception::class;

                if ($this->capture->redactsAuditExceptions()) {
                    // Report a stand-in built here from strings only: the original
                    // carries its message, previous chain and context(), and a
                    // helper that received it would keep it in its trace arguments.
                    $this->safeReport(new SwarmException(
                        "Audit sink failed with {$class} ([redacted]) at {$exception->getFile()}:{$exception->getLine()}.",
                    ));
                } else {
                    $this->safeReport($exception);
                }

                $error = mb_substr($exception->getMessage(), 0, 1000);
                $loggedError = mb_substr($this->capture->auditExceptionMessage($exception), 0, 1000);
                $failures[] = [$entry, $error, $attempts >= $maxAttempts, $loggedError, $class];
            }
        }

        if ($replayedIds !== []) {
            $this->table()->whereIn('id', $replayedIds)->where('reserved_at', $now)->delete();
        }

        foreach ($failures as $failure) {
            [$entry, $error, $deadLetter] = $failure;

            try {
                $updated = $this->recordFailure($entry, $now, $error, $deadLetter, $failure[3] ?? null, $failure[4] ?? null);
                if ($deadLetter && $updated > 0) {
                    $deadLettered++;

                    continue;
                }
            } catch (Throwable $exception) {
                $this->safeReport($exception);
            }

            $failed++;
        }

        return new AuditDrainResult(count($replayedIds), $deadLettered, $failed, $claimed, $reclaimed);
    }

    /**
     * The sealed column keeps the full $error. The dead-letter log entry gets
     * $loggedError (the message after the audit redaction rule) and the
     * exception $exceptionClass when the failure came from the sink; other
     * failures log their fixed code.
     */
    protected function recordFailure(
        object $entry,
        Carbon $reservedAt,
        string $error,
        bool $deadLetter,
        ?string $loggedError = null,
        ?string $exceptionClass = null,
    ): int {
        $now = Carbon::now('UTC');
        $failure = [
            'last_error' => $this->cipher->seal($error),
            'last_attempted_at' => $now,
            'updated_at' => $now,
        ];
        $row = $this->table()->where('id', $entry->id);
        $updated = (clone $row)->where('reserved_at', $reservedAt)->increment('attempts', 1, [
            ...$failure,
            'status' => $deadLetter ? 'dead_letter' : 'pending',
            'reserved_at' => null,
        ]);

        if ($updated === 0) {
            // Count this emit failure while leaving the current owner's reservation and status intact.
            $row->increment('attempts', 1, $failure);
        }

        if ($updated && $deadLetter) {
            $this->safeLog($this->logger, 'error', 'Swarm audit record reached dead_letter status.', [
                'category' => $entry->category,
                'run_id' => $entry->run_id,
                'attempts' => (int) $entry->attempts + 1,
                'last_error' => $loggedError ?? $error,
                ...($exceptionClass !== null ? ['class' => $exceptionClass] : []),
            ]);
        }

        return $updated;
    }

    public function isAvailable(): bool
    {
        if ($this->config->get('swarm.persistence.driver') !== 'database') {
            return false;
        }

        try {
            return $this->connection->getSchemaBuilder()->hasTable($this->tableName());
        } catch (Throwable) {
            return false;
        }
    }

    public function assertReady(): void
    {
        if (! $this->isAvailable()) {
            throw new SwarmException(
                'Audit outbox is not available. The swarm_audit_outbox table is required for '
                .'swarm.audit.failure_policy=queue (or dead_letter). Run the package migrations or '
                .'switch to a different failure policy.'
            );
        }
    }

    public function pending(int $limit = 100): array
    {
        return $this->readRows('pending', $limit);
    }

    public function deadLettered(int $limit = 100): array
    {
        return $this->readRows('dead_letter', $limit);
    }

    public function record(int $id): ?array
    {
        if (! $this->isAvailable()) {
            return null;
        }

        /** @var object|null $record */
        $record = $this->table()->where('id', $id)->first();

        if ($record === null) {
            return null;
        }

        // The single-row detail read is the only place the full (potentially
        // large, most-sensitive) evidence payload is decrypted — the list reads
        // deliberately omit it (record 632 payload-minimization).
        [$rawPayload, $payloadAvailable] = $this->cipher->openForDisplay(
            $record->payload === null ? null : (string) $record->payload,
        );

        $payload = null;

        if ($payloadAvailable && is_string($rawPayload)) {
            $decoded = json_decode($rawPayload, true);
            if (is_array($decoded)) {
                $payload = $decoded;
            } else {
                $payloadAvailable = false;
            }
        }

        return $this->mapRowSummary($record) + [
            'payload' => $payload,
            'payload_available' => $payloadAvailable,
        ];
    }

    public function healthSummary(): array
    {
        if (! $this->isAvailable()) {
            return [
                'available' => false,
                'pending' => 0,
                'dead_letter' => 0,
                'reserved' => 0,
                'oldest_pending_at' => null,
            ];
        }

        $reservationTimeoutSeconds = (int) $this->config->get('swarm.durable.relay.reservation_timeout_seconds', 60);
        $freshThreshold = Carbon::now('UTC')->subSeconds($reservationTimeoutSeconds);

        $pending = (int) $this->table()->where('status', 'pending')->count();
        $deadLetter = (int) $this->table()->where('status', 'dead_letter')->count();
        $reserved = (int) $this->table()
            ->where('status', 'pending')
            ->whereNotNull('reserved_at')
            ->where('reserved_at', '>=', $freshThreshold)
            ->count();
        $oldestPendingAt = $this->table()
            ->where('status', 'pending')
            ->min('created_at');

        return [
            'available' => true,
            'pending' => $pending,
            'dead_letter' => $deadLetter,
            'reserved' => $reserved,
            'oldest_pending_at' => $oldestPendingAt !== null ? (string) $oldestPendingAt : null,
        ];
    }

    /**
     * Pure-SELECT read of outbox rows by status, newest first, display-decrypted
     * per row. Never writes `reserved_at` and never deletes, so it coexists with a
     * concurrent `swarm:relay --type=audit` drainer instead of stealing its rows
     * (record 632).
     *
     * @return array<int, array<string, mixed>>
     */
    protected function readRows(string $status, int $limit): array
    {
        if (! $this->isAvailable()) {
            return [];
        }

        return $this->table()
            ->where('status', $status)
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get()
            ->map(fn (object $record): array => $this->mapRowSummary($record))
            ->all();
    }

    /**
     * Row metadata + display-decrypted `last_error` — NO payload. The full
     * evidence payload is decrypted only on demand via {@see record()}.
     *
     * @return array<string, mixed>
     */
    protected function mapRowSummary(object $record): array
    {
        [$lastError, $lastErrorAvailable] = $this->cipher->openForDisplay(
            $record->last_error === null ? null : (string) $record->last_error,
        );

        return [
            'id' => (int) $record->id,
            'category' => $record->category,
            'run_id' => $record->run_id,
            'status' => $record->status,
            'attempts' => (int) $record->attempts,
            'last_error' => $lastError,
            'last_error_available' => $lastErrorAvailable,
            'reserved_at' => $record->reserved_at ?? null,
            'last_attempted_at' => $record->last_attempted_at ?? null,
            'created_at' => $record->created_at,
            'updated_at' => $record->updated_at,
        ];
    }

    protected function table(): Builder
    {
        return $this->connection->table($this->tableName());
    }

    protected function tableName(): string
    {
        return (string) $this->config->get('swarm.tables.audit_outbox', 'swarm_audit_outbox');
    }
}
