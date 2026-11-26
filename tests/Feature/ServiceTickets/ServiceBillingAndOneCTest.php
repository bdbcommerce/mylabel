<?php

namespace Tests\Feature\ServiceTickets;

use App\Enums\ClientInvoiceStatus;
use App\Enums\IntegrationSystem;
use App\Enums\OneCSyncType;
use App\Enums\SyncState;
use App\Enums\SyncTrigger;
use App\Jobs\PushServicePartsToOneC;
use App\Models\ClientInvoice;
use App\Models\IntegrationLog;
use App\Models\ServiceTicket;
use App\Models\SyncCursor;
use App\Services\Documents\DeliveryAlreadyBilled;
use App\Services\Documents\InvoiceBilling;
use App\Services\Documents\InvoiceWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\OneC\InvoiceSync;
use App\Services\OneC\ServicePartsSync;
use App\Services\Payments\CreditPosition;
use App\Services\Pricing\StockAvailability;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * S14 Q7 + R6: a paid ticket as the third client-invoice source (queue, scope, exposure, numbering, 1C wait) and the
 * "service parts used" document to 1C, with availability until 1C reflects it.
 */
class ServiceBillingAndOneCTest extends TestCase
{
    use RefreshDatabase, ServiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpService();
    }

    private function invoices(): InvoiceWorkflow
    {
        return app(InvoiceWorkflow::class);
    }

    private function closedPaidTicket(): ServiceTicket
    {
        $ticket = $this->approvedRepair();
        $ready = $this->service()->workDone($ticket, $this->technician, ['resolution' => 'repaired']);

        return $this->service()->handOver($ready, $this->operator, ['recipient' => 'Dilshod']);
    }

    private function configure(): void
    {
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm',
            'one_c.token' => 'secret',
            'one_c.retries' => 0,
            'one_c.idempotency_header' => 'Idempotency-Key',
            'one_c.endpoints.service_parts.method' => 'POST',
            'one_c.endpoints.service_parts.path' => '/service-parts',
            'one_c.endpoints.service_parts.response_id_path' => 'guid',
            'one_c.endpoints.service_parts.response_number_path' => 'number',
            'one_c.endpoints.client_invoices.method' => 'POST',
            'one_c.endpoints.client_invoices.path' => '/invoices',
            'one_c.endpoints.client_invoices.response_id_path' => 'guid',
        ]);
    }

    public function test_a_closed_paid_ticket_is_in_the_queue_and_becomes_an_invoice_with_its_billable_lines(): void
    {
        $ticket = $this->closedPaidTicket();
        $billing = app(InvoiceBilling::class);

        $this->assertSame(['service_ticket'], $billing->queue()->pluck('kind')->all());
        $this->assertSame(1, $billing->queueCount());
        $this->assertSame(1_750_000.0, $billing->queue()->sole()['estimate']);

        $this->expectsAuthorization(fn () => $this->invoices()->createForServiceTicket($ticket, $this->technician));

        $draft = $this->invoices()->createForServiceTicket($ticket, $this->finance);
        $this->assertSame(ClientInvoiceStatus::Draft, $draft->status);
        $this->assertNull($draft->order_id);
        $this->assertSame($ticket->id, $draft->service_ticket_id);
        $this->assertSame('ru', $draft->language);
        $this->assertSame(1_750_000.0, (float) $draft->total);
        $this->assertSame(2, $draft->items()->whereNotNull('service_ticket_item_id')->count());
        $this->assertSame(0, $billing->queueCount(), 'A draft takes it out of the queue.');

        try {
            $this->invoices()->createForServiceTicket($ticket, $this->finance);
            $this->fail('One active invoice per ticket.');
        } catch (DeliveryAlreadyBilled) {
        }

        // Due date from the company terms (no order), number on issue.
        $issued = $this->invoices()->issue($draft, $this->finance);
        $this->assertMatchesRegularExpression('/^INV-/', $issued->number);
        $this->assertSame(today()->addDays(14)->toDateString(), $issued->due_date->toDateString());
        $this->assertSame('company', $issued->payment_terms_basis);

        // Lines lock and work can't restart while an invoice exists (§8 default 4).
        $cancelled = $this->invoices()->cancel($issued, $this->finance, 'Xato');
        $this->assertSame(ClientInvoiceStatus::Cancelled, $cancelled->status);
        $this->assertSame(1, $billing->queueCount(), 'Cancelling frees the ticket.');
    }

    public function test_warranty_and_unfinished_tickets_are_never_billed(): void
    {
        $warranty = $this->openRepair($this->warrantyUnit);
        $this->expectsRefusalMessage(fn () => $this->invoices()->createForServiceTicket($warranty, $this->finance), __('service.errors.invoice_not_ready'));

        $this->service()->assign($warranty, $this->technician, $this->technician->id);
        $work = $this->service()->startRepair($this->service()->startDiagnosis($warranty->fresh(), $this->technician), $this->technician);
        $this->service()->saveWork($work, $this->technician, $this->partAndLabour(), 'Kafolat', true);
        $ready = $this->service()->workDone($work->fresh(), $this->technician, ['resolution' => 'repaired']);

        $this->expectsRefusalMessage(fn () => $this->invoices()->createForServiceTicket($ready, $this->finance), __('service.errors.invoice_not_billable'));
        $this->assertSame(0, app(InvoiceBilling::class)->queueCount());
    }

    public function test_back_to_work_is_refused_while_an_invoice_draft_exists(): void
    {
        $ticket = $this->approvedRepair();
        $ready = $this->service()->workDone($ticket, $this->technician, ['resolution' => 'repaired']);
        $draft = $this->invoices()->createForServiceTicket($ready, $this->finance);

        $this->expectsRefusalMessage(fn () => $this->service()->backToWork($ready, $this->technician, 'Qayta'), __('service.errors.invoice_exists', ['number' => $draft->displayNumber()]));
    }

    public function test_ticket_invoices_follow_the_ticket_scope_for_sales_managers(): void
    {
        $ticket = $this->closedPaidTicket();
        $invoice = $this->invoices()->createForServiceTicket($ticket, $this->finance);

        $this->assertTrue($ticket->isVisibleTo($this->salesManager));
        $this->assertTrue($invoice->isVisibleTo($this->salesManager));
        $this->assertSame([$invoice->id], ClientInvoice::query()->visibleTo($this->salesManager)->pluck('id')->all());
        $this->assertFalse($invoice->isVisibleTo($this->otherManager));
        $this->assertSame(0, ClientInvoice::query()->visibleTo($this->otherManager)->count());
        $this->assertFalse($ticket->isVisibleTo($this->otherManager));
        $this->assertFalse($ticket->isVisibleTo($this->courier));
        $this->assertTrue($ticket->isVisibleTo($this->finance));

        // The existing invoice screens cope with an invoice that has no order.
        $this->actingAs($this->finance)->get(route('crm.invoices.show', $invoice))->assertOk()->assertSee($ticket->number);
        $this->actingAs($this->salesManager)->get(route('crm.invoices.show', $invoice))->assertOk();
        $this->actingAs($this->otherManager)->get(route('crm.invoices.show', $invoice))->assertNotFound();
        $this->actingAs($this->finance)->get(route('crm.invoices', ['filter' => 'to_bill']))->assertOk();
    }

    public function test_exposure_counts_unbilled_paid_tickets_until_an_invoice_is_issued(): void
    {
        $before = CreditPosition::for($this->annualClient)['unbilled'];
        $ticket = $this->closedPaidTicket();

        $this->assertSame($before + 1_750_000.0, CreditPosition::for($this->annualClient)['unbilled']);

        $issued = $this->invoices()->issue($this->invoices()->createForServiceTicket($ticket, $this->finance), $this->finance);
        $position = CreditPosition::for($this->annualClient);
        $this->assertSame($before, $position['unbilled']);
        $this->assertSame(1_750_000.0, $position['owed']);
        $this->assertSame(ClientInvoiceStatus::Issued, $issued->status);
    }

    public function test_parts_used_on_a_closed_ticket_stay_subtracted_until_1c_reflects_them(): void
    {
        $stock = app(StockAvailability::class);
        $this->assertSame(4.0, $stock->forProducts([$this->printhead->id])[$this->printhead->id]);

        $ticket = $this->approvedRepair();
        $this->assertSame(3.0, $stock->forProducts([$this->printhead->id])[$this->printhead->id], 'Reserved while at work.');

        $ready = $this->service()->workDone($ticket, $this->technician, ['resolution' => 'repaired']);
        $this->service()->handOver($ready, $this->operator, ['recipient' => 'Dilshod']);
        $this->assertSame(3.0, $stock->forProducts([$this->printhead->id])[$this->printhead->id], 'Consumed at close, still not available.');

        // 1C posted the parts document and a later stock sync ran.
        ServiceTicket::whereKey($ticket->id)->update(['sync_state' => SyncState::Synced, 'synced_at' => now()->subHour(), 'external_1c_id' => 'SP-1']);
        SyncCursor::create(['system' => IntegrationSystem::OneC, 'entity' => OneCSyncType::Stock->value, 'last_synced_at' => now()]);
        $this->assertSame(4.0, $stock->forProducts([$this->printhead->id])[$this->printhead->id], 'Now 1C on-hand (not updated in the test) is trusted.');
    }

    public function test_the_parts_document_is_queued_on_close_and_sent_once_with_billable_flags(): void
    {
        $this->configure();
        Queue::fake();
        $this->annualClient->update(['external_1c_id' => 'cmp-1']);
        $this->printhead->update(['external_1c_id' => 'p-ph']);
        $ticket = $this->approvedRepair();
        $this->service()->saveWork($ticket, $this->technician, [
            ['product_id' => $this->printhead->id, 'qty' => 1],
            ['product_id' => $this->toner->id, 'qty' => 1, 'is_billable' => false, 'non_billable_reason' => 'Bepul'],
            ['product_id' => $this->labour->id, 'qty' => 1],
        ]);
        $ticket = $this->service()->partsArrived($this->service()->waitForParts($ticket->fresh(), $this->technician), $this->technician)['ticket'];
        $closed = $this->service()->handOver($this->service()->workDone($ticket, $this->technician, ['resolution' => 'repaired']), $this->operator, ['recipient' => 'D']);

        $this->assertSame(SyncState::Pending, $closed->sync_state);
        Queue::assertPushed(PushServicePartsToOneC::class, fn (PushServicePartsToOneC $job): bool => $job->ticketId === $ticket->id);
        $this->assertTrue(OneCSyncType::ServiceParts->hasWork());

        Http::fake(['1c.test/*' => Http::response(['guid' => 'SP-77', 'number' => 'СП-77'])]);
        $this->assertSame('created', app(ServicePartsSync::class)->push($ticket->id, SyncTrigger::Schedule));
        $this->assertSame('skipped', app(ServicePartsSync::class)->push($ticket->id, SyncTrigger::Schedule));

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($ticket): bool {
            $lines = collect($request->data()['lines']);

            return $request->header('Idempotency-Key')[0] === "service_ticket:{$ticket->id}:parts"
                && $request->data()['number'] === $ticket->number
                && $request->data()['company_external_id'] === 'cmp-1'
                && $lines->count() === 2
                && $lines->firstWhere('sku', 'PH-ZD421')['billable'] === true
                && $lines->firstWhere('sku', 'HP-CF259A')['billable'] === false
                && ! array_key_exists('diagnosis', $request->data());
        });

        $fresh = $closed->fresh();
        $this->assertSame([SyncState::Synced, 'SP-77'], [$fresh->sync_state, $fresh->external_1c_id]);
        $this->assertSame(1, IntegrationLog::where('idempotency_key', "service_ticket:{$ticket->id}:parts")->count());
    }

    public function test_the_parts_document_waits_for_the_client_in_1c_and_a_ticket_invoice_waits_for_the_parts(): void
    {
        $this->configure();
        Queue::fake();
        $closed = $this->closedPaidTicket();
        Http::fake(['1c.test/hs/crm/service-parts' => Http::response(['guid' => 'SP-1']), '1c.test/hs/crm/invoices' => Http::response(['guid' => 'INV-1C'])]);

        $this->assertSame('skipped', app(ServicePartsSync::class)->push($closed->id));
        $this->assertTrue($closed->fresh()->awaitsCompanyInOneC());
        $this->assertSame(SyncState::Pending, $closed->fresh()->sync_state, 'Never flagged.');

        $invoice = $this->invoices()->issue($this->invoices()->createForServiceTicket($closed, $this->finance), $this->finance);
        $this->assertSame('skipped', app(InvoiceSync::class)->push($invoice->id));
        $this->assertTrue($invoice->fresh()->awaitsServicePartsInOneC());
        Http::assertNothingSent();

        $this->annualClient->update(['external_1c_id' => 'cmp-1']);
        ClientInvoice::whereKey($invoice->id)->update(['sync_next_attempt_at' => now()]);
        $this->assertSame('created', app(InvoiceSync::class)->push($invoice->id));

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/service-parts'));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/invoices') && $request->data()['service_ticket_number'] === $closed->number && $request->data()['order_id'] === null);
    }

    public function test_a_ticket_without_goods_sends_nothing_to_1c(): void
    {
        $ticket = $this->diagnosing();
        $this->service()->saveWork($ticket, $this->technician, [['product_id' => $this->labour->id, 'qty' => 1]], 'Sozlandi', true);
        $this->service()->sendEstimate($ticket->fresh(), $this->technician);
        $approved = $this->service()->clientApproved($ticket->fresh(), $this->operator, ['name' => 'D', 'method' => 'phone']);
        $closed = $this->service()->handOver($this->service()->workDone($approved, $this->technician, ['resolution' => 'repaired']), $this->operator, ['recipient' => 'D']);

        $this->assertNull($closed->sync_state);
    }

    public function test_only_an_approved_total_is_billed_and_paid_needs_a_client_and_a_work_status(): void
    {
        // A warranty ticket that is ready can't turn paid (QA M1): back to work first, then a new approval.
        $ticket = $this->openRepair($this->warrantyUnit);
        $this->service()->assign($ticket, $this->technician, $this->technician->id);
        $work = $this->service()->startRepair($this->service()->startDiagnosis($ticket->fresh(), $this->technician), $this->technician);
        $this->service()->saveWork($work, $this->technician, $this->partAndLabour(), 'Suyuqlik', true);
        $ready = $this->service()->workDone($work->fresh(), $this->technician, ['resolution' => 'repaired']);
        $this->expectsRefusalMessage(fn () => $this->service()->changeBilling($ready, $this->technician, 'paid', 'Suyuqlik'), __('service.errors.paid_needs_work_status'));

        $back = $this->service()->backToWork($ready, $this->technician, 'Kafolat bekor');
        $paid = $this->service()->changeBilling($back, $this->technician, 'paid', 'Suyuqlik tushgan');
        $this->assertSame('awaiting_approval', $paid->status->value);
        $this->expectsRefusalMessage(fn () => $this->invoices()->createForServiceTicket($paid, $this->finance), __('service.errors.invoice_not_ready'));

        // A total above the approved one is never billed, nor queued, nor counted in B.
        ServiceTicket::whereKey($paid->id)->update(['status' => 'ready', 'approved_total' => 1_000_000]);
        $this->expectsRefusalMessage(fn () => $this->invoices()->createForServiceTicket($paid->fresh(), $this->finance), __('service.errors.invoice_not_approved'));
        $this->assertSame(0, app(InvoiceBilling::class)->queueCount());
        $this->assertTrue(CreditPosition::unbilledTickets($this->annualClient)->isEmpty());

        // m1: a clientless internal repair never turns paid.
        $internal = ServiceTicket::factory()->create(['company_id' => null, 'manager_id' => null, 'billing' => 'internal', 'technician_id' => $this->technician->id, 'equipment_id' => null]);
        $this->expectsRefusalMessage(fn () => $this->service()->changeBilling($internal, $this->technician, 'paid', 'x'), __('service.errors.paid_needs_client'));
    }

    private function expectsAuthorization(callable $action): void
    {
        try {
            $action();
            $this->fail('Expected an authorization failure.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
    }

    private function expectsRefusalMessage(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail('Expected a refusal.');
        } catch (TransitionNotAllowed $exception) {
            $this->assertSame($message, $exception->getMessage());
        }
    }
}
