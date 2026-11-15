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
        Schema::create('orders', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('number', 32)->unique();
            $table->string('status', 32)->index();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            // Null for a direct order (no offer). Unique: one offer becomes at most one order (NULLs never collide).
            $table->foreignUlid('offer_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->foreignUlid('price_agreement_id')->nullable()->constrained()->nullOnDelete();
            // Copied from the offer the order was created from.
            $table->foreignId('price_type_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('contact_user_id')->nullable()->constrained('users')->nullOnDelete();
            // Operator handling the order.
            $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            // Null = pickup from our warehouse.
            $table->foreignId('delivery_address_id')->nullable()->constrained('company_addresses')->nullOnDelete();
            // Payment terms in days (S11 D1): 0 = due on the invoice date, null = the client card's terms.
            $table->unsignedSmallInteger('payment_terms_days')->nullable();
            // Document language of the print view / PDF (uz | ru | en).
            $table->string('language', 5)->default('uz');
            // The sales contract issued or reused when the order was created (App\Services\Documents\SalesContracts).
            $table->foreignId('sales_contract_id')->nullable()->constrained()->restrictOnDelete();
            $table->char('currency', 3)->default('UZS');
            // Sales-side totals are VAT-inclusive: total = Σ line_total (what the client pays),
            // vat_total = Σ line vat_amount, subtotal = net amount excluding VAT (total − vat_total).
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('vat_total', 15, 2)->default(0);
            $table->decimal('total', 15, 2)->default(0);
            $table->text('notes')->nullable();
            $table->string('external_1c_id', 64)->nullable()->unique();
            $table->string('external_1c_number', 64)->nullable();
            // 1C sync state, never mixed into the business status; null = not queued for 1C.
            $table->string('sync_state', 16)->nullable();
            $table->timestamp('synced_at')->nullable();
            // Credit block override (S11 review §3): who accepted the order over the client's credit block, and when
            // (list filter "Accepted over credit"; details in the credit_override history event).
            $table->foreignId('credit_override_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('credit_override_at')->nullable();
            // Last "Ask finance to approve" (history event credit_approval_requested), for the "Credit approval asked"
            // chip and the 30-minute repeat limit.
            $table->timestamp('credit_approval_requested_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['manager_id', 'status']);
            $table->index(['company_id', 'status']);
            // Orders list: newest first per status chip, the sales-manager scope's created_by branch, the 1C problem chip.
            $table->index(['status', 'created_at']);
            $table->index(['created_by', 'created_at']);
            $table->index(['sync_state', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
