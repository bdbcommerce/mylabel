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
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            // 1C-owned: overwritten by the sync, read-only in the CRM. Stock lives in stock_balances.
            $table->string('external_1c_id', 64)->nullable()->unique();
            $table->string('sku', 64)->unique();
            $table->string('name');
            $table->string('unit', 16)->default('pcs');
            // Prices are VAT-inclusive (gross) UZS, as 1C sales prices are.
            $table->decimal('base_price', 15, 2)->default(0);
            $table->decimal('compare_at_price', 15, 2)->nullable();
            $table->decimal('vat_rate', 5, 2)->default(12);
            $table->string('supplier_ref', 64)->nullable();
            $table->string('barcode', 32)->nullable()->index();
            $table->decimal('weight', 10, 3)->nullable();
            $table->decimal('length', 10, 2)->nullable();
            $table->decimal('width', 10, 2)->nullable();
            $table->decimal('height', 10, 2)->nullable();
            // S16 (user 2026-11-16 / 2026-12-06), from crm/item: the tax classifier (MXIK / IKPU, text with its leading
            // zeros), the package code, the accountant's code and name (may be empty, not unique) and the short name.
            $table->string('class_code', 32)->nullable();
            $table->string('package_code', 32)->nullable();
            $table->string('acc_code', 64)->nullable();
            $table->string('acc_name')->nullable();
            $table->string('short_name')->nullable();
            // The product's main supplier in 1C (crm/item company_id, display only until the 1C programmer confirms the
            // meaning): the raw 1C id is always kept; main_supplier_id is set once a company with that external_1c_id
            // exists (product import, companies import, company-create reply). Never creates or flags a company.
            $table->string('main_supplier_external_id', 64)->nullable()->index();
            $table->foreignId('main_supplier_id')->nullable()->constrained('companies')->nullOnDelete();
            // CRM-owned: never touched by the sync.
            $table->string('slug')->unique();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('brand_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 16)->default('consumable');
            // True: every physical unit gets an equipment row (printers, MFPs, scanners).
            $table->boolean('is_serialized')->default(false);
            $table->unsignedSmallInteger('warranty_months')->nullable();
            $table->decimal('min_order_qty', 12, 3)->default(1);
            $table->decimal('pack_qty', 12, 3)->default(1);
            // ISO 3166-1 alpha-2 (CN, JP, ...); null = unknown. EAN is stored in the 1C-owned barcode column.
            $table->char('country_of_origin', 2)->nullable();
            $table->string('status', 16)->default('draft')->index();
            // One optional shop badge (ProductBadge enum: hit, new, recommended); CRM-owned, set by staff.
            $table->string('badge', 16)->nullable();
            $table->longText('description')->nullable();
            $table->string('seo_title')->nullable();
            $table->string('seo_description', 500)->nullable();
            $table->string('seo_keywords', 500)->nullable();
            // ru/en description and SEO texts (S7, user 2026-11-04): {"ru": {"description": …, "seo_title": …}, "en": {…}}; the
            // uz texts are the columns above, which ru/en fall back to. Only filled values are stored.
            $table->json('translations')->nullable();
            $table->string('canonical_url')->nullable();
            $table->string('og_image')->nullable();
            $table->string('robots_meta', 64)->nullable();
            $table->json('structured_data')->nullable();
            // SaaS calculator rates (App\Services\Pricing\SaasPricing, edited on /crm/products/{id}/saas-pricing) and the
            // cached shop "from" price they give (default configuration, 1 month, whole UZS incl. VAT), written only when
            // the rates are saved or seeded. Null = a normal product.
            $table->json('saas_pricing')->nullable();
            $table->unsignedBigInteger('saas_from_price')->nullable();
            // Auto-drawn label / ribbon / receipt-roll images (S11b, CRM-owned, never synced): the per-product "Don't
            // draw images" tick, and the drawing job's state (App\Enums\DrawingStatus queued | ready | failed, null = no
            // drawings), the inputs hash of the saved files, the last error and when the state last changed.
            $table->boolean('draw_images_off')->default(false);
            $table->string('drawing_status', 8)->nullable();
            $table->string('drawing_hash', 12)->nullable();
            $table->string('drawing_error')->nullable();
            $table->timestamp('drawing_updated_at')->nullable();
            // Bookkeeping.
            $table->string('source_system', 16)->nullable();
            $table->timestamp('synced_at')->nullable();
            // S16: a 1C product missing from a complete crm/item list is archived by the sync: when it went missing and
            // the status it had then (restored when 1C sends it again). Null = not archived by the sync (staff archive).
            $table->timestamp('missing_since')->nullable();
            $table->string('status_before_missing', 16)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['category_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
