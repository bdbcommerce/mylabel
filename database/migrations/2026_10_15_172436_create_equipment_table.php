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
            // How the unit got into the register (S14): receipt | delivery | manual.
            $table->string('origin', 16)->default('manual');
            $table->date('sold_at')->nullable();
            // sold_at + the product's warranty_months − 1 day (frozen at sale); null = no warranty data.
            $table->date('warranty_until')->nullable();
            // Where a hand-entered or corrected warranty end comes from (contract, paper warranty card…).
            $table->text('warranty_source_note')->nullable();
            $table->date('supplier_warranty_until')->nullable();
            // Page counter (printers/MFPs).
            $table->unsignedInteger('counter_reading')->nullable();
            $table->text('notes')->nullable();
            // Pre-sale testing (R2, R12): passed → tested_at; failed → test_failed_at, the unit stays held (reserved)
            // until test_decision repair | write_off | return_to_supplier.
            $table->timestamp('tested_at')->nullable();
            $table->timestamp('test_failed_at')->nullable();
            $table->string('test_decision', 24)->nullable();
            $table->timestamp('test_decided_at')->nullable();
            // A delivery recorded this serial while the unit belongs to someone else, is held, written off or deleted
            // (review §2): never overwritten, never blocking; resolved on the unit page. Kind: other_owner |
            // under_test | open_ticket | written_off | deleted.
            $table->string('serial_conflict_kind', 24)->nullable();
            $table->foreignId('serial_conflict_delivery_item_id')->nullable()->constrained('delivery_items')->nullOnDelete();
            $table->timestamp('serial_conflict_at')->nullable();
            // "Return to stock" count (R3): a delivery serial is unique per product + serial + this cycle, so a unit
            // returned to stock may go out on a new delivery.
            $table->unsignedSmallInteger('stock_returns')->default(0);
            $table->timestamp('returned_to_stock_at')->nullable();
            // Something staff must do in 1C by hand (C18): write_off | return_to_stock | return_to_supplier | replaced;
            // cleared when an admin marks it done.
            $table->string('manual_1c_reminder', 24)->nullable();
            $table->timestamp('manual_1c_done_at')->nullable();
            $table->foreignId('manual_1c_done_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            // Intake searches by serial alone across products (review §2: manual units may have no product).
            $table->index('serial_normalized');
            $table->index(['company_id', 'status']);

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
