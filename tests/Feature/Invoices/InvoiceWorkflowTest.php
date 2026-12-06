<?php

namespace Tests\Feature\Invoices;

use App\Enums\AllocationSource;
use App\Enums\ClientInvoiceStatus;
use App\Enums\CompanyStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\OrderStatus;
use App\Enums\SyncState;
use App\Models\ClientInvoice;
use App\Models\ClientInvoiceItem;
use App\Models\DocumentSequence;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\StockBalance;
use App\Services\Companies\CompanyManager;
use App\Services\Documents\DeliveryAlreadyBilled;
use App\Services\Documents\DeliveryWorkflow;
use App\Services\Documents\InvoiceBilling;
use App\Services\Documents\InvoiceChanged;
use App\Services\Documents\OfferDocument;
use App\Services\Documents\OrderWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Settings\CompanyDetails;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * S11 Part A: client invoice workflow (review §2.1, D1, D3, E1, E9, E11, finding 11).
 */
class InvoiceWorkflowTest extends TestCase
{
    use InvoiceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        Queue::fake();
    }

    private function refused(callable $call, string $message): void
    {
        try {
            $call();
            $this->fail("Expected refusal: {$message}");
        } catch (TransitionNotAllowed $exception) {
            $this->assertSame($message, $exception->getMessage());
        }
    }

    public function test_a_delivery_invoice_copies_the_accepted_lines_and_ticks_services_on_the_first_invoice(): void
    {
        $order = $this->mixedOrder();
        $delivery = $this->deliver($order, $this->printer, 2, 1);

        $invoice = $this->workflow()->createForDelivery($delivery, $this->finance);

        $this->assertSame(ClientInvoiceStatus::Draft, $invoice->status);
        $this->assertNull($invoice->number);
        $this->assertSame($delivery->id, $invoice->delivery_id);
        $this->assertSame($order->sales_contract_id, $invoice->sales_contract_id);
        $this->assertSame($order->language, $invoice->language);

        $goods = $invoice->items()->whereNotNull('delivery_item_id')->sole();
        $deliveryItem = $delivery->items->sole();
        $this->assertEquals(1, (float) $goods->qty);
        $this->assertEquals((float) $deliveryItem->line_total, (float) $goods->line_total);
        $this->assertEquals((float) $deliveryItem->vat_amount, (float) $goods->vat_amount);
        $this->assertEquals(6_900_000, (float) $goods->unit_price);

        $service = $invoice->items()->whereNotNull('billed_service_order_item_id')->sole();
        $this->assertSame($order->items()->where('product_id', $this->service->id)->value('id'), $service->billed_service_order_item_id);
        $this->assertEquals(6_900_000 + 250_000, (float) $invoice->total);
        $this->assertEquals((float) $goods->vat_amount + (float) $service->vat_amount, (float) $invoice->vat_total);
        $this->assertSame(['draft'], $invoice->statusHistory()->pluck('to_status')->all());
    }

    public function test_nothing_accepted_or_pending_is_refused_and_a_delivery_is_billed_once(): void
    {
        $order = $this->mixedOrder();
        $refusedAll = $this->deliver($order, $this->printer, 1, 0);
        $this->refused(fn () => $this->workflow()->createForDelivery($refusedAll, $this->finance), __('invoices.errors.nothing_accepted'));

        $delivery = $this->deliver($order, $this->printer, 1);
        $first = $this->workflow()->createForDelivery($delivery, $this->finance);

        try {
            $this->workflow()->createForDelivery($delivery, $this->finance);
            $this->fail('Billed twice');
        } catch (DeliveryAlreadyBilled $exception) {
            $this->assertTrue($exception->invoice->is($first));
        }

        // The DB guard too: one active invoice per delivery.
        $this->expectException(QueryException::class);
        ClientInvoice::factory()->draft()->create(['company_id' => $order->company_id, 'order_id' => $order->id, 'delivery_id' => $delivery->id]);
    }

    public function test_deleting_or_cancelling_frees_the_delivery_and_its_service_lines(): void
    {
        $order = $this->mixedOrder();
        $delivery = $this->deliver($order, $this->printer, 3);
        $draft = $this->workflow()->createForDelivery($delivery, $this->finance);

        $this->workflow()->deleteDraft($draft, $this->finance);
        $this->assertSoftDeleted($draft);
        $this->assertSame(0, ClientInvoiceItem::whereNotNull('billed_service_order_item_id')->count());
        $this->assertTrue($order->statusHistory()->where('event', DocumentHistoryEvent::InvoiceDraftDeleted)->exists());

        $issued = $this->issuedInvoice($delivery);
        $this->refused(fn () => $this->workflow()->cancel($issued, $this->finance, '  '), __('crm.confirm.reason_required'));
        $cancelled = $this->workflow()->cancel($issued, $this->finance, 'Wrong due date');

        $this->assertSame(ClientInvoiceStatus::Cancelled, $cancelled->status);
        $this->assertSame($this->finance->id, $cancelled->cancelled_by);
        $this->assertNull($cancelled->sync_state, 'A push still waiting is dropped: cancellations are never sent.');
        $this->assertSame('Wrong due date', $cancelled->statusHistory()->where('to_status', 'cancelled')->value('comment'));

        $again = $this->issuedInvoice($delivery);
        $this->assertNotSame($issued->number, $again->number);
        $this->assertSame(1, $again->items()->whereNotNull('billed_service_order_item_id')->count());
    }

    public function test_issue_takes_the_number_due_date_snapshots_and_queues_for_1c(): void
    {
        CompanyDetails::save(['legal_name' => '"MYLABEL TRADE" MChJ', 'tax_id' => '305123456', 'bank_name' => 'Kapitalbank', 'bank_mfo' => '01088', 'bank_account' => '20208000123456789012']);
        $order = $this->mixedOrder();
        $draft = $this->workflow()->createForDelivery($this->deliver($order, $this->printer, 3), $this->finance);

        $this->travel(2)->days();
        $issued = $this->workflow()->issue($draft, $this->finance);

        $this->assertMatchesRegularExpression('/^INV-\d{4}-\d{6}$/', $issued->number);
        $this->assertSame(ClientInvoiceStatus::Issued, $issued->status);
        $this->assertSame(today()->addDays(14)->toDateString(), $issued->due_date->toDateString(), 'D1: the order terms (copied from the card, 14), from the issue day.');
        $this->assertSame('order', $issued->payment_terms_basis);
        $this->assertSame('20208000123456789012', $issued->bank_details['bank_account']);
        $this->assertSame($this->finance->id, $issued->issued_by);
        $this->assertSame(SyncState::Pending, $issued->sync_state);
        $this->assertSame(['draft', 'issued'], $issued->statusHistory()->orderBy('id')->pluck('to_status')->all());

        CompanyDetails::save(['legal_name' => 'Changed', 'bank_account' => '99999999999999999999']);
        $this->assertSame('20208000123456789012', $issued->fresh()->bank_details['bank_account']);
    }

    public function test_d1_due_date_basis_order_then_company_then_the_invoice_date(): void
    {
        $order = $this->mixedOrder();
        $day = today();

        $order->payment_terms_days = 0;
        $this->assertSame(['days' => 0, 'basis' => 'order'], array_diff_key(InvoiceBilling::dueDate($order, $this->annualClient, $day), ['date' => 1]));
        $order->payment_terms_days = null;
        $this->assertSame(14, InvoiceBilling::dueDate($order, $this->annualClient, $day)['days']);
        $this->assertSame('company', InvoiceBilling::dueDate($order, $this->annualClient, $day)['basis']);
        $this->annualClient->payment_terms_days = null;
        $this->assertSame(['days' => 0, 'basis' => 'none'], array_diff_key(InvoiceBilling::dueDate($order, $this->annualClient, $day), ['date' => 1]));
        $this->assertSame($day->toDateString(), InvoiceBilling::dueDate($order, $this->annualClient, $day)['date']->toDateString());
    }

    public function test_a_due_date_picked_on_the_draft_is_kept_and_one_before_today_is_refused(): void
    {
        $draft = $this->workflow()->createForDelivery($this->deliver($this->mixedOrder(), $this->printer, 3), $this->finance);

        $this->refused(fn () => $this->workflow()->updateDraft($draft, $this->finance, ['due_date' => today()->subDay()->toDateString()]), __('invoices.errors.due_before_today'));

        $picked = today()->addDays(30)->toDateString();
        $saved = $this->workflow()->updateDraft($draft, $this->finance, ['due_date' => $picked, 'notes' => 'Call before']);
        $this->assertTrue($saved->due_date_manual);
        $this->assertTrue($saved->statusHistory()->where('event', DocumentHistoryEvent::InvoiceDraftSaved)->exists());

        $this->travel(3)->days();
        $this->assertSame($picked, $this->workflow()->issue($saved, $this->finance)->due_date->toDateString());
    }

    public function test_a_zero_total_goes_straight_to_paid_and_a_blocked_client_may_be_invoiced(): void
    {
        $free = Product::factory()->consumable()->create(['base_price' => 0, 'vat_rate' => 12]);
        ProductPrice::factory()->create(['product_id' => $free->id, 'price_type_id' => $this->priceType->id, 'price' => 0]);
        StockBalance::factory()->create(['product_id' => $free->id, 'warehouse_id' => $this->warehouse->id, 'on_hand' => 5]);
        // A deliberate 0 is typed by hand (price_source manual): an unpriced line can't be accepted (user 2026-12-06).
        $order = app(OrderWorkflow::class)->createDirect($this->operator, ['company_id' => $this->annualClient->id]);
        app(OrderWorkflow::class)->update($order, $this->operator, ['contact_user_id' => $order->contact_user_id], [['product_id' => $free->id, 'qty' => 1, 'unit_price' => '0']]);
        $order = app(OrderWorkflow::class)->accept($order->fresh(), $this->operator)->fresh();
        $draft = $this->workflow()->createForDelivery($this->deliver($order, $free, 1), $this->finance);

        $this->assertTrue($this->workflow()->issuePreview($draft)['zero']);
        $this->assertSame(ClientInvoiceStatus::Paid, $this->workflow()->issue($draft, $this->finance)->status);

        $other = $this->workflow()->createForDelivery($this->deliver($this->mixedOrder(), $this->printer, 1), $this->finance);
        $this->annualClient->update(['status' => CompanyStatus::Blocked]);
        $this->assertTrue($this->workflow()->issuePreview($other)['blocked']);
        $this->assertSame(ClientInvoiceStatus::Issued, $this->workflow()->issue($other, $this->finance)->status);
    }

    public function test_issue_refuses_when_what_would_be_issued_changed_since_the_dialog(): void
    {
        $draft = $this->workflow()->createForDelivery($this->deliver($this->mixedOrder(), $this->printer, 1), $this->finance);
        $signature = $this->workflow()->issuePreview($draft)['signature'];
        $this->workflow()->updateDraft($draft, $this->finance, ['services' => []]);

        $this->expectException(InvoiceChanged::class);
        $this->workflow()->issue($draft, $this->finance, $signature);
    }

    public function test_service_ticks_can_be_moved_to_a_later_delivery_and_each_service_line_is_billed_once(): void
    {
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 5], [$this->service, 1]]);
        $serviceLine = $order->items()->where('product_id', $this->service->id)->value('id');
        $first = $this->workflow()->createForDelivery($this->deliver($order, $this->printer, 1), $this->finance);

        $this->workflow()->updateDraft($first, $this->finance, ['services' => []]);
        $this->assertSame(0, $first->items()->whereNotNull('billed_service_order_item_id')->count());
        $this->workflow()->issue($first, $this->finance);

        // Not the first invoice and not completing the order: services not ticked by default, but may be ticked.
        $second = $this->workflow()->createForDelivery($this->deliver($order, $this->printer, 1), $this->finance);
        $this->assertSame(0, $second->items()->whereNotNull('billed_service_order_item_id')->count());
        $this->workflow()->updateDraft($second, $this->finance, ['services' => [$serviceLine]]);
        $this->assertSame(1, $second->items()->whereNotNull('billed_service_order_item_id')->count());

        $third = $this->workflow()->createForDelivery($this->deliver($order, $this->printer, 1), $this->finance);
        $this->refused(fn () => $this->workflow()->updateDraft($third, $this->finance, ['services' => [$serviceLine]]), __('invoices.errors.service_taken'));

        $this->expectException(QueryException::class);
        ClientInvoiceItem::factory()->create(['client_invoice_id' => $third->id, 'order_item_id' => $serviceLine, 'billed_service_order_item_id' => $serviceLine]);
    }

    public function test_d3_services_are_locked_onto_the_invoice_of_the_delivery_that_completes_the_order(): void
    {
        $order = $this->mixedOrder();
        $first = $this->workflow()->createForDelivery($this->deliver($order, $this->printer, 2), $this->finance);
        $this->workflow()->updateDraft($first, $this->finance, ['services' => []]);
        $this->workflow()->issue($first, $this->finance);

        $last = $this->deliver($order, $this->printer, 1);
        $this->assertSame(OrderStatus::Delivered, $order->fresh()->status);
        $this->assertTrue(app(InvoiceBilling::class)->locksServices($order->fresh(), $last));

        $draft = $this->workflow()->createForDelivery($last, $this->finance);
        $this->assertSame(1, $draft->items()->whereNotNull('billed_service_order_item_id')->count());

        $this->workflow()->updateDraft($draft, $this->finance, ['services' => []]);
        $this->assertSame(1, $draft->items()->whereNotNull('billed_service_order_item_id')->count(), 'Locked: unticking is ignored.');
    }

    public function test_d3_a_draft_made_before_the_order_completed_gets_the_services_on_issue(): void
    {
        $order = $this->mixedOrder();
        $first = $this->workflow()->createForDelivery($this->deliver($order, $this->printer, 2), $this->finance);
        $this->workflow()->updateDraft($first, $this->finance, ['services' => []]);
        $this->assertSame(0, $this->workflow()->issuePreview($first->fresh())['added_services']);

        // "Close remaining" ends the order: this draft's delivery is now the one that completes it.
        app(OrderWorkflow::class)->closeRemaining($order->fresh(), $this->operator, 'Client keeps 2');
        $this->assertSame(OrderStatus::Delivered, $order->fresh()->status);
        $preview = $this->workflow()->issuePreview($first->fresh());
        $this->assertSame(1, $preview['added_services']);

        $issued = $this->workflow()->issue($first->fresh(), $this->finance, $preview['signature']);
        $this->assertSame(1, $issued->items()->whereNotNull('billed_service_order_item_id')->count());
        $this->assertEquals(2 * 6_900_000 + 250_000, (float) $issued->total);
    }

    public function test_service_only_orders_and_remaining_services(): void
    {
        $billing = app(InvoiceBilling::class);
        $pending = $this->acceptedOrder($this->annualClient, [[$this->service, 2]]);
        $this->assertFalse($billing->canBillServiceOnly($pending), 'Only after Mark as completed.');

        $done = app(OrderWorkflow::class)->complete($pending, $this->operator)->fresh();
        $this->assertTrue($billing->canBillServiceOnly($done));
        $invoice = $this->workflow()->createForServices($done, $this->finance);
        $this->assertNull($invoice->delivery_id);
        $this->assertEquals(500_000, (float) $invoice->total);
        $this->refused(fn () => $this->workflow()->createForServices($done->fresh(), $this->finance), __('invoices.errors.services_already_billed', ['number' => __('invoices.draft_label')]));

        // Goods order: services unticked on the delivery invoice, then the rest of the order is closed.
        $mixed = $this->acceptedOrder($this->annualClient, [[$this->printer, 3], [$this->service, 1]]);
        $this->assertFalse($billing->canBillRemainingServices($mixed), 'Nothing went out yet.');
        $delivery = $this->deliver($mixed, $this->printer, 2);
        $pendingDelivery = app(DeliveryWorkflow::class)->create($mixed->fresh(), $this->operator, ['lines' => [['order_item_id' => $mixed->items()->where('product_id', $this->printer->id)->value('id'), 'qty' => 1]]])['delivery'];
        $draft = $this->workflow()->createForDelivery($delivery, $this->finance);
        $this->workflow()->updateDraft($draft, $this->finance, ['services' => []]);
        $this->workflow()->issue($draft, $this->finance);
        $this->assertFalse($billing->canBillRemainingServices($mixed->fresh()), 'Q4: hidden while a delivery is pending.');

        app(DeliveryWorkflow::class)->cancel($pendingDelivery, $this->operator, 'Client changed mind');
        app(OrderWorkflow::class)->closeRemaining($mixed->fresh(), $this->operator, 'Client keeps 2');
        $this->assertTrue($billing->canBillRemainingServices($mixed->fresh()));
        $remaining = $this->workflow()->createForServices($mixed->fresh(), $this->finance);
        $this->assertEquals(250_000, (float) $remaining->total);
        $this->assertFalse($billing->canBillRemainingServices($mixed->fresh()));
    }

    public function test_e11_delivered_goods_orders_without_deliveries_were_billed_outside_the_crm(): void
    {
        $legacy = Order::factory()->create(['company_id' => $this->annualClient->id, 'status' => OrderStatus::Delivered]);
        $legacy->items()->create(['line_no' => 1, 'product_id' => $this->printer->id, 'sku' => 'X', 'name' => 'Printer', 'unit' => 'pcs', 'qty' => 1, 'unit_price' => 100, 'line_total' => 100, 'vat_amount' => 11]);

        $billing = app(InvoiceBilling::class);
        $this->assertTrue($billing->isBilledOutsideCrm($legacy));
        $this->assertFalse($billing->canBillRemainingServices($legacy));
        $this->assertSame(0, $billing->queueCount());
    }

    public function test_the_queue_lists_billable_deliveries_service_orders_and_remaining_services(): void
    {
        $billing = app(InvoiceBilling::class);
        $order = $this->mixedOrder();
        $this->deliver($order, $this->printer, 1, 0);
        $delivery = $this->deliver($order, $this->printer, 1);
        $this->serviceOnlyOrder();

        $queue = $billing->queue();
        $this->assertSame(['delivery', 'service_only'], $queue->pluck('kind')->sort()->values()->all());
        $this->assertSame(2, $billing->queueCount());
        $this->assertEquals(6_900_000 + 250_000, $queue->firstWhere('kind', 'delivery')['estimate']);

        $this->workflow()->createForDelivery($delivery, $this->finance);
        $this->assertSame(1, $billing->queueCount(), 'A draft takes the delivery out of the queue.');
    }

    public function test_cancel_is_refused_while_active_allocations_exist(): void
    {
        $invoice = $this->issuedInvoice($this->deliver($this->mixedOrder(), $this->printer, 1));
        $payment = Payment::factory()->confirmed()->create(['company_id' => $invoice->company_id, 'amount' => 1_000_000]);
        $allocation = PaymentAllocation::factory()->for($payment)->toInvoice($invoice)->create(['amount' => 1_000_000, 'source' => AllocationSource::Manual]);

        $this->refused(fn () => $this->workflow()->cancel($invoice, $this->finance, 'x'), __('invoices.errors.cancel_has_allocations', ['payments' => $payment->number.' ('.OfferDocument::money(1_000_000).' '.__('crm.documents.currency').')']));

        $allocation->update(['removed_at' => now(), 'removed_by' => $this->finance->id, 'removed_reason' => 'Wrong invoice']);
        $this->assertSame(ClientInvoiceStatus::Cancelled, $this->workflow()->cancel($invoice, $this->finance, 'x')->status);
    }

    public function test_a_cancelled_invoice_1c_had_needs_a_manual_cancel(): void
    {
        $invoice = $this->issuedInvoice($this->deliver($this->mixedOrder(), $this->printer, 1));
        $invoice->forceFill(['external_1c_id' => 'INV-1C', 'sync_state' => SyncState::Synced])->save();

        $cancelled = $this->workflow()->cancel($invoice, $this->finance, 'x');

        $this->assertTrue($cancelled->needsManualOneCCancel());
        $this->assertSame(SyncState::Synced, $cancelled->sync_state);
    }

    public function test_only_admin_and_finance_create_issue_and_cancel(): void
    {
        $delivery = $this->deliver($this->mixedOrder(), $this->printer, 1);

        foreach ([$this->operator, $this->salesManager, $this->courier] as $user) {
            try {
                $this->workflow()->createForDelivery($delivery, $user);
                $this->fail("{$user->name} created an invoice");
            } catch (AuthorizationException) {
                $this->assertTrue(true);
            }
        }

        $draft = $this->workflow()->createForDelivery($delivery, $this->admin);
        $this->expectException(AuthorizationException::class);
        $this->workflow()->issue($draft, $this->salesManager);
    }

    public function test_e1_a_billed_service_line_can_no_longer_be_reduced(): void
    {
        $order = $this->mixedOrder();
        $serviceLine = $order->items()->where('product_id', $this->service->id)->first();
        $invoice = $this->workflow()->createForDelivery($this->deliver($order, $this->printer, 1), $this->finance);

        $this->refused(fn () => app(OrderWorkflow::class)->reduceLines($order->fresh(), $this->operator, [$serviceLine->id => 0], 'Client cancels setup'),
            __('orders.errors.reduce_service_invoiced', ['line' => $serviceLine->line_no, 'number' => __('invoices.draft_label')]));

        $this->workflow()->deleteDraft($invoice, $this->finance);
        app(OrderWorkflow::class)->reduceLines($order->fresh(), $this->operator, [$serviceLine->id => 0], 'Client cancels setup');
        $this->assertEquals(0, (float) $serviceLine->fresh()->qty);
    }

    public function test_an_order_with_a_draft_invoice_cannot_be_cancelled(): void
    {
        $order = $this->serviceOnlyOrder();
        $this->workflow()->createForServices($order, $this->finance);

        $this->assertSame(__('orders.errors.cancel_has_invoice', ['number' => __('invoices.draft_label')]), $order->fresh()->cancelBlockedReason());
    }

    public function test_finding_11_unpaid_invoices_and_unbilled_deliveries_block_archiving(): void
    {
        $manager = app(CompanyManager::class);
        $order = $this->mixedOrder();
        $delivery = $this->deliver($order, $this->printer, 3);

        $open = $manager->openDocuments($this->annualClient);
        $this->assertSame(1, $open['unbilled_deliveries']);
        $this->assertSame(0, $open['invoices']);

        $draft = $this->workflow()->createForDelivery($delivery, $this->finance);
        $this->assertSame(1, $manager->openDocuments($this->annualClient)['unbilled_deliveries'], 'A draft is not invoiced yet.');

        $this->workflow()->issue($draft, $this->finance);
        $open = $manager->openDocuments($this->annualClient);
        $this->assertSame(0, $open['unbilled_deliveries']);
        $this->assertSame(1, $open['invoices']);
    }

    public function test_numbers_come_from_the_client_invoice_sequence_only_on_issue(): void
    {
        $draft = $this->workflow()->createForDelivery($this->deliver($this->mixedOrder(), $this->printer, 1), $this->finance);
        $this->assertSame(0, (int) DocumentSequence::where('document_type', 'client_invoice')->value('last_number'));

        $this->workflow()->issue($draft, $this->finance);
        $this->assertSame(1, (int) DocumentSequence::where('document_type', 'client_invoice')->value('last_number'));
    }
}
