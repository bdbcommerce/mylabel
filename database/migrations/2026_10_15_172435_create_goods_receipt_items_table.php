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
            // Every receipt line belongs to a PO line (S12 G15, C4).
            $table->foreignId('purchase_order_item_id')->constrained()->restrictOnDelete();
            // The PO line's product (substitution is not used in S12, G19; the column stays).
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->boolean('is_substitution')->default(false);
            // Accepted into stock; rejected = arrived but refused (G17), stays open on the PO.
            $table->decimal('qty_received', 12, 3);
            $table->decimal('qty_rejected', 12, 3)->default(0);
            // GoodsReceiptRejectReason (damaged / wrong_item / not_ordered / other), text required for other.
            $table->string('reject_reason_code', 16)->nullable();
            $table->string('reject_reason_text', 1000)->nullable();
            // G23: EquipmentCondition of the units; supplier warranty in months (null = none).
            $table->string('condition', 16)->default('new');
            $table->unsignedSmallInteger('supplier_warranty_months')->nullable();
            // Serials typed / scanned while the receipt is a draft (serialized products, D6); equipment rows are made
            // from them at approval.
            $table->json('serials')->nullable();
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
