<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Shop posts (S6, user 2026-11-04): news, articles and client cases. Per-language texts in post_translations.
     * Shown on the shop when published, published_at has passed and the language is complete ("Scheduled" is derived:
     * published with a future date). first_published_at drives the "old links stop working" slug warning. Soft deleted
     * (no restore screen); files under website/posts/{id}/ are kept until a later force delete.
     */
    public function up(): void
    {
        Schema::create('posts', function (Blueprint $table) {
            $table->id();
            $table->string('type', 16);
            $table->string('slug')->unique();
            $table->string('status', 16)->default('draft');
            $table->dateTime('published_at')->nullable();
            $table->dateTime('first_published_at')->nullable();
            $table->string('cover_image')->nullable();
            $table->string('client_name', 120)->nullable();
            $table->string('industry', 32)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'published_at'], 'posts_status_published_at_index');
            $table->index(['type', 'status', 'published_at'], 'posts_type_status_published_at_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('posts');
    }
};
