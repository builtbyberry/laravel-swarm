<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Support\DurableContextWrite;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;

/**
 * #733: the retry loop of a durable context write, with the database's answers stubbed.
 *
 * @param  list<int>  $changed  rows each write reports changed, in order
 * @param  list<array<string, mixed>|null>  $rows  the row each re-read returns, in order
 * @param  Connection|null  $connection  the connection the write runs on (only its kind is read)
 * @return array{writes: list<string>, reapplied: int}
 */
function contextWriteRun(array $changed, array $rows, ?Connection $connection = null): array
{
    $log = ['writes' => [], 'reapplied' => 0];

    DurableContextWrite::write(
        $connection ?? DB::connection(),
        'run-733',
        'v0',
        ['k' => 'mine'],
        static function (string $expected) use (&$changed, &$log): int {
            $log['writes'][] = $expected;

            return array_shift($changed) ?? 0;
        },
        static function () use (&$rows): ?array {
            return array_shift($rows);
        },
        static function (array $row) use (&$log): array {
            $log['reapplied']++;

            return array_replace($row['metadata'], ['k' => 'mine']);
        },
    );

    return $log;
}

test('a write that lands first time is written once (#733)', function (): void {
    expect(contextWriteRun([1], []))->toBe(['writes' => ['v0'], 'reapplied' => 0]);
});

test('a write that misses re-reads, re-applies and writes under the newer text (#733)', function (): void {
    $log = contextWriteRun([0, 0, 1], [
        ['metadata' => ['b' => 1], 'metadata_text' => 'v1'],
        ['metadata' => ['b' => 1, 'c' => 1], 'metadata_text' => 'v2'],
    ]);

    expect($log)->toBe(['writes' => ['v0', 'v1', 'v2'], 'reapplied' => 2]);
});

test('a write whose row is gone on re-read fails loud (#733)', function (): void {
    contextWriteRun([0], [null]);
})->throws(SwarmException::class, 'lost its persisted context while it was being written');

test('off MySQL, a write that matches no row although the row has not changed fails loud (#733)', function (): void {
    contextWriteRun([0], [['metadata' => ['k' => 'mine'], 'metadata_text' => 'v0']]);
})->throws(SwarmException::class, 'the write matched no row although the row had not changed since it was read');

// MySQL reports changed rows, not matched ones: a write equal to the stored row changes
// none. The connection is never queried here; only its kind is read.
test('on MySQL, a write that changes no row of an unchanged row already holding its metadata counts as landed (#733)', function (): void {
    $log = contextWriteRun([0], [['metadata' => ['k' => 'mine'], 'metadata_text' => 'v0']], new MySqlConnection(static fn () => null));

    expect($log)->toBe(['writes' => ['v0'], 'reapplied' => 0]);
});

test('on MySQL, a write that changes no row of an unchanged row holding other metadata fails loud (#733)', function (): void {
    contextWriteRun([0], [['metadata' => ['k' => 'theirs'], 'metadata_text' => 'v0']], new MySqlConnection(static fn () => null));
})->throws(SwarmException::class, 'the write matched no row although the row had not changed since it was read');

test('a row written again inside every attempt stops after the retry cap (#733)', function (): void {
    $writes = 0;

    // A closure, not an arrow function: the write counter is shared by reference.
    expect(static function () use (&$writes): void {
        DurableContextWrite::write(
            DB::connection(),
            'run-733',
            'v0',
            [],
            static function () use (&$writes): int {
                $writes++;

                return 0;
            },
            static function () use (&$writes): array {
                return ['metadata' => [], 'metadata_text' => 'v'.$writes];
            },
            static fn (array $row): array => $row['metadata'],
        );
    })->toThrow(SwarmException::class, 'written again inside each of '.(DurableContextWrite::MAX_RETRIES + 1).' attempts')
        ->and($writes)->toBe(DurableContextWrite::MAX_RETRIES + 1);
});
