<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Change log of KPI plans (S15a, review §6): every set / change / removal with old → new, who and when; a change made
 * after the month started carries its (required) reason. Kept by person + code + period, so a removed plan keeps its log.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('kpi_plan_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('kpi_code', 32);
            $table->char('period', 7);
            $table->decimal('old_target', 15, 2)->nullable();
            $table->decimal('new_target', 15, 2)->nullable();
            $table->text('reason')->nullable();
            // The month had already started when the change was made.
            $table->boolean('after_start')->default(false);
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index(['period', 'kpi_code'], 'kpi_plan_changes_period_code_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('kpi_plan_changes');
    }
};
