<?php

namespace Tests\Feature\Kpi;

use App\Enums\KpiCause;
use App\Enums\KpiCode;
use App\Enums\KpiEntryKind;
use App\Enums\KpiPeriodReason;
use App\Models\ClientInvoice;
use App\Models\KpiEntry;
use App\Models\ServiceTicket;
use App\Services\Documents\OrderWorkflow;
use App\Services\Kpi\KpiReconciler;
use App\Services\Kpi\KpiScoring;
use App\Services\Payments\PaymentAllocations;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Invoices\InvoiceFixtures;
use Tests\Feature\ServiceTickets\ServiceFixtures;
use Tests\TestCase;

/**
 * S15a Part A review §7 cases 18–23 and example 9: who gets the credit (order manager snapshot, technicians, D2), the
 * race between Close remaining and the last allocation, simultaneous removals, and the go-live backfill.
 */
class KpiCreditAndBackfillTest extends TestCase
{
    use InvoiceFixtures, KpiFixtures, RefreshDatabase, ServiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpService();
        $this->fakeQueueButKpi();
        $this->travelTo(CarbonImmutable::parse('2026-12-10 11:00', config('app.timezone')));
    }

    private function ticketInvoice(ServiceTicket $ticket): ClientInvoice
    {
        return $this->workflow()->issue($this->workflow()->createForServiceTicket($ticket->fresh(), $this->finance), $this->finance);
    }

    public function test_18_an_order_without_a_manager_counts_only_in_the_company_total(): void
    {
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 1]]);
        $order->forceFill(['manager_id' => null])->save();
        $this->pay($this->issuedInvoice($this->deliver($order, $this->printer, 1)));

        $entry = $this->ledger()->sole();
        $this->assertNull($entry->user_id);
        $this->assertNull($entry->user_name);

        $report = app(KpiScoring::class)->compute('2026-12');
        $this->assertEquals(6_900_000, $report['company']['fact']);
        $this->assertEquals(6_900_000, $report['company']['unassigned']);
        $this->assertSame([], app(KpiScoring::class)->newPayingClients('2026-12'), 'Nobody’s new client.');
    }

    public function test_19_changing_the_clients_manager_after_the_order_never_moves_the_credit(): void
    {
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 1]]);
        $this->annualClient->update(['manager_id' => $this->otherManager->id]);

        $this->pay($this->issuedInvoice($this->deliver($order, $this->printer, 1)));

        $this->assertSame($this->salesManager->id, $this->ledger()->sole()->user_id);
    }

    public function test_20_and_example_9_the_technician_of_the_ready_row_gets_a_paid_repair_before_hand_over(): void
    {
        $ticket = $this->approvedRepair();
        $this->travelTo(CarbonImmutable::parse('2026-11-28 10:00', config('app.timezone')));
        $ready = $this->service()->workDone($ticket->fresh(), $this->technician, ['resolution' => 'repaired']);
        // Reassigned after the work was done: changes nothing.
        $this->service()->assign($ready, $this->admin, $this->otherTechnician->id);
        $invoice = $this->ticketInvoice($ready);

        $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', config('app.timezone')));
        $this->pay($invoice, bankAt: CarbonImmutable::parse('2026-11-30 12:00', config('app.timezone')));

        $entry = $this->ledger()->sole();
        $this->assertSame(KpiCode::ServiceRevenue, $entry->kpi_code);
        $this->assertSame(KpiCause::RepairPaid, $entry->cause);
        $this->assertSame($this->technician->id, $entry->user_id);
        $this->assertSame('2026-11', $entry->period, 'Bank date 30 November; the unit is not handed over yet.');
        $this->assertSame($invoice->id, $entry->source_id);
        $this->assertSame($ticket->id, $entry->service_ticket_id);
        $this->assertFalse($entry->new_client, 'A ticket invoice never makes a new paying client.');
        $this->assertEquals(1_750_000, (float) $entry->amount);
    }

    public function test_20_ready_twice_credits_the_latest_ready_user(): void
    {
        $ticket = $this->approvedRepair();
        $ready = $this->service()->workDone($ticket->fresh(), $this->technician, ['resolution' => 'repaired']);
        $back = $this->service()->backToWork($ready, $this->technician, 'Sinovda nosoz');
        $this->service()->assign($back, $this->admin, $this->otherTechnician->id);
        $again = $this->service()->workDone($back->fresh(), $this->otherTechnician, ['resolution' => 'repaired']);

        $this->pay($this->ticketInvoice($again));

        $this->assertSame($this->otherTechnician->id, $this->ledger()->sole()->user_id);
    }

    public function test_20_d2_a_refusal_fee_goes_to_whoever_sent_the_estimate(): void
    {
        $ticket = $this->diagnosing();
        $this->service()->saveWork($ticket, $this->technician, $this->partAndLabour(), 'Kallak kuygan', true);
        $sent = $this->service()->sendEstimate($ticket->fresh(), $this->technician);
        $refused = $this->service()->clientRefused($sent, $this->operator, ['fee' => true, 'name' => 'Dilshod', 'method' => 'phone']);

        $this->pay($this->ticketInvoice($refused));

        $entry = $this->ledger()->sole();
        $this->assertSame($this->technician->id, $entry->user_id, 'Not the operator who recorded the refusal.');
        $this->assertSame(KpiCause::FeeOnly, $entry->cause);
        $this->assertEquals(150_000, (float) $entry->amount);
    }

    public function test_21_close_remaining_racing_the_last_allocation_ends_with_exactly_one_plus(): void
    {
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 2]]);
        $invoice = $this->issuedInvoice($this->deliver($order, $this->printer, 1));

        // Both commits happen with neither evaluation run (each saw the other's half unfinished).
        Queue::fake();
        $this->pay($invoice);
        app(OrderWorkflow::class)->closeRemaining($order->fresh(), $this->operator, 'Qolgani kerak emas');
        $this->assertCount(0, $this->ledger());

        app(KpiReconciler::class)->dirty();
        app(KpiReconciler::class)->dirty();

        $this->assertEquals([6_900_000.0], $this->amounts());
    }

    public function test_22_two_allocations_removed_at_once_sum_to_the_true_amount(): void
    {
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 2]]);
        $first = $this->issuedInvoice($this->deliver($order, $this->printer, 1));
        $second = $this->issuedInvoice($this->deliver($order->fresh(), $this->printer, 1));
        $payment = $this->pay($first, 6_900_000, paymentAmount: 13_800_000);
        app(PaymentAllocations::class)->allocate($payment->fresh(), $this->finance, [$second->id => 6_900_000]);
        $this->assertEquals([13_800_000.0], $this->amounts());

        Queue::fake();
        $this->removeAllocations($payment->fresh(), 'Ikkala hisob ham xato');
        app(KpiReconciler::class)->dirty();

        $this->assertEquals([13_800_000.0, -13_800_000.0], $this->amounts());
        $this->assertEquals(0, (float) KpiEntry::query()->sum('amount'));
    }

    public function test_23_the_backfill_is_repeatable_and_pre_start_streaks_stay_outside_every_total(): void
    {
        // Before go-live: an order paid in October; no KPI evaluation ran (jobs never processed).
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2026-10-15 10:00', config('app.timezone')));
        $old = $this->acceptedOrder($this->annualClient, [[$this->printer, 1]]);
        $oldPayment = $this->pay($this->issuedInvoice($this->deliver($old, $this->printer, 1)));

        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00', config('app.timezone')));
        $this->artisan('kpi:reconcile', ['--all' => true, '--start' => '2026-12'])->assertSuccessful();
        $this->artisan('kpi:reconcile', ['--all' => true])->assertSuccessful();

        $opening = $this->ledger()->sole();
        $this->assertSame(KpiEntryKind::Opening, $opening->kind);
        $this->assertNull($opening->period);
        $this->assertSame(KpiPeriodReason::BeforeStart, $opening->reason);

        // A December order of the same client: a normal row, but the client paid before, so not new.
        $this->fakeQueueButKpi();
        $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00', config('app.timezone')));
        $new = $this->acceptedOrder($this->annualClient, [[$this->printer, 1]]);
        $this->pay($this->issuedInvoice($this->deliver($new, $this->printer, 1)));
        $last = $this->ledger()->last();
        $this->assertSame(KpiEntryKind::FullyPaid, $last->kind);
        $this->assertFalse($last->new_client);

        // The old order's later un-payment is an opening row too; nobody is charged.
        $this->removeAllocations($oldPayment);
        $this->assertSame([KpiEntryKind::Opening, KpiEntryKind::FullyPaid, KpiEntryKind::Opening], $this->ledger()->pluck('kind')->all());
        $this->assertNull($this->ledger()->last()->period);

        $report = app(KpiScoring::class)->compute('2026-12');
        $this->assertEquals(6_900_000, $report['company']['fact'], 'Opening rows count nowhere.');
        $this->assertSame(3, KpiEntry::count());
    }
}
