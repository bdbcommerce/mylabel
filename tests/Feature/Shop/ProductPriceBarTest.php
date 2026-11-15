<?php

namespace Tests\Feature\Shop;

use App\Models\PriceType;
use App\Models\Product;
use App\Services\Shop\ShopLocale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * S2 sticky price bar (user, 2026-10-31): product pages only, phones only (hidden from 901px in shop.css): the Client
 * price as an estimate incl. VAT ("price on request" without one, "/ month" for monthly products) and (S4) an "Add to
 * quote" button using the buy box quantity, in a labelled region; it stacks under the Compare bar (syncBottomBars).
 */
class ProductPriceBarTest extends TestCase
{
    use RefreshDatabase;

    private string $hotFile;

    private PriceType $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hotFile = storage_path('framework/testing/shop-price-bar-vite.hot');
        File::ensureDirectoryExists(dirname($this->hotFile));
        File::put($this->hotFile, 'http://vite.test');
        Vite::useHotFile($this->hotFile);

        $this->client = PriceType::factory()->create(['code' => 'client', 'name' => 'Mijoz']);
    }

    protected function tearDown(): void
    {
        File::delete($this->hotFile);

        parent::tearDown();
    }

    public function test_the_bar_shows_the_estimate_price_and_an_add_to_quote_button(): void
    {
        $product = Product::factory()->create(['base_price' => 1_000_000]);
        $product->prices()->create(['price_type_id' => $this->client->id, 'price' => 1_350_000]);

        $bar = $this->bar($this->get(route('shop.product', $product))->assertOk());

        $this->assertStringContainsString('role="region" aria-label="Narx va taklif roʻyxati"', $bar);
        $this->assertStringContainsString("1\u{00A0}350\u{00A0}000 soʻm", $bar);
        $this->assertStringContainsString('taxminiy, QQS bilan', $bar);
        $this->assertStringContainsString('data-shop-add-to-quote="'.$product->id.'"', $bar);
        $this->assertStringContainsString('@click="$store.quote.add(quoteId, qty)"', $bar);
        $this->assertStringNotContainsString('href="tel:', $bar);
        $this->assertStringContainsString('Taklifga qoʻshish', $bar);
    }

    public function test_the_bar_says_price_on_request_without_a_price_and_per_month_for_monthly_products(): void
    {
        $noPrice = Product::factory()->create(['base_price' => 0]);
        $bar = $this->bar($this->get(route('shop.product', $noPrice))->assertOk());
        $this->assertStringContainsString(__('shop.price.on_request'), $bar);
        $this->assertStringNotContainsString('taxminiy, QQS bilan', $bar);

        $monthly = Product::factory()->service()->create(['unit' => 'month', 'base_price' => 450_000]);
        $monthly->prices()->create(['price_type_id' => $this->client->id, 'price' => 450_000]);
        $bar = $this->bar($this->get(route('shop.product', $monthly))->assertOk());
        $this->assertStringContainsString("450\u{00A0}000 soʻm / oy", $bar);
    }

    public function test_the_bar_is_translated(): void
    {
        $product = Product::factory()->create(['base_price' => 500_000]);
        $product->prices()->create(['price_type_id' => $this->client->id, 'price' => 500_000]);

        $ru = $this->bar($this->get(ShopLocale::url('shop.product', [$product], 'ru'))->assertOk());
        $this->assertStringContainsString('aria-label="Цена и список для КП"', $ru);
        $this->assertStringContainsString('ориентировочно, с НДС', $ru);
        $this->assertStringContainsString('В список для КП', $ru);

        $en = $this->bar($this->get(ShopLocale::url('shop.product', [$product], 'en'))->assertOk());
        $this->assertStringContainsString('estimate, incl. VAT', $en);
        $this->assertStringContainsString('Add to quote', $en);
    }

    public function test_only_product_pages_have_the_bar(): void
    {
        $product = Product::factory()->create();

        $this->get(route('shop.home'))->assertOk()->assertDontSee('data-shop-pdp-bar', false);
        $this->get(route('shop.category', $product->category))->assertOk()->assertDontSee('data-shop-pdp-bar', false);
        $this->get(route('shop.product', $product))->assertOk()->assertSee('data-shop-pdp-bar', false);
    }

    public function test_the_bar_is_phones_only_and_stacks_with_the_compare_bar(): void
    {
        $css = File::get(resource_path('css/shop.css'));
        $js = File::get(resource_path('js/shop.js'));

        $this->assertMatchesRegularExpression('/@media \(min-width: 901px\) \{ \.pdp-bar \{ display: none; \} \}/', $css);
        $this->assertStringContainsString('.cmp-bar { bottom: var(--shop-pdp-bar-h, 0px); }', $css);
        $this->assertStringContainsString('body { padding-bottom: var(--shop-bars-h, 0px); }', $css);
        $this->assertStringContainsString("root.style.setProperty('--shop-bars-h', `\${pdpHeight + quoteHeight + compareHeight}px`);", $js);
    }

    /**
     * The bar's markup.
     */
    private function bar(TestResponse $response): string
    {
        $html = $response->getContent();
        $start = strpos($html, '<div class="pdp-bar"');
        $this->assertNotFalse($start, 'The page has no price bar.');

        return substr($html, $start, strpos($html, '</button>', $start) - $start + 9);
    }
}
