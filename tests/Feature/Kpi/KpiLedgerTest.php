<?php

namespace Tests\Feature\Kpi;

use App\Enums\ClientInvoiceStatus;
use App\Enums\KpiCause;
use App\Enums\KpiCode;
use App\Enums\KpiEntryKind;
use App\Enums\OrderStatus;
use App\Enums\PaymentReviewFlag;
use App\Models\ClientInvoice;
use App\Models\InvestmentAgreement;
use App\Models\KpiEntry;
use App\Models\KpiSource;
use App\Models\Order;
use App\Services\Companies\BankAccounts;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\OrderWorkflow;
use App\Services\Kpi\KpiEvaluator;
use App\Services\Kpi\KpiReconciler;
use App\Services\Payments\RefundWorkflow;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Feature\Payments\PaymentFixtures;
use Tests\TestCase;

/**
 * S15a Part A review §7, cases 1–15: what "fully paid" means for an order, and which events write a plus or a minus
 * (D1: a part un-payment takes back only what left). Every case runs through the real hooks and the after-commit job.
 */
class KpiLedgerTest extends TestCase
{
    use KpiFixtures, PaymentFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        $this->fakeQueueButKpi();
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(11, 0));
    }

    private function orders(): OrderWorkflow
    {
        return app(OrderWorkflow::class);
    }

    private function printerOrder(int $qty = 1): Order
    {
        return $this->acceptedOrder($this->annualClient, [[$this->printer, $qty]]);
    }

    public function test_1_partial_deliveries_paid_count_only_after_close_remaining(): void
    {
        $order = $this->printerOrder(3);
        $this->pay($this->issuedInvoice($this->deliver($order, $this->printer, 1)));
        $this->pay($this->issuedInvoice($this->deliver($order->fresh(), $this->printer, 1)));

        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);
        $this->assertCount(0, $this->ledger(), 'One line still open: not counted.');

        $this->orders()->closeRemaining($order->fresh(), $this->operator, 'Mijoz qolganidan voz kechdi');

        $entry = $this->ledger()->sole();
        $this->assertSame(KpiEntryKind::FullyPaid, $entry->kind);
        $this->assertSame(KpiCause::OrderPaid, $entry->cause);
        $this->assertEquals(13_800_000, (float) $entry->amount);
        $this->assertSame($this->salesManager->id, $entry->user_id);
        $this->assertSame('Aziza Karimova', $entry->user_name);
        $this->assertSame('2026-12', $entry->period);
        $this->assertNotNull($entry->payment_id);
        $this->assertTrue($entry->new_client);
    }

    public function test_2_unbilled_services_hold_the_order_until_remaining_services_are_paid(): void
    {
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 2], [$this->service, 1]]);
        $draft = $this->workflow()->createForDelivery($this->deliver($order, $this->printer, 1), $this->finance);
        $this->workflow()->updateDraft($draft, $this->finance, ['services' => []]);
        $this->pay($this->workflow()->issue($draft->fresh(), $this->finance));
        $this->orders()->closeRemaining($order->fresh(), $this->operator, 'Bittasi yetarli');

        $this->assertSame(OrderStatus::Delivered, $order->fresh()->status);
        $this->assertCount(0, $this->ledger(), 'The service line is not billed yet.');

        $services = $this->workflow()->issue($this->workflow()->createForServices($order->fresh(), $this->finance), $this->finance);
        $this->pay($services);

        $this->assertEquals(6_900_000 + 250_000, (float) $this->ledger()->sole()->amount);
    }

    public function test_3_a_service_only_order_counts_once_invoiced_and_paid(): void
    {
        $order = $this->serviceOnlyOrder();
        $invoice = $this->workflow()->issue($this->workflow()->createForServices($order, $this->finance), $this->finance);
        $this->assertCount(0, $this->ledger());

        $this->pay($invoice);

        $this->assertEquals(500_000, (float) $this->ledger()->sole()->amount);
    }

    public function test_4_a_fully_refused_delivery_adds_nothing_and_the_second_delivery_counts_once(): void
    {
        $order = $this->printerOrder(1);
        $this->deliver($order, $this->printer, 1, 0);
        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);

        $this->pay($this->issuedInvoice($this->deliver($order->fresh(), $this->printer, 1)));

        $this->assertEquals([6_900_000.0], $this->amounts());
    }

    public function test_5_a_draft_invoice_holds_the_order_until_issued_and_paid(): void
    {
        $order = $this->printerOrder(2);
        $this->pay($this->issuedInvoice($this->deliver($order, $this->printer, 1)));
        $draft = $this->workflow()->createForDelivery($this->deliver($order->fresh(), $this->printer, 1), $this->finance);

        $this->assertSame(OrderStatus::Delivered, $order->fresh()->status);
        $this->assertCount(0, $this->ledger());

        $this->pay($this->workflow()->issue($draft, $this->finance));

        $this->assertEquals([13_800_000.0], $this->amounts());
    }

    public function test_6_a_zero_total_last_invoice_counts_at_issue_and_only_zero_invoices_never(): void
    {
        $order = $this->printerOrder(2);
        $this->pay($this->issuedInvoice($this->deliver($order, $this->printer, 1)));
        $draft = $this->workflow()->createForDelivery($this->deliver($order->fresh(), $this->printer, 1), $this->finance);
        $this->zero($draft);
        $this->assertCount(0, $this->ledger());

        $issued = $this->workflow()->issue($draft->fresh(), $this->finance);

        $this->assertSame(ClientInvoiceStatus::Paid, $issued->status);
        $this->assertEquals([6_900_000.0], $this->amounts(), 'The zero invoice completes the order at issue.');

        // An order billed only with zero-total invoices: fully paid, amount 0 → no row.
        $other = $this->printerOrder(1);
        $zero = $this->workflow()->createForDelivery($this->deliver($other, $this->printer, 1), $this->finance);
        $this->zero($zero);
        $this->workflow()->issue($zero->fresh(), $this->finance);
        $this->assertCount(1, $this->ledger());
    }

    public function test_7_e11_and_cancelled_orders_never_get_a_row(): void
    {
        $e11 = $this->printerOrder(1);
        $e11->forceFill(['status' => OrderStatus::Delivered])->save();
        $cancelled = $this->orders()->cancel($this->printerOrder(1), $this->operator, 'Mijoz rad etdi');

        $evaluator = app(KpiEvaluator::class);
        $this->assertNull($evaluator->evaluate($e11->getMorphClass(), $e11->id));
        $this->assertNull($evaluator->evaluate($cancelled->getMorphClass(), $cancelled->id));
        app(KpiReconciler::class)->all();

        $this->assertCount(0, $this->ledger());
    }

    public function test_8_an_overpayment_counts_only_the_invoice_totals(): void
    {
        $invoice = $this->issuedInvoice($this->deliver($this->printerOrder(1), $this->printer, 1));

        $this->pay($invoice, 6_900_000, paymentAmount: 10_000_000);

        $this->assertEquals([6_900_000.0], $this->amounts());
    }

    public function test_9_a_removed_allocation_takes_back_only_what_left_d1_and_goes_to_the_plus_user(): void
    {
        $invoice = $this->issuedInvoice($this->deliver($this->printerOrder(1), $this->printer, 1));
        $this->pay($invoice, 5_000_000);
        $second = $this->pay($invoice, 1_900_000);
        $this->assertEquals([6_900_000.0], $this->amounts());

        $this->removeAllocations($second, 'Boshqa hisobga tegishli');

        $minus = $this->ledger()->last();
        $this->assertEquals(-1_900_000, (float) $minus->amount);
        $this->assertSame(KpiEntryKind::Reversal, $minus->kind);
        $this->assertSame(KpiCause::AllocationRemoved, $minus->cause);
        $this->assertSame('Boshqa hisobga tegishli', $minus->cause_text);
        $this->assertSame($this->salesManager->id, $minus->user_id);
        $this->assertSame($this->ledger()->first()->id, $minus->reverses_entry_id);
        $this->assertSame($second->id, $minus->payment_id);
        $this->assertSame($this->finance->id, $minus->caused_by);

        // Paid again: the money returns to the same streak (repaid), linked to the minus.
        $this->pay($invoice, 1_900_000);
        $repaid = $this->ledger()->last();
        $this->assertSame(KpiEntryKind::Repaid, $repaid->kind);
        $this->assertEquals(1_900_000, (float) $repaid->amount);
        $this->assertSame($minus->id, $repaid->reverses_entry_id);
        $this->assertSame(1, $repaid->streak);
    }

    public function test_10_1c_cancel_lowered_amount_and_payer_change_each_write_a_minus(): void
    {
        $this->annualClient->update(['external_1c_id' => 'C-1']);
        $this->perOrderClient->update(['external_1c_id' => 'C-2']);

        $cancelled = $this->issued();
        $this->import([$this->record('K1', 6_900_000, ['purpose' => $cancelled->number])]);
        $this->import([$this->record('K1', 6_900_000, ['purpose' => $cancelled->number, 'status' => 'deleted'])]);

        $first = $this->issued();
        $second = $this->issued();
        $this->import([$this->record('K2', 13_800_000, ['purpose' => "{$first->number} {$second->number}"])]);
        // A lowered amount that still covers what is allocated changes nothing; lower → the newest allocation goes.
        $this->import([$this->record('K2', 10_000_000, ['purpose' => "{$first->number} {$second->number}"])]);

        $moved = $this->issued();
        $this->import([$this->record('K3', 6_900_000, ['purpose' => $moved->number])]);
        $this->import([$this->record('K3', 6_900_000, ['company_external_id' => 'C-2', 'payer_tax_id' => $this->perOrderClient->tax_id, 'purpose' => $moved->number])]);

        $minuses = $this->ledger()->where('kind', KpiEntryKind::Reversal)->values();
        $this->assertSame([KpiCause::OneCCancelled, KpiCause::OneCLowered, KpiCause::PayerChanged], $minuses->pluck('cause')->all());
        $this->assertEquals([-6_900_000.0, -6_900_000.0, -6_900_000.0], $minuses->map(fn (KpiEntry $entry): float => (float) $entry->amount)->all());
        $this->assertNull($minuses->first()->caused_by, '1C, not a person.');
        $this->assertEquals(6_900_000, (float) $this->ledger()->sum('amount'), 'Only the first of K2’s invoices stays counted.');
    }

    public function test_10b_a_lowered_amount_that_still_covers_the_allocations_writes_nothing(): void
    {
        $this->annualClient->update(['external_1c_id' => 'C-1']);
        $invoice = $this->issued();
        $this->import([$this->record('K4', 8_000_000, ['purpose' => $invoice->number])]);
        $this->import([$this->record('K4', 7_000_000, ['purpose' => $invoice->number])]);

        $this->assertEquals([6_900_000.0], $this->amounts());
    }

    public function test_11_refunds_from_credit_write_no_row(): void
    {
        $invoice = $this->issuedInvoice($this->deliver($this->printerOrder(1), $this->printer, 1));
        $this->pay($invoice, 6_900_000, paymentAmount: 8_000_000);
        $account = app(BankAccounts::class)->save($this->annualClient, $this->admin, null, ['bank_name' => 'Asaka bank', 'mfo' => '00873', 'account_number' => '20208000900123456001', 'currency' => 'UZS']);

        app(RefundWorkflow::class)->create($this->annualClient, $this->finance, ['amount' => 1_100_000, 'reason_code' => 'overpayment', 'bank_account_id' => $account->id]);

        $this->assertEquals([6_900_000.0], $this->amounts());
    }

    public function test_12_cancel_after_un_payment_adds_no_second_minus_and_a_re_issued_invoice_starts_a_new_streak(): void
    {
        $order = $this->printerOrder(1);
        $delivery = $this->deliver($order, $this->printer, 1);
        $invoice = $this->issuedInvoice($delivery);
        $payment = $this->pay($invoice);
        $this->removeAllocations($payment);
        $this->workflow()->cancel($invoice->fresh(), $this->finance, 'Notoʻgʻri rekvizitlar');

        $this->assertEquals([6_900_000.0, -6_900_000.0], $this->amounts());

        $this->pay($this->issuedInvoice($delivery->fresh()));

        $this->assertEquals([6_900_000.0, -6_900_000.0, 6_900_000.0], $this->amounts());
        $this->assertSame([1, 1, 2], $this->ledger()->pluck('streak')->all());
        $this->assertFalse($this->ledger()->last()->new_client, 'A re-payment never makes the client new again.');
    }

    public function test_13_cancelling_a_zero_total_paid_invoice_of_a_counted_order_is_recomputed_without_a_row(): void
    {
        $order = $this->printerOrder(2);
        $this->pay($this->issuedInvoice($this->deliver($order, $this->printer, 1)));
        $draft = $this->workflow()->createForDelivery($this->deliver($order->fresh(), $this->printer, 1), $this->finance);
        $this->zero($draft);
        $zero = $this->workflow()->issue($draft->fresh(), $this->finance);
        $this->assertEquals([6_900_000.0], $this->amounts());

        $this->workflow()->cancel($zero, $this->finance, 'Xato');

        $this->assertEquals([6_900_000.0], $this->amounts(), 'The money is still paid (D1): nothing to take back.');
        $this->assertNull(KpiSource::query()->sole()->dirty_at);
    }

    public function test_14_the_same_trigger_run_twice_writes_one_row(): void
    {
        $order = $this->printerOrder(1);
        $this->pay($this->issuedInvoice($this->deliver($order, $this->printer, 1)));

        $evaluator = app(KpiEvaluator::class);
        $this->assertNull($evaluator->evaluate($order->getMorphClass(), $order->id));
        app(KpiReconciler::class)->dirty();
        app(KpiReconciler::class)->all();

        $this->assertCount(1, $this->ledger());
    }

    public function test_15_investment_held_foreign_and_unknown_payer_money_never_reaches_the_ledger(): void
    {
        $this->annualClient->update(['external_1c_id' => 'C-1']);
        $invoice = $this->issued();

        $this->import([
            $this->record('F1', 500, ['currency' => 'USD', 'purpose' => $invoice->number]),
            $this->record('U1', 6_900_000, ['company_external_id' => 'C-NEW', 'payer_tax_id' => '309887120', 'payer_name' => 'ZARAFSHON', 'purpose' => $invoice->number]),
        ]);

        // An investor with an active agreement: a payment not naming its own invoice is held "Investor toʻlovimi?".
        $this->annualClient->forceFill(['is_investor' => true])->save();
        InvestmentAgreement::factory()->active()->create(['company_id' => $this->annualClient->id]);
        $this->import([$this->record('H1', 6_900_000, ['purpose' => 'Investitsiya'])]);
        $this->assertSame(PaymentReviewFlag::InvestorPayment, $this->paymentByOneC('H1')->review_flag);

        $this->assertSame(ClientInvoiceStatus::Issued, $invoice->fresh()->status);
        $this->assertCount(0, $this->ledger());
    }

    public function test_ledger_rows_have_no_update_or_delete_path(): void
    {
        $this->pay($this->issuedInvoice($this->deliver($this->printerOrder(1), $this->printer, 1)));
        $entry = $this->ledger()->sole();

        foreach ([fn () => $entry->update(['amount' => 1]), fn () => $entry->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('A ledger row changed.');
            } catch (LogicException) {
            }
        }

        // The database refuses it too (raw query, no model events).
        foreach ([fn () => DB::table('kpi_entries')->update(['amount' => 1]), fn () => DB::table('kpi_entries')->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('The database let a ledger row change.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('append-only', $exception->getMessage());
            }
        }

        $this->assertEquals(6_900_000, (float) $entry->fresh()->amount);
        $this->assertSame(KpiCode::SalesRevenue, $entry->kpi_code);
        $this->assertEquals(DocumentTotals::wholeSum(6_900_000 * 100 / 112), (float) $entry->amount_net);
    }

    /**
     * Make a draft invoice total 0 (a goodwill zero-price delivery), as a real draft with zero lines would be.
     */
    private function zero(ClientInvoice $draft): void
    {
        $draft->items()->update(['unit_price' => 0, 'line_total' => 0, 'vat_amount' => 0]);
        $draft->forceFill(['subtotal' => 0, 'vat_total' => 0, 'total' => 0])->save();
    }
}
