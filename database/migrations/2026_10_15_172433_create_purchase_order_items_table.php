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
        Schema::create('purchase_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('purchase_order_id')->constrained()->cascadeOnDelete();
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
            // Back-to-back link: the client order line this was bought for. Not used in S12 (G33); never sent to 1C.
            $table->foreignId('order_item_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            // One line per product (S12 G8): the same product again raises that line's qty.
            $table->unique(['purchase_order_id', 'product_id'], 'purchase_order_items_product_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('purchase_order_items');
    }
};
