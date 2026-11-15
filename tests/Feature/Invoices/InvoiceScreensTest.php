<?php

namespace Tests\Feature\Invoices;

use App\Enums\ClientInvoiceStatus;
use App\Livewire\Crm\Deliveries\Show as DeliveryShow;
use App\Livewire\Crm\Invoices\Index;
use App\Livewire\Crm\Invoices\Show;
use App\Livewire\Crm\Orders\Show as OrderShow;
use App\Models\ClientInvoice;
use App\Models\User;
use App\Services\Documents\DeliveryWorkflow;
use App\Services\Documents\OrderWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S11 spec §1–§3, §11: invoices list, To be invoiced queue, quick view, invoice page (draft editing, issue, delete,
 * cancel), the order panel section, the delivery page section, the sidebar item and badge, and 360px markup.
 */
class InvoiceScreensTest extends TestCase
{
    use InvoiceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        Queue::fake();
    }

    public function test_list_search_chips_quick_view_and_phone_cards(): void
    {
        $issued = $this->issuedInvoice($this->deliver($this->mixedOrder(), $this->printer, 1));
        $draft = $this->workflow()->createForDelivery($this->deliver($this->mixedOrder(), $this->printer, 1), $this->finance);

        Livewire::actingAs($this->finance)->test(Index::class)
            ->assertSee([$issued->number, __('invoices.draft_label'), 'data-chip="to_bill"', 'data-chip="overdue"', 'data-chip="1c_problem"', 'data-chip="1c_waiting"'], false)
            // Phones: cards below 56rem of list width, one select instead of chips, 44px targets.
            ->assertSee(['divide-y divide-line @4xl:hidden', 'hidden @4xl:block', 'sm:hidden', 'min-h-11'], false)
            ->set('search', 'zz')
            ->assertSee(__('crm.offer_editor.min_chars'))
            ->set('search', substr($issued->number, -6))
            ->assertSee($issued->number)
            ->assertDontSee('data-invoice-link="'.$draft->id.'"', false)
            ->set('search', '')
            ->call('filterByStatus', 'draft')
            ->assertSee('data-invoice-link="'.$draft->id.'"', false)
            ->assertDontSee('data-invoice-link="'.$issued->id.'"', false)
            ->call('filterByStatus', '')
            ->call('openInvoice', $issued->id)
            ->assertSet('selected', $issued->id)
            ->assertSee(['data-quick-view', 'data-action="open-full-page"'], false);
    }

    public function test_overdue_filter_and_badge(): void
    {
        $invoice = $this->issuedInvoice($this->deliver($this->mixedOrder(), $this->printer, 1));
        $invoice->forceFill(['due_date' => today()->subDays(9)])->save();

        Livewire::actingAs($this->finance)->test(Index::class)
            ->call('toggleFilter', 'overdue')
            ->assertSee([$invoice->number, __('invoices.overdue_short'), trans_choice('invoices.due.overdue_days', 9, ['count' => 9])]);

        $this->assertSame(9, $invoice->fresh()->overdueDays());
    }

    public function test_the_to_bill_queue_creates_the_draft_and_opens_it(): void
    {
        $delivery = $this->deliver($this->mixedOrder(), $this->printer, 2);
        $serviceOrder = $this->serviceOnlyOrder();

        $component = Livewire::actingAs($this->finance)->test(Index::class)
            ->call('toggleFilter', 'to_bill')
            ->assertSee(['data-to-bill="delivery"', 'data-to-bill="service_only"', $delivery->number, $serviceOrder->number], false)
            ->call('createDeliveryInvoice', $delivery->id);

        $invoice = ClientInvoice::where('delivery_id', $delivery->id)->sole();
        $component->assertRedirect(route('crm.invoices.show', $invoice));

        Livewire::actingAs($this->finance)->test(Index::class)
            ->call('toggleFilter', 'to_bill')
            ->call('createDeliveryInvoice', $delivery->id)
            ->assertSet('invoiceConflictId', $invoice->id)
            ->assertSee('data-invoice-conflict', false);

        Livewire::actingAs($this->operator)->test(Index::class)
            ->call('toggleFilter', 'to_bill')
            ->assertSet('filter', '');
    }

    public function test_the_draft_page_edits_ticks_and_due_date_and_issues(): void
    {
        $draft = $this->workflow()->createForDelivery($this->deliver($this->mixedOrder(), $this->printer, 1), $this->finance);
        $serviceLine = $draft->order->items()->where('product_id', $this->service->id)->value('id');

        $page = Livewire::actingAs($this->finance)->test(Show::class, ['invoice' => $draft])
            ->assertSee(['data-sticky-bar', 'data-service-tick="'.$serviceLine.'"', 'data-unsaved-guard', 'invoice-due-date'], false)
            ->assertSet('services', [$serviceLine])
            ->set('services', [])
            ->assertSee('data-unsaved', false)
            ->set('dueDate', today()->subDay()->toDateString())
            ->call('save')
            ->assertHasErrors('dueDate')
            ->set('dueDate', today()->addDays(20)->toDateString())
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee(__('invoices.flash.saved'));

        $this->assertEquals(6_900_000, (float) $draft->fresh()->total);
        $this->assertTrue($draft->fresh()->due_date_manual);

        $page->call('prepareIssue')->assertHasNoErrors()
            ->call('issueInvoice', '')
            ->assertSee(__('invoices.issue.flash', ['number' => $draft->fresh()->number]))
            ->assertDontSee('data-sticky-bar', false);
        $this->assertSame(ClientInvoiceStatus::Issued, $draft->fresh()->status);
    }

    public function test_delete_draft_returns_to_the_order_and_cancel_needs_a_reason(): void
    {
        $order = $this->mixedOrder();
        $draft = $this->workflow()->createForDelivery($this->deliver($order, $this->printer, 1), $this->finance);

        Livewire::actingAs($this->finance)->test(Show::class, ['invoice' => $draft])
            ->call('deleteInvoice')
            ->assertRedirect(route('crm.orders.show', $order));

        $invoice = $this->issuedInvoice($draft->delivery);
        Livewire::actingAs($this->finance)->test(Show::class, ['invoice' => $invoice])
            ->assertSee('data-action="cancel"', false)
            ->call('cancelInvoice', '')
            ->assertReturned(__('crm.confirm.reason_required'))
            ->call('cancelInvoice', 'Wrong client')
            ->assertSee(__('invoices.cancel.flash'));

        $this->assertSame(ClientInvoiceStatus::Cancelled, $invoice->fresh()->status);
    }

    public function test_the_d3_lock_shows_on_the_draft_of_the_delivery_that_completes_the_order(): void
    {
        $order = $this->mixedOrder();
        $first = $this->workflow()->createForDelivery($this->deliver($order, $this->printer, 2), $this->finance);
        $this->workflow()->updateDraft($first, $this->finance, ['services' => []]);
        $this->workflow()->issue($first, $this->finance);
        $last = $this->workflow()->createForDelivery($this->deliver($order, $this->printer, 1), $this->finance);

        Livewire::actingAs($this->finance)->test(Show::class, ['invoice' => $last])
            ->assertSee(['data-services-locked-hint', __('invoices.lines.locked_chip')], false)
            ->assertDontSee('data-service-tick=', false);
    }

    public function test_the_order_panel_section_for_finance_and_viewers(): void
    {
        $order = $this->mixedOrder();
        $pending = app(DeliveryWorkflow::class)->create($order->fresh(), $this->operator, ['lines' => [['order_item_id' => $order->items()->where('product_id', $this->printer->id)->value('id'), 'qty' => 1]], 'method' => 'pickup'])['delivery'];
        $refused = $this->deliver($order, $this->printer, 1, 0);
        $billable = $this->deliver($order, $this->printer, 1);

        $page = Livewire::actingAs($this->finance)->test(OrderShow::class, ['order' => $order])
            ->assertSee(['data-order-invoices', 'data-delivery-billing="pending"', 'data-delivery-billing="nothing_accepted"', 'data-delivery-billing="billable"', 'data-action="create-invoice"', 'data-services-locked-next'], false)
            ->assertSee([$pending->number, $refused->number, __('invoices.order.pending'), __('invoices.order.nothing_accepted')]);

        $page->call('createDeliveryInvoice', $billable->id);
        $invoice = ClientInvoice::where('delivery_id', $billable->id)->sole();
        $page->assertRedirect(route('crm.invoices.show', $invoice));

        Livewire::actingAs($this->operator)->test(OrderShow::class, ['order' => $order])
            ->assertSee(['data-delivery-billing="billed"', __('invoices.draft_label')], false)
            ->assertDontSee('data-action="create-invoice"', false);

        $this->actingAs(User::factory()->create()->assignRole('purchase-manager'))->get(route('crm.orders.show', $order))->assertForbidden();
    }

    public function test_service_only_order_section_before_and_after_completion(): void
    {
        $order = $this->acceptedOrder($this->annualClient, [[$this->service, 1]]);

        Livewire::actingAs($this->finance)->test(OrderShow::class, ['order' => $order])
            ->assertSee('data-awaiting-completion', false)
            ->assertDontSee('data-action="create-service-invoice"', false);

        app(OrderWorkflow::class)->complete($order, $this->operator);

        Livewire::actingAs($this->finance)->test(OrderShow::class, ['order' => $order->fresh()])
            ->assertSee('data-action="create-service-invoice"', false)
            ->call('createServicesInvoice', $order->id)
            ->assertRedirect();

        $this->assertSame(1, ClientInvoice::where('order_id', $order->id)->whereNull('delivery_id')->count());
    }

    public function test_remaining_services_button(): void
    {
        $order = $this->mixedOrder();
        $draft = $this->workflow()->createForDelivery($this->deliver($order, $this->printer, 2), $this->finance);
        $this->workflow()->updateDraft($draft, $this->finance, ['services' => []]);
        $this->workflow()->issue($draft, $this->finance);
        app(OrderWorkflow::class)->closeRemaining($order->fresh(), $this->operator, 'Client keeps 2');

        Livewire::actingAs($this->finance)->test(OrderShow::class, ['order' => $order->fresh()])
            ->assertSee('data-action="create-remaining-invoice"', false)
            ->call('createServicesInvoice', $order->id)
            ->assertRedirect();
    }

    public function test_the_delivery_page_section_and_admin_command(): void
    {
        $delivery = $this->deliver($this->mixedOrder(), $this->printer, 1);

        Livewire::actingAs($this->admin)->test(DeliveryShow::class, ['delivery' => $delivery])
            ->assertSee(['data-delivery-invoice', __('invoices.delivery.none'), 'data-action="create-invoice"'], false)
            ->assertDontSee('soʻm');

        Livewire::actingAs($this->operator)->test(DeliveryShow::class, ['delivery' => $delivery])
            ->assertSee('data-delivery-invoice', false)
            ->assertDontSee('data-action="create-invoice"', false);

        $invoice = $this->issuedInvoice($delivery);
        Livewire::actingAs($this->admin)->test(DeliveryShow::class, ['delivery' => $delivery->fresh()])
            ->assertSee($invoice->number)
            ->assertDontSee('data-action="create-invoice"', false);
    }

    public function test_sidebar_item_is_live_and_finance_gets_the_badge(): void
    {
        $this->deliver($this->mixedOrder(), $this->printer, 1);

        $this->actingAs($this->finance)->get(route('crm.invoices'))->assertOk()
            ->assertSee('href="'.route('crm.invoices').'"', false)
            ->assertSee('data-nav-badge="invoices"', false);

        $this->actingAs($this->operator)->get(route('crm.invoices'))->assertOk()
            ->assertDontSee('data-nav-badge="invoices"', false);

        $this->actingAs($this->courier)->get(route('crm.deliveries'))->assertOk()
            ->assertDontSee('href="'.route('crm.invoices').'"', false);
    }

    public function test_qa_m1_the_services_group_row_spans_exactly_the_visible_columns(): void
    {
        $invoice = $this->issuedInvoice($this->deliver($this->mixedOrder(), $this->printer, 1));

        $this->actingAs($this->finance)->get(route('crm.invoices.show', $invoice))->assertOk()
            ->assertSee(['colspan="4" class="@md:hidden', 'colspan="5" class="hidden @md:table-cell @xl:hidden', 'colspan="6" class="hidden @xl:table-cell'], false)
            ->assertDontSee('<colgroup>', false);
    }

    public function test_qa_m2_an_automatic_due_date_shows_the_date_issue_would_set_today(): void
    {
        $this->travelTo(now()->subDays(20));
        $draft = $this->workflow()->createForDelivery($this->deliver($this->mixedOrder(), $this->printer, 1), $this->finance);
        $this->travelBack();

        Livewire::actingAs($this->finance)->test(Show::class, ['invoice' => $draft->fresh()])
            ->assertSet('dueDate', today()->addDays(14)->toDateString())
            ->call('save')
            ->assertHasNoErrors();
        $this->assertFalse($draft->fresh()->due_date_manual, 'An untouched date stays automatic.');

        $preview = $this->workflow()->issuePreview($draft->fresh());
        $this->assertSame(today()->addDays(14)->toDateString(), $preview['due_date']);

        // A hand-picked date that has since passed: saving other fields works, Issue refuses it.
        $draft->forceFill(['due_date' => today()->subDay(), 'due_date_manual' => true])->save();
        $this->assertSame(today()->subDay()->toDateString(), DB::table('client_invoices')->where('id', $draft->id)->value('due_date'));
        Livewire::actingAs($this->finance)->test(Show::class, ['invoice' => $draft->fresh()])
            ->set('notes', 'x')->call('save')->assertHasNoErrors()
            ->call('issueInvoice', '')
            ->assertReturned(__('invoices.errors.due_before_today'));
    }

    public function test_the_invoice_page_works_at_phone_width(): void
    {
        $invoice = $this->issuedInvoice($this->deliver($this->mixedOrder(), $this->printer, 1));

        $this->actingAs($this->finance)->get(route('crm.invoices.show', $invoice))->assertOk()
            // Container-query columns (price below 28rem, VAT below 36rem move under the name), drawer panel, 44px targets.
            ->assertSee(['@container', 'hidden text-right @md:table-cell', 'hidden text-right @xl:table-cell', '@md:hidden', 'doc-panel', 'min-h-11'], false);
    }
}
