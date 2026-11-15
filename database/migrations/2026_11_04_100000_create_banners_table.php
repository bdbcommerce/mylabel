<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Home hero slider slides (S6, user 2026-11-04). Not a business document (auto-increment). Texts are JSON per
     * locale ({uz, ru, en}); a slide shows in a language only when it has a title there. Images live on the public disk
     * under website/banners/{id}/. At most 5 slides may be enabled and not ended (App\Services\Website\BannerSlider,
     * checked under a lock). Dates are whole days in Tashkent time, inclusive.
     */
    public function up(): void
    {
        Schema::create('banners', function (Blueprint $table) {
            $table->id();
            $table->json('title');
            $table->json('text')->nullable();
            $table->json('button_text')->nullable();
            $table->string('link', 500)->nullable();
            $table->string('desktop_image');
            $table->string('phone_image')->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_enabled', 'position'], 'banners_enabled_position_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banners');
    }
};
