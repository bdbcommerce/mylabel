<?php

namespace Tests\Feature\Shop;

use App\Enums\OrderStatus;
use App\Enums\PrintMethod;
use App\Enums\ReservationStatus;
use App\Livewire\Shop\Category as CategoryPage;
use App\Models\Brand;
use App\Models\Category;
use App\Models\LabelPrinterSpec;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductImage;
use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\StockReservation;
use App\Models\Warehouse;
use App\Services\Shop\ShopLocale;
use App\Services\Shop\Storefront;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Storefront Phase 2a category page (user, 2026-10-29): active products of a category and its sub-categories, the
 * Client price as an estimate, stock as a flag only, filters (brand, stock, price, spec attributes) and sort in the
 * URL, 24 per page with "Show more", empty states.
 */
class CategoryPageTest extends TestCase
{
    use RefreshDatabase;

    private string $hotFile;

    private PriceType $client;

    private PriceType $dealer;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hotFile = storage_path('framework/testing/category-page-vite.hot');
        File::ensureDirectoryExists(dirname($this->hotFile));
        File::put($this->hotFile, 'http://vite.test');
        Vite::useHotFile($this->hotFile);

        $this->client = PriceType::factory()->create(['code' => 'client', 'name' => 'Mijoz']);
        $this->dealer = PriceType::factory()->create(['code' => 'dealer', 'name' => 'Diler', 'is_default' => true]);
        $this->warehouse = Warehouse::factory()->create();
        Setting::create(['key' => 'stock.default_warehouse_id', 'value' => $this->warehouse->id]);
    }

    protected function tearDown(): void
    {
        File::delete($this->hotFile);

        parent::tearDown();
    }

    public function test_a_group_page_lists_only_active_products_of_its_active_sub_categories(): void
    {
        $group = Category::factory()->create(['name' => 'Etiketka printerlari', 'slug' => 'label-printers']);
        $desktop = Category::factory()->childOf($group)->create(['name' => 'Stol printerlari']);
        $industrial = Category::factory()->childOf($group)->create(['name' => 'Sanoat printerlari']);
        $hidden = Category::factory()->childOf($group)->create(['name' => 'Yashirin', 'is_active' => false]);
        $other = Category::factory()->create(['name' => 'Skanerlar']);

        $this->product($desktop, ['name' => 'Zebra ZD421t']);
        $this->product($industrial, ['name' => 'Zebra ZT411']);
        $this->product($desktop, ['name' => 'Qoralama printer'], fn ($factory) => $factory->draft());
        $this->product($desktop, ['name' => 'Arxiv printer'], fn ($factory) => $factory->archived());
        $this->product($desktop, ['name' => 'Oʻchirilgan printer'])->delete();
        $this->product($hidden, ['name' => 'Yashirin printer']);
        $this->product($other, ['name' => 'Honeywell 1470g']);

        $this->get(route('shop.category', $group))
            ->assertOk()
            ->assertSee(['Zebra ZD421t', 'Zebra ZT411', 'Stol printerlari', 'Sanoat printerlari'])
            ->assertDontSee(['Qoralama printer', 'Arxiv printer', 'Oʻchirilgan printer', 'Yashirin printer', 'Honeywell 1470g'])
            ->assertSee(trans_choice('shop.products_count', 2));

        $this->get(route('shop.category', $desktop))->assertOk()->assertSee('Zebra ZD421t')->assertDontSee('Zebra ZT411');
    }

    public function test_an_inactive_category_or_one_under_an_inactive_group_is_not_found(): void
    {
        $inactive = Category::factory()->create(['is_active' => false]);
        $child = Category::factory()->childOf($inactive)->create();

        $this->get(route('shop.category', $inactive))->assertNotFound();
        $this->get(route('shop.category', $child))->assertNotFound();
        $this->get('/catalog/no-such-category')->assertNotFound();
    }

    public function test_every_visitor_sees_the_client_price_as_an_estimate_incl_vat(): void
    {
        $category = Category::factory()->create();
        $priced = $this->product($category, ['name' => 'Narxli', 'base_price' => 1_000_000]);
        $priced->prices()->create(['price_type_id' => $this->client->id, 'price' => 1_234_000]);
        $priced->prices()->create(['price_type_id' => $this->dealer->id, 'price' => 987_000]);
        $baseOnly = $this->product($category, ['name' => 'Faqat bazaviy', 'base_price' => 456_000]);
        $baseOnly->prices()->create(['price_type_id' => $this->dealer->id, 'price' => 400_000]);
        $this->product($category, ['name' => 'Narxsiz', 'base_price' => 0]);

        $this->get(route('shop.category', $category))
            ->assertOk()
            ->assertSee("1\u{00A0}234\u{00A0}000 soʻm")
            ->assertSee("456\u{00A0}000 soʻm")
            ->assertDontSee("987\u{00A0}000")
            ->assertDontSee("400\u{00A0}000")
            ->assertSee(__('shop.price.estimate'))
            ->assertSee(__('shop.price.on_request'));
    }

    public function test_stock_is_a_flag_and_never_a_quantity(): void
    {
        $category = Category::factory()->create();
        $inStock = $this->product($category, ['name' => 'Bor mahsulot']);
        StockBalance::factory()->create(['product_id' => $inStock->id, 'warehouse_id' => $this->warehouse->id, 'on_hand' => 4321]);
        $reservedOut = $this->product($category, ['name' => 'Band qilingan']);
        StockBalance::factory()->create(['product_id' => $reservedOut->id, 'warehouse_id' => $this->warehouse->id, 'on_hand' => 3]);
        StockReservation::factory()->create(['product_id' => $reservedOut->id, 'warehouse_id' => $this->warehouse->id, 'qty' => 3, 'status' => ReservationStatus::Active]);
        $this->product($category, ['name' => 'Yoʻq mahsulot']);
        $this->product($category, ['name' => 'Oʻrnatish xizmati'], fn ($factory) => $factory->service());

        $response = $this->get(route('shop.category', $category))->assertOk();
        $html = $response->getContent();
        // Livewire snapshots and ids, the CSRF token and asset hashes are random strings that may contain the digits.
        $text = (string) preg_replace('/\s(wire:snapshot|wire:id|wire:effects|content|value|data-csrf|data-update-uri|href|src)="[^"]*"/', '', $html);
        $this->assertStringNotContainsString('4321', $text);
        $this->assertStringNotContainsString("4\u{00A0}321", $text);

        $this->assertSame('in', $this->stockOf($html, $inStock));
        $this->assertSame('order', $this->stockOf($html, $reservedOut));
        $response->assertSee([__('shop.stock.in'), __('shop.stock.order'), __('shop.stock.service')]);

        Livewire::withQueryParams(['stock' => 'in'])->test(CategoryPage::class, ['category' => $category])
            ->assertSee(['Bor mahsulot', 'Oʻrnatish xizmati'])->assertDontSee(['Band qilingan', 'Yoʻq mahsulot']);
        Livewire::withQueryParams(['stock' => 'order'])->test(CategoryPage::class, ['category' => $category])
            ->assertSee(['Band qilingan', 'Yoʻq mahsulot'])->assertDontSee(['Bor mahsulot', 'Oʻrnatish xizmati']);
    }

    public function test_filters_by_brand_price_and_spec_attributes_from_the_url(): void
    {
        $category = Category::factory()->create();
        $connection = ProductAttribute::factory()->create(['key' => 'connection']);
        $dpi = ProductAttribute::factory()->number('dpi')->create(['key' => 'dpi', 'spec_field' => 'printer.dpi', 'labels' => ['uz' => 'Ruxsat', 'ru' => 'Разрешение', 'en' => 'Resolution']]);
        $category->specAttributes()->attach($connection->id, ['is_filterable' => true, 'sort' => 1]);
        $category->specAttributes()->attach($dpi->id, ['is_filterable' => true, 'sort' => 2]);

        $zebra = Brand::factory()->create(['name' => 'Zebra', 'slug' => 'zebra']);
        $tsc = Brand::factory()->create(['name' => 'TSC', 'slug' => 'tsc']);

        $a = $this->product($category, ['name' => 'Alfa printer', 'brand_id' => $zebra->id, 'base_price' => 2_000_000]);
        $a->syncSpecValues(['connection' => 'wired']);
        LabelPrinterSpec::factory()->create(['product_id' => $a->id, 'dpi' => 203]);
        $b = $this->product($category, ['name' => 'Beta printer', 'brand_id' => $zebra->id, 'base_price' => 6_000_000]);
        $b->syncSpecValues(['connection' => 'wireless']);
        LabelPrinterSpec::factory()->create(['product_id' => $b->id, 'dpi' => 300]);
        $c = $this->product($category, ['name' => 'Gamma printer', 'brand_id' => $tsc->id, 'base_price' => 3_000_000]);
        $c->syncSpecValues(['connection' => 'wired']);
        LabelPrinterSpec::factory()->create(['product_id' => $c->id, 'dpi' => 300, 'print_method' => PrintMethod::DirectThermal]);

        $page = fn (array $query) => Livewire::withQueryParams($query)->test(CategoryPage::class, ['category' => $category]);

        $page(['brand' => 'zebra'])->assertSee(['Alfa printer', 'Beta printer'])->assertDontSee('Gamma printer');
        $page(['brand' => 'zebra,tsc'])->assertSee(['Alfa printer', 'Beta printer', 'Gamma printer']);
        $page(['price_from' => '2500000', 'price_to' => '4000000'])->assertSee('Gamma printer')->assertDontSee(['Alfa printer', 'Beta printer']);
        $page(['f' => ['connection' => 'wired']])->assertSee(['Alfa printer', 'Gamma printer'])->assertDontSee('Beta printer');
        $page(['f' => ['dpi' => '300']])->assertSee(['Beta printer', 'Gamma printer'])->assertDontSee('Alfa printer');
        $page(['f' => ['connection' => 'wired', 'dpi' => '300'], 'brand' => 'tsc'])->assertSee('Gamma printer')->assertDontSee(['Alfa printer', 'Beta printer']);

        // Facets are the category's own attributes, with option labels in the visitor's language and counts.
        $this->get(route('shop.category', $category))
            ->assertSee(['data-filter-group="connection"', 'data-filter-group="dpi"', 'data-filter-group="brand"'], false)
            ->assertSee(['Simli', 'Simsiz', '203 dpi', '300 dpi', 'Zebra', 'TSC']);
        $this->get(ShopLocale::url('shop.category', [$category], 'ru'))->assertSee(['Подключение', 'Проводной', 'Разрешение']);
    }

    public function test_ticking_a_filter_updates_the_shareable_url_state(): void
    {
        $category = Category::factory()->create();
        $zebra = Brand::factory()->create(['slug' => 'zebra']);
        $this->product($category, ['name' => 'Alfa', 'brand_id' => $zebra->id]);
        $this->product($category, ['name' => 'Beta']);

        Livewire::test(CategoryPage::class, ['category' => $category])
            ->call('toggle', 'brand', 'zebra')
            ->assertSet('brand', 'zebra')
            ->assertSee('Alfa')->assertDontSee('Beta')
            ->set('sort', 'price_desc')
            ->assertSet('sort', 'price_desc')
            ->call('toggle', 'brand', 'zebra')
            ->assertSet('brand', '')
            ->assertSee(['Alfa', 'Beta'])
            ->set('priceFrom', '1 000 abc')
            ->assertSet('priceFrom', '1000')
            ->call('clearFilters')
            ->assertSet('priceFrom', '');

        // The same state, opened from a shared link, shows the same list.
        $this->get(route('shop.category', $category).'?brand=zebra&sort=price_desc')->assertOk()->assertSee('Alfa')->assertDontSee('>Beta<', false);
    }

    public function test_sorts_by_price_newest_and_popularity(): void
    {
        $category = Category::factory()->create();
        $cheap = $this->product($category, ['name' => 'Arzon', 'base_price' => 100_000, 'created_at' => now()->subDays(3)]);
        $dear = $this->product($category, ['name' => 'Qimmat', 'base_price' => 900_000, 'created_at' => now()->subDays(1)]);
        $mid = $this->product($category, ['name' => 'Oʻrta', 'base_price' => 500_000, 'created_at' => now()->subDays(2)]);
        // The Client price wins over the base price for sorting too.
        $mid->prices()->create(['price_type_id' => $this->client->id, 'price' => 50_000]);

        $this->sorted($category, 'price_asc', ['Oʻrta', 'Arzon', 'Qimmat']);
        $this->sorted($category, 'price_desc', ['Qimmat', 'Arzon', 'Oʻrta']);
        $this->sorted($category, 'newest', ['Qimmat', 'Oʻrta', 'Arzon']);

        // Popular: order lines of orders that weren't cancelled, in the last 12 months.
        $this->orderLines($cheap, 3, OrderStatus::Accepted);
        $this->orderLines($mid, 1, OrderStatus::Delivered);
        $this->orderLines($dear, 5, OrderStatus::Cancelled);
        $this->orderLines($dear, 5, OrderStatus::Delivered, now()->subMonths(13));

        $this->sorted($category, 'popular', ['Arzon', 'Oʻrta', 'Qimmat']);
    }

    public function test_shows_24_products_then_more_and_the_page_is_in_the_url(): void
    {
        $category = Category::factory()->create();
        Product::factory()->count(30)->create(['category_id' => $category->id]);

        $response = $this->get(route('shop.category', $category))->assertOk()->assertSee('data-shop-show-more', false);
        $this->assertSame(24, substr_count($response->getContent(), 'data-product-card='));
        $response->assertSee(__('shop.category.show_more', ['count' => 6]));

        Livewire::test(CategoryPage::class, ['category' => $category])
            ->call('loadMore')
            ->assertSet('page', 2)
            ->assertDontSee('data-shop-show-more', false);

        $shared = $this->get(route('shop.category', $category).'?page=2')->assertOk();
        $this->assertSame(30, substr_count($shared->getContent(), 'data-product-card='));
    }

    public function test_bad_url_values_are_ignored(): void
    {
        $category = Category::factory()->create();
        $this->product($category, ['name' => 'Alfa']);

        $this->get(route('shop.category', $category).'?sort=bogus&stock=all&price_from=abc&page=999&f[unknown]=x&f[bad key]=y&brand=nope')
            ->assertOk()
            ->assertSee(__('shop.category.no_results_title'));

        Livewire::withQueryParams(['sort' => 'bogus', 'stock' => 'x', 'price_to' => 'abc', 'page' => '0'])
            ->test(CategoryPage::class, ['category' => $category])
            ->assertSet('sort', 'popular')->assertSet('stock', '')->assertSet('priceTo', '')->assertSet('page', 1)
            ->assertSee('Alfa');
    }

    public function test_empty_category_and_no_results_states(): void
    {
        $empty = Category::factory()->create();
        $this->get(route('shop.category', $empty))->assertOk()->assertSee(__('shop.category.empty_title'))->assertSee('data-shop-category-empty', false);

        $category = Category::factory()->create();
        $this->product($category, ['name' => 'Alfa', 'base_price' => 100_000]);
        Livewire::withQueryParams(['price_from' => '5000000'])->test(CategoryPage::class, ['category' => $category])
            ->assertSee(__('shop.category.no_results_title'))
            ->assertSee(__('shop.filters.clear'))
            ->call('clearFilters')
            ->assertSee('Alfa');
    }

    public function test_the_page_query_count_does_not_grow_with_the_products_shown(): void
    {
        $category = Category::factory()->create();
        $attribute = ProductAttribute::factory()->create(['key' => 'connection']);
        $category->specAttributes()->attach($attribute->id, ['is_filterable' => true, 'sort' => 1]);

        $few = $this->countQueries($category, 3, $attribute);
        $many = $this->countQueries($category, 24, $attribute);

        $this->assertSame($few, $many);
    }

    public function test_filtered_states_are_not_indexed_and_point_at_the_plain_page(): void
    {
        $category = Category::factory()->create(['seo_title' => 'Etiketka printerlari — Toshkentda sotib olish', 'seo_description' => 'Printerlar tavsifi']);
        $this->product($category, []);

        $this->get(route('shop.category', $category))
            ->assertSee('<title>Etiketka printerlari — Toshkentda sotib olish — MyLabel</title>', false)
            ->assertSee('<meta name="description" content="Printerlar tavsifi">', false)
            ->assertSee('<link rel="canonical" href="'.route('shop.category', $category).'">', false)
            ->assertSee('<meta name="robots" content="index, follow">', false);

        $this->get(route('shop.category', $category).'?sort=price_asc')
            ->assertSee('<meta name="robots" content="noindex, follow">', false)
            ->assertSee('<link rel="canonical" href="'.route('shop.category', $category).'">', false);
    }

    public function test_the_uz_only_category_seo_fields_are_not_used_on_ru_and_en_pages(): void
    {
        $category = Category::factory()->create([
            'name' => 'Chek printerlari', 'name_translations' => ['ru' => 'Чековые принтеры', 'en' => 'Receipt printers'],
            'seo_title' => 'Chek printerlari — Toshkentda sotib olish', 'seo_description' => 'Uzbekcha tavsif', 'seo_keywords' => 'chek, printer',
        ]);
        $this->product($category, []);

        $this->get(ShopLocale::url('shop.category', [$category], 'uz'))
            ->assertSee('<title>Chek printerlari — Toshkentda sotib olish — MyLabel</title>', false)
            ->assertSee('<meta name="keywords" content="chek, printer">', false);

        foreach (['ru' => 'Чековые принтеры', 'en' => 'Receipt printers'] as $locale => $name) {
            app()->forgetScopedInstances();
            $this->get(ShopLocale::url('shop.category', [$category], $locale))
                ->assertOk()
                ->assertSee('<title>'.$name.' — MyLabel</title>', false)
                ->assertSee('<meta name="description" content="'.e(trans('shop.category.meta_description', ['name' => $name], $locale)).'">', false)
                ->assertDontSee(['Toshkentda sotib olish', 'Uzbekcha tavsif'])
                ->assertDontSee('name="keywords"', false);
        }
    }

    public function test_a_spec_filter_with_a_single_option_in_the_category_is_hidden_unless_selected(): void
    {
        $category = Category::factory()->create();
        $single = ProductAttribute::factory()->create(['key' => 'single_option']);
        $double = ProductAttribute::factory()->create(['key' => 'two_options']);
        $category->specAttributes()->attach($single->id, ['is_filterable' => true, 'sort' => 1]);
        $category->specAttributes()->attach($double->id, ['is_filterable' => true, 'sort' => 2]);
        $this->product($category, [])->syncSpecValues(['single_option' => 'wired', 'two_options' => 'wired']);
        $this->product($category, [])->syncSpecValues(['single_option' => 'wired', 'two_options' => 'wireless']);

        $this->get(route('shop.category', $category))
            ->assertSee('data-filter-group="two_options"', false)
            ->assertDontSee('data-filter-group="single_option"', false);

        Livewire::withQueryParams(['f' => ['single_option' => 'wired']])->test(CategoryPage::class, ['category' => $category])
            ->assertSeeHtml('data-filter-group="single_option"');
    }

    public function test_a_monthly_product_shows_its_price_per_month(): void
    {
        $category = Category::factory()->create();
        $this->product($category, ['name' => 'Bulutli server (VPS)', 'unit' => 'month', 'base_price' => 290_000], fn ($factory) => $factory->service());
        $this->product($category, ['name' => 'Oddiy mahsulot', 'unit' => 'pcs', 'base_price' => 100_000]);

        $html = $this->get(route('shop.category', $category))->assertOk()->getContent();

        // Livewire may put its block markers (HTML comments) between the amount and the suffix.
        $this->assertMatchesRegularExpression('#290\x{00A0}000 soʻm</span>(<!--.*?-->)*<span class="price-per"> / oy</span>#u', $html);
        $this->assertSame(1, substr_count($html, 'class="price-per"'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function product(Category $category, array $attributes, ?callable $state = null): Product
    {
        $factory = Product::factory();
        $factory = $state ? $state($factory) : $factory;

        return $factory->create(['category_id' => $category->id, ...$attributes]);
    }

    private function stockOf(string $html, Product $product): ?string
    {
        $start = strpos($html, 'data-product-card="'.$product->id.'"');
        $end = strpos($html, '</article>', $start);

        return preg_match('/data-stock="(\w+)"/', substr($html, $start, $end - $start), $match) === 1 ? $match[1] : null;
    }

    /**
     * @param  list<string>  $names
     */
    private function sorted(Category $category, string $sort, array $names): void
    {
        $html = Livewire::withQueryParams(['sort' => $sort])->test(CategoryPage::class, ['category' => $category])->html();
        $positions = array_map(fn (string $name): int|false => strpos($html, '>'.$name.'</a></h3>'), $names);

        $this->assertNotContains(false, $positions, "{$sort}: a product is missing.");
        $sortedPositions = $positions;
        sort($sortedPositions);
        $this->assertSame($sortedPositions, $positions, "{$sort}: wrong order.");
    }

    private function orderLines(Product $product, int $count, OrderStatus $status, $createdAt = null): void
    {
        foreach (range(1, $count) as $i) {
            $order = Order::factory()->create(['status' => $status, 'created_at' => $createdAt ?? now()->subDays(10)]);
            OrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $product->id]);
        }
    }

    private function countQueries(Category $category, int $products, ProductAttribute $attribute): int
    {
        Product::query()->forceDelete();
        foreach (range(1, $products) as $i) {
            $product = $this->product($category, [], fn ($factory) => $factory->has(ProductImage::factory()->main(), 'images'));
            $product->syncSpecValues([$attribute->key => 'wired']);
            $product->prices()->create(['price_type_id' => $this->client->id, 'price' => 100_000 * $i]);
        }

        // Warm the settings cache, then rebuild the Katalog menu in both runs, so they differ only in the products.
        $this->get(route('shop.category', $category))->assertOk();
        app()->forgetScopedInstances();
        Storefront::forgetCatalogMenu();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('shop.category', $category))->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
