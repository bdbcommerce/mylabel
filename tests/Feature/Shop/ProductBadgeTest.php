<?php

namespace Tests\Feature\Shop;

use App\Enums\ProductBadge;
use App\Models\Category;
use App\Models\LabelSpec;
use App\Models\PriceType;
use App\Models\Product;
use App\Services\Shop\ShopLocale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Tests\TestCase;

/**
 * S2 badges (user, 2026-10-31): one optional badge per product in the photo corner of product cards (category, search,
 * finder results) and on the product page, translated; never in Compare.
 */
class ProductBadgeTest extends TestCase
{
    use RefreshDatabase;

    private string $hotFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hotFile = storage_path('framework/testing/shop-badge-vite.hot');
        File::ensureDirectoryExists(dirname($this->hotFile));
        File::put($this->hotFile, 'http://vite.test');
        Vite::useHotFile($this->hotFile);

        PriceType::factory()->create(['code' => 'client', 'name' => 'Mijoz']);
    }

    protected function tearDown(): void
    {
        File::delete($this->hotFile);

        parent::tearDown();
    }

    public function test_category_cards_show_the_badge_and_products_without_one_show_none(): void
    {
        $category = Category::factory()->create();
        Product::factory()->badge(ProductBadge::Hit)->create(['name' => 'Termoetiketka 58x40 Hit', 'category_id' => $category->id]);
        Product::factory()->badge(ProductBadge::New)->create(['name' => 'Termoetiketka 43x25 Yangi', 'category_id' => $category->id]);
        Product::factory()->badge(ProductBadge::Recommended)->create(['name' => 'Termoetiketka 30x20 Tavsiya', 'category_id' => $category->id]);
        Product::factory()->create(['name' => 'Termoetiketka 100x150 Oddiy', 'category_id' => $category->id]);

        $html = $this->get(route('shop.category', $category))
            ->assertOk()
            ->assertSee('<span class="badge badge-hit" data-badge="hit">Xit savdo</span>', false)
            ->assertSee('<span class="badge badge-new" data-badge="new">Yangi</span>', false)
            ->assertSee('<span class="badge badge-recommended" data-badge="recommended">Tavsiya etamiz</span>', false)
            ->getContent();

        $this->assertSame(3, substr_count($html, 'data-badge='));
    }

    public function test_the_badge_is_translated(): void
    {
        $category = Category::factory()->create();
        Product::factory()->badge(ProductBadge::Recommended)->create(['category_id' => $category->id]);

        $this->get(ShopLocale::url('shop.category', [$category], 'ru'))->assertOk()->assertSee('data-badge="recommended">'.trans('shop.badges.recommended', [], 'ru').'</span>', false);
        $this->get(ShopLocale::url('shop.category', [$category], 'en'))->assertOk()->assertSee('data-badge="recommended">Recommended</span>', false);
    }

    public function test_search_and_finder_result_cards_show_the_badge(): void
    {
        $product = Product::factory()->badge(ProductBadge::New)->create(['name' => 'Termoetiketka Zebrafix 58x40']);
        LabelSpec::factory()->create(['product_id' => $product->id, 'width_mm' => 58, 'height_mm' => 40]);

        $this->get(route('shop.search', ['q' => 'Zebrafix']))->assertOk()->assertSee('data-badge="new"', false);
        $this->get(route('shop.find.labels', ['w' => 58, 'h' => 40]))->assertOk()->assertSee('data-badge="new"', false);
    }

    public function test_the_product_page_shows_the_badge_in_the_gallery(): void
    {
        $product = Product::factory()->badge(ProductBadge::Hit)->create();

        $this->get(route('shop.product', $product))
            ->assertOk()
            ->assertSeeInOrder(['data-shop-gallery', 'data-badge="hit">Xit savdo</span>'], false);

        $plain = Product::factory()->create();
        $this->get(route('shop.product', $plain))->assertOk()->assertDontSee('data-badge=', false);
    }

    public function test_compare_never_shows_badges(): void
    {
        $category = Category::factory()->create();
        $a = Product::factory()->badge(ProductBadge::Hit)->create(['category_id' => $category->id]);
        $b = Product::factory()->badge(ProductBadge::New)->create(['category_id' => $category->id]);

        $this->get(route('shop.compare', ['ids' => "{$a->id},{$b->id}"]))
            ->assertOk()
            ->assertSee($a->name)
            ->assertDontSee('data-badge=', false);
    }
}
