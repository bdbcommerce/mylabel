<?php

namespace Tests\Feature\Shop;

use App\Enums\LabelMaterial;
use App\Models\Category;
use App\Models\LabelSpec;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\Warehouse;
use App\Services\Shop\ShopLocale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Tests\TestCase;

/**
 * S2 "Other sizes" on label product pages (user, 2026-10-31): visible label rolls with the same material and core,
 * any size / columns / brand, the current product left out, nearest size first, up to 12 chips (size · N across,
 * price, In stock / On order, never a quantity); hidden when there are none; a fixed number of queries.
 */
class OtherLabelSizesTest extends TestCase
{
    use RefreshDatabase;

    private string $hotFile;

    private PriceType $client;

    private Warehouse $warehouse;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hotFile = storage_path('framework/testing/shop-other-sizes-vite.hot');
        File::ensureDirectoryExists(dirname($this->hotFile));
        File::put($this->hotFile, 'http://vite.test');
        Vite::useHotFile($this->hotFile);

        $this->client = PriceType::factory()->create(['code' => 'client', 'name' => 'Mijoz']);
        $this->warehouse = Warehouse::factory()->create();
        Setting::create(['key' => 'stock.default_warehouse_id', 'value' => $this->warehouse->id]);
        $this->category = Category::factory()->create();
    }

    protected function tearDown(): void
    {
        File::delete($this->hotFile);

        parent::tearDown();
    }

    public function test_same_material_and_core_nearest_size_first_with_price_and_stock_flag(): void
    {
        $current = $this->label(58, 40);
        $wide = $this->label(100, 150, columns: 2, name: 'Roll 100x150 two across');
        $near = $this->label(57, 40, name: 'Roll 57x40', price: 120_000, onHand: 4321);
        $close = $this->label(60, 40, name: 'Roll 60x40');
        $lower = $this->label(58, 30, name: 'Roll 58x30');
        $this->label(58, 40, material: LabelMaterial::Polypropylene, name: 'Other material');
        $this->label(58, 40, core: 25, name: 'Other core');
        $this->label(58, 41, name: 'Draft roll', status: 'draft');
        $hidden = $this->label(58, 42, name: 'Hidden category roll');
        $hidden->update(['category_id' => Category::factory()->create(['is_active' => false])->id]);

        $response = $this->get(route('shop.product', $current))
            ->assertOk()
            ->assertSee('data-shop-other-sizes', false)
            ->assertSee(__('shop.product.other_sizes'))
            ->assertSeeInOrder([
                'data-other-size="'.$near->id.'"', '57 × 40 mm · 1 ustun', "120\u{00A0}000 soʻm", __('shop.stock.in'),
                'data-other-size="'.$close->id.'"', '60 × 40 mm · 1 ustun', __('shop.stock.order'),
                'data-other-size="'.$lower->id.'"', '58 × 30 mm',
                'data-other-size="'.$wide->id.'"', '100 × 150 mm · 2 ustun',
            ], false)
            ->assertDontSee(['Other material', 'Other core', 'Draft roll', 'Hidden category roll', '4321', "4\u{00A0}321"])
            ->assertDontSee('data-other-size="'.$current->id.'"', false);

        $this->assertSame(4, substr_count($response->getContent(), 'data-other-size='));
    }

    public function test_at_most_twelve_chips_and_a_fixed_number_of_queries(): void
    {
        $current = $this->label(58, 40);
        foreach (range(1, 3) as $step) {
            $this->label(58 + $step, 40);
        }

        // Each count follows a warm-up request (settings, menu and in-process price caches), so both see the same state.
        $this->get(route('shop.product', $current))->assertOk();
        $few = $this->countQueries(fn () => $this->get(route('shop.product', $current))->assertOk());

        foreach (range(4, 16) as $step) {
            $this->label(58 + $step, 40);
        }

        $this->get(route('shop.product', $current))->assertOk();
        $html = '';
        $many = $this->countQueries(function () use ($current, &$html): void {
            $html = $this->get(route('shop.product', $current))->assertOk()->getContent();
        });

        $this->assertSame(12, substr_count($html, 'data-other-size='));
        $this->assertSame($few, $many);
    }

    public function test_the_block_is_hidden_when_empty_and_on_other_products(): void
    {
        $alone = $this->label(58, 40);
        $this->label(58, 40, material: LabelMaterial::Polypropylene);

        $this->get(route('shop.product', $alone))->assertOk()->assertDontSee('data-shop-other-sizes', false);

        $printer = Product::factory()->equipment()->create();
        $this->get(route('shop.product', $printer))->assertOk()->assertDontSee('data-shop-other-sizes', false);
    }

    public function test_the_chips_are_translated(): void
    {
        $current = $this->label(58, 40);
        $this->label(43, 25, columns: 2);

        $this->get(ShopLocale::url('shop.product', [$current], 'ru'))->assertOk()
            ->assertSee(['Другие размеры', '43 × 25 мм · 2 в ряд']);
        $this->get(ShopLocale::url('shop.product', [$current], 'en'))->assertOk()
            ->assertSee(['Other sizes', '43 × 25 mm · 2 across']);
    }

    /**
     * A visible label roll in the shared category with its spec (default: direct thermal, 40 mm core) and a Client price.
     */
    private function label(
        float $width, float $height, int $columns = 1, LabelMaterial $material = LabelMaterial::Thermal, float $core = 40,
        ?string $name = null, int $price = 100_000, float $onHand = 0, string $status = 'active',
    ): Product {
        $product = Product::factory()->consumable()->create([
            'name' => $name ?? "Termoetiketka {$width}x{$height} x{$columns}",
            'status' => $status,
            'category_id' => $this->category->id,
        ]);
        $product->prices()->create(['price_type_id' => $this->client->id, 'price' => $price]);
        LabelSpec::factory()->create([
            'product_id' => $product->id, 'width_mm' => $width, 'height_mm' => $height, 'columns' => $columns,
            'material' => $material, 'core_mm' => $core,
        ]);

        if ($onHand > 0) {
            StockBalance::factory()->create(['product_id' => $product->id, 'warehouse_id' => $this->warehouse->id, 'on_hand' => $onHand]);
        }

        return $product;
    }

    private function countQueries(callable $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
