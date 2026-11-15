<?php

namespace Tests\Feature\Orders;

use App\Enums\ContractType;
use App\Enums\OrderStatus;
use App\Enums\SyncState;
use App\Livewire\Crm\Orders\Create;
use App\Livewire\Crm\Orders\Form;
use App\Livewire\Crm\Orders\Index;
use App\Livewire\Crm\Orders\Show;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\Order;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\OrderWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The Orders screens (mockup orders-and-contracts.html, user decisions 2026-10-21): two-step New order, the editor,
 * the order page and its commands, list + quick view, role scope, print/PDF.
 */
class OrderPagesTest extends TestCase
{
    use OrderFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
    }

    public function test_step_one_validates_previews_the_contract_and_creates_the_order_with_its_contract(): void
    {
        Livewire::actingAs($this->salesManager)->test(Create::class)
            ->set('paymentTermsDays', '400')
            ->call('continueToLines')
            ->assertHasErrors(['companyId' => 'required', 'paymentTermsDays'])
            ->assertSee('data-error-summary', false)
            ->set('clientSearch', 'Sa')
            ->assertSee('data-min-chars', false)
            ->set('clientSearch', 'Samarqand')
            ->assertSee('Samarqand Agro')
            ->call('selectClient', $this->annualClient->id)
            ->assertSet('contactUserId', $this->contact->id)
            ->assertSet('language', 'ru')
            ->assertSet('paymentTermsDays', '14')
            ->assertSee(['data-contract-preview="issue"', __('orders.contract.preview_annual_first', ['year' => now()->year, 'number' => '1/'.now()->year])], false)
            ->call('continueToLines')
            ->assertHasNoErrors()
            ->assertReturned(fn (string $url): bool => str_ends_with($url, '/edit'));

        $order = Order::sole();
        $this->assertSame(OrderStatus::New, $order->status);
        $this->assertSame('1/'.now()->year, $order->salesContract->number);

        Livewire::actingAs($this->salesManager)->test(Create::class)
            ->call('selectClient', $this->annualClient->id)
            ->assertSee('data-contract-preview="reuse"', false);
    }

    public function test_step_one_asks_for_the_contract_type_when_the_card_has_none(): void
    {
        $client = Company::factory()->withoutContractType()->create(['price_type_id' => $this->priceType->id]);

        Livewire::actingAs($this->operator)->test(Create::class)
            ->call('selectClient', $client->id)
            ->assertSee('data-contract-type-missing', false)
            ->call('continueToLines')
            ->assertHasErrors(['contractType' => 'required'])
            ->set('contractType', 'per_order')
            ->call('continueToLines')
            ->assertHasNoErrors();

        $this->assertSame(ContractType::PerOrder, $client->fresh()->contract_type);
    }

    public function test_the_editor_adds_lines_with_stock_hints_saves_and_accepts_with_the_reservation_summary(): void
    {
        $order = $this->newOrder();

        $component = Livewire::actingAs($this->operator)->test(Form::class, ['order' => $order])
            ->assertSee(['data-header-summary', 'data-summary-contract'], false)
            ->assertSee($order->salesContract->number)
            ->set('productSearch', 'HP-')
            ->assertSee(['data-stock="ok"', 'data-stock="none"'], false)
            ->call('addProduct', $this->printer->id)
            ->call('addProduct', $this->printer->id)
            ->call('addProduct', $this->toner->id)
            ->assertSet('lines.0.qty', '2')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(2, $order->items()->count());

        $dialog = $component->instance()->prepareAccept(app(OrderWorkflow::class))['dialog'];
        $this->assertSame([[__('orders.accept.reserved_full'), '1'], [__('orders.accept.short_count'), '1'], [__('orders.accept.services'), '0']], $dialog['summary']);
        $this->assertCount(1, $dialog['warnings']);

        $component->call('acceptOrder', $dialog['signature'])->assertRedirect(route('crm.orders.show', $order));
        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);

        // Accepted: lines are locked, the editor sends you to the read-only page.
        Livewire::actingAs($this->operator)->test(Form::class, ['order' => $order->fresh()])->assertRedirect(route('crm.orders.show', $order));
    }

    public function test_accept_from_the_page_reports_changed_stock_and_keeps_the_dialog_open(): void
    {
        $order = $this->newOrder($this->annualClient, [[$this->printer, 4]]);
        $component = Livewire::actingAs($this->operator)->test(Show::class, ['order' => $order])->assertRedirect(route('crm.orders.edit', $order));

        $component = Livewire::actingAs($this->operator)->test(Index::class, ['order' => $order->id])->set('selected', $order->id);
        $signature = $component->instance()->prepareAccept(app(OrderWorkflow::class))['dialog']['signature'];
        $this->acceptedOrder($this->perOrderClient, [[$this->printer, 2]]);

        $result = $component->instance()->acceptOrder(app(OrderWorkflow::class), $signature);
        $this->assertTrue($result['changed']);
        $this->assertSame('1', $result['dialog']['summary'][1][1]);
        $this->assertSame(OrderStatus::New, $order->fresh()->status);

        $this->assertNull($component->instance()->acceptOrder(app(OrderWorkflow::class), $result['dialog']['signature']));
        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);
    }

    public function test_the_page_shows_short_lines_contract_and_cancel_with_a_required_reason(): void
    {
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 1], [$this->toner, 2]]);

        Livewire::actingAs($this->operator)->test(Show::class, ['order' => $order])
            ->assertSee(['data-short-badge', 'data-short-pill', 'data-backorder-note', 'data-stock-section', 'data-action="cancel"'], false)
            ->assertDontSee(['data-action="deliver"', 'data-action="complete"'], false)
            ->assertSee([$order->salesContract->printedLabel(), __('orders.lines.short'), __('orders.one_c.not_connected')])
            ->call('cancelOrder', '')
            ->assertReturned(__('crm.confirm.reason_required'))
            ->call('cancelOrder', 'Mijoz rad etdi')
            ->assertReturned(null)
            ->assertSee([__('orders.lines.was_short'), 'Mijoz rad etdi', __('orders.flash.cancelled')]);

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
    }

    public function test_a_cancelled_order_1c_had_reminds_to_cancel_it_in_1c_by_hand(): void
    {
        $order = $this->acceptedOrder();
        Order::whereKey($order->id)->update(['external_1c_id' => 'ZK-1', 'external_1c_number' => 'ЗК-000001', 'sync_state' => SyncState::Synced->value]);

        Livewire::actingAs($this->operator)->test(Show::class, ['order' => $order->fresh()])
            ->call('cancelOrder', 'Sabab')
            ->assertSee(['data-cancel-in-1c', 'data-history-cancel-in-1c'], false)
            ->assertSee(__('orders.flash.cancelled_cancel_in_1c'));
    }

    public function test_mark_as_delivered_is_gone_and_only_a_service_only_order_gets_mark_as_completed(): void
    {
        $goods = $this->acceptedOrder($this->annualClient, [[$this->toner, 2]]);

        $this->actingAs($this->operator)->get(route('crm.orders.show', $goods))
            ->assertOk()
            ->assertDontSee(['data-action="deliver"', 'data-action="complete"'], false);
        Livewire::actingAs($this->operator)->test(Show::class, ['order' => $goods])->call('completeOrder')->assertReturned(__('orders.errors.has_goods'));
        $this->assertSame(OrderStatus::Accepted, $goods->fresh()->status);

        $service = $this->service;
        $servicesOnly = $this->acceptedOrder($this->annualClient, [[$service, 3]]);

        $this->actingAs($this->operator)->get(route('crm.orders.show', $servicesOnly))->assertOk()->assertSee('data-action="complete"', false);
        Livewire::actingAs($this->operator)->test(Show::class, ['order' => $servicesOnly])->call('completeOrder')->assertReturned(null)
            ->assertSee(__('orders.flash.completed'));
        $this->assertSame(OrderStatus::Delivered, $servicesOnly->fresh()->status);
    }

    public function test_cancel_is_disabled_with_the_reason_while_a_client_invoice_exists(): void
    {
        $order = $this->acceptedOrder();
        ClientInvoice::factory()->create(['order_id' => $order->id, 'company_id' => $order->company_id]);

        $this->actingAs($this->operator)->get(route('crm.orders.show', $order))->assertSee('data-cancel-blocked', false);
    }

    public function test_scope_per_role(): void
    {
        $own = $this->newOrder($this->annualClient, [], $this->operator);          // managed by salesManager
        $foreign = $this->newOrder($this->perOrderClient, [], $this->operator);    // managed by otherManager
        $authored = $this->newOrder($this->perOrderClient, [], $this->salesManager); // created by salesManager

        foreach ([$this->admin, $this->operator, $this->finance] as $user) {
            $this->assertSame(3, Order::visibleTo($user)->count());
        }

        $this->assertEqualsCanonicalizing([$own->id, $authored->id], Order::visibleTo($this->salesManager)->pluck('id')->all());
        $this->actingAs($this->salesManager)->get(route('crm.orders.show', $foreign))->assertNotFound();
        $this->actingAs($this->salesManager)->get(route('crm.orders.print', $foreign))->assertNotFound();

        $this->actingAs($this->courier)->get(route('crm.orders'))->assertForbidden();

        // Finance: view and print only.
        $accepted = app(OrderWorkflow::class)->accept($this->newOrder(null, [[$this->printer, 1]]), $this->operator);
        $this->actingAs($this->finance)->get(route('crm.orders'))->assertOk()->assertDontSee('data-action="new-order"', false);
        $this->actingAs($this->finance)->get(route('crm.orders.create'))->assertForbidden();
        $this->actingAs($this->finance)->get(route('crm.orders.edit', $own))->assertForbidden();
        $this->actingAs($this->finance)->get(route('crm.orders.show', $accepted))->assertOk()
            ->assertSee(['data-action="print"', 'data-action="pdf"'], false)
            ->assertDontSee(['data-action="complete"', 'data-action="cancel"', 'data-action="accept"'], false);
        $this->actingAs($this->finance)->get(route('crm.orders.show', $own))->assertOk()->assertDontSee('data-action="edit"', false);

        Livewire::actingAs($this->finance)->test(Show::class, ['order' => $accepted])->call('completeOrder')->assertForbidden();
    }

    public function test_the_list_searches_from_3_characters_filters_and_hides_the_manager_column_for_sales_managers(): void
    {
        $plain = $this->newOrder($this->annualClient, [[$this->printer, 1]]);
        $short = $this->acceptedOrder($this->perOrderClient, [[$this->toner, 2]]);
        $problem = $this->acceptedOrder($this->annualClient, [[$this->printer, 1]]);
        Order::whereKey($problem->id)->update(['sync_state' => SyncState::Failed->value, 'external_1c_number' => 'ЗК-555']);

        Livewire::actingAs($this->operator)->test(Index::class)
            ->assertSee([$plain->number, $short->number, $problem->number])
            ->set('search', 'NA')
            ->assertSee('data-min-chars', false)->assertSee($plain->number)
            ->set('search', 'NAVOIY')
            ->assertSee($short->number)->assertDontSee($plain->number)
            ->set('search', '308111')
            ->assertSee($short->number)->assertDontSee($plain->number)
            ->set('search', $short->salesContract->number)
            ->assertSee($short->number)->assertDontSee($plain->number)
            ->set('search', 'ЗК-555')
            ->assertSee($problem->number)->assertDontSee($short->number)
            ->set('search', '')
            ->call('filterByStatus', 'backorder')
            ->assertSee($short->number)->assertDontSee([$plain->number, $problem->number])
            ->call('filterByStatus', '1c-problem')
            ->assertSee($problem->number)->assertDontSee($short->number)
            ->call('filterByStatus', 'new')
            ->assertSee($plain->number)->assertDontSee($short->number)
            ->set('status', '')
            ->set('contract', (string) $short->sales_contract_id)
            ->assertSee($short->number)->assertDontSee($plain->number)
            ->assertSee(__('orders.columns.manager'));

        Livewire::actingAs($this->salesManager)->test(Index::class)->assertDontSee(__('orders.columns.manager'));
    }

    public function test_the_quick_view_opens_over_the_list_only_for_visible_orders(): void
    {
        $order = $this->acceptedOrder();
        $foreign = $this->newOrder($this->perOrderClient);

        Livewire::actingAs($this->operator)->test(Index::class)
            ->call('openOrder', $order->id)
            ->assertSee(['data-quick-view', 'data-action="open-full-page"', 'data-action="cancel"'], false)
            ->assertSet('selected', $order->id)
            ->call('closeOrder')
            ->assertDontSee('data-quick-view', false);

        Livewire::actingAs($this->salesManager)->withQueryParams(['order' => $foreign->id])->test(Index::class)
            ->assertDontSee('data-quick-view', false);
    }

    public function test_print_and_pdf_show_the_contract_in_the_order_language_and_only_cancelled_gets_a_watermark(): void
    {
        $order = $this->acceptedOrder();
        $contract = $order->salesContract;
        $this->assertSame('ru', $order->language);

        $this->actingAs($this->operator)->get(route('crm.orders.print', $order))->assertOk()
            ->assertSee(__('order_document.contract_line', ['number' => $contract->number, 'date' => $contract->contract_date->format('d.m.Y')], 'ru'))
            ->assertSee('Заказ № '.$order->number, false)
            ->assertDontSee('data-watermark', false)
            ->assertDontSee($order->id);

        app(OrderWorkflow::class)->cancel($order, $this->operator, 'Ichki sabab matni');
        $this->actingAs($this->operator)->get(route('crm.orders.print', $order))
            ->assertSee(['data-watermark', 'ОТМЕНЁН'], false)
            ->assertDontSee('Ichki sabab matni');

        $this->actingAs($this->finance)->get(route('crm.orders.pdf', $order))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename="'.$order->number.'.pdf"');
    }

    public function test_the_order_timeline_and_offer_page_link_to_each_other(): void
    {
        $offers = app(OfferWorkflow::class);
        $offer = $offers->send($offers->create($this->operator, ['company_id' => $this->annualClient->id], [['product_id' => $this->printer->id, 'qty' => 1]]), $this->operator);
        $order = $offers->accept($offer, $this->operator);

        $this->actingAs($this->operator)->get(route('crm.orders.edit', $order))->assertOk()
            ->assertSee(route('crm.offers.show', $offer), false);
        $this->actingAs($this->operator)->get(route('crm.offers.show', $offer))
            ->assertSee(route('crm.orders.show', $order), false);
        // Finance can't open offers: the source is plain text.
        $this->actingAs($this->finance)->get(route('crm.orders.show', $order))->assertOk()
            ->assertSee($offer->number)->assertDontSee(route('crm.offers.show', $offer), false);
    }

    public function test_search_matches_cyrillic_1c_and_contract_numbers_typed_in_lower_case(): void
    {
        $order = $this->acceptedOrder();
        $other = $this->acceptedOrder($this->perOrderClient);
        Order::whereKey($order->id)->update(['external_1c_number' => 'ЗК-000379']);

        Livewire::actingAs($this->operator)->test(Index::class)
            ->set('search', 'зк-000379')
            ->assertSee($order->number)
            ->assertDontSee($other->number);
    }

    public function test_quick_view_client_and_source_offer_links_are_44px_tap_targets_on_phones(): void
    {
        $offers = app(OfferWorkflow::class);
        $offer = $offers->send($offers->create($this->operator, ['company_id' => $this->annualClient->id], [['product_id' => $this->printer->id, 'qty' => 1]]), $this->operator);
        $order = $offers->accept($offer, $this->operator);

        $html = Livewire::actingAs($this->operator)->test(Index::class)->call('openOrder', $order->id)->html();

        foreach (['data-client-link', 'data-offer-link'] as $marker) {
            $this->assertMatchesRegularExpression('/<a [^>]*class="[^"]*\bmin-h-11\b[^"]*"[^>]*'.$marker.'/', $html, "{$marker} must be at least 44px tall on phones.");
        }
    }

    public function test_the_accept_dialog_error_can_take_focus_when_stock_changed(): void
    {
        $order = $this->newOrder($this->annualClient);

        $this->actingAs($this->operator)->get(route('crm.orders.edit', $order))->assertOk()
            ->assertSee('role="alert" tabindex="-1" data-confirm-error', false)
            // The Accept button hands itself to the dialog, so Cancel can focus it again after the re-render.
            ->assertSee('crmAcceptOrder($wire, $el)', false);
    }

    public function test_step_one_price_type_error_uses_order_wording(): void
    {
        $client = Company::factory()->create(['price_type_id' => null]);

        Livewire::actingAs($this->operator)->test(Create::class)
            ->call('selectClient', $client->id)
            ->assertSee(__('orders.errors.price_type_missing'))
            ->call('continueToLines')
            ->assertHasErrors(['priceTypeId' => 'required'])
            ->assertSee(__('orders.errors.price_type_required'));
    }
}
