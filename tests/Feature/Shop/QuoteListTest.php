<?php

namespace Tests\Feature\Shop;

use App\Enums\PriceSource;
use App\Enums\ProductStatus;
use App\Models\Category;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Services\Shop\QuoteList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The storefront Quote List (S4, user 2026-10-31): session lines, qty 1–9,999, max 50 lines, same product +1, one SaaS
 * line per configuration, Client prices, "price needed" lines, hidden products dropped.
 */
class QuoteListTest extends TestCase
{
    use RefreshDatabase;

    private QuoteList $list;

    private PriceType $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = PriceType::factory()->create(['code' => 'client', 'name' => 'Mijoz']);
        PriceType::factory()->create(['code' => 'dealer', 'is_default' => true]);
        $this->list = app(QuoteList::class);
    }

    private function assertRefused(callable $callback, string $key): void
    {
        try {
            $callback();
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($key, $exception->errors());
        }
    }

    public function test_adding_the_same_product_raises_its_qty_and_counts_one_line(): void
    {
        $product = Product::factory()->create();

        $key = $this->list->add($product->id);
        $this->assertSame($key, $this->list->add($product->id, 4));

        $this->assertSame(1, $this->list->count());
        $this->assertSame(5, $this->list->summary()->lines[0]->qty);
        $this->assertTrue($this->list->contains($product->id));
        $this->assertNotEmpty(session(QuoteList::SESSION_KEY));
    }

    public function test_qty_must_be_between_1_and_9999_and_adding_never_goes_above_the_cap(): void
    {
        $product = Product::factory()->create();
        $key = $this->list->add($product->id, 9_999);

        $this->assertRefused(fn () => $this->list->setQty($key, 0), 'qty');
        $this->assertRefused(fn () => $this->list->setQty($key, 10_000), 'qty');
        $this->assertRefused(fn () => $this->list->add($product->id, 0), 'qty');

        $this->list->add($product->id, 5);
        $this->assertSame(9_999, $this->list->summary()->lines[0]->qty);

        $this->list->setQty($key, 12);
        $this->assertSame(12, $this->list->summary()->lines[0]->qty);
        $this->assertRefused(fn () => $this->list->setQty('missing', 2), 'line');
    }

    public function test_min_order_and_pack_qty_are_ignored(): void
    {
        $product = Product::factory()->create(['min_order_qty' => 10, 'pack_qty' => 6]);

        $this->list->add($product->id);

        $this->assertSame(1, $this->list->summary()->lines[0]->qty);
    }

    public function test_the_list_holds_at_most_50_lines(): void
    {
        $category = Category::factory()->create();
        $products = Product::factory()->count(51)->create(['category_id' => $category->id]);

        foreach ($products->take(50) as $product) {
            $this->list->add($product->id);
        }

        $this->assertRefused(fn () => $this->list->add($products->last()->id), 'quote_list');
        $this->assertSame(50, $this->list->count());

        // Raising the qty of a listed product still works when full.
        $this->list->add($products->first()->id);
        $this->assertSame(50, $this->list->count());
    }

    public function test_lines_are_priced_at_the_client_price_and_a_product_without_a_price_needs_one(): void
    {
        $typed = Product::factory()->create(['base_price' => 100_000, 'vat_rate' => 12]);
        ProductPrice::create(['product_id' => $typed->id, 'price_type_id' => $this->client->id, 'price' => 112_000]);
        $base = Product::factory()->create(['base_price' => 50_000, 'vat_rate' => 12]);
        $onRequest = Product::factory()->create(['base_price' => 0]);

        $this->list->add($typed->id, 2);
        $this->list->add($base->id);
        $this->list->add($onRequest->id, 3);
        $summary = $this->list->summary();

        [$first, $second, $third] = $summary->lines;
        $this->assertSame([112_000, 224_000, 24_000, PriceSource::PriceType], [$first->unitPrice, $first->lineTotal, $first->vatAmount, $first->priceSource]);
        $this->assertSame([50_000, PriceSource::Base], [$second->unitPrice, $second->priceSource]);
        $this->assertTrue($third->needsPrice());
        $this->assertSame([null, 0], [$third->unitPrice, $third->lineTotal]);
        $this->assertSame(274_000, $summary->total);
        $this->assertSame(1, $summary->priceNeededCount());
    }

    public function test_hidden_products_cannot_be_added_and_are_dropped_from_the_list_with_their_names(): void
    {
        $archived = Product::factory()->create(['status' => ProductStatus::Archived]);
        $this->assertRefused(fn () => $this->list->add($archived->id), 'product');
        $this->assertRefused(fn () => $this->list->add(999_999), 'product');

        $keeps = Product::factory()->create();
        $goes = Product::factory()->create(['name' => 'Eski printer']);
        $hiddenCategory = Product::factory()->create(['name' => 'Yashirin lenta']);
        $this->list->add($keeps->id);
        $this->list->add($goes->id);
        $this->list->add($hiddenCategory->id);

        $goes->update(['status' => ProductStatus::Archived]);
        $hiddenCategory->category->update(['is_active' => false]);
        $summary = $this->list->summary();

        $this->assertSame(['Eski printer', 'Yashirin lenta'], $summary->dropped);
        $this->assertSame(1, $summary->count());
        $this->assertSame(1, $this->list->count());
        $this->assertSame([], $this->list->summary()->dropped);
    }

    public function test_one_saas_line_per_configuration_with_qty_months_and_the_calculator_price(): void
    {
        $saas = Product::factory()->saas()->create();

        $first = $this->list->addSaas($saas->id, ['vcpu' => 4, 'ram' => 8], 12);
        $this->assertSame($first, $this->list->addSaas($saas->id, ['vcpu' => 4, 'ram' => 8, 'backup' => false, 'os' => 'linux'], 12));
        $this->list->addSaas($saas->id, ['vcpu' => 4, 'ram' => 8], 6);
        // A calculable product added like any product gets the default configuration for 1 month.
        $this->list->add($saas->id);

        $lines = $this->list->summary('uz')->lines;
        $this->assertCount(3, $lines);
        // (4 × 45 000 + 8 × 25 000) = 380 000 − 10 % = 342 000 a month, 12 months.
        $this->assertSame([12, 342_000, 4_104_000, PriceSource::Manual], [$lines[0]->qty, $lines[0]->unitPrice, $lines[0]->lineTotal, $lines[0]->priceSource]);
        $this->assertTrue($lines[0]->isSaas());
        $this->assertStringContainsString('12', (string) $lines[0]->configuration);
        $this->assertSame([1, 190_000], [$lines[2]->qty, $lines[2]->unitPrice]);

        $this->assertRefused(fn () => $this->list->setQty($first, 3), 'qty');
        $this->assertRefused(fn () => $this->list->addSaas($saas->id, ['vcpu' => 99], 1), 'values.vcpu');
    }

    public function test_remove_and_clear(): void
    {
        $a = Product::factory()->create();
        $b = Product::factory()->create();
        $key = $this->list->add($a->id);
        $this->list->add($b->id);

        $this->list->remove($key);
        $this->assertSame(1, $this->list->count());

        $this->list->clear();
        $this->assertTrue($this->list->isEmpty());
        $this->assertTrue($this->list->summary()->isEmpty());
    }
}
