<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('investment_settlements', function (Blueprint $table) {
            // What the investor is owed for a period or a run-off step (S12b review §2, §8.4, §8.8). Built by the
            // settlement engine (Part B): estimate snapshot → finance confirms the final after-tax figure → an admin
            // other than the confirming user approves. Immutable after approval except Reopen of the chain's latest
            // one (G17). All money whole UZS; signed where a loss is possible.
            $table->id();
            $table->foreignUlid('investment_agreement_id')->constrained()->restrictOnDelete();
            // The chain's first agreement: the loss ledger runs over the chain in approval order (§8.8).
            $table->foreignUlid('chain_root_id')->constrained('investment_agreements')->restrictOnDelete();
            // App\Enums\InvestmentSettlementKind (period / run_off) and App\Enums\InvestmentSettlementStatus.
            $table->string('kind', 16);
            $table->string('status', 16);
            $table->date('period_from');
            // Sales count only when fully paid by this date (bank date, §8.3): ends_on, or the run-off date.
            $table->date('cut_off_on');
            // Estimate (G13, G14), snapshotted.
            $table->decimal('revenue_net', 15, 2)->default(0);
            $table->decimal('cost_of_sales', 15, 2)->default(0);
            $table->decimal('writeoff_cost', 15, 2)->default(0);
            $table->decimal('recovery_revenue', 15, 2)->default(0);
            $table->decimal('adjustments', 15, 2)->default(0);
            $table->decimal('gross_margin', 15, 2)->default(0);
            $table->decimal('pool_landed_cost', 15, 2)->default(0);
            $table->decimal('contributions_total', 15, 2)->default(0);
            // Weighted funded fraction (U1, ≤ 1).
            $table->decimal('funded_fraction', 9, 6)->default(0);
            $table->decimal('carry_in_value', 15, 2)->default(0);
            $table->decimal('carry_out_value', 15, 2)->default(0);
            $table->decimal('pending_sales_value', 15, 2)->default(0);
            // Finance inputs (G14): other costs and returns as one figure + note, profit tax, the final result.
            $table->decimal('other_costs', 15, 2)->nullable();
            $table->decimal('profit_tax', 15, 2)->nullable();
            $table->decimal('final_profit', 15, 2)->nullable();
            $table->text('finance_note')->nullable();
            // Loss ledger (§8.8): base = final × fraction; adjusted = base − brought forward; share when > 0, else
            // carried forward = −adjusted; lapsed when the chain ends.
            $table->decimal('investor_base', 15, 2)->nullable();
            $table->decimal('loss_brought_forward', 15, 2)->default(0);
            $table->decimal('loss_used', 15, 2)->default(0);
            $table->decimal('adjusted_base', 15, 2)->nullable();
            $table->decimal('loss_carried_forward', 15, 2)->default(0);
            $table->decimal('loss_lapsed', 15, 2)->default(0);
            // Result.
            $table->decimal('profit_share_pct', 5, 2);
            $table->decimal('investor_share', 15, 2)->default(0);
            $table->decimal('principal_released', 15, 2)->default(0);
            $table->decimal('principal_tied', 15, 2)->default(0);
            // The estimate's working data (pending sales, unsold layers, carried-in items, write-offs, recoveries),
            // recomputed on demand in draft and frozen at confirmation; at approval also the carry-over changes made
            // ("applied"), so Reopen can undo exactly them. computed_at = when the estimate was last run.
            $table->json('snapshot')->nullable();
            $table->timestamp('computed_at')->nullable();
            // The final run-off settlement (nothing left open) or one recorded by "End run-off by agreement".
            $table->boolean('is_final')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->boolean('self_approved')->default(false);
            $table->foreignId('reopened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reopened_at')->nullable();
            $table->string('reopen_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['investment_agreement_id', 'status'], 'investment_settlements_agreement_status_index');
            $table->index(['chain_root_id', 'approved_at'], 'investment_settlements_chain_approved_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('investment_settlements');
    }
};
