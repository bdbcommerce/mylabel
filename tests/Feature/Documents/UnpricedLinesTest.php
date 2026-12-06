<?php

namespace Tests\Feature\Documents;

use App\Enums\OfferSource;
use App\Enums\OfferStatus;
use App\Enums\OrderStatus;
use App\Enums\PriceSource;
use App\Livewire\Crm\Offers\Form as OfferForm;
use App\Livewire\Crm\Orders\Form as OrderForm;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Product;
use App\Services\Documents\CustomerAcceptance;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\OrderWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Documents\UnpricedLines;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Tenders\TenderFixtures;
use Tests\TestCase;

/**
 * User 2026-12-06 ("block 0 price offers / orders"): a line with unit price 0 that nobody typed by hand stops Send on
 * an offer and Accept (and "Accept anyway") on an order; a hand-typed 0 passes. Customer acceptance via the link and
 * tender Won create a new order and are never blocked.
 */
class UnpricedLinesTest extends TestCase
{
    use RefreshDatabase, TenderFixtures;

    private Product $free;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenders();
        Queue::fake();
        $this->free = Product::factory()->consumable()->create(['sku' => 'NO-PRICE', 'name' => 'Narxsiz mahsulot', 'base_price' => 0, 'vat_rate' => 12]);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function draftOffer(array $lines): Offer
    {
        return app(OfferWorkflow::class)->create($this->salesManager, ['company_id' => $this->annualClient->id], $lines)->fresh();
    }

    public function test_the_rule_counts_only_a_zero_that_was_not_typed_by_hand(): void
    {
        $this->assertTrue(UnpricedLines::isUnpriced(0, PriceSource::Base));
        $this->assertTrue(UnpricedLines::isUnpriced('0', PriceSource::Agreement->value));
        $this->assertFalse(UnpricedLines::isUnpriced(0, PriceSource::Manual));
        $this->assertFalse(UnpricedLines::isUnpriced('0', true));
        $this->assertFalse(UnpricedLines::isUnpriced(1500, PriceSource::Base));
        $this->assertSame(['count' => 1, 'first' => 'b'], UnpricedLines::inEditor([
            ['key' => 'a', 'product_id' => 1, 'unit_price' => '10 000', 'manual' => false],
            ['key' => 'b', 'product_id' => 2, 'unit_price' => '0', 'manual' => false],
            ['key' => 'c', 'product_id' => 3, 'unit_price' => '0', 'manual' => true],
        ]));
    }

    public function test_an_offer_with_a_zero_base_price_line_is_not_sent(): void
    {
        $offer = $this->draftOffer([['product_id' => $this->printer->id, 'qty' => 1], ['product_id' => $this->free->id, 'qty' => 2]]);

        try {
            app(OfferWorkflow::class)->send($offer, $this->salesManager);
            $this->fail('An unpriced line must stop Send.');
        } catch (TransitionNotAllowed $exception) {
            $this->assertSame(UnpricedLines::offerMessage(1), $exception->getMessage());
        }

        $this->assertSame(OfferStatus::Draft, $offer->fresh()->status);
    }

    public function test_a_hand_typed_zero_may_be_sent(): void
    {
        $offer = $this->draftOffer([['product_id' => $this->printer->id, 'qty' => 1], ['product_id' => $this->free->id, 'qty' => 1, 'unit_price' => '0']]);

        $this->assertSame(PriceSource::Manual, $offer->items->firstWhere('product_id', $this->free->id)->price_source);
        $this->assertSame(OfferStatus::Sent, app(OfferWorkflow::class)->send($offer, $this->salesManager)->status);
    }

    public function test_the_offer_editor_and_panel_disable_send_with_the_reason_and_a_fix(): void
    {
        $offer = $this->draftOffer([['product_id' => $this->free->id, 'qty' => 2]]);

        Livewire::actingAs($this->salesManager)->test(OfferForm::class, ['offer' => $offer])
            ->assertSee(UnpricedLines::offerMessage(1))
            ->assertSee('data-action="fix-unpriced"', false)
            // Phones: the fix opens the line's sheet with the price field focused (QA 2026-12-07), not the quantity.
            ->assertSeeHtml("document.getElementById('sheet-price-' + key)")
            ->assertSeeHtml('data-action="send"')
            ->call('sendDraft')
            ->assertSet('lines.0.unit_price', '0');
        $this->assertSame(OfferStatus::Draft, $offer->fresh()->status);

        $this->actingAs($this->salesManager)->get(route('crm.offers.show', $offer))
            ->assertOk()
            ->assertSee('data-send-unpriced', false)
            ->assertSee(UnpricedLines::offerMessage(1))
            ->assertSee(route('crm.offers.edit', $offer), false);

        $this->actingAs($this->salesManager)->get(route('crm.offers', ['offer' => $offer->id]))
            ->assertSee('data-send-unpriced', false);
    }

    public function test_a_website_draft_with_a_price_needed_line_waits_until_it_is_priced(): void
    {
        $offer = $this->draftOffer([['product_id' => $this->free->id, 'qty' => 3]]);
        $offer->forceFill(['source' => OfferSource::Website])->save();

        $this->expectException(TransitionNotAllowed::class);
        app(OfferWorkflow::class)->send($offer->fresh(), $this->salesManager);
    }

    public function test_a_priced_website_draft_is_sent(): void
    {
        $offer = $this->draftOffer([['product_id' => $this->free->id, 'qty' => 3]]);
        $offer->forceFill(['source' => OfferSource::Website])->save();
        // The manager types the price on the line (manual).
        $offer->items()->update(['unit_price' => 45000, 'line_total' => 135000, 'price_source' => PriceSource::Manual->value]);

        $this->assertSame(OfferStatus::Sent, app(OfferWorkflow::class)->send($offer->fresh(), $this->salesManager)->status);
    }

    public function test_an_order_with_an_unpriced_line_is_not_accepted_also_not_anyway(): void
    {
        $order = $this->newOrder(null, [[$this->printer, 1], [$this->free, 1]]);

        foreach ([fn () => app(OrderWorkflow::class)->accept($order, $this->operator), fn () => app(OrderWorkflow::class)->acceptOverCredit($order, $this->admin, 'Mijoz kafolat berdi')] as $attempt) {
            try {
                $attempt();
                $this->fail('An unpriced line must stop Accept.');
            } catch (TransitionNotAllowed $exception) {
                $this->assertSame(UnpricedLines::orderMessage(1), $exception->getMessage());
            }
        }

        $this->assertSame(OrderStatus::New, $order->fresh()->status);
    }

    public function test_an_order_with_a_hand_typed_zero_is_accepted(): void
    {
        $order = $this->newOrder(null, [[$this->printer, 1]]);
        app(OrderWorkflow::class)->update($order, $this->operator, ['contact_user_id' => $order->contact_user_id], [
            ['item_id' => $order->items->first()->id, 'product_id' => $this->printer->id, 'qty' => 1],
            ['product_id' => $this->free->id, 'qty' => 1, 'unit_price' => '0'],
        ]);

        $this->assertSame(OrderStatus::Accepted, app(OrderWorkflow::class)->accept($order->fresh(), $this->operator)->status);
    }

    public function test_the_order_editor_page_and_quick_view_disable_accept(): void
    {
        $order = $this->newOrder(null, [[$this->free, 1]]);

        Livewire::actingAs($this->operator)->test(OrderForm::class, ['order' => $order])
            ->assertSee(UnpricedLines::orderMessage(1))
            ->assertSee('data-action="fix-unpriced"', false)
            ->assertSeeHtml("document.getElementById('sheet-price-' + key)");

        // A new order's page is its editor; the list's quick view carries the panel commands.
        $this->actingAs($this->operator)->get(route('crm.orders', ['order' => $order->id]))
            ->assertOk()->assertSee('data-accept-unpriced', false)->assertSee(route('crm.orders.edit', $order), false);
    }

    public function test_customer_acceptance_and_tender_won_are_never_blocked(): void
    {
        $offer = $this->sentOfferFor();
        $offer->items()->update(['unit_price' => 0, 'price_source' => PriceSource::Base->value]);

        $order = app(OfferWorkflow::class)->acceptByCustomer($offer->fresh(), $offer->public_code, new CustomerAcceptance('Dilshod Rahimov', '998933456789'));
        $this->assertSame(OrderStatus::New, $order->status);

        [$tender, $tenderOffer] = $this->submittedTender();
        $tenderOffer->items()->update(['unit_price' => 0, 'price_source' => PriceSource::Base->value]);
        $this->assertSame(OrderStatus::New, $this->tenders()->won($tender->fresh(), $this->salesManager)->status);
        $this->assertSame(2, Order::count());
    }
}
