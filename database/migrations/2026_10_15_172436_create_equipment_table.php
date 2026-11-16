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
        Schema::create('equipment', function (Blueprint $table) {
            $table->id();
            // Null for client equipment we didn't sell; model_text describes it instead.
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('model_text')->nullable();
            $table->string('serial_number', 64)->index();
            // DeliveryItemSerial::normalize(serial_number), set by the model (S12 G22, C5).
            $table->string('serial_normalized', 64);
            // Current owner; null means our own stock.
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('goods_receipt_item_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('delivery_item_id')->nullable()->constrained()->nullOnDelete();
            $table->string('condition', 16)->default('new');
            $table->string('status', 16)->default('in_stock')->index();
            $table->date('sold_at')->nullable();
            $table->date('warranty_until')->nullable();
            $table->date('supplier_warranty_until')->nullable();
            // Page counter (printers/MFPs).
            $table->unsignedInteger('counter_reading')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            // One unit per product + normalised serial; a cancelled receipt hard-deletes its units so they can be entered again.
            $table->unique(['product_id', 'serial_normalized'], 'equipment_product_serial_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('equipment');
    }
};
