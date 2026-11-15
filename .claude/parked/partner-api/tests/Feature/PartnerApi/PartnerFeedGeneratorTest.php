<?php

namespace Tests\Feature\PartnerApi;

use App\Models\Brand;
use App\Models\Company;
use App\Models\LabelSpec;
use App\Models\PartnerFeed;
use App\Models\PriceAgreement;
use App\Models\PriceAgreementItem;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductImage;
use App\Models\ProductPrice;
use App\Models\StockBalance;
use App\Models\Warehouse;
use App\Services\PartnerApi\PartnerFeedGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The partner file (user, 2026-10-29): picked active products only, the partner's price (agreement > price type >
 * base, VAT-inclusive whole UZS) with its source, a stock flag never a quantity, uz/ru/en spec labels, absolute image
 * URLs main first. No price → left out and counted.
 */
class PartnerFeedGeneratorTest extends TestCase
{
    use RefreshDatabase;

    private PriceType $dealer;

    private Company $company;

    private PartnerFeed $feed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dealer = PriceType::factory()->create(['code' => 'dealer']);
        $this->company = Company::factory()->create(['price_type_id' => $this->dealer->id, 'short_name' => 'Partner LLC']);
        $this->feed = PartnerFeed::factory()->for($this->company)->create();
    }

    private function pick(Product ...$products): void
    {
        foreach ($products as $product) {
            $this->feed->feedProducts()->create(['product_id' => $product->id]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function generate(): array
    {
        app(PartnerFeedGenerator::class)->generate($this->feed);

        return json_decode($this->feed->fresh()->payload, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(array $payload, string $sku): array
    {
        return collect($payload['products'])->firstWhere('sku', $sku) ?? $this->fail("{$sku} is not in the file.");
    }

    public function test_top_level_shape(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-29 06:00:00', 'Asia/Tashkent'));
        $this->pick(Product::factory()->create());

        $payload = $this->generate();

        $this->assertSame(['api_version', 'company', 'currency', 'prices_include_vat', 'generated_at', 'product_count', 'products'], array_keys($payload));
        $this->assertSame('Partner LLC', $payload['company']['name']);
        $this->assertSame('UZS', $payload['currency']);
        $this->assertTrue($payload['prices_include_vat']);
        $this->assertSame('2026-10-29T06:00:00+05:00', $payload['generated_at']);
        $this->assertSame(1, $payload['product_count']);
        $this->assertSame([
            'sku', 'name', 'brand', 'category', 'unit', 'unit_name', 'barcode', 'vat_rate', 'price', 'price_source',
            'stock', 'description', 'specs', 'images',
        ], array_keys($payload['products'][0]));
        Carbon::setTestNow();
    }

    public function test_prices_follow_agreement_then_price_type_then_base(): void
    {
        $agreed = Product::factory()->create(['sku' => 'AGR-1', 'base_price' => 1_000_000]);
        $typed = Product::factory()->create(['sku' => 'TYP-1', 'base_price' => 1_000_000]);
        $base = Product::factory()->create(['sku' => 'BAS-1', 'base_price' => 1_000_000.4]);
        ProductPrice::factory()->for($agreed)->for($this->dealer)->create(['price' => 900_000]);
        ProductPrice::factory()->for($typed)->for($this->dealer)->create(['price' => 880_000]);
        $agreement = PriceAgreement::factory()->active()->for($this->company)->create(['valid_from' => today()->subDay(), 'valid_to' => null]);
        PriceAgreementItem::factory()->for($agreement)->for($agreed)->create(['price' => 850_000, 'min_qty' => null]);
        $this->pick($agreed, $typed, $base);

        $payload = $this->generate();

        $this->assertSame([850000, 'agreement'], [$this->row($payload, 'AGR-1')['price'], $this->row($payload, 'AGR-1')['price_source']]);
        $this->assertSame([880000, 'price_type'], [$this->row($payload, 'TYP-1')['price'], $this->row($payload, 'TYP-1')['price_source']]);
        $this->assertSame([1000000, 'base'], [$this->row($payload, 'BAS-1')['price'], $this->row($payload, 'BAS-1')['price_source']]);
    }

    public function test_the_same_product_gets_each_partners_own_price_type(): void
    {
        $product = Product::factory()->create(['sku' => 'P-1', 'base_price' => 1_000_000]);
        ProductPrice::factory()->for($product)->for($this->dealer)->create(['price' => 800_000]);
        $client = PriceType::factory()->create(['code' => 'client']);
        ProductPrice::factory()->for($product)->for($client)->create(['price' => 950_000]);
        $otherFeed = PartnerFeed::factory()->for(Company::factory()->create(['price_type_id' => $client->id]))->create();
        $otherFeed->feedProducts()->create(['product_id' => $product->id]);
        $this->pick($product);

        $this->assertSame(800000, $this->generate()['products'][0]['price']);
        app(PartnerFeedGenerator::class)->generate($otherFeed);
        $this->assertSame(950000, json_decode($otherFeed->fresh()->payload, true)['products'][0]['price']);
    }

    public function test_inactive_deleted_and_unpriced_products_are_left_out(): void
    {
        $active = Product::factory()->create(['sku' => 'OK-1']);
        $archived = Product::factory()->archived()->create(['sku' => 'ARC-1']);
        $draft = Product::factory()->draft()->create(['sku' => 'DRF-1']);
        $deleted = Product::factory()->create(['sku' => 'DEL-1']);
        $unpriced = Product::factory()->create(['sku' => 'NOP-1', 'base_price' => 0]);
        $this->pick($active, $archived, $draft, $deleted, $unpriced);
        $deleted->delete();

        $payload = $this->generate();

        $this->assertSame(['OK-1'], array_column($payload['products'], 'sku'));
        $this->assertSame(1, $this->feed->fresh()->product_count);
        $this->assertSame([$unpriced->id], $this->feed->fresh()->skipped_product_ids);
    }

    public function test_stock_is_a_flag_never_a_quantity(): void
    {
        $warehouse = Warehouse::factory()->create(['is_active' => true]);
        $inStock = Product::factory()->create(['sku' => 'IN-1']);
        $onOrder = Product::factory()->create(['sku' => 'OUT-1']);
        StockBalance::factory()->for($inStock)->for($warehouse)->create(['on_hand' => 37]);
        StockBalance::factory()->for($onOrder)->for($warehouse)->create(['on_hand' => 0]);
        $this->pick($inStock, $onOrder);

        $payload = $this->generate();

        $this->assertSame('in_stock', $this->row($payload, 'IN-1')['stock']);
        $this->assertSame('on_order', $this->row($payload, 'OUT-1')['stock']);
        $this->assertStringNotContainsString('37', json_encode(array_map(fn (array $row): array => array_diff_key($row, ['name' => 1, 'sku' => 1, 'price' => 1, 'barcode' => 1, 'images' => 1]), $payload['products'])));
    }

    public function test_specs_carry_three_language_labels_and_typed_label_specs(): void
    {
        $product = Product::factory()->for(Brand::factory()->create(['name' => 'Zebra']))->create(['sku' => 'SPEC-1', 'unit' => 'pcs']);
        $connection = ProductAttribute::factory()->create(['key' => 'connection']);
        $product->syncSpecValues(['connection' => 'wireless']);
        ProductAttribute::factory()->number('mm')->create(['key' => 'label_width', 'spec_field' => 'label.width_mm', 'labels' => ['uz' => 'Eni', 'ru' => 'Ширина', 'en' => 'Width'], 'options' => null]);
        LabelSpec::factory()->for($product)->create(['width_mm' => 58]);
        $this->pick($product);

        $row = $this->row($this->generate(), 'SPEC-1');

        $this->assertSame('Zebra', $row['brand']);
        $this->assertSame(['uz', 'ru', 'en'], array_keys($row['unit_name']));
        $specs = collect($row['specs'])->keyBy('key');
        $this->assertSame(['uz' => 'Ulanish', 'ru' => 'Подключение', 'en' => 'Connection'], $specs['connection']['label']);
        $this->assertSame('wireless', $specs['connection']['value']);
        $this->assertSame(['uz' => 'Simsiz', 'ru' => 'Беспроводной', 'en' => 'Wireless'], $specs['connection']['value_label']);
        $this->assertSame(58, $specs['label_width']['value']);
        $this->assertSame('mm', $specs['label_width']['unit']);
        $this->assertNotNull($connection);
    }

    public function test_images_are_absolute_urls_main_first(): void
    {
        $product = Product::factory()->create(['sku' => 'IMG-1']);
        ProductImage::factory()->for($product)->create(['path' => 'products/1/b.jpg', 'sort_order' => 0]);
        ProductImage::factory()->for($product)->main()->create(['path' => 'products/1/a.jpg', 'sort_order' => 1]);
        $this->pick($product);

        $images = $this->row($this->generate(), 'IMG-1')['images'];

        $this->assertSame([url('storage/products/1/a.jpg'), url('storage/products/1/b.jpg')], $images);
        $this->assertStringStartsWith('http', $images[0]);
    }
}
