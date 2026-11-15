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
        Schema::create('refunds', function (Blueprint $table) {
            // Money back to a client from its unallocated credit (S11 review §2.3): requested → paid | cancelled.
            // No soft delete: a refund is cancelled, never removed.
            $table->ulid('id')->primary();
            $table->string('number', 32)->unique();
            $table->string('status', 32);
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('amount', 15, 2);
            // What 1C's outgoing payment actually paid (may differ from amount).
            $table->decimal('paid_amount', 15, 2)->nullable();
            $table->char('currency', 3)->default('UZS');
            // App\Enums\RefundReason; reason_text required only for "other".
            $table->string('reason_code', 32);
            $table->text('reason_text')->nullable();
            // The client bank account picked, plus its snapshot (D5): bank_name, mfo, swift, account_number, holder.
            $table->foreignId('company_bank_account_id')->nullable()->constrained()->nullOnDelete();
            $table->json('bank_account_snapshot')->nullable();
            // The outgoing 1C payment that paid it (unique: one payment closes at most one refund).
            $table->foreignUlid('payment_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('external_1c_id', 64)->nullable()->unique();
            $table->string('external_1c_number', 64)->nullable();
            // 1C refund-request push, never mixed into the business status; failed = "1C problem" from the first failure.
            $table->string('sync_state', 16)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->unsignedSmallInteger('sync_attempts')->default(0);
            $table->timestamp('sync_next_attempt_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status']);
            $table->index(['manager_id', 'status']);
            $table->index(['sync_state', 'sync_next_attempt_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('refunds');
    }
};
