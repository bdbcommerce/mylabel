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
        /**
         * Letterhead and texts for the customer-facing offer document (page, print, PDF). Not a business document
         * (auto-increment). Never frozen on an offer: sent offers always render the current template (user, 2026-10-18).
         */
        Schema::create('offer_templates', function (Blueprint $table) {
            $table->id();
            // Internal only, never shown to the customer.
            $table->string('name', 120);
            // Files on the public disk; PNG/JPG only (dompdf).
            $table->string('logo_path')->nullable();
            $table->string('signature_path')->nullable();
            $table->string('stamp_path')->nullable();
            // Fixed link-preview image (og:image); falls back to the logo.
            $table->string('preview_image_path')->nullable();
            // #RRGGBB; white text on it must reach a 4.5:1 contrast (checked on save).
            $table->string('accent_color', 7)->default('#1E3A8A');
            $table->string('signatory_name', 120)->nullable();
            // Keyed by locale: {"uz": {"title", "intro", "payment_terms", "delivery", "warranty", "footer", "position"}, ...}.
            // Plain text, no HTML. A language is complete when title, payment_terms and position are filled.
            $table->json('texts')->nullable();
            // Column / block toggles: sku, unit, discount, vat, manager, validity.
            $table->json('columns')->nullable();
            $table->boolean('is_default')->default(false);
            // Hidden from the offer picker when false (a template in use is hidden, never deleted).
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('offer_templates');
    }
};
