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
        Schema::create('goods_receipt_items', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('goods_receipt_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('line_no')->default(1);
            $table->foreignId('purchase_order_item_id')->nullable()->constrained()->nullOnDelete();
            // May differ from the PO line's product when the supplier substitutes an equivalent SKU.
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->boolean('is_substitution')->default(false);
            $table->decimal('qty_received', 12, 3);
            $table->decimal('qty_rejected', 12, 3)->default(0);
            $table->string('reject_reason')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('goods_receipt_items');
    }
};
