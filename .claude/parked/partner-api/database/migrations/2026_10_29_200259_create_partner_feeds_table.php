<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Partner price API (user, 2026-10-29): one row per partner company. It holds the company's single API token
     * (sha256 only, never the token itself; null = none or revoked) and the last generated JSON file, served as is by
     * GET /api/v1/partner/products without rebuilding it.
     */
    public function up(): void
    {
        Schema::create('partner_feeds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained()->cascadeOnDelete();

            $table->char('token_hash', 64)->nullable()->unique();
            $table->string('token_hint', 8)->nullable();
            $table->timestamp('token_created_at')->nullable();
            $table->foreignId('token_created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('token_revoked_at')->nullable();
            $table->timestamp('token_last_used_at')->nullable();

            $table->longText('payload')->nullable();
            $table->char('payload_etag', 40)->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->unsignedInteger('product_count')->default(0);
            $table->json('skipped_product_ids')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('partner_feeds');
    }
};
