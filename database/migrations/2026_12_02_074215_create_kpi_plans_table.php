<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * KPI plans (S15a, review §6): one target per person, KPI code and month; the company row (user_id null) carries the
 * company revenue plan. Only kpi.manage writes them (App\Services\Kpi\KpiPlans): free until the month starts, then
 * with a reason (kpi_plan_changes), never for a closed month. user_key makes the company row unique too.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('kpi_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('user_key')->virtualAs('coalesce(user_id, 0)');
            $table->string('kpi_code', 32);
            $table->char('period', 7);
            // Whole UZS incl. VAT, or a count (new paying clients).
            $table->decimal('target', 15, 2);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_key', 'kpi_code', 'period'], 'kpi_plans_user_code_period_unique');
            $table->index(['period', 'kpi_code'], 'kpi_plans_period_code_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('kpi_plans');
    }
};
