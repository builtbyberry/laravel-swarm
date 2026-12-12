<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A child swarm's operational input, kept apart from the capture/evidence view in
 * `context_payload`, so swarm:recover can start a child its parent never started with the
 * input the parent gave it (#455).
 *
 * Additive and not backfilled: rows written before this migration keep NULL, which tells
 * recovery that only the evidence view exists for them.
 */
return new class extends Migration
{
    public function up(): void
    {
        $children = $this->childRunsTable();

        if (! Schema::hasTable($children) || Schema::hasColumn($children, 'recovery_input')) {
            return;
        }

        Schema::table($children, function (Blueprint $table): void {
            $table->longText('recovery_input')->nullable();
        });
    }

    public function down(): void
    {
        $children = $this->childRunsTable();

        if (! Schema::hasTable($children) || ! Schema::hasColumn($children, 'recovery_input')) {
            return;
        }

        Schema::table($children, function (Blueprint $table): void {
            $table->dropColumn('recovery_input');
        });
    }

    private function childRunsTable(): string
    {
        return (string) config('swarm.tables.durable_child_runs', 'swarm_durable_child_runs');
    }
};
