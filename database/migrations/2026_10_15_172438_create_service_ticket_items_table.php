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
        Schema::create('service_ticket_items', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('service_ticket_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('line_no')->default(1);
            $table->string('kind', 16);
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('sku', 64)->nullable();
            $table->string('name');
            $table->string('unit', 16)->default('pcs');
            $table->decimal('qty', 12, 3);
            $table->decimal('unit_price', 15, 2)->default(0);
            // S15a-2 (addendum §7): what PriceResolver gives without a manual price (agreement > price type > base) when the
            // line was priced; null = not known (a line priced before the snapshot existed, or a product with no price).
            $table->decimal('list_unit_price', 15, 2)->nullable();
            $table->decimal('discount_pct', 5, 2)->default(0);
            // Which rule produced the price (manual > agreement > price type > base), as on order lines.
            $table->string('price_source', 16)->nullable();
            $table->decimal('vat_rate', 5, 2)->default(12);
            // Gross (VAT-inclusive): qty × unit_price × (1 − discount_pct / 100), rounded half up to whole sum.
            $table->decimal('line_total', 15, 2)->default(0);
            // VAT contained in line_total: line_total × vat_rate / (100 + vat_rate), rounded per line. Frozen so vat_total is reproducible.
            $table->decimal('vat_amount', 15, 2)->default(0);
            $table->boolean('is_billable')->default(true);
            // A line of a paid ticket made non-billable: the reason (an override, R11: logged, admin "Overrides").
            $table->text('non_billable_reason')->nullable();
            // A serialized part used in the repair (an in-stock unit, held while it is on the line).
            $table->foreignId('equipment_id')->nullable()->constrained('equipment')->nullOnDelete();
            // Goods line short of stock since (the "Qismlar · N kun" flag and the purchase manager's parts list).
            $table->timestamp('short_since')->nullable();
            // Consumed at close and sent to 1C on the ticket's "service parts used" document (R6).
            $table->timestamp('written_off_at')->nullable();
            $table->timestamps();

            $table->index(['product_id', 'short_since']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('service_ticket_items');
    }
};
