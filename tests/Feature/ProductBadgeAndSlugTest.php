<?php

namespace Tests\Feature;

use App\Enums\OneCSyncType;
use App\Enums\ProductBadge;
use App\Enums\SyncTrigger;
use App\Models\Product;
use App\Services\Categories\CategoryManager;
use App\Services\OneC\Handlers\ProductsImporter;
use App\Services\OneC\SyncRunner;
use App\Services\Shop\Slug;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * S2 (user, 2026-10-31): one optional CRM-owned product badge (hit / new / recommended) that the 1C sync never
 * writes, and "×" kept as "x" in generated slugs (58×40 → 58x40).
 */
class ProductBadgeAndSlugTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_badge_is_cast_to_the_enum_and_is_optional(): void
    {
        $product = Product::factory()->badge(ProductBadge::Recommended)->create();
        $plain = Product::factory()->create();

        $this->assertSame(ProductBadge::Recommended, $product->fresh()->badge);
        $this->assertSame('recommended', $product->getRawOriginal('badge'));
        $this->assertNull($plain->fresh()->badge);
        $this->assertContains('badge', Product::CRM_OWNED_COLUMNS);
        $this->assertNotContains('badge', Product::ONE_C_OWNED_COLUMNS);
    }

    public function test_badge_labels_exist_in_every_language(): void
    {
        $expected = [
            'uz' => ['Xit savdo', 'Yangi', 'Tavsiya etamiz'],
            'ru' => ['Хит продаж', 'Новинка', 'Рекомендуем'],
            'en' => ['Best seller', 'New', 'Recommended'],
        ];

        foreach ($expected as $locale => $labels) {
            App::setLocale($locale);
            $this->assertSame($labels, array_map(fn (ProductBadge $badge): string => $badge->label(), ProductBadge::cases()));
        }
    }

    public function test_the_1c_product_import_leaves_the_badge_untouched(): void
    {
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm',
            'one_c.token' => 'secret',
            'one_c.retries' => 1,
            'one_c.retry_sleep_ms' => 0,
            'one_c.endpoints.products.method' => 'GET',
            'one_c.endpoints.products.path' => '/products',
        ]);
        $product = Product::factory()->badge(ProductBadge::Hit)->create(['external_1c_id' => 'P-1', 'sku' => 'TE-1', 'name' => 'Old']);

        // S16: the real crm/item reply ({ count, data[] }, 1C field names, crm = 1), still carrying the hostile badge key.
        Http::fake(['1c.test/*' => Http::response(['count' => 2, 'data' => [
            ['id' => 'P-1', 'code' => 'TE-1', 'name' => 'New name', 'crm' => 1, 'badge' => 'new'],
            ['id' => 'P-2', 'code' => 'TE-2', 'name' => 'Brand new', 'crm' => 1, 'badge' => 'hit'],
        ]])]);

        app(SyncRunner::class)->run(OneCSyncType::Products, SyncTrigger::Schedule);

        $product->refresh();
        $this->assertSame('New name', $product->name, 'The sync ran.');
        $this->assertSame(ProductBadge::Hit, $product->badge);
        $this->assertNull(Product::where('sku', 'TE-2')->sole()->badge);
    }

    public function test_slugs_keep_the_size_sign_as_x(): void
    {
        $this->assertSame('termoetiketka-58x40-mm-700-dona', Slug::from('Termoetiketka 58×40 mm, 700 dona'));
        $this->assertSame('etiketka-100x150-mm', Slug::from('Etiketka 100 × 150 mm'));
        $this->assertSame('ribbon-wax-110-mm-x-300-m', Slug::from('Ribbon wax 110 mm × 300 m'));
        $this->assertSame('qogoz-etiketka-58x40', CategoryManager::slugFrom('Qogʻoz etiketka 58×40'));
    }

    public function test_the_1c_import_slugs_a_new_size_product_with_x(): void
    {
        $this->assertSame('termoetiketka-58x40-mm', ProductsImporter::uniqueSlug('Termoetiketka 58×40 mm', 'TE-5840'));
        $this->assertSame('termoetiketka-100x150-mm', ProductsImporter::uniqueSlug('Termoetiketka 100 × 150 mm', 'TE-100150'));
    }
}
