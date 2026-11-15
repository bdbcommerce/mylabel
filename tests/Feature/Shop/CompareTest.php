<?php

namespace Tests\Feature\Shop;

use App\Livewire\Shop\Compare;
use App\Models\Brand;
use App\Models\Category;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Compare (Storefront Phase 2b; mockup screen 6): up to 4 visible products of one category from ?ids=, side by side
 * with the estimate price incl. VAT, the stock flag, brand and specs; rows that differ marked; remove / clear sync the
 * browser's list; noindex. Compare ticks on cards and the product page.
 */
class CompareTest extends TestCase
{
    use RefreshDatabase;

    private string $hotFile;

    private Category $scanners;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hotFile = storage_path('framework/testing/shop-compare-vite.hot');
        File::ensureDirectoryExists(dirname($this->hotFile));
        File::put($this->hotFile, 'http://vite.test');
        Vite::useHotFile($this->hotFile);

        PriceType::factory()->create(['code' => 'client', 'name' => 'Mijoz']);
        $this->warehouse = Warehouse::factory()->create();
        Setting::create(['key' => 'stock.default_warehouse_id', 'value' => $this->warehouse->id]);

        $this->scanners = Category::factory()->create(['name' => 'Skanerlar', 'slug' => 'scanners']);
        $attribute = ProductAttribute::factory()->create(['key' => 'connection']);
        $this->scanners->specAttributes()->attach($attribute->id, ['is_filterable' => true, 'sort' => 1]);
    }

    protected function tearDown(): void
    {
        File::delete($this->hotFile);

        parent::tearDown();
    }

    private function scanner(string $name, string $connection, int $price, string $brand = 'Honeywell'): Product
    {
        $product = Product::factory()->equipment()->create([
            'name' => $name, 'category_id' => $this->scanners->id, 'base_price' => $price,
            'brand_id' => Brand::query()->firstOrCreate(['name' => $brand], ['slug' => strtolower($brand)])->id,
            'warranty_months' => 12, 'country_of_origin' => null, 'pack_qty' => 1,
        ]);
        $product->syncSpecValues(['connection' => $connection]);

        return $product;
    }

    public function test_the_compare_page_shows_products_side_by_side_with_price_stock_and_differences(): void
    {
        $a = $this->scanner('Voyager 1470g', 'wired', 1_200_000);
        $b = $this->scanner('Voyager 1472g', 'wireless', 2_400_000);
        StockBalance::factory()->create(['product_id' => $a->id, 'warehouse_id' => $this->warehouse->id, 'on_hand' => 7]);

        $html = $this->get(route('shop.compare', ['ids' => "{$a->id},{$b->id}"]))
            ->assertOk()
            ->assertSee('<meta name="robots" content="noindex, follow">', false)
            ->assertSeeInOrder(['Voyager 1470g', 'Voyager 1472g'])
            ->assertSee(__('shop.compare_page.price'))
            ->assertSee(__('shop.price.estimate'))
            ->assertSee("1\u{00A0}200\u{00A0}000 soʻm")
            ->assertSee([__('shop.stock.in'), __('shop.stock.order')])
            ->assertSee(__('shop.compare_page.only_diff'))
            ->assertDontSee('hreflang="x-default"', false)
            ->getContent();

        // Price, stock and connection differ; brand and warranty are the same.
        $this->assertMatchesRegularExpression('/<tr class="diff"\s+data-row="price"/', $html);
        $this->assertMatchesRegularExpression('/<tr class="diff"\s+data-row="connection"/', $html);
        $this->assertMatchesRegularExpression('/<tr class=""\s+data-same\s+data-row="brand"/', $html);
        $this->assertMatchesRegularExpression('/<tr class=""\s+data-same\s+data-row="warranty"/', $html);
        $this->assertStringNotContainsString("\u{00A0}7\u{00A0}", $html);
    }

    public function test_at_most_four_products_of_the_first_products_category_and_only_visible_ones(): void
    {
        $products = collect(range(1, 5))->map(fn (int $i): Product => $this->scanner("Skaner {$i}", 'wired', 1_000_000 + $i));
        $other = Product::factory()->create(['name' => 'Begona etiketka']);
        $draft = $this->scanner('Qoralama skaner', 'wired', 1);
        $draft->update(['status' => 'draft']);

        $ids = [$products[0]->id, $other->id, $draft->id, ...$products->slice(1)->pluck('id')->all()];

        $this->get(route('shop.compare', ['ids' => implode(',', $ids)]))->assertOk()
            ->assertSee(['Skaner 1', 'Skaner 2'])
            ->assertDontSee(['Skaner 3', 'Skaner 4', 'Skaner 5', 'Qoralama skaner'])
            // Only the first 4 ids are read; a hidden product is dropped, the other-category product is named as left out.
            ->assertSee('data-shop-compare-dropped', false)
            ->assertSee('Begona etiketka');

        $this->assertSame([3, 1, 2, 9], Compare::parseIds('3,abc,1,1,-2,0,2,9,10'));
        $this->assertCount(Compare::MAX, Compare::parseIds('1,2,3,4,5,6'));
    }

    public function test_an_empty_list_shows_the_empty_state(): void
    {
        $this->get(route('shop.compare'))->assertOk()->assertSee('data-shop-compare-empty', false);
        $this->get(route('shop.compare', ['ids' => 'x,y']))->assertOk()->assertSee('data-shop-compare-empty', false);
    }

    public function test_removing_and_clearing_update_the_url_and_the_browser_list(): void
    {
        $a = $this->scanner('Voyager 1470g', 'wired', 1_200_000);
        $b = $this->scanner('Voyager 1472g', 'wireless', 2_400_000);

        Livewire::withQueryParams(['ids' => "{$a->id},{$b->id}"])
            ->test(Compare::class)
            ->assertSet('ids', "{$a->id},{$b->id}")
            ->call('remove', $a->id)
            ->assertSet('ids', (string) $b->id)
            ->assertDispatched('shop-compare-replace', items: [Compare::browserItem($b->fresh('category'))])
            ->assertDontSee('Voyager 1470g')
            ->call('clear')
            ->assertSet('ids', '')
            ->assertDispatched('shop-compare-replace', items: [])
            ->assertSee(__('shop.compare_page.empty_title'));
    }

    public function test_cards_and_the_product_page_have_a_compare_tick_with_the_category(): void
    {
        $a = $this->scanner('Voyager 1470g', 'wired', 1_200_000);

        $this->get(route('shop.category', $this->scanners))->assertOk()
            ->assertSee('shopCompareTick(', false)
            ->assertSee(['categoryName', 'Skanerlar', "data-compare-id=\"{$a->id}\""], false);
        $this->get(route('shop.product', $a))->assertOk()->assertSee('data-compare-id="'.$a->id.'"', false);

        // The layout carries the compare URL for the browser's list, the bar and the dialog.
        $this->get(route('shop.home'))->assertOk()
            ->assertSee('data-compare-url="'.route('shop.compare').'"', false)
            ->assertSee('data-compare-max="4"', false)
            ->assertSee('data-shop-compare-bar', false);
    }
}
