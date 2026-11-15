<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A product's spec values (CRM-owned). Typed columns keep filters indexable on MySQL: select / multiselect / text
     * values go to value_text (option codes; one row per value for multiselect), number and boolean (0/1) values to
     * value_number. A filter is "attribute = X and value in (...)" or "value between ...", each served by an index
     * that leads with the attribute and ends with product_id.
     */
    public function up(): void
    {
        Schema::create('product_attribute_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_attribute_id')->constrained()->cascadeOnDelete();
            $table->string('value_text', 191)->nullable();
            $table->decimal('value_number', 14, 4)->nullable();
            $table->timestamps();

            $table->index(['product_attribute_id', 'value_text', 'product_id'], 'pav_attribute_text_product_index');
            $table->index(['product_attribute_id', 'value_number', 'product_id'], 'pav_attribute_number_product_index');
            $table->index(['product_id', 'product_attribute_id'], 'pav_product_attribute_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('product_attribute_values');
    }
};
