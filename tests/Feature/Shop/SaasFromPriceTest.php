<?php

namespace Tests\Feature\Shop;

use App\Livewire\Shop\Category as CategoryPage;
use App\Livewire\Shop\Product as ProductPage;
use App\Models\Category;
use App\Models\Company;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Warehouse;
use App\Services\Pricing\PriceResolver;
use App\Services\Pricing\SaasCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S3 (user, 2026-10-31): a calculable SaaS product shows its "from" price (default configuration, 1 month) wherever
 * the shop uses a price: cards, product page, Compare, search, the category price filter and sort, JSON-LD. SaaS
 * products without rates and physical servers keep the Client price; CRM documents keep the 1C / price-type price.
 */
class SaasFromPriceTest extends TestCase
{
    use RefreshDatabase;

    private string $hotFile;

    private PriceType $client;

    private Category $cloud;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hotFile = storage_path('framework/testing/saas-from-price-vite.hot');
        File::ensureDirectoryExists(dirname($this->hotFile));
        File::put($this->hotFile, 'http://vite.test');
        Vite::useHotFile($this->hotFile);

        $this->client = PriceType::factory()->create(['code' => 'client', 'name' => 'Mijoz']);
        Setting::create(['key' => 'stock.default_warehouse_id', 'value' => Warehouse::factory()->create()->id]);
        $this->cloud = Category::factory()->create(['name' => 'Bulutli serverlar', 'icon' => SaasCalculator::CATEGORY_ICON]);
    }

    protected function tearDown(): void
    {
        File::delete($this->hotFile);

        parent::tearDown();
    }

    public function test_cards_filter_and_sort_use_the_from_price_for_calculable_products_only(): void
    {
        $vps = $this->saas('Kalkulyatorli VPS', 290_000, 300_000);
        $this->plain('Oddiy hosting', 250_000);
        $this->plain('Arzon hosting', 200_000);

        $html = Livewire::test(CategoryPage::class, ['category' => $this->cloud])->html();
        $this->assertStringContainsString("190\u{00A0}000", $html);
        $this->assertStringNotContainsString("300\u{00A0}000", $html);
        $this->assertStringNotContainsString("290\u{00A0}000", $html);
        $this->assertStringContainsString("250\u{00A0}000", $html);

        $sorted = Livewire::withQueryParams(['sort' => 'price_asc'])->test(CategoryPage::class, ['category' => $this->cloud])->html();
        $positions = array_map(fn (string $name): int|false => strpos($sorted, '>'.$name.'</a></h3>'), ['Kalkulyatorli VPS', 'Arzon hosting', 'Oddiy hosting']);
        $this->assertNotContains(false, $positions);
        $ordered = $positions;
        sort($ordered);
        $this->assertSame($ordered, $positions, 'Price sort must use the from price.');

        Livewire::withQueryParams(['price_to' => '195000'])->test(CategoryPage::class, ['category' => $this->cloud])
            ->assertSee('Kalkulyatorli VPS')->assertDontSee(['Arzon hosting', 'Oddiy hosting']);
        Livewire::withQueryParams(['price_from' => '280000'])->test(CategoryPage::class, ['category' => $this->cloud])
            ->assertDontSee(['Kalkulyatorli VPS', 'Arzon hosting', 'Oddiy hosting']);

        $this->assertSame(190_000, $vps->saas_from_price);
    }

    public function test_the_product_page_and_json_ld_carry_the_from_price_per_month(): void
    {
        $vps = $this->saas('Kalkulyatorli VPS', 290_000, 300_000);

        $html = $this->get(route('shop.product', $vps))->assertOk()->assertSee("190\u{00A0}000 soʻm")->assertDontSee("300\u{00A0}000")->getContent();

        preg_match('#<script type="application/ld\+json">(.+?)</script>#s', $html, $match);
        $offer = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR)['offers'];
        $this->assertSame(190_000, $offer['price']);
        $this->assertSame(190_000, $offer['priceSpecification']['price']);
        $this->assertSame('MON', $offer['priceSpecification']['referenceQuantity']['unitCode']);

        Livewire::test(ProductPage::class, ['product' => $vps])
            ->assertViewHas('saas', fn (?array $payload): bool => $payload !== null && $payload['quote']['monthly_price'] === 190_000);
    }

    public function test_compare_and_search_show_the_from_price(): void
    {
        $vps = $this->saas('Kalkulyatorli VPS', 290_000, 300_000);
        $other = $this->plain('Oddiy hosting', 250_000);

        $this->get(route('shop.compare', ['ids' => "{$vps->id},{$other->id}"]))->assertOk()
            ->assertSee("190\u{00A0}000")->assertDontSee("300\u{00A0}000");
        $this->get(route('shop.search', ['q' => 'Kalkulyatorli']))->assertOk()
            ->assertSee("190\u{00A0}000")->assertDontSee("300\u{00A0}000");
    }

    public function test_saas_without_rates_and_servers_with_rates_keep_the_client_price(): void
    {
        $plain = $this->plain('Oddiy hosting', 250_000, 260_000);
        $servers = Category::factory()->create(['icon' => 'server']);
        $server = Product::factory()->equipment()->saas()->create(['name' => 'Rack server', 'category_id' => $servers->id, 'base_price' => 9_000_000]);
        $server->prices()->create(['price_type_id' => $this->client->id, 'price' => 9_500_000]);

        $this->get(route('shop.product', $plain))->assertOk()->assertSee("260\u{00A0}000 soʻm");
        $this->get(route('shop.product', $server))->assertOk()->assertSee("9\u{00A0}500\u{00A0}000 soʻm")->assertDontSee("190\u{00A0}000");
        Livewire::test(ProductPage::class, ['product' => $server])->assertViewHas('saas', null);
        Livewire::withQueryParams(['price_to' => '200000'])->test(CategoryPage::class, ['category' => $servers])->assertDontSee('Rack server');
    }

    public function test_crm_prices_ignore_the_calculator(): void
    {
        $vps = $this->saas('Kalkulyatorli VPS', 290_000, 300_000);
        $company = Company::factory()->create(['price_type_id' => $this->client->id]);

        $this->assertSame(300_000.0, app(PriceResolver::class)->resolve($company, $vps, 1)->unitPrice);
    }

    private function saas(string $name, int $basePrice, ?int $clientPrice = null): Product
    {
        $product = Product::factory()->saas()->create(['name' => $name, 'category_id' => $this->cloud->id, 'base_price' => $basePrice]);

        if ($clientPrice !== null) {
            $product->prices()->create(['price_type_id' => $this->client->id, 'price' => $clientPrice]);
        }

        return $product;
    }

    private function plain(string $name, int $basePrice, ?int $clientPrice = null): Product
    {
        $product = Product::factory()->service()->create(['name' => $name, 'unit' => 'month', 'category_id' => $this->cloud->id, 'base_price' => $basePrice]);

        if ($clientPrice !== null) {
            $product->prices()->create(['price_type_id' => $this->client->id, 'price' => $clientPrice]);
        }

        return $product;
    }
}
