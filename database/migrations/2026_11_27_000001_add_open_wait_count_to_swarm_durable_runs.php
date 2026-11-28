<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each durable run counts its open waits, under its own row lock, so the close of its
 * last wait releases it even when the closer's snapshot still shows an older wait open
 * (#656). Existing runs are counted from their wait rows. Run this migration with every
 * worker, web and console process that creates or closes waits stopped, and start only
 * the new version afterwards: a wait an older process creates after this backfill is not
 * counted. NULL means "not counted": that run keeps the earlier summary decision.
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

        // Always backfill, so a retry after a failed backfill (MySQL commits the ADD
        // COLUMN before this runs) completes it. One set-based statement over every run.
        $connection = Schema::getConnection();
        $connection->table($runs)->update([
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
        return (string) config('swarm.tables.durable_runs', 'swarm_durable_runs');
    }

    private function waitsTable(): string
    {
        return (string) config('swarm.tables.durable_waits', 'swarm_durable_waits');
    }
};
