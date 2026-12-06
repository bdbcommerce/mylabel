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
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('number', 32)->unique();
            $table->string('status', 32)->index();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            $table->date('expected_at')->nullable();
            // Language of the supplier print / PDF (uz | ru | en; S12 G35: ru by default for a foreign supplier).
            $table->string('language', 5)->default('uz');
            // Who sent it for approval last (S12 G11: "own PO" = created_by or submitted_by; neither may approve it).
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            // S15a-2 P2: the expected date as it stood at approval (auto or by an admin; set again on re-approval after
            // a reopen). Supplier on-time receipt is measured against it, not against a later edit. Never sent to 1C.
            $table->date('expected_at_approval')->nullable();
            // A sole admin approved their own PO (S12 D3): also logged as the self_approved history event.
            $table->boolean('self_approved')->default(false);
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            // The supplier's own order number.
            $table->string('supplier_ref', 64)->nullable();
            // UZS only in S12 (user, 2026-11-16, D1: validation refuses any other currency); kept for the later
            // foreign-currency session.
            $table->char('currency', 3)->default('UZS');
            // This document's own CBU rate to UZS on exchange_rate_date (null when UZS, S12 C1). The PO, its supplier
            // invoice and the payment each record their own rate; the difference is booked as an FX gain/loss.
            $table->decimal('exchange_rate', 18, 6)->nullable();
            $table->date('exchange_rate_date')->nullable();
            // VAT-inclusive like sales (user, 2026-10-17): total = Σ line_total, vat_total = Σ line vat_amount, subtotal = net (total − vat_total).
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('vat_total', 15, 2)->default(0);
            $table->decimal('total', 15, 2)->default(0);
            $table->text('notes')->nullable();
            $table->string('external_1c_id', 64)->nullable()->unique();
            $table->string('external_1c_number', 64)->nullable();
            // 1C sync state, never mixed into the business status; null = not queued for 1C.
            $table->string('sync_state', 16)->nullable();
            $table->timestamp('synced_at')->nullable();
            // S12 G27: every approval is a new version for 1C (idempotency key purchase_order:{id}:v{n}); a failed
            // push backs off like a delivery (PurchaseOrderSync).
            $table->unsignedInteger('sync_version')->default(0);
            $table->unsignedInteger('synced_version')->nullable();
            $table->unsignedSmallInteger('sync_attempts')->default(0);
            $table->timestamp('sync_next_attempt_at')->nullable();
            // S12b G10: the investment agreement whose pool this PO belongs to (at most one). Tagged by admin or
            // finance while the agreement is active and before any receipt of the PO is approved. Never shown to
            // purchase managers, never sent to 1C or the Mini App (hidden on the model).
            $table->foreignUlid('investment_agreement_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('investment_tagged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('investment_tagged_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['manager_id', 'status']);
            $table->index(['company_id', 'status']);
            $table->index(['investment_agreement_id', 'status'], 'purchase_orders_investment_status_index');
            // Lists by status (newest first) and the admin's approval queue.
            $table->index(['status', 'created_at'], 'purchase_orders_status_created_index');
            $table->index(['sync_state', 'sync_next_attempt_at'], 'purchase_orders_sync_due_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('purchase_orders');
    }
};
