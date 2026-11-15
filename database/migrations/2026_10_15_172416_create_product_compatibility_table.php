<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Explicit compatibility list (CRM-owned) for parts and accessories: the product fits either a product we sell
     * (compatible_product_id) or a model we don't sell, by name (model_name, e.g. "Zebra ZD420t"). Exactly one of the
     * two is set (ProductCompatibility::saving). model_key is the normalised model name, for finder lookups.
     */
    public function up(): void
    {
        Schema::create('product_compatibility', function (Blueprint $table) {
            $table->id();
            // The consumable, spare part or accessory...
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            // ...and the device it fits: one we sell, or a free-text model name.
            $table->foreignId('compatible_product_id')->nullable()->constrained('products')->cascadeOnDelete();
            $table->string('model_name', 128)->nullable();
            $table->string('model_key', 128)->nullable()->index();
            $table->timestamps();

            $table->unique(['product_id', 'compatible_product_id'], 'product_compatibility_product_unique');
            $table->unique(['product_id', 'model_key'], 'product_compatibility_model_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('product_compatibility');
    }
};
