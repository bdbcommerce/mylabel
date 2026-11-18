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
        Schema::create('investment_payouts', function (Blueprint $table) {
            // Money we pay the investor (S12b review §2, §2.2, G20–G22): finance requests, an admin other than the
            // requester approves, the linked 1C outgoing payment marks it paid. Number IPY-YYYY-NNNNNN. Built in
            // Part B, pushed to 1C in Part D (after 1C answers review §7 Q3).
            $table->ulid('id')->primary();
            $table->string('number', 32)->unique();
            // App\Enums\InvestmentPayoutStatus, App\Enums\InvestmentPayoutType.
            $table->string('status', 32);
            $table->string('type', 32);
            $table->foreignUlid('investment_agreement_id')->constrained()->restrictOnDelete();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            // The approved settlement a profit share or released principal comes from.
            $table->foreignId('investment_settlement_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('amount', 15, 2);
            // Withholding tax for an individual investor, entered per payout (G16).
            $table->decimal('tax_withheld', 15, 2)->default(0);
            $table->decimal('net_amount', 15, 2);
            // What the 1C payment actually paid; less = the rest is still due.
            $table->decimal('paid_amount', 15, 2)->nullable();
            $table->char('currency', 3)->default('UZS');
            // The investor's bank account and its snapshot (as refunds): bank_name, mfo, swift, account_number,
            // holder. Refused if the same user changed that account in the last 30 days.
            $table->foreignId('company_bank_account_id')->nullable()->constrained()->nullOnDelete();
            $table->json('bank_account_snapshot')->nullable();
            // The outgoing 1C payment that paid it (unique). A rollover has none.
            $table->foreignUlid('payment_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->boolean('self_approved')->default(false);
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->text('notes')->nullable();
            $table->string('external_1c_id', 64)->nullable()->unique();
            $table->string('external_1c_number', 64)->nullable();
            $table->string('sync_state', 16)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->unsignedSmallInteger('sync_attempts')->default(0);
            $table->timestamp('sync_next_attempt_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status'], 'investment_payouts_company_status_index');
            $table->index(['investment_agreement_id', 'status'], 'investment_payouts_agreement_status_index');
            $table->index(['sync_state', 'sync_next_attempt_at'], 'investment_payouts_sync_due_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('investment_payouts');
    }
};
