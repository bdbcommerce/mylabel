<?php

namespace Tests\Feature\Shop;

use App\Livewire\Shop\Brand as BrandPage;
use App\Models\Brand;
use App\Models\Category;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\Warehouse;
use App\Services\Shop\ShopLocale;
use App\Services\Shop\Storefront;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Shop brand page (S11c, user 2026-11-14): /brand/{slug} per language lists every product of the brand the shop
 * shows, with category chips, the category page's stock/price filters, sort and "Show more"; the plain page is
 * indexable with hreflang + canonical, other states noindex; brands link to it from the menu, cards and product page.
 */
class BrandPageTest extends TestCase
{
    use RefreshDatabase;

    private string $hotFile;

    private PriceType $client;

    private Warehouse $warehouse;

    private Brand $zebra;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hotFile = storage_path('framework/testing/brand-page-vite.hot');
        File::ensureDirectoryExists(dirname($this->hotFile));
        File::put($this->hotFile, 'http://vite.test');
        Vite::useHotFile($this->hotFile);

        $this->client = PriceType::factory()->create(['code' => 'client', 'name' => 'Mijoz', 'is_default' => true]);
        $this->warehouse = Warehouse::factory()->create();
        Setting::create(['key' => 'stock.default_warehouse_id', 'value' => $this->warehouse->id]);
        $this->zebra = Brand::factory()->create(['name' => 'Zebra', 'slug' => 'zebra']);
    }

    protected function tearDown(): void
    {
        File::delete($this->hotFile);

        parent::tearDown();
    }

    public function test_the_page_exists_in_every_language_and_unknown_prefixes_are_not_found(): void
    {
        $this->product(Category::factory()->create(), ['name' => 'Zebra ZD421t']);

        $this->get('/brand/zebra')->assertOk()->assertSee('Zebra ZD421t')->assertSee('<html lang="uz"', false);
        $this->get('/ru/brand/zebra')->assertOk()->assertSee('Zebra ZD421t')->assertSee('<html lang="ru"', false);
        $this->get('/en/brand/zebra')->assertOk()->assertSee('Zebra ZD421t')->assertSee('<html lang="en"', false);
        $this->get('/uz/brand/zebra')->assertNotFound();

        $this->assertSame(url('/ru/brand/zebra'), ShopLocale::url('shop.brand', [$this->zebra], 'ru'));
    }

    public function test_an_unknown_brand_or_one_with_no_product_the_shop_shows_is_not_found(): void
    {
        $this->get('/brand/no-such-brand')->assertNotFound();

        $hiddenGroup = Category::factory()->create(['is_active' => false]);
        $this->product(Category::factory()->create(['is_active' => false]), []);
        $this->product(Category::factory()->childOf($hiddenGroup)->create(), []);
        $this->product(Category::factory()->create(), [], fn ($factory) => $factory->draft());
        $this->product(Category::factory()->create(), [], fn ($factory) => $factory->archived());
        $this->product(Category::factory()->create(), [])->delete();

        $this->get('/brand/zebra')->assertNotFound();

        Brand::factory()->create(['slug' => 'empty-brand']);
        $this->get('/brand/empty-brand')->assertNotFound();
    }

    public function test_it_lists_only_the_brands_visible_products_across_categories(): void
    {
        $printers = Category::factory()->create(['name' => 'Printerlar']);
        $scanners = Category::factory()->create(['name' => 'Skanerlar']);
        $hidden = Category::factory()->create(['name' => 'Yashirin', 'is_active' => false]);
        $honeywell = Brand::factory()->create(['name' => 'Honeywell']);

        $this->product($printers, ['name' => 'Zebra ZD421t']);
        $this->product($printers, ['name' => 'Zebra ZT411']);
        $this->product($scanners, ['name' => 'Zebra DS2208']);
        $this->product($printers, ['name' => 'Zebra qoralama'], fn ($factory) => $factory->draft());
        $this->product($hidden, ['name' => 'Zebra yashirin']);
        $this->product($scanners, ['name' => 'Honeywell 1470g', 'brand_id' => $honeywell->id]);
        // Active with no category: its product page exists, so the brand page lists it too.
        Product::factory()->create(['name' => 'Zebra kategoriyasiz', 'category_id' => null, 'brand_id' => $this->zebra->id]);

        $this->get(route('shop.brand', $this->zebra))
            ->assertOk()
            ->assertSee(['Zebra ZD421t', 'Zebra ZT411', 'Zebra DS2208', 'Zebra kategoriyasiz'])
            ->assertDontSee(['Zebra qoralama', 'Zebra yashirin', 'Honeywell 1470g'])
            ->assertSee(trans_choice('shop.products_count', 4))
            ->assertSee('<h1 id="shop-brand-title">Zebra</h1>', false)
            // The brand filter makes no sense here, so it is hidden.
            ->assertDontSee('data-filter-group="brand"', false);
    }

    public function test_category_chips_with_counts_narrow_the_list(): void
    {
        $printers = Category::factory()->create(['name' => 'Printerlar', 'slug' => 'printers']);
        $scanners = Category::factory()->create(['name' => 'Skanerlar', 'slug' => 'scanners']);
        $this->product($printers, ['name' => 'Zebra ZD421t']);
        $this->product($printers, ['name' => 'Zebra ZT411']);
        $this->product($scanners, ['name' => 'Zebra DS2208']);

        $html = $this->get(route('shop.brand', $this->zebra))->assertOk()->getContent();
        $this->assertStringContainsString('data-shop-brand-categories', $html);
        $this->assertMatchesRegularExpression('/data-brand-category="printers">\s*Printerlar <span class="chip-n">2<\/span>/', $html);
        $this->assertMatchesRegularExpression('/data-brand-category="scanners">\s*Skanerlar <span class="chip-n">1<\/span>/', $html);
        $this->assertStringContainsString('href="'.route('shop.brand', ['brand' => $this->zebra, 'category' => 'scanners']).'"', $html);
        // Most products first.
        $this->assertLessThan(strpos($html, 'data-brand-category="scanners"'), strpos($html, 'data-brand-category="printers"'));

        Livewire::test(BrandPage::class, ['brand' => $this->zebra])
            ->call('$set', 'category', 'scanners')
            ->assertSet('category', 'scanners')
            ->assertSee('Zebra DS2208')
            ->assertDontSee('Zebra ZT411');

        $this->get(route('shop.brand', ['brand' => $this->zebra, 'category' => 'scanners']))
            ->assertOk()->assertSee('Zebra DS2208')->assertDontSee('Zebra ZD421t');

        // A category the brand has nothing in is ignored.
        $this->get(route('shop.brand', ['brand' => $this->zebra, 'category' => 'other']))
            ->assertOk()->assertSee(['Zebra DS2208', 'Zebra ZD421t']);
    }

    public function test_one_category_shows_no_chip_row(): void
    {
        $this->product(Category::factory()->create(), ['name' => 'Zebra ZD421t']);

        $this->get(route('shop.brand', $this->zebra))->assertOk()->assertDontSee('data-shop-brand-categories', false);
    }

    public function test_stock_and_price_filters_and_sort_work_from_the_url(): void
    {
        $category = Category::factory()->create();
        $cheap = $this->product($category, ['name' => 'Arzon', 'base_price' => 100_000]);
        $this->product($category, ['name' => 'Oʻrtacha', 'base_price' => 500_000]);
        $this->product($category, ['name' => 'Qimmat', 'base_price' => 2_000_000]);
        StockBalance::factory()->create(['product_id' => $cheap->id, 'warehouse_id' => $this->warehouse->id, 'on_hand' => 5]);

        Livewire::withQueryParams(['stock' => 'in'])->test(BrandPage::class, ['brand' => $this->zebra])
            ->assertSee('Arzon')->assertDontSee('Qimmat');

        Livewire::withQueryParams(['price_from' => '400000', 'price_to' => '1000000'])->test(BrandPage::class, ['brand' => $this->zebra])
            ->assertSee('Oʻrtacha')->assertDontSee('Arzon')->assertDontSee('Qimmat');

        $html = Livewire::withQueryParams(['sort' => 'price_desc'])->test(BrandPage::class, ['brand' => $this->zebra])->html();
        $this->assertLessThan(strpos($html, '>Arzon</a></h3>'), strpos($html, '>Qimmat</a></h3>'));

        Livewire::withQueryParams(['price_from' => '9000000'])->test(BrandPage::class, ['brand' => $this->zebra])
            ->assertSee(__('shop.category.no_results_title'))
            ->call('clearFilters')
            ->assertSet('priceFrom', '')
            ->assertSee('Arzon');

        Livewire::withQueryParams(['sort' => 'bogus', 'stock' => 'x', 'price_to' => 'abc', 'category' => 'Bad Slug!', 'page' => '0'])
            ->test(BrandPage::class, ['brand' => $this->zebra])
            ->assertSet('sort', 'popular')->assertSet('stock', '')->assertSet('priceTo', '')->assertSet('category', '')->assertSet('page', 1);
    }

    public function test_shows_24_products_then_more(): void
    {
        Product::factory()->count(30)->create(['category_id' => Category::factory(), 'brand_id' => $this->zebra->id]);

        $response = $this->get(route('shop.brand', $this->zebra))->assertOk()->assertSee('data-shop-show-more', false);
        $this->assertSame(24, substr_count($response->getContent(), 'data-product-card='));
        $response->assertSee('href="'.route('shop.brand', $this->zebra).'?page=2"', false);

        Livewire::test(BrandPage::class, ['brand' => $this->zebra])
            ->call('loadMore')
            ->assertSet('page', 2)
            ->assertDontSee('data-shop-show-more', false);

        $this->assertSame(30, substr_count($this->get(route('shop.brand', $this->zebra).'?page=2')->getContent(), 'data-product-card='));
    }

    public function test_the_plain_page_is_indexable_with_hreflang_and_canonical_and_other_states_are_noindex(): void
    {
        $printers = Category::factory()->create(['slug' => 'printers']);
        $this->product($printers, []);
        $this->product(Category::factory()->create(), []);

        $html = $this->get('/ru/brand/zebra')->assertOk()->getContent();
        $this->assertStringContainsString('<title>Zebra — MyLabel</title>', $html);
        $this->assertStringContainsString('<meta name="robots" content="index, follow">', $html);
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/ru/brand/zebra').'">', $html);
        $this->assertStringContainsString('<meta name="description" content="'.e(trans('shop.brand.meta_description', ['name' => 'Zebra'], 'ru')).'">', $html);
        foreach (['uz' => '/brand/zebra', 'ru' => '/ru/brand/zebra', 'en' => '/en/brand/zebra'] as $locale => $path) {
            $this->assertStringContainsString('<link rel="alternate" hreflang="'.$locale.'" href="'.url($path).'">', $html);
        }
        $this->assertStringContainsString('<link rel="alternate" hreflang="x-default" href="'.url('/brand/zebra').'">', $html);

        foreach (['?category=printers', '?stock=in', '?price_from=1000', '?sort=newest', '?page=2'] as $query) {
            $state = $this->get('/ru/brand/zebra'.$query)->assertOk()->getContent();
            $this->assertStringContainsString('<meta name="robots" content="noindex, follow">', $state, $query);
            $this->assertStringContainsString('<link rel="canonical" href="'.url('/ru/brand/zebra').'">', $state, $query);
            $this->assertStringNotContainsString('hreflang="x-default"', $state, $query);
        }
    }

    public function test_cards_the_product_page_and_the_katalog_menu_link_to_the_brand_page(): void
    {
        $group = Category::factory()->create(['slug' => 'printers']);
        $desktop = Category::factory()->childOf($group)->create(['slug' => 'desktop-printers']);
        $product = $this->product($desktop, ['name' => 'Zebra ZD421t', 'slug' => 'zebra-zd421t']);
        Storefront::forgetCatalogMenu();

        $brandUrl = route('shop.brand', $this->zebra);

        $this->get(route('shop.category', $desktop))
            ->assertOk()
            ->assertSee('<a href="'.$brandUrl.'" data-card-brand>Zebra<span class="sr-only">: '.__('shop.brand.all_products').'</span></a>', false);

        $this->get(route('shop.product', $product))
            ->assertOk()
            ->assertSee('href="'.$brandUrl.'" data-product-brand', false);

        $menu = $this->get(route('shop.home'))->assertOk()->getContent();
        $this->assertStringContainsString('<li><a href="'.$brandUrl.'">', $menu);

        // ru pages link to the ru brand page.
        $this->get('/ru/product/zebra-zd421t')->assertOk()->assertSee('href="'.url('/ru/brand/zebra').'" data-product-brand', false);
    }

    /**
     * A product of the Zebra brand (unless overridden) in $category.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function product(Category $category, array $attributes, ?callable $state = null): Product
    {
        $factory = Product::factory();
        $factory = $state ? $state($factory) : $factory;

        return $factory->create(['category_id' => $category->id, 'brand_id' => $this->zebra->id, ...$attributes]);
    }
}
