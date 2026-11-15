<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per page and language, as post_translations (no summary).
     */
    public function up(): void
    {
        Schema::create('page_translations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('page_id')->constrained()->cascadeOnDelete();
            $table->string('locale', 5);
            $table->string('title', 160)->nullable();
            $table->mediumText('body')->nullable();
            $table->string('seo_title', 70)->nullable();
            $table->string('seo_description', 300)->nullable();
            $table->boolean('is_complete')->default(false);
            $table->timestamps();

            $table->unique(['page_id', 'locale'], 'page_translations_page_locale_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('page_translations');
    }
};
