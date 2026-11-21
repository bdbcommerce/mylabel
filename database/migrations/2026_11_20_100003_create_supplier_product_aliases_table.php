<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Matching dictionary (S13 "line linking", user 2026-11-20): how a supplier writes one of our products on its invoices.
 * Linking order: SKU → barcode → supplier_ref → this supplier's entry; an exact name is only a suggestion.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('supplier_product_aliases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            // SearchTerm::fold() of the line text: trimmed, lower case, one space, ё = е, one apostrophe.
            $table->string('key');
            // The text as the supplier wrote it (first time it was linked).
            $table->string('text', 500);
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'key'], 'spa_company_key_unique');
            $table->index('product_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('supplier_product_aliases');
    }
};
