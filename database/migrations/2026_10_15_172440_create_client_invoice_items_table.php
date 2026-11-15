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
        Schema::create('client_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('client_invoice_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('line_no')->default(1);
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            // Snapshots taken when the line is created, so later catalog changes don't rewrite history.
            $table->string('sku', 64)->nullable();
            $table->string('name');
            $table->string('unit', 16)->default('pcs');
            $table->decimal('qty', 12, 3);
            $table->decimal('unit_price', 15, 2);
            $table->decimal('discount_pct', 5, 2)->default(0);
            $table->decimal('vat_rate', 5, 2)->default(12);
            // Gross (VAT-inclusive): qty × unit_price × (1 − discount_pct / 100), rounded half up to whole sum.
            $table->decimal('line_total', 15, 2)->default(0);
            // VAT contained in line_total: line_total × vat_rate / (100 + vat_rate), rounded per line. Frozen so vat_total is reproducible.
            $table->decimal('vat_amount', 15, 2)->default(0);
            // The order line billed (S11: always set; nullable for service-ticket lines, S14). Order lines are never
            // deleted once an invoice exists, so restrict.
            $table->foreignId('order_item_id')->nullable()->constrained()->restrictOnDelete();
            // Goods line: the signed delivery line whose accepted qty and amounts it copies (review F12/E9).
            $table->foreignId('delivery_item_id')->nullable()->constrained()->restrictOnDelete();
            // Service line: the order line again, so each service line is billed once (unique; NULLs never collide).
            // Set by the invoice workflow on service lines, cleared when the invoice is cancelled or its draft deleted.
            $table->foreignId('billed_service_order_item_id')->nullable()->unique()->constrained('order_items')->restrictOnDelete();
            $table->foreignId('service_ticket_item_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('client_invoice_items');
    }
};
