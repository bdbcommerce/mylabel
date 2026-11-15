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
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('categories')->nullOnDelete();
            // Fallback name (uz), also what 1C group mapping and the CRM lists use.
            $table->string('name');
            // Shop display names per locale {uz, ru, en} (user, 2026-10-29); a missing locale falls back to `name`.
            $table->json('name_translations')->nullable();
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            // Storefront menu/tile icon: a symbol name of the shop icon sprite (x-shop.icon), e.g. "scan". CRM-owned.
            $table->string('icon', 32)->nullable();
            $table->unsignedInteger('sort')->default(0);
            $table->boolean('is_active')->default(true);
            // Auto-drawn product images (S11b): true / false, null = same as the parent (a top-level null = off).
            $table->boolean('draw_images')->nullable();
            $table->string('seo_title')->nullable();
            $table->string('seo_description', 500)->nullable();
            $table->string('seo_keywords', 500)->nullable();
            // Maps a 1C product group; groups are mapped, not mirrored.
            $table->string('external_1c_id', 64)->nullable()->unique();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('categories');
    }
};
