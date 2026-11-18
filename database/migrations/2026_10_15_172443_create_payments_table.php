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
        Schema::create('payments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('number', 32)->unique();
            $table->string('status', 32)->index();
            // Null while the payer isn't in the CRM yet (S11 D6): payer_tax_id / payer_name are kept and every 1C run
            // tries to resolve the company again (review_flag unknown_company).
            $table->foreignId('company_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('payer_tax_id', 14)->nullable();
            $table->string('payer_name')->nullable();
            // Last time an unknown payer was looked up again.
            $table->timestamp('payer_checked_at')->nullable();
            $table->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('direction', 16);
            $table->string('method', 16)->default('bank');
            $table->decimal('amount', 15, 2);
            $table->char('currency', 3)->default('UZS');
            // This payment's own CBU rate to UZS on exchange_rate_date (1 / null when UZS); may differ from the invoice's rate.
            $table->decimal('exchange_rate', 18, 6)->default(1);
            $table->date('exchange_rate_date')->nullable();
            $table->timestamp('paid_at')->nullable();
            // Bank payment order number.
            $table->string('reference', 64)->nullable();
            // The 1C document date, the payment purpose text (назначение платежа) and the 1C basis document (the
            // invoice or refund request it pays): matching inputs (review §6, E7).
            $table->date('document_date')->nullable();
            $table->text('purpose')->nullable();
            $table->string('basis_external_id', 64)->nullable();
            // Auto-match runs once per payment (on its first confirmed import).
            $table->timestamp('auto_matched_at')->nullable();
            // App\Enums\PaymentReviewFlag: shown in the payments queue until finance marks it reviewed.
            $table->string('review_flag', 32)->nullable();
            // amount − Σ active allocations, kept by the allocation service under lock.
            $table->decimal('unallocated_amount', 15, 2)->default(0);
            $table->text('notes')->nullable();
            $table->string('external_1c_id', 64)->nullable()->unique();
            $table->string('external_1c_number', 64)->nullable();
            // 1C sync state, never mixed into the business status; null = not queued for 1C.
            $table->string('sync_state', 16)->nullable();
            $table->timestamp('synced_at')->nullable();
            // S12b G9: investment money of this agreement (an incoming payment linked as a contribution; an outgoing
            // one paying an investment payout, Part B). Such a payment is never client credit, never auto-matched
            // and never allocated to invoices.
            $table->foreignUlid('investment_agreement_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['manager_id', 'status']);
            $table->index(['company_id', 'status']);
            // Company credit (Σ confirmed incoming UZS payments) and basis-document matching.
            $table->index(['company_id', 'direction', 'status']);
            $table->index('basis_external_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
