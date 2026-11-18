<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Dated before purchase_orders and payments: both carry a nullable link to an agreement (S12b G9, G10).
     */
    public function up(): void
    {
        Schema::create('investment_agreements', function (Blueprint $table) {
            // One investor + one period (S12b review §2, G5). Number IA-YYYY-NNNNNN at creation (not "INV": the
            // payment matcher reads INV- numbers from payment purposes). Status App\Enums\InvestmentAgreementStatus;
            // the history is in document_status_history (morph alias investment_agreement). Never soft-deleted: a
            // draft that was never submitted is deleted for good, anything later is cancelled.
            $table->ulid('id')->primary();
            $table->string('number', 32)->unique();
            $table->string('status', 32)->index();
            // The investor (companies.is_investor).
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('contact_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('language', 5)->default('uz');
            // Information only (G6): the maths uses contributions received.
            $table->decimal('committed_amount', 15, 2)->nullable();
            // UZS only (U5).
            $table->char('currency', 3)->default('UZS');
            $table->decimal('profit_share_pct', 5, 2)->default(50);
            // "after_tax" (user, 2026-11-16: 50% of profit after tax).
            $table->string('profit_basis', 16)->default('after_tax');
            // The period. Required to submit; a renewal starts the day after its predecessor's ends_on (G5).
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            // App\Enums\InvestmentPrincipalTerms: the free part of the principal at the end (§8.5).
            $table->string('principal_terms', 16)->default('return_at_end');
            // The signed paper (G8): its number and signed date are required to submit; the scan is an optional
            // attachment (kind signed_agreement, private disk).
            $table->string('paper_number', 64)->nullable();
            $table->date('signed_on')->nullable();
            // "Submit for activation": a flag on a draft, cleared by a return or a withdraw.
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('activated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('activated_at')->nullable();
            // A sole active admin activated their own agreement (logged as self_activated).
            $table->boolean('self_activated')->default(false);
            // active → ended: by the system when ends_on has passed (ended_by null), or End early (admin, reason).
            $table->timestamp('ended_at')->nullable();
            $table->foreignId('ended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('end_reason', 500)->nullable();
            // Run-off (Part B, §8.4): settled without a renewal; settled every 3 months until nothing is left, or
            // ended by agreement with the investor.
            $table->date('run_off_next_settlement_on')->nullable();
            $table->timestamp('run_off_ended_at')->nullable();
            $table->foreignId('run_off_ended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('run_off_end_reason', 500)->nullable();
            // Derived "closed" (Part B): set when nothing is left, cleared if a linked 1C payment is cancelled.
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            // investor_note may later be shown to the investor (cabinet, S19); internal_note never.
            $table->text('investor_note')->nullable();
            $table->text('internal_note')->nullable();
            // Renew (G5): the agreement this one renews (at most one renewal each) and the chain's first agreement
            // (null on the first one itself); carry-over, tied principal and the loss balance move along the chain.
            $table->foreignUlid('renewed_from_id')->nullable()->unique()->constrained('investment_agreements')->restrictOnDelete();
            $table->foreignUlid('chain_root_id')->nullable()->constrained('investment_agreements')->restrictOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'status'], 'investment_agreements_company_status_index');
            // The "ends_on passed" job and the 3-monthly run-off settlement badge.
            $table->index(['status', 'ends_on'], 'investment_agreements_status_ends_index');
            $table->index(['status', 'run_off_next_settlement_on'], 'investment_agreements_run_off_due_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('investment_agreements');
    }
};
