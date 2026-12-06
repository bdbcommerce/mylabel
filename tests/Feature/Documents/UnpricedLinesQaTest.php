<?php

namespace Tests\Feature\Documents;

use App\Enums\OfferStatus;
use App\Enums\OrderStatus;
use App\Enums\PriceSource;
use App\Livewire\Crm\Offers\Form as OfferForm;
use App\Livewire\Crm\Orders\Form as OrderForm;
use App\Models\Offer;
use App\Models\Product;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\UnpricedLines;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Tenders\TenderFixtures;
use Tests\TestCase;

/**
 * QA probes (2026-12-06, "block 0 price"): which editor actions mark a line manual, and the Livewire actions called
 * directly past the disabled buttons.
 */
class UnpricedLinesQaTest extends TestCase
{
    use RefreshDatabase, TenderFixtures;

    private Product $free;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenders();
        Queue::fake();
        $this->free = Product::factory()->consumable()->create(['sku' => 'QA-NO-PRICE', 'name' => 'QA narxsiz', 'base_price' => 0, 'vat_rate' => 12]);
    }

    private function draftOffer(): Offer
    {
        return app(OfferWorkflow::class)->create($this->salesManager, ['company_id' => $this->annualClient->id], [['product_id' => $this->free->id, 'qty' => 2]])->fresh();
    }

    public function test_changing_the_quantity_never_makes_a_line_manual(): void
    {
        $offer = $this->draftOffer();

        Livewire::actingAs($this->salesManager)->test(OfferForm::class, ['offer' => $offer])
            ->set('lines.0.qty', '5')
            ->assertSet('lines.0.manual', false)
            ->call('sendDraft');

        $this->assertSame(OfferStatus::Draft, $offer->fresh()->status);
        $this->assertSame(PriceSource::Base, $offer->fresh()->items->first()->price_source);
    }

    public function test_a_cleared_price_stays_blocked_and_a_typed_zero_is_sent(): void
    {
        foreach (['' => [OfferStatus::Draft, PriceSource::Base], '0' => [OfferStatus::Sent, PriceSource::Manual]] as $value => [$status, $source]) {
            $offer = $this->draftOffer();
            Livewire::actingAs($this->salesManager)->test(OfferForm::class, ['offer' => $offer])
                ->set('lines.0.unit_price', $value)
                ->call('sendDraft');
            $fresh = $offer->fresh();
            $this->assertSame($status, $fresh->status, "price '{$value}'");
            $this->assertSame($source, $fresh->items->first()->price_source, "price '{$value}'");
        }
    }

    public function test_order_accept_actions_called_directly_are_refused(): void
    {
        $order = $this->newOrder(null, [[$this->printer, 1], [$this->free, 1]]);

        Livewire::actingAs($this->admin)->test(OrderForm::class, ['order' => $order])->call('acceptOrder');
        $this->assertSame(OrderStatus::New, $order->fresh()->status);

        Livewire::actingAs($this->admin)->test(OrderForm::class, ['order' => $order])->call('acceptOverCredit', '', 'QA reason long enough');
        $this->assertSame(OrderStatus::New, $order->fresh()->status);

        $this->assertSame(1, UnpricedLines::count($order->fresh()->items));
    }
}
