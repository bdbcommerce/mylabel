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
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('order_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('line_no')->default(1);
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            // Snapshots taken when the line is created, so later catalog changes don't rewrite history.
            $table->string('sku', 64)->nullable();
            $table->string('name');
            $table->string('unit', 16)->default('pcs');
            $table->decimal('qty', 12, 3);
            // VAT-inclusive (gross) unit price, as 1C prices are.
            $table->decimal('unit_price', 15, 2);
            // S15a-2 (addendum §7): what PriceResolver gives without a manual price (agreement > price type > base) when the
            // line was priced; null = not known (a line priced before the snapshot existed, or a product with no price).
            $table->decimal('list_unit_price', 15, 2)->nullable();
            $table->decimal('discount_pct', 5, 2)->default(0);
            $table->decimal('vat_rate', 5, 2)->default(12);
            // Gross (VAT-inclusive): qty × unit_price × (1 − discount_pct / 100), rounded half up to whole sum.
            $table->decimal('line_total', 15, 2)->default(0);
            // VAT contained in line_total: line_total × vat_rate / (100 + vat_rate), rounded per line. Frozen so vat_total is reproducible.
            $table->decimal('vat_amount', 15, 2)->default(0);
            $table->string('price_source', 16)->default('base');
            $table->foreignId('offer_item_id')->nullable()->constrained()->nullOnDelete();
            // A line copied from an accepted offer (user 2026-11-27): the accepted unit price, kept on every save of a
            // new order and restored by "Taklif narxini tiklash". Null = a line added to the order (priced normally).
            $table->decimal('offer_unit_price', 15, 2)->nullable();
            // Accepted beyond available stock: supplied later, becomes purchasing demand.
            $table->boolean('is_backorder')->default(false);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('order_items');
    }
};
