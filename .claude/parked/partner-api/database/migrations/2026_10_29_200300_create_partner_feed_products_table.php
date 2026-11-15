<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The products staff picked one by one for a partner's feed. Rows stay when a product is archived or soft-deleted
     * (shown as unavailable in the CRM, left out of the generated file).
     */
    public function up(): void
    {
        Schema::create('partner_feed_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_feed_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['partner_feed_id', 'product_id']);
            $table->index('product_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('partner_feed_products');
    }
};
