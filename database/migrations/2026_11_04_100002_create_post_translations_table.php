<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per post and language. body is sanitized HTML (App\Services\Website\RichText). is_complete (title and
     * text) is kept by the model on save, so "visible in this language" and the "Missing translation" filter are plain
     * queries.
     */
    public function up(): void
    {
        Schema::create('post_translations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->constrained()->cascadeOnDelete();
            $table->string('locale', 5);
            $table->string('title', 160)->nullable();
            $table->string('summary', 240)->nullable();
            $table->mediumText('body')->nullable();
            $table->string('seo_title', 70)->nullable();
            $table->string('seo_description', 300)->nullable();
            $table->boolean('is_complete')->default(false);
            $table->timestamps();

            $table->unique(['post_id', 'locale'], 'post_translations_post_locale_unique');
            $table->index(['locale', 'is_complete', 'post_id'], 'post_translations_locale_complete_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('post_translations');
    }
};
