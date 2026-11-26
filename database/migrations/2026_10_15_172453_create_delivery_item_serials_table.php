<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Serial numbers recorded when a delivery is completed (S10, user 2026-11-11: stored only, no equipment rows yet).
     * One serial per product across all deliveries: unique on (product_id, serial_normalized), where the normalised
     * form is trimmed and lower-case. Two different products may share a serial string.
     */
    public function up(): void
    {
        Schema::create('delivery_item_serials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('serial', 64);
            $table->string('serial_normalized', 64);
            // The unit's equipment.stock_returns when delivered (S14 R3): a unit put back in our stock may be serialised
            // again on a new delivery; otherwise one serial per product across all deliveries.
            $table->unsignedSmallInteger('cycle')->default(0);
            $table->timestamps();

            $table->unique(['product_id', 'serial_normalized', 'cycle'], 'dis_product_serial_cycle_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('delivery_item_serials');
    }
};
