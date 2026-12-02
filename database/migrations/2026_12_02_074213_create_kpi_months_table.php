<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * KPI months (S15a, review §3.3, §6): one row per period (YYYY-MM, Asia/Tashkent), created ahead of use. A ledger row
 * is written under a lock on its month row; a closed month never gets a row (service + the kpi_entries trigger).
 * Closing is irreversible (no reopen) and freezes the per person / KPI fact, plan, achievement and score in snapshot.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('kpi_months', function (Blueprint $table) {
            $table->id();
            $table->char('period', 7)->unique();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            // The closer had own rows in the month and was the only user who may close (logged, review §6).
            $table->boolean('self_closed')->default(false);
            // Frozen at close: people → KPI → fact / plan / achievement / score, totals, ledger row counts.
            $table->json('snapshot')->nullable();
            // Non-blocking warnings shown before closing, as they were at close.
            $table->json('warnings')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('kpi_months');
    }
};
