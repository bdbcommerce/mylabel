<?php

namespace Tests\Feature\Shop;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Services\Shop\ShopLocale;
use App\Services\Shop\Storefront;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Tests\TestCase;

/**
 * The Katalog mega menu (2026-10-25 redesign): groups, sub-categories, active-product counts and top brands per group
 * from the CRM's categories, built in a fixed number of queries and cached.
 */
class CatalogMenuTest extends TestCase
{
    use RefreshDatabase;

    private string $hotFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hotFile = storage_path('framework/testing/catalog-menu-vite.hot');
        File::ensureDirectoryExists(dirname($this->hotFile));
        File::put($this->hotFile, 'http://vite.test');
        Vite::useHotFile($this->hotFile);
    }

    protected function tearDown(): void
    {
        File::delete($this->hotFile);

        parent::tearDown();
    }

    public function test_the_menu_shows_groups_sub_categories_counts_and_brands_from_the_database(): void
    {
        $scanners = Category::factory()->create(['name' => 'Shtrix-kod skanerlari', 'slug' => 'scanners', 'icon' => 'scan', 'sort' => 10]);
        $labels = Category::factory()->create(['name' => 'Etiketka va ribbonlar', 'slug' => 'labels-ribbons', 'icon' => 'label', 'sort' => 20]);
        $handheld = Category::factory()->childOf($scanners)->create(['name' => 'Qoʻl skanerlari', 'slug' => 'handheld-scanners', 'sort' => 1]);
        $ring = Category::factory()->childOf($scanners)->create(['name' => 'Halqa skanerlar', 'slug' => 'ring-scanners', 'sort' => 2]);
        Category::factory()->childOf($scanners)->create(['name' => 'Boʻsh turi', 'slug' => 'empty-type', 'sort' => 3]);
        $thermal = Category::factory()->childOf($labels)->create(['name' => 'Termoetiketkalar', 'slug' => 'thermal-labels']);

        $zebra = Brand::factory()->create(['name' => 'Zebra', 'slug' => 'zebra']);
        $honeywell = Brand::factory()->create(['name' => 'Honeywell', 'slug' => 'honeywell']);
        $myLabel = Brand::factory()->create(['name' => 'MyLabel', 'slug' => 'mylabel']);

        Product::factory()->count(3)->create(['category_id' => $handheld->id, 'brand_id' => $honeywell->id]);
        Product::factory()->create(['category_id' => $ring->id, 'brand_id' => $zebra->id]);
        Product::factory()->count(2)->create(['category_id' => $thermal->id, 'brand_id' => $myLabel->id]);

        $menu = app(Storefront::class)->catalogMenu();

        $this->assertSame(['scanners', 'labels-ribbons'], array_column($menu, 'slug'));
        $this->assertSame(4, $menu[0]['count']);
        $this->assertSame([3, 1, 0], array_column($menu[0]['children'], 'count'));
        $this->assertSame(['honeywell', 'zebra'], array_column($menu[0]['brands'], 'slug'));
        $this->assertSame([3, 1], array_column($menu[0]['brands'], 'count'));
        $this->assertNull($menu[0]['promo']);
        $this->assertSame('custom_labels', $menu[1]['promo']);

        $this->get(route('shop.home'))
            ->assertOk()
            ->assertSeeInOrder([
                'data-shop-catalog-menu',
                'id="shop-mg-'.$scanners->id.'"', 'Shtrix-kod skanerlari', 'aria-hidden="true">4<',
                'id="shop-mg-'.$labels->id.'"', 'Etiketka va ribbonlar',
                'id="shop-mp-'.$scanners->id.'"', route('shop.category', 'scanners'),
                route('shop.category', $handheld), 'Qoʻl skanerlari', 'aria-hidden="true">3<',
                route('shop.category', $ring), 'Halqa skanerlar',
                // Menu brands open the brand page (S11c).
                'data-mega-brands', route('shop.brand', 'honeywell'), 'Honeywell', 'Zebra',
                'id="shop-mp-'.$labels->id.'"', 'Termoetiketkalar', 'MyLabel', 'data-mega-promo="custom_labels"', trans('shop.mega.promos.custom_labels.title'),
            ], false)
            ->assertDontSee('Boʻsh turi');
    }

    public function test_inactive_categories_and_products_that_are_not_active_are_left_out(): void
    {
        $scanners = Category::factory()->create(['name' => 'Shtrix-kod skanerlari', 'slug' => 'scanners', 'sort' => 10]);
        $handheld = Category::factory()->childOf($scanners)->create(['name' => 'Qoʻl skanerlari']);
        $hiddenChild = Category::factory()->childOf($scanners)->create(['name' => 'Yashirin boʻlim', 'is_active' => false]);
        $hiddenGroup = Category::factory()->create(['name' => 'Eski katalog', 'is_active' => false]);
        $underHiddenGroup = Category::factory()->childOf($hiddenGroup)->create(['name' => 'Eski turi']);
        $brand = Brand::factory()->create(['name' => 'Datalogic']);
        $draftBrand = Brand::factory()->create(['name' => 'Qoralama brend']);

        Product::factory()->create(['category_id' => $handheld->id, 'brand_id' => $brand->id]);
        Product::factory()->draft()->create(['category_id' => $handheld->id, 'brand_id' => $draftBrand->id]);
        Product::factory()->archived()->create(['category_id' => $handheld->id, 'brand_id' => $draftBrand->id]);
        Product::factory()->create(['category_id' => $handheld->id, 'brand_id' => $draftBrand->id])->delete();
        Product::factory()->create(['category_id' => $hiddenChild->id, 'brand_id' => $brand->id]);
        Product::factory()->create(['category_id' => $underHiddenGroup->id, 'brand_id' => $brand->id]);

        $menu = app(Storefront::class)->catalogMenu();

        $this->assertSame(['scanners'], array_column($menu, 'slug'));
        $this->assertSame(1, $menu[0]['count']);
        $this->assertSame([$handheld->id], array_column($menu[0]['children'], 'id'));
        $this->assertSame([['name' => 'Datalogic', 'slug' => $brand->slug, 'count' => 1]], $menu[0]['brands']);

        $this->get(route('shop.home'))
            ->assertOk()
            ->assertSee('Qoʻl skanerlari')
            ->assertDontSee(['Yashirin boʻlim', 'Eski katalog', 'Eski turi', 'Qoralama brend']);
    }

    public function test_a_group_without_active_products_is_shown_muted_with_the_shop_phone(): void
    {
        $software = Category::factory()->create(['name' => 'Dasturlar va servis', 'slug' => 'software-service']);
        Category::factory()->childOf($software)->create(['name' => 'Etiketka dasturi']);

        $this->get(route('shop.home'))
            ->assertOk()
            ->assertSeeInOrder(['class="mega-group is-empty"', 'Dasturlar va servis', trans('shop.mega.empty_short')], false)
            ->assertSeeInOrder(['id="shop-mp-'.$software->id.'"', trans('shop.mega.empty'), 'href="tel:+998712000000"'], false)
            ->assertDontSee('Etiketka dasturi');
    }

    public function test_a_group_lists_at_most_the_configured_number_of_brands_most_products_first(): void
    {
        config(['shop.menu_brand_limit' => 2]);
        $printers = Category::factory()->create(['slug' => 'label-printers']);
        $desktop = Category::factory()->childOf($printers)->create();

        foreach (['Argox' => 1, 'TSC' => 3, 'Zebra' => 3] as $name => $products) {
            Product::factory()->count($products)->create(['category_id' => $desktop->id, 'brand_id' => Brand::factory()->create(['name' => $name])->id]);
        }

        $this->assertSame(['TSC', 'Zebra'], array_column(app(Storefront::class)->catalogMenu()[0]['brands'], 'name'));
    }

    public function test_the_menu_is_built_in_three_queries_whatever_the_size_of_the_catalog(): void
    {
        $this->seedCatalog(groups: 1, childrenPerGroup: 1);
        $small = $this->countMenuQueries();

        $this->seedCatalog(groups: 9, childrenPerGroup: 4);
        $large = $this->countMenuQueries();

        $this->assertSame(3, $small);
        $this->assertSame($small, $large);
        $this->assertCount(10, app(Storefront::class)->catalogMenu());
    }

    public function test_the_home_page_query_count_does_not_grow_with_the_catalog(): void
    {
        // Settings (theme, company details) are cached forever after the first lookup: warm them first.
        $this->get(route('shop.home'))->assertOk();

        $this->seedCatalog(groups: 1, childrenPerGroup: 1);
        $small = $this->countPageQueries();

        $this->seedCatalog(groups: 9, childrenPerGroup: 4);
        $large = $this->countPageQueries();

        $this->assertSame($small, $large);
        // 10 before S6; the S6 home blocks add a fixed few: hero slides, badge tabs (one query for all tabs), posts of
        // every type (one query + their translations) and the visible information pages for the links.
        $this->assertLessThanOrEqual(16, $large);
    }

    public function test_the_menu_is_cached_and_a_category_or_brand_change_rebuilds_it(): void
    {
        $scanners = Category::factory()->create(['name' => 'Shtrix-kod skanerlari']);
        $brand = Brand::factory()->create(['name' => 'Zebra']);
        Product::factory()->create(['category_id' => Category::factory()->childOf($scanners)->create()->id, 'brand_id' => $brand->id]);

        $this->assertSame('Shtrix-kod skanerlari', app(Storefront::class)->catalogMenu()[0]['name']);
        $this->assertTrue(Cache::has(Storefront::catalogMenuCacheKey(app()->getLocale())));

        $this->forgetStorefront();
        DB::enableQueryLog();
        app(Storefront::class)->catalogMenu();
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();

        $scanners->update(['name' => 'Skanerlar']);
        $this->forgetStorefront();
        $this->assertSame('Skanerlar', app(Storefront::class)->catalogMenu()[0]['name']);

        $brand->update(['name' => 'Zebra Technologies']);
        $this->forgetStorefront();
        $this->assertSame('Zebra Technologies', app(Storefront::class)->catalogMenu()[0]['brands'][0]['name']);
    }

    /**
     * Adds groups with sub-categories, each holding two active products of their own brand.
     */
    private function seedCatalog(int $groups, int $childrenPerGroup): void
    {
        for ($group = 0; $group < $groups; $group++) {
            $parent = Category::factory()->create();

            for ($child = 0; $child < $childrenPerGroup; $child++) {
                $category = Category::factory()->childOf($parent)->create();
                Product::factory()->count(2)->create(['category_id' => $category->id, 'brand_id' => Brand::factory()->create()->id]);
            }
        }
    }

    private function countMenuQueries(): int
    {
        Storefront::forgetCatalogMenu();
        $this->forgetStorefront();

        DB::flushQueryLog();
        DB::enableQueryLog();
        app(Storefront::class)->catalogMenu();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    private function countPageQueries(): int
    {
        Storefront::forgetCatalogMenu();
        $this->forgetStorefront();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('shop.home'))->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /**
     * Storefront is request-scoped and memoises the menu; drop the instance as a new request would.
     */
    public function test_category_names_are_translated_everywhere_in_the_shop_and_fall_back_to_the_name(): void
    {
        $scanners = Category::factory()->create(['name' => 'Shtrix-kod skanerlari', 'slug' => 'scanners', 'name_translations' => ['uz' => 'Shtrix-kod skanerlari', 'ru' => 'Сканеры штрихкода', 'en' => 'Barcode scanners']]);
        $handheld = Category::factory()->childOf($scanners)->create(['name' => 'Qoʻl skanerlari', 'name_translations' => ['ru' => 'Ручные сканеры']]);
        Product::factory()->create(['category_id' => $handheld->id]);

        $this->get(ShopLocale::url('shop.home', [], 'ru'))
            ->assertOk()
            ->assertSee(['Сканеры штрихкода', 'Ручные сканеры'])
            ->assertDontSee(['Shtrix-kod skanerlari', 'Qoʻl skanerlari']);

        // Scoped services live for one request in production; the test client reuses the app, so reset them.
        $this->forgetStorefront();

        // No en translation for the sub-category: its name is the fallback.
        $this->get(ShopLocale::url('shop.category', [$handheld], 'en'))
            ->assertOk()
            ->assertSee(['Barcode scanners', 'Qoʻl skanerlari']);

        $this->forgetStorefront();
        $this->get(ShopLocale::url('shop.home', [], 'uz'))->assertOk()->assertSee('Shtrix-kod skanerlari')->assertDontSee('Сканеры штрихкода');

        $this->assertTrue(Cache::has(Storefront::catalogMenuCacheKey('ru')));
        $scanners->update(['name_translations' => ['ru' => 'Сканеры']]);
        $this->assertFalse(Cache::has(Storefront::catalogMenuCacheKey('ru')), 'A category save forgets every locale.');
    }

    public function test_a_crm_product_change_that_moves_the_counts_rebuilds_the_menu_but_a_1c_field_change_does_not(): void
    {
        $category = Category::factory()->create();
        $product = Product::factory()->create(['category_id' => $category->id]);
        $menu = fn (): int => app(Storefront::class)->catalogMenu()[0]['count'];

        $this->assertSame(1, $menu());

        $product->update(['base_price' => 999_000, 'name' => 'Yangi nom']);
        $this->forgetStorefront();
        $this->assertTrue(Cache::has(Storefront::catalogMenuCacheKey(app()->getLocale())), '1C-owned fields keep the cache.');

        $product->update(['status' => 'archived']);
        $this->forgetStorefront();
        $this->assertSame(0, $menu());

        $product->update(['status' => 'active']);
        $this->forgetStorefront();
        $this->assertSame(1, $menu());

        $product->delete();
        $this->forgetStorefront();
        $this->assertSame(0, $menu());
    }

    private function forgetStorefront(): void
    {
        $this->app->forgetScopedInstances();
    }
}
