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
        Schema::create('price_agreement_items', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('price_agreement_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('line_no')->default(1);
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            // VAT-inclusive (gross) UZS price, as 1C sales prices are.
            $table->decimal('price', 15, 2);
            $table->timestamps();

            // One line per product per agreement (S8); no quantity breaks (min_qty removed, S8 decision 5).
            $table->unique(['price_agreement_id', 'product_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('price_agreement_items');
    }
};
