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
        Schema::create('delivery_items', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('delivery_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('line_no')->default(1);
            $table->foreignId('order_item_id')->constrained()->restrictOnDelete();
            $table->decimal('qty', 12, 3);
            // What the client signed for; less than qty makes the delivery "partial".
            $table->decimal('qty_accepted', 12, 3)->nullable();
            // Amount of the accepted qty incl. VAT, set on completion (S10 F12: the shipment that completes a line
            // takes the line's remainder, so a line's shipments always add up to its line_total).
            $table->decimal('line_total', 15, 2)->nullable();
            $table->decimal('vat_amount', 15, 2)->nullable();
            // The consumed reservation row this line's accepted qty was split into on completion (F7, F8.1).
            $table->foreignId('reservation_id')->nullable()->constrained('stock_reservations')->nullOnDelete();
            $table->timestamps();

            // One line per order line per delivery; partial shipments of a line go in separate deliveries.
            $table->unique(['delivery_id', 'order_item_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('delivery_items');
    }
};
