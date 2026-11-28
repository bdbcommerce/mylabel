<?php

namespace Tests\Feature\Orders;

use App\Livewire\Crm\Orders\Form;
use App\Models\Order;
use App\Services\Documents\OfferWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Tenders\TenderFixtures;
use Tests\TestCase;

/**
 * S15 spec screen 9 D / §10 (user Q2): the order editor shows what the save keeps — a line copied from the accepted
 * offer keeps the offer's price on screen when its quantity or the price type changes (marker T / П / O), a manual
 * price turns it into Q and "Taklif narxini tiklash" puts the offer price back; lines added later are priced today.
 */
class OrderEditorOfferPriceTest extends TestCase
{
    use RefreshDatabase;
    use TenderFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenders();
    }

    private function orderFromOffer(): Order
    {
        $offers = app(OfferWorkflow::class);
        $offer = $this->sentOfferFor();

        return $offers->accept($offer->fresh(), $this->salesManager)->fresh('items');
    }

    public function test_a_copied_line_keeps_the_offer_price_on_screen_and_on_save(): void
    {
        $order = $this->orderFromOffer();
        $offerPrice = (string) (int) $order->items->first()->unit_price;
        $this->printer->forceFill(['base_price' => 9_900_000])->save();

        $editor = Livewire::actingAs($this->salesManager)->test(Form::class, ['order' => $order])
            ->assertSee('data-price-marker="offer"', false)
            ->assertSee(__('tenders_ui.order_editor.offer_hint', ['offer' => $order->offer->number]))
            ->set('lines.0.qty', '5')
            ->assertSet('lines.0.unit_price', $offerPrice)
            ->set('lines.0.unit_price', '5000000')
            ->assertSet('lines.0.manual', true)
            ->assertSee(__('tenders_ui.order_editor.restore'))
            ->call('resetPrice', 0)
            ->assertSet('lines.0.unit_price', $offerPrice)
            ->assertSet('lines.0.manual', false)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame($offerPrice, (string) (int) $order->fresh('items')->items->first()->unit_price);
        $this->assertSame('5.000', (string) $order->fresh('items')->items->first()->qty);

        // A product added later is priced today (no offer price, no marker).
        $editor->call('addProduct', $this->toner->id)->assertSet('lines.1.offer_price', null);
    }

    public function test_a_tender_won_order_says_tender_price(): void
    {
        [$tender] = $this->submittedTender();
        $order = $this->tenders()->won($tender, $this->salesManager);

        Livewire::actingAs($this->salesManager)->test(Form::class, ['order' => $order])
            ->assertSee(__('tenders_ui.order_editor.tender_hint', ['lot' => $tender->external_ref]));
    }
}
