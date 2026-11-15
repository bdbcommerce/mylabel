<?php

namespace Tests\Feature\Orders;

use App\Models\Offer;
use App\Models\OfferTemplate;
use App\Models\Order;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\OrderDocument;
use App\Services\Documents\OrderWorkflow;
use App\Services\Settings\CompanyDetails;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Order print/PDF follow a template (user, 2026-10-24): the source offer's template, else the default one, else the
 * original look (#1E3A8A, Company details logo, fixed columns). The template gives accent, logo and row settings;
 * the order's own texts (title, contract line, terms) stay.
 */
class OrderDocumentTemplateTest extends TestCase
{
    use OrderFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();

        Storage::fake('public');
        Storage::disk('public')->put('company/logo.png', 'company-logo');
        Storage::disk('public')->put('offer-templates/red-logo.png', 'template-logo');
        CompanyDetails::save(['legal_name' => '"MYLABEL TRADE" MChJ', 'tax_id' => '305123456', 'director_name' => 'Rustam Aliyev', 'logo_path' => 'company/logo.png']);
    }

    private function orderFromOffer(OfferTemplate $template): Order
    {
        $offers = app(OfferWorkflow::class);
        $offer = $offers->send($offers->create($this->operator, ['company_id' => $this->annualClient->id, 'offer_template_id' => $template->id], [
            ['product_id' => $this->printer->id, 'qty' => 1],
        ]), $this->operator);

        return $offers->accept($offer, $this->operator)->fresh();
    }

    private function redTemplate(): OfferTemplate
    {
        return OfferTemplate::factory()->create([
            'accent_color' => '#BE123C',
            'logo_path' => 'offer-templates/red-logo.png',
            'columns' => [...OfferTemplate::COLUMNS, 'sku' => false, 'vat' => true, 'price_vat' => 'both', 'amount_vat' => 'excl'],
        ]);
    }

    public function test_without_any_template_the_order_keeps_its_original_look(): void
    {
        $order = $this->acceptedOrder();

        $this->assertNull(OrderDocument::template($order));
        $this->actingAs($this->operator)->get(route('crm.orders.print', $order))->assertOk()
            ->assertSee(['data-line-columns="n,name_sku,qty,unit,price,sum"', 'background: #1E3A8A', Storage::disk('public')->url('company/logo.png')], false)
            ->assertSeeInOrder(['HP LaserJet Pro M404dn', 'HP-W1A53A'])
            ->assertDontSee('без НДС');
        $this->actingAs($this->operator)->get(route('crm.orders.pdf', $order))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_an_order_from_an_offer_uses_that_offers_template_accent_logo_and_columns(): void
    {
        OfferTemplate::factory()->asDefault()->create(['accent_color' => '#0F766E']);
        $order = $this->orderFromOffer($this->redTemplate());
        $contract = $order->salesContract;

        $this->actingAs($this->operator)->get(route('crm.orders.print', $order))->assertOk()
            ->assertSee([
                'data-line-columns="n,name,unit,qty,price_excl,price,sum_excl,vat"',
                'background: #BE123C',
                Storage::disk('public')->url('offer-templates/red-logo.png'),
                'Цена без НДС, сум', 'Цена с НДС, сум', 'Сумма без НДС, сум', 'в т.ч. НДС',
                __('order_document.contract_line', ['number' => $contract->number, 'date' => $contract->contract_date->format('d.m.Y')], 'ru'),
                'Заказ № '.$order->number,
            ], false)
            ->assertDontSee(['#0F766E', 'background: #1E3A8A', Storage::disk('public')->url('company/logo.png'), 'Сумма с НДС, сум'], false);
        $this->actingAs($this->finance)->get(route('crm.orders.pdf', $order))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_a_cancelled_templated_order_keeps_its_watermark_title_and_total_label(): void
    {
        $order = $this->orderFromOffer($this->redTemplate());
        app(OrderWorkflow::class)->cancel($order, $this->operator, 'Client changed plans');

        $this->actingAs($this->operator)->get(route('crm.orders.print', $order->fresh()))->assertOk()
            ->assertSee(['data-watermark', 'ОТМЕНЁН', 'background: #BE123C', 'Заказ № '.$order->number, 'Итого с НДС'], false);
    }

    public function test_the_order_renders_the_template_as_it_currently_is(): void
    {
        $template = $this->redTemplate();
        $order = $this->orderFromOffer($template);
        $template->forceFill(['accent_color' => '#111827', 'columns' => OfferTemplate::COLUMNS])->save();

        $this->actingAs($this->operator)->get(route('crm.orders.print', $order))->assertOk()
            ->assertSee(['background: #111827', 'data-line-columns="n,sku,name,unit,qty,price,sum"'], false)
            ->assertDontSee('#BE123C', false);
    }

    public function test_a_direct_order_uses_the_default_template_with_the_company_logo_as_fallback(): void
    {
        OfferTemplate::factory()->asDefault()->create(['accent_color' => '#0F766E', 'columns' => [...OfferTemplate::COLUMNS, 'amount_vat' => 'both']]);
        $order = $this->acceptedOrder();

        $this->actingAs($this->operator)->get(route('crm.orders.print', $order))->assertOk()
            ->assertSee(['data-line-columns="n,sku,name,unit,qty,price,sum_excl,sum"', 'background: #0F766E', Storage::disk('public')->url('company/logo.png')], false)
            ->assertDontSee('background: #1E3A8A', false);
    }

    public function test_an_offer_without_a_template_falls_back_to_the_default_template(): void
    {
        $order = $this->orderFromOffer($this->redTemplate());
        Offer::whereKey($order->offer_id)->update(['offer_template_id' => null]);
        OfferTemplate::factory()->asDefault()->create(['accent_color' => '#0F766E']);

        $this->actingAs($this->operator)->get(route('crm.orders.print', $order->fresh()))->assertOk()
            ->assertSee('background: #0F766E', false)
            ->assertDontSee('#BE123C', false);
    }

    public function test_the_discount_column_needs_the_template_toggle_and_a_discounted_line(): void
    {
        $template = OfferTemplate::factory()->asDefault()->create();
        $order = $this->newOrder();
        app(OrderWorkflow::class)->update($order, $this->operator, ['contact_user_id' => $order->contact_user_id], [
            ['product_id' => $this->printer->id, 'qty' => 1, 'discount_pct' => 10],
        ]);

        $this->actingAs($this->operator)->get(route('crm.orders.print', $order))
            ->assertSee('data-line-columns="n,sku,name,unit,qty,price,discount,sum"', false);

        $template->forceFill(['columns' => [...OfferTemplate::COLUMNS, 'discount' => false]])->save();
        $this->actingAs($this->operator)->get(route('crm.orders.print', $order))
            ->assertSee('data-line-columns="n,sku,name,unit,qty,price,sum"', false);
    }
}
