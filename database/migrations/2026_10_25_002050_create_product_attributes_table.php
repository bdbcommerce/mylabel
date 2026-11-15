<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Catalog spec attribute definitions (CRM-owned, never written by 1C). One definition is shared by every category
     * it is attached to (category_product_attribute): "ip" (IP rating) serves scanners and TSDs alike. Values live in
     * product_attribute_values, except for a definition with a `spec_field`, whose value is a typed column of
     * label_printer_specs / label_specs / ribbon_specs (ProductAttribute::SPEC_FIELDS), so finder data is stored once.
     */
    public function up(): void
    {
        Schema::create('product_attributes', function (Blueprint $table) {
            $table->id();
            // Stable machine key for filter URLs (?ip=ip65): lower-case, language independent.
            $table->string('key', 64)->unique();
            // App\Enums\AttributeType: text | number | boolean | select | multiselect.
            $table->string('type', 16);
            // Display unit (mm, dpi, kg, m, mah, inch).
            $table->string('unit', 16)->nullable();
            // select / multiselect: [{value: "2d", labels: {uz, ru, en}}, ...] in display order; values are codes.
            $table->json('options')->nullable();
            // {uz, ru, en} display name.
            $table->json('labels');
            $table->string('spec_field', 64)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('product_attributes');
    }
};
