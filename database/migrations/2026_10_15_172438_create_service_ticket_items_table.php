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
            $table->decimal('vat_rate', 5, 2)->default(12);
            // Gross (VAT-inclusive): qty × unit_price, rounded half up to whole sum.
            $table->decimal('line_total', 15, 2)->default(0);
            // VAT contained in line_total: line_total × vat_rate / (100 + vat_rate), rounded per line. Frozen so vat_total is reproducible.
            $table->decimal('vat_amount', 15, 2)->default(0);
            $table->boolean('is_billable')->default(true);
            // A serialized part used in the repair.
            $table->foreignId('equipment_id')->nullable()->constrained('equipment')->nullOnDelete();
            // Pushed to 1C as a write-off/sale.
            $table->timestamp('written_off_at')->nullable();
            $table->timestamps();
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
