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
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            // The supplier's own order number.
            $table->string('supplier_ref', 64)->nullable();
            $table->char('currency', 3)->default('UZS');
            // This document's own CBU rate to UZS on exchange_rate_date (1 / null when UZS). The PO, its supplier
            // invoice and the payment each record their own rate; the difference is booked as an FX gain/loss.
            $table->decimal('exchange_rate', 18, 6)->default(1);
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
            $table->timestamps();
            $table->softDeletes();

            $table->index(['manager_id', 'status']);
            $table->index(['company_id', 'status']);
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
