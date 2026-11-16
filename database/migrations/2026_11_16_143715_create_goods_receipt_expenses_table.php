<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additional costs of a goods receipt (S12 addendum §3–§7, user 2026-11-16 Q13–Q19): entered by an admin while the
     * receipt waits for approval, split over its accepted lines at approval (goods_receipt_expense_allocations), sent to
     * 1C one document each after the receipt. A child row like the receipt's lines, so auto-increment.
     */
    public function up(): void
    {
        Schema::create('goods_receipt_expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('goods_receipt_id')->constrained()->restrictOnDelete();
            // GoodsReceiptExpenseType: delivery / customs_duty / customs_fee / insurance / other (+ type_text).
            $table->string('type', 16);
            $table->string('type_text')->nullable();
            // Exactly one of the two: a CRM company (transport / other / supplier) or a free-text name.
            $table->foreignId('provider_company_id')->nullable()->constrained('companies')->restrictOnDelete();
            $table->string('provider_name')->nullable();
            // Whole UZS incl. VAT; VAT 12% or 0% only (B1); vat_amount via DocumentTotals.
            $table->decimal('amount', 15, 2);
            $table->decimal('vat_rate', 5, 2)->default(12);
            $table->decimal('vat_amount', 15, 2)->default(0);
            // ExpenseAllocationMethod: value / qty / weight / manual.
            $table->string('allocation_method', 16)->default('value');
            // By hand only: the typed incl.-VAT share per PO line (purchase_order_item_id => whole UZS) until approval
            // stores the allocations.
            $table->json('manual_shares')->nullable();
            $table->string('document_number', 64)->nullable();
            $table->date('document_date')->nullable();
            // The receipt was cancelled: kept for the audit trail and the 1C reminder, left out of the landed cost.
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('external_1c_id', 64)->nullable()->unique();
            $table->string('external_1c_number', 64)->nullable();
            $table->string('sync_state', 16)->nullable();
            $table->unsignedSmallInteger('sync_attempts')->default(0);
            $table->timestamp('sync_next_attempt_at')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->index(['sync_state', 'sync_next_attempt_at'], 'gr_expenses_sync_due_index');
            $table->index(['provider_company_id', 'document_number'], 'gr_expenses_provider_document_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('goods_receipt_expenses');
    }
};
