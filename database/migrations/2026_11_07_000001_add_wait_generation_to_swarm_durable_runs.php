<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $table = $this->table();

        if (! Schema::hasTable($table) || Schema::hasColumn($table, 'wait_generation')) {
            return;
        }

        Schema::table($table, function (Blueprint $table): void {
            $table->bigInteger('wait_generation')->default(0);
        });
    }

    public function down(): void
    {
        $table = $this->table();

        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'wait_generation')) {
            return;
        }

        Schema::table($table, function (Blueprint $table): void {
            $table->dropColumn('wait_generation');
        });
    }

    private function table(): string
    {
        return (string) config('swarm.tables.durable', 'swarm_durable_runs');
    }
};
