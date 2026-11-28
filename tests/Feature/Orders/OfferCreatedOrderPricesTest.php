<?php

namespace Tests\Feature\Orders;

use App\Enums\PriceSource;
use App\Models\Order;
use App\Models\PriceAgreement;
use App\Models\PriceAgreementItem;
use App\Models\ProductPrice;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\OrderWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * User decision 2026-11-27 (S15 review Q2): an order created from an accepted offer keeps the offer's prices on every
 * save while new — also through the "agreement started / ended" re-price; only lines added later are priced; a manual
 * edit stays possible and sending the line without a manual price again restores the offer price. Directly created
 * orders re-price as before.
 */
class OfferCreatedOrderPricesTest extends TestCase
{
    use OrderFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
    }

    private function orderFromOffer(): Order
    {
        $offers = app(OfferWorkflow::class);
        $offer = $offers->create($this->salesManager, ['company_id' => $this->annualClient->id], [
            ['product_id' => $this->printer->id, 'qty' => 2],
            ['product_id' => $this->toner->id, 'qty' => 5],
        ]);
        $offers->send($offer, $this->salesManager);

        return $offers->accept($offer->fresh(), $this->salesManager)->fresh('items');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function inputs(Order $order, array $overrides = []): array
    {
        return $order->items->map(fn ($item): array => ['item_id' => $item->id, 'product_id' => $item->product_id, 'qty' => (float) $item->qty, ...($overrides[$item->line_no] ?? [])])->values()->all();
    }

    private function save(Order $order, array $lines): Order
    {
        return app(OrderWorkflow::class)->update($order, $this->salesManager, ['contact_user_id' => $order->contact_user_id], $lines)->fresh('items');
    }

    public function test_copied_lines_are_marked_with_the_offer_price(): void
    {
        $order = $this->orderFromOffer();

        foreach ($order->items as $item) {
            $this->assertTrue($item->isCopiedFromOffer());
            $this->assertSame((float) $item->unit_price, (float) $item->offer_unit_price);
            $this->assertNotNull($item->offer_item_id);
        }
    }

    public function test_a_price_change_and_a_new_agreement_never_touch_copied_lines_but_price_added_ones(): void
    {
        $order = $this->orderFromOffer();
        ProductPrice::query()->where('product_id', $this->printer->id)->update(['price' => 7_500_000]);
        $this->app->forgetScopedInstances();
        $agreement = PriceAgreement::factory()->active()->create(['company_id' => $this->annualClient->id, 'valid_from' => today()->subDay(), 'valid_to' => today()->addMonth()]);
        PriceAgreementItem::factory()->create(['price_agreement_id' => $agreement->id, 'product_id' => $this->toner->id, 'price' => 1_000_000]);

        $lines = self::inputs($order, [2 => ['qty' => 6]]);
        $lines[] = ['product_id' => $this->printer->id, 'qty' => 1];
        $saved = $this->save($order, $lines);

        [$printer, $toner, $added] = $saved->items->sortBy('line_no')->values()->all();
        $this->assertSame(6_900_000.0, (float) $printer->unit_price);
        $this->assertSame(1_290_000.0, (float) $toner->unit_price, 'Quantity changed, the offer price stays.');
        $this->assertSame(6.0, (float) $toner->qty);
        $this->assertNotSame(PriceSource::Manual, $toner->price_source);
        $this->assertTrue($toner->isCopiedFromOffer());
        $this->assertSame(7_500_000.0, (float) $added->unit_price);
        $this->assertFalse($added->isCopiedFromOffer());
        $this->assertSame($agreement->id, $saved->price_agreement_id);
    }

    public function test_a_manual_price_stays_and_clearing_it_restores_the_offer_price(): void
    {
        $order = $this->orderFromOffer();
        $source = $order->items->firstWhere('line_no', 1)->price_source;

        $manual = $this->save($order, self::inputs($order, [1 => ['unit_price' => '6000000']]));
        $line = $manual->items->firstWhere('line_no', 1);
        $this->assertSame(6_000_000.0, (float) $line->unit_price);
        $this->assertSame(PriceSource::Manual, $line->price_source);
        $this->assertTrue($line->isCopiedFromOffer(), 'The mark survives a manual edit so the offer price can be restored.');

        $restored = $this->save($manual, self::inputs($manual));
        $line = $restored->items->firstWhere('line_no', 1);
        $this->assertSame(6_900_000.0, (float) $line->unit_price);
        $this->assertSame($source, $line->price_source);
        $this->assertSame((float) $order->total, (float) $restored->total);
    }

    public function test_changing_the_product_of_a_copied_line_prices_it_normally(): void
    {
        $order = $this->orderFromOffer();
        ProductPrice::query()->where('product_id', $this->service->id)->update(['price' => 300_000]);
        $this->app->forgetScopedInstances();

        $saved = $this->save($order, self::inputs($order, [2 => ['product_id' => $this->service->id, 'qty' => 1]]));
        $line = $saved->items->firstWhere('line_no', 2);

        $this->assertSame($this->service->id, $line->product_id);
        $this->assertSame(300_000.0, (float) $line->unit_price);
        $this->assertFalse($line->isCopiedFromOffer());
    }

    public function test_directly_created_orders_still_re_price_on_save(): void
    {
        $order = $this->newOrder(null, [[$this->printer, 1]]);
        ProductPrice::query()->where('product_id', $this->printer->id)->update(['price' => 7_500_000]);
        $this->app->forgetScopedInstances();

        $saved = $this->save($order->fresh('items'), self::inputs($order->fresh('items')));

        $this->assertSame(7_500_000.0, (float) $saved->items->first()->unit_price);
        $this->assertFalse($saved->items->first()->isCopiedFromOffer());
    }
}
