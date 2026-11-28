<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each durable run counts its open waits, under its own row lock, so the close of its
 * last wait releases it even when the closer's snapshot still shows an older wait open
 * (#656).
 *
 * Unfinished runs are counted from their wait rows. Finished runs are left NULL ("not
 * counted"), which keeps the earlier decision and costs nothing for a run that is over.
 * Run this migration with every process that creates or closes waits stopped, and start
 * only the new version afterwards: a wait an older process creates after this backfill is
 * not counted.
 */
return new class extends Migration
{
    public function up(): void
    {
        $runs = $this->runsTable();
        $waits = $this->waitsTable();

        if (! Schema::hasTable($runs)) {
            return;
        }

        if (! Schema::hasColumn($runs, 'open_wait_count')) {
            Schema::table($runs, function (Blueprint $table): void {
                $table->bigInteger('open_wait_count')->nullable();
            });
        }

        // Always recount, so a retry after a failed backfill (MySQL commits the ADD
        // COLUMN before this runs) completes it. One set-based statement over the runs
        // that are still going.
        $connection = Schema::getConnection();
        $connection->table($runs)->whereNull('finished_at')->update([
            'open_wait_count' => Schema::hasTable($waits)
                ? $connection->table($waits)
                    ->selectRaw('count(*)')
                    ->whereColumn($waits.'.run_id', $runs.'.run_id')
                    ->where($waits.'.status', 'waiting')
                : 0,
        ]);
    }

    public function down(): void
    {
        $runs = $this->runsTable();

        if (! Schema::hasTable($runs) || ! Schema::hasColumn($runs, 'open_wait_count')) {
            return;
        }

        Schema::table($runs, function (Blueprint $table): void {
            $table->dropColumn('open_wait_count');
        });
    }

    private function runsTable(): string
    {
        return (string) config('swarm.tables.durable', 'swarm_durable_runs');
    }

    private function waitsTable(): string
    {
        return (string) config('swarm.tables.durable_waits', 'swarm_durable_waits');
    }
};
