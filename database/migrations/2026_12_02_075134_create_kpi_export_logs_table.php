<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who downloaded which KPI export of a closed month, and when (S15a spec §9 "Export log"; the latest is shown).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('kpi_export_logs', function (Blueprint $table) {
            $table->id();
            $table->char('period', 7);
            // summary | ledger
            $table->string('file', 16);
            $table->string('format', 8)->default('csv');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index(['period', 'id'], 'kpi_export_logs_period_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('kpi_export_logs');
    }
};
