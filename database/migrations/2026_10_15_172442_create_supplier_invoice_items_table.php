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
        Schema::create('supplier_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('supplier_invoice_id')->constrained()->cascadeOnDelete();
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
            // Line text exactly as read by OCR, before it is matched to a product.
            $table->text('raw_description')->nullable();
            $table->foreignId('purchase_order_item_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('goods_receipt_item_id')->nullable()->constrained()->nullOnDelete();
            $table->string('match_state', 16)->default('unmatched');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('supplier_invoice_items');
    }
};
