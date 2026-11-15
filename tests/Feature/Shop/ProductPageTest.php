<?php

namespace Tests\Feature\Shop;

use App\Enums\PrintMethod;
use App\Models\Brand;
use App\Models\Category;
use App\Models\LabelPrinterSpec;
use App\Models\LabelSpec;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductImage;
use App\Models\RibbonSpec;
use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\Warehouse;
use App\Services\Shop\ShopLocale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Tests\TestCase;

/**
 * Storefront Phase 2a product page (user, 2026-10-29): only active products, the Client price as an estimate, stock
 * as a flag, specs in the visitor's language, compatibility blocks, photos and SEO (meta tags + schema.org Product
 * JSON-LD whose Offer claims no price).
 */
class ProductPageTest extends TestCase
{
    use RefreshDatabase;

    private string $hotFile;

    private PriceType $client;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hotFile = storage_path('framework/testing/product-page-vite.hot');
        File::ensureDirectoryExists(dirname($this->hotFile));
        File::put($this->hotFile, 'http://vite.test');
        Vite::useHotFile($this->hotFile);

        $this->client = PriceType::factory()->create(['code' => 'client', 'name' => 'Mijoz']);
        $this->warehouse = Warehouse::factory()->create();
        Setting::create(['key' => 'stock.default_warehouse_id', 'value' => $this->warehouse->id]);
    }

    protected function tearDown(): void
    {
        File::delete($this->hotFile);

        parent::tearDown();
    }

    public function test_an_active_product_shows_price_stock_specs_and_breadcrumbs(): void
    {
        $group = Category::factory()->create(['name' => 'Shtrix-kod skanerlari', 'name_translations' => ['ru' => 'Сканеры штрихкода']]);
        $category = Category::factory()->childOf($group)->create(['name' => 'Qoʻl skanerlari']);
        $attribute = ProductAttribute::factory()->create(['key' => 'connection']);
        $category->specAttributes()->attach($attribute->id, ['is_filterable' => true, 'sort' => 1]);
        $product = Product::factory()->equipment()->create([
            'name' => 'Honeywell Voyager 1470g', 'sku' => '1470G2D', 'category_id' => $category->id,
            'brand_id' => Brand::factory()->create(['name' => 'Honeywell'])->id, 'base_price' => 1_000_000,
            'description' => 'Ishonchli 2D qoʻl skaneri.',
        ]);
        $product->prices()->create(['price_type_id' => $this->client->id, 'price' => 1_350_000]);
        $product->syncSpecValues(['connection' => 'wired']);
        StockBalance::factory()->create(['product_id' => $product->id, 'warehouse_id' => $this->warehouse->id, 'on_hand' => 4321]);

        $this->get(route('shop.product', $product))
            ->assertOk()
            ->assertSee(['Honeywell Voyager 1470g', 'Artikul: 1470G2D', 'Ishonchli 2D qoʻl skaneri.'])
            ->assertSee("1\u{00A0}350\u{00A0}000 soʻm")
            ->assertSee(__('shop.price.estimate'))
            ->assertSee(__('shop.stock.in'))
            ->assertDontSee(['4321', "4\u{00A0}321"])
            ->assertSee(['Ulanish', 'Simli'])
            ->assertSeeInOrder([route('shop.home'), route('shop.category', $group), 'Shtrix-kod skanerlari', route('shop.category', $category), 'Qoʻl skanerlari'])
            ->assertSee('data-shop-add-to-quote="'.$product->id.'"', false)
            ->assertSee('data-shop-buy-qty', false)
            ->assertDontSee('data-shop-placeholder="add-to-quote"', false);

        $this->get(ShopLocale::url('shop.product', [$product], 'ru'))
            ->assertOk()
            ->assertSee(['Подключение', 'Проводной', 'Сканеры штрихкода', 'В наличии', "1\u{00A0}350\u{00A0}000 сум"]);
    }

    public function test_draft_archived_deleted_unknown_and_hidden_category_products_are_not_found(): void
    {
        $draft = Product::factory()->draft()->create();
        $archived = Product::factory()->archived()->create();
        $deleted = Product::factory()->create();
        $deleted->delete();
        $hiddenCategory = Product::factory()->create(['category_id' => Category::factory()->create(['is_active' => false])->id]);
        $underHiddenGroup = Product::factory()->create(['category_id' => Category::factory()->childOf(Category::factory()->create(['is_active' => false]))->create()->id]);

        foreach ([$draft, $archived, $hiddenCategory, $underHiddenGroup] as $product) {
            $this->get(route('shop.product', $product))->assertNotFound();
        }

        $this->get('/product/'.$deleted->slug)->assertNotFound();
        $this->get('/product/no-such-product')->assertNotFound();
    }

    public function test_seo_tags_use_the_crm_fields(): void
    {
        $product = Product::factory()->create([
            'name' => 'Zebra ZD421t', 'seo_title' => 'Zebra ZD421t sotib olish', 'seo_description' => 'Zebra ZD421t narxi va xususiyatlari',
            'seo_keywords' => 'zebra, zd421t, etiketka printeri', 'canonical_url' => 'https://mylabel.uz/product/zebra-zd421t',
            'og_image' => 'https://cdn.example.test/zd421t.jpg', 'robots_meta' => 'noindex, nofollow',
        ]);

        $this->get(route('shop.product', $product))
            ->assertOk()
            ->assertSee('<title>Zebra ZD421t sotib olish — MyLabel</title>', false)
            ->assertSee('<meta name="description" content="Zebra ZD421t narxi va xususiyatlari">', false)
            ->assertSee('<meta name="keywords" content="zebra, zd421t, etiketka printeri">', false)
            ->assertSee('<link rel="canonical" href="https://mylabel.uz/product/zebra-zd421t">', false)
            ->assertSee('<meta name="robots" content="noindex, nofollow">', false)
            ->assertSee('<meta property="og:image" content="https://cdn.example.test/zd421t.jpg">', false)
            ->assertSee('<meta property="og:type" content="product">', false);
    }

    public function test_seo_falls_back_to_name_description_and_main_photo_and_the_offer_has_the_client_price(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 30)->setTime(23, 30));
        $product = Product::factory()->create(['name' => 'Godex G500', 'sku' => 'G500-SKU', 'description' => "Ishonchli stol printeri.\nOmbor uchun.", 'base_price' => 3_100_000]);
        $product->prices()->create(['price_type_id' => $this->client->id, 'price' => 3_250_000]);
        $product->prices()->create(['price_type_id' => PriceType::factory()->create(['code' => 'dealer'])->id, 'price' => 2_900_000]);
        $image = ProductImage::factory()->main()->create(['product_id' => $product->id, 'path' => 'products/g500.jpg']);

        $response = $this->get(route('shop.product', $product))
            ->assertOk()
            ->assertSee('<title>Godex G500 — MyLabel</title>', false)
            ->assertSee('<meta name="description" content="Ishonchli stol printeri. Ombor uchun.">', false)
            ->assertSee('<link rel="canonical" href="'.route('shop.product', $product).'">', false)
            ->assertSee('<meta name="robots" content="index, follow">', false)
            ->assertSee('<meta property="og:image" content="'.$image->url().'">', false)
            ->assertSee('src="'.$image->url().'"', false);

        $jsonLd = $this->jsonLd($response->getContent());

        $this->assertSame('Product', $jsonLd['@type']);
        $this->assertSame('Godex G500', $jsonLd['name']);
        $this->assertSame('G500-SKU', $jsonLd['sku']);
        $this->assertSame([$image->url()], $jsonLd['image']);

        // The Offer has the Client price the page shows (not the base or dealer price), valid 30 days (Tashkent).
        $offer = $jsonLd['offers'];
        $this->assertSame('Offer', $offer['@type']);
        $this->assertSame(3_250_000, $offer['price']);
        $this->assertSame('UZS', $offer['priceCurrency']);
        $this->assertSame('2026-11-29', $offer['priceValidUntil']);
        $this->assertSame(['@type' => 'UnitPriceSpecification', 'price' => 3_250_000, 'priceCurrency' => 'UZS', 'valueAddedTaxIncluded' => true], $offer['priceSpecification']);
        $this->assertSame('https://schema.org/BackOrder', $offer['availability']);
        $response->assertSee("3\u{00A0}250\u{00A0}000 soʻm");

        config(['shop.json_ld_price_valid_days' => 7]);
        $this->assertSame('2026-11-06', $this->jsonLd($this->get(route('shop.product', $product))->getContent())['offers']['priceValidUntil']);
    }

    public function test_a_product_without_a_price_has_no_offer_in_the_json_ld(): void
    {
        $product = Product::factory()->create(['name' => 'Narxsiz', 'base_price' => 0]);

        $response = $this->get(route('shop.product', $product))->assertOk()->assertSee(__('shop.price.on_request'));
        $jsonLd = $this->jsonLd($response->getContent());

        $this->assertSame('Narxsiz', $jsonLd['name']);
        $this->assertArrayNotHasKey('offers', $jsonLd);
    }

    public function test_a_monthly_product_offer_is_priced_per_month_and_crm_structured_data_wins(): void
    {
        $product = Product::factory()->service()->create(['name' => 'Bulutli server (VPS)', 'unit' => 'month', 'base_price' => 290_000]);

        $offer = $this->jsonLd($this->get(route('shop.product', $product))->getContent())['offers'];

        $this->assertSame(290_000, $offer['price']);
        $this->assertSame('https://schema.org/InStock', $offer['availability']);
        $this->assertSame(['@type' => 'QuantitativeValue', 'value' => 1, 'unitCode' => 'MON', 'unitText' => 'oy'], $offer['priceSpecification']['referenceQuantity']);

        $custom = ['@context' => 'https://schema.org', '@type' => 'Service', 'name' => 'VPS (CRM)'];
        $product->update(['structured_data' => $custom]);
        app()->forgetScopedInstances();

        $this->assertSame($custom, $this->jsonLd($this->get(route('shop.product', $product))->getContent()));
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonLd(string $html): array
    {
        $this->assertSame(1, preg_match('#<script type="application/ld\+json">(.+?)</script>#s', $html, $match), 'No JSON-LD on the page.');

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_a_product_without_photos_shows_a_placeholder(): void
    {
        $product = Product::factory()->create(['name' => 'Rasmsiz']);

        $this->get(route('shop.product', $product))
            ->assertOk()
            ->assertSee(__('shop.product.no_photo', ['name' => 'Rasmsiz']))
            ->assertDontSee('og:image', false);
    }

    public function test_a_label_printer_lists_fitting_labels_ribbons_and_parts(): void
    {
        $printer = Product::factory()->equipment()->create(['name' => 'Zebra ZD421t']);
        LabelPrinterSpec::factory()->create(['product_id' => $printer->id, 'max_media_width_mm' => 118, 'accepted_core_mm' => [25, 40]]);

        $fits = Product::factory()->create(['name' => 'Termoetiketka 58×40']);
        LabelSpec::factory()->create(['product_id' => $fits->id, 'roll_width_mm' => 61, 'core_mm' => 40]);
        $tooWide = Product::factory()->create(['name' => 'Keng etiketka 200 mm']);
        LabelSpec::factory()->create(['product_id' => $tooWide->id, 'roll_width_mm' => 203, 'width_mm' => 200, 'core_mm' => 40]);
        $draftLabel = Product::factory()->draft()->create(['name' => 'Qoralama etiketka']);
        LabelSpec::factory()->create(['product_id' => $draftLabel->id, 'roll_width_mm' => 61, 'core_mm' => 40]);
        $ribbon = Product::factory()->create(['name' => 'Ribbon wax 110×300']);
        RibbonSpec::factory()->create(['product_id' => $ribbon->id]);
        $part = Product::factory()->sparePart()->create(['name' => 'Printhead ZD421t']);
        $part->compatibilities()->create(['compatible_product_id' => $printer->id]);

        $this->get(route('shop.product', $printer))
            ->assertOk()
            ->assertSee('data-shop-compat="printer"', false)
            ->assertSee(['Termoetiketka 58×40', 'Ribbon wax 110×300', 'Printhead ZD421t'])
            ->assertDontSee(['Keng etiketka 200 mm', 'Qoralama etiketka']);

        // The label and the part link back to the printer.
        $this->get(route('shop.product', $fits))->assertOk()->assertSee('data-shop-compat="media"', false)->assertSee(['Zebra ZD421t', route('shop.product', $printer)]);
        $this->get(route('shop.product', $tooWide))->assertOk()->assertSee(__('shop.product.no_printers'));
    }

    public function test_compatibility_lists_leave_out_products_in_hidden_categories(): void
    {
        $hidden = Category::factory()->create(['is_active' => false]);
        $underHidden = Category::factory()->childOf($hidden)->create();

        $printer = Product::factory()->equipment()->create(['name' => 'Zebra ZD421t']);
        LabelPrinterSpec::factory()->create(['product_id' => $printer->id]);
        $visibleLabel = Product::factory()->create(['name' => 'Koʻrinadigan etiketka']);
        LabelSpec::factory()->create(['product_id' => $visibleLabel->id, 'roll_width_mm' => 61, 'core_mm' => 40]);
        $hiddenLabel = Product::factory()->create(['name' => 'Yashirin etiketka', 'category_id' => $underHidden->id]);
        LabelSpec::factory()->create(['product_id' => $hiddenLabel->id, 'roll_width_mm' => 61, 'core_mm' => 40]);
        $hiddenRibbon = Product::factory()->create(['name' => 'Yashirin ribbon', 'category_id' => $hidden->id]);
        RibbonSpec::factory()->create(['product_id' => $hiddenRibbon->id]);
        $hiddenPart = Product::factory()->sparePart()->create(['name' => 'Yashirin printhead', 'category_id' => $hidden->id]);
        $hiddenPart->compatibilities()->create(['compatible_product_id' => $printer->id]);

        $this->get(route('shop.product', $printer))
            ->assertOk()
            ->assertSee('Koʻrinadigan etiketka')
            ->assertDontSee(['Yashirin etiketka', 'Yashirin ribbon', 'Yashirin printhead']);

        // A printer in a hidden category isn't listed for a label, and a part shows it as a name without a link.
        $hiddenPrinter = Product::factory()->equipment()->create(['name' => 'Yashirin printer', 'category_id' => $underHidden->id]);
        LabelPrinterSpec::factory()->create(['product_id' => $hiddenPrinter->id]);
        $part = Product::factory()->sparePart()->create(['name' => 'Platen roller']);
        $part->compatibilities()->create(['compatible_product_id' => $hiddenPrinter->id]);

        $this->get(route('shop.product', $visibleLabel))->assertOk()->assertSee('Zebra ZD421t')->assertDontSee('Yashirin printer');
        $this->get(route('shop.product', $part))
            ->assertOk()
            ->assertSee('Yashirin printer')
            ->assertDontSee(route('shop.product', $hiddenPrinter));
    }

    public function test_a_monthly_product_page_shows_the_price_per_month(): void
    {
        $product = Product::factory()->service()->create(['name' => 'Bulutli server (VPS)', 'unit' => 'month', 'base_price' => 290_000]);

        $this->get(route('shop.product', $product))->assertOk()->assertSeeInOrder(["290\u{00A0}000 soʻm", '<span class="price-per"> / oy</span>'], false);
        $this->get(ShopLocale::url('shop.product', [$product], 'en'))->assertOk()->assertSee(' / month');
    }

    public function test_a_direct_thermal_printer_offers_no_ribbons_and_a_part_lists_the_devices_it_fits(): void
    {
        $printer = Product::factory()->equipment()->create(['name' => 'Xprinter XP-365B']);
        LabelPrinterSpec::factory()->directThermal()->create(['product_id' => $printer->id, 'print_method' => PrintMethod::DirectThermal]);
        $ribbon = Product::factory()->create(['name' => 'Ribbon wax 110×300']);
        RibbonSpec::factory()->create(['product_id' => $ribbon->id]);

        $this->get(route('shop.product', $printer))->assertOk()->assertSee(__('shop.product.printer_no_ribbon'))->assertDontSee('Ribbon wax 110×300');

        $part = Product::factory()->sparePart()->create(['name' => 'Platen roller']);
        $part->compatibilities()->create(['compatible_product_id' => $printer->id]);
        $part->compatibilities()->create(['model_name' => 'Zebra ZD420t']);

        $this->get(route('shop.product', $part))
            ->assertOk()
            ->assertSee('data-shop-compat="fits"', false)
            ->assertSee(['Xprinter XP-365B', route('shop.product', $printer), 'Zebra ZD420t']);
    }
}
