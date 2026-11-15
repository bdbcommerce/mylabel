<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A receipt-paper roll (S11b, CRM-owned, never synced; 1C sends none and its names are not parsed). Paper width is
     * required; core_mm null = coreless; at least one of length_m / outer_diameter_mm (the missing one is calculated
     * for display only, App\Services\Products\Drawings\RollSize).
     */
    public function up(): void
    {
        Schema::create('receipt_roll_specs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->unique()->constrained()->cascadeOnDelete();
            $table->decimal('paper_width_mm', 6, 1);
            $table->decimal('core_mm', 5, 1)->nullable();
            $table->decimal('length_m', 7, 1)->nullable();
            $table->decimal('outer_diameter_mm', 6, 1)->nullable();
            // App\Enums\PaperType: thermal | offset.
            $table->string('paper_type', 16)->default('thermal');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('receipt_roll_specs');
    }
};
