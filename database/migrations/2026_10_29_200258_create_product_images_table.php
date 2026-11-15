<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Product photos (CRM-owned, never written by 1C), stored on the public disk. Ordered by sort_order; exactly one
     * main photo per product once it has any. The DB enforces "at most one main" with a virtual generated column and a
     * unique index (as company_user.primary_user_id: MySQL has no partial indexes, NULLs never collide); ProductImage
     * keeps "at least one" (the first upload is main, deleting the main promotes the next).
     */
    public function up(): void
    {
        Schema::create('product_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('path');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_main')->default(false);
            $table->string('alt', 255)->nullable();
            // S11b: upload (staff photo) | auto (drawn by DrawProductImages: view front | side | roll, an SVG in `path`
            // and its PNG in raster_path). Auto rows sort after every upload; auto front is main only without uploads.
            $table->string('source', 8)->default('upload');
            $table->string('view', 8)->nullable();
            $table->string('raster_path')->nullable();
            $table->unsignedBigInteger('main_product_id')->nullable()->virtualAs('case when is_main then product_id end');
            $table->timestamps();

            $table->index(['product_id', 'sort_order']);
            $table->unique('main_product_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('product_images');
    }
};
