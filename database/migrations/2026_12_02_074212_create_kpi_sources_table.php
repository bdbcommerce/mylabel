<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per KPI ledger source (S15a Part A review §5.1): an order (sales revenue) or a service-ticket client invoice
 * (service revenue). Holds what is counted now and the open streak (credited user, its latest plus month), and the
 * dirty mark the business hooks set inside their transaction (first event time = the KPI "event" time, M7). Evaluation
 * (App\Services\Kpi\KpiEvaluator) locks this row; it is the only writer of kpi_entries.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('kpi_sources', function (Blueprint $table) {
            $table->id();
            // Morph-map alias: order | client_invoice.
            $table->string('source_type', 32);
            $table->char('source_id', 26);
            $table->string('kpi_code', 32);
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            // Ticket invoices only: the ticket (ticket-mix reporting, credit lookup).
            $table->char('service_ticket_id', 26)->nullable();
            $table->decimal('counted_amount', 15, 2)->default(0);
            $table->decimal('counted_net', 15, 2)->default(0);
            // Streak = from the first plus until counted is back at 0; the next full payment opens streak + 1.
            $table->unsignedInteger('streak')->default(0);
            $table->foreignId('streak_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('streak_user_name')->nullable();
            $table->boolean('streak_opening')->default(false);
            $table->char('last_plus_period', 7)->nullable();
            $table->unsignedBigInteger('last_plus_entry_id')->nullable();
            // Last kpi_entries.seq written for this source.
            $table->unsignedInteger('seq')->default(0);
            // Dirty mark: set by the hooks (first time wins until evaluated), cleared by the evaluation.
            $table->timestamp('dirty_at')->nullable();
            $table->string('dirty_trigger', 32)->nullable();
            $table->foreignId('dirty_by')->nullable()->constrained('users')->nullOnDelete();
            // What took money away (App\Enums\KpiCause, a minus) with the finance reason text, and the payment involved.
            $table->string('dirty_cause', 32)->nullable();
            $table->text('dirty_cause_text')->nullable();
            $table->char('dirty_payment_id', 26)->nullable();
            $table->timestamp('evaluated_at')->nullable();
            $table->timestamps();

            $table->unique(['source_type', 'source_id'], 'kpi_sources_source_unique');
            $table->index('dirty_at', 'kpi_sources_dirty_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('kpi_sources');
    }
};
