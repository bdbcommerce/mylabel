<?php

namespace Tests\Feature\Payments;

use App\Enums\ClientInvoiceStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\PaymentReviewFlag;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Enums\SyncState;
use App\Models\Company;
use App\Models\Payment;
use App\Models\Refund;
use App\Services\OneC\Handlers\PaymentsImporter;
use App\Services\OneC\Handlers\StockImporter;
use App\Services\Payments\CreditPosition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * S11 Part B: the 1C payments import (review §2.2, D6, E3–E8, findings 3, 4, 13).
 */
class PaymentImportTest extends TestCase
{
    use PaymentFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        Queue::fake();
        $this->annualClient->update(['external_1c_id' => 'C-1']);
        $this->perOrderClient->update(['external_1c_id' => 'C-2']);
    }

    public function test_a_payment_naming_a_crm_invoice_is_auto_matched_and_the_rest_is_credit(): void
    {
        $invoice = $this->issued();
        $total = (float) $invoice->total;

        $this->import([$this->record('P1', $total + 500_000, ['purpose' => "Oplata po schetu {$invoice->number}, NDS"])]);

        $payment = $this->paymentByOneC('P1');
        $this->assertSame(PaymentStatus::Confirmed, $payment->status);
        $this->assertNotNull($payment->auto_matched_at);
        $this->assertEquals(500_000, (float) $payment->unallocated_amount);
        $this->assertSame(ClientInvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertEquals($total, (float) $invoice->fresh()->paid_total);
        $this->assertSame('auto', $payment->allocations()->sole()->source->value);
        $this->assertEquals(500_000, CreditPosition::credit($this->annualClient->id));

        // Auto-match runs once: a later re-import doesn't match again.
        $this->import([$this->record('P1', $total + 500_000, ['purpose' => "Oplata po schetu {$invoice->number}, NDS"])]);
        $this->assertSame(1, $payment->allocations()->count());
    }

    public function test_part_payment_and_the_1c_basis_document(): void
    {
        $invoice = $this->issued();
        $invoice->forceFill(['external_1c_id' => 'INV-1C-9'])->save();

        $this->import([$this->record('P2', 1_000_000, ['basis_external_id' => 'INV-1C-9', 'purpose' => 'avans'])]);

        $this->assertSame(ClientInvoiceStatus::PartiallyPaid, $invoice->fresh()->status);
        $this->assertEquals(1_000_000, (float) $invoice->fresh()->paid_total);
    }

    public function test_1c_numbers_match_only_within_the_company_and_the_payments_year(): void
    {
        $thisYear = $this->issued();
        $thisYear->forceFill(['external_1c_number' => '0000-000123'])->save();
        $old = $this->issued();
        $old->forceFill(['external_1c_number' => '0000-000777', 'issued_at' => now()->subYear()])->save();

        $this->import([
            $this->record('P3', 1_000_000, ['purpose' => 'Schet № 0000-000123 ot 01.11']),
            $this->record('P4', 1_000_000, ['purpose' => 'Schet № 0000-000777']),
        ]);

        $this->assertSame(1, $this->paymentByOneC('P3')->allocations()->count());
        $this->assertSame(0, $this->paymentByOneC('P4')->allocations()->count(), 'An old-year 1C number is never matched.');
        $this->assertEquals(1_000_000, (float) $this->paymentByOneC('P4')->unallocated_amount);
    }

    public function test_an_invoice_of_another_company_is_never_matched_but_flagged(): void
    {
        $foreign = $this->issued($this->perOrderClient);

        $this->import([$this->record('P5', 1_000_000, ['purpose' => "Za {$foreign->number}"])]);

        $payment = $this->paymentByOneC('P5');
        $this->assertSame(0, $payment->allocations()->count());
        $this->assertSame(PaymentReviewFlag::OtherCompanyInvoice, $payment->review_flag);
        $this->assertSame(ClientInvoiceStatus::Issued, $foreign->fresh()->status);
    }

    public function test_d6_an_unknown_payer_is_stored_flagged_and_resolved_on_a_later_run(): void
    {
        $this->import([$this->record('P6', 2_400_000, ['company_external_id' => 'C-NEW', 'payer_tax_id' => '309887120', 'payer_name' => 'ZARAFSHON'])]);

        $payment = $this->paymentByOneC('P6');
        $this->assertNull($payment->company_id);
        $this->assertSame('309887120', $payment->payer_tax_id);
        $this->assertSame(PaymentReviewFlag::UnknownCompany, $payment->review_flag);
        $this->assertTrue(Payment::query()->unknownPayer()->exists());

        $company = Company::factory()->create(['tax_id' => '309887120']);
        $this->import([]);

        $payment->refresh();
        $this->assertSame($company->id, $payment->company_id);
        $this->assertNull($payment->review_flag);
        $this->assertNotNull($payment->auto_matched_at);
    }

    public function test_e8_a_foreign_currency_payment_is_flagged_not_matched_not_credit(): void
    {
        $invoice = $this->issued();

        $this->import([$this->record('P7', 500, ['currency' => 'USD', 'purpose' => $invoice->number])]);

        $payment = $this->paymentByOneC('P7');
        $this->assertSame(PaymentReviewFlag::ForeignCurrency, $payment->review_flag);
        $this->assertSame(0, $payment->allocations()->count());
        $this->assertEquals(0, CreditPosition::credit($this->annualClient->id));
    }

    public function test_status_mapping_and_a_1c_cancel_removes_allocations(): void
    {
        $invoice = $this->issued();
        $this->import([$this->record('P8', 1_000_000, ['status' => 'unposted', 'purpose' => $invoice->number])]);
        $this->assertPaymentStatus(PaymentStatus::Pending, 'P8');
        $this->assertSame(0, $this->paymentByOneC('P8')->allocations()->count(), 'Pending: not allocatable.');

        $this->import([$this->record('P8', 1_000_000, ['purpose' => $invoice->number])]);
        $this->assertPaymentStatus(PaymentStatus::Confirmed, 'P8');
        $this->assertSame(ClientInvoiceStatus::PartiallyPaid, $invoice->fresh()->status);

        $this->import([$this->record('P8', 1_000_000, ['status' => 'deleted', 'purpose' => $invoice->number])]);
        $payment = $this->paymentByOneC('P8');
        $this->assertSame(PaymentStatus::Cancelled, $payment->status);
        $this->assertSame(PaymentReviewFlag::CancelledInOneC, $payment->review_flag);
        $this->assertSame(0, $payment->allocations()->active()->count());
        $this->assertSame(__('payments.removed.cancelled'), $payment->allocations()->sole()->removed_reason);
        $this->assertSame(ClientInvoiceStatus::Issued, $invoice->fresh()->status);
        $this->assertEquals(0, (float) $invoice->fresh()->paid_total);

        // Re-posted: back to unallocated, no automatic re-match.
        $this->import([$this->record('P8', 1_000_000, ['purpose' => $invoice->number])]);
        $this->assertEquals(1_000_000, (float) $this->paymentByOneC('P8')->unallocated_amount);
        $this->assertSame(0, $this->paymentByOneC('P8')->allocations()->active()->count());
    }

    public function test_an_amount_lowered_in_1c_removes_the_newest_allocations_until_it_fits(): void
    {
        $first = $this->issued();
        $second = $this->issued();
        // 10 000 000: the first invoice (6 900 000) in full, 3 100 000 on the second.
        $this->import([$this->record('P9', 10_000_000, ['purpose' => "{$first->number} {$second->number}"])]);
        $payment = $this->paymentByOneC('P9');
        $this->assertSame(2, $payment->allocations()->active()->count());
        $this->assertSame(ClientInvoiceStatus::PartiallyPaid, $second->fresh()->status);

        $this->import([$this->record('P9', 8_000_000, ['purpose' => "{$first->number} {$second->number}"])]);

        $payment->refresh();
        $this->assertSame(PaymentReviewFlag::AmountChanged, $payment->review_flag);
        $this->assertSame(1, $payment->allocations()->active()->count(), 'The newest allocation went.');
        $this->assertSame(ClientInvoiceStatus::Paid, $first->fresh()->status);
        $this->assertSame(ClientInvoiceStatus::Issued, $second->fresh()->status);
        $this->assertEquals(8_000_000 - 6_900_000, (float) $payment->unallocated_amount);
        $this->assertEquals(8_000_000, (float) $payment->amount);
    }

    public function test_a_payer_changed_in_1c_removes_every_allocation_and_moves_the_payment(): void
    {
        $invoice = $this->issued();
        $this->import([$this->record('P10', 1_000_000, ['purpose' => $invoice->number])]);

        $this->import([$this->record('P10', 1_000_000, ['company_external_id' => 'C-2', 'payer_tax_id' => $this->perOrderClient->tax_id, 'purpose' => $invoice->number])]);

        $payment = $this->paymentByOneC('P10');
        $this->assertSame($this->perOrderClient->id, $payment->company_id);
        $this->assertSame(PaymentReviewFlag::PayerChanged, $payment->review_flag);
        $this->assertSame(0, $payment->allocations()->active()->count());
        $this->assertSame(ClientInvoiceStatus::Issued, $invoice->fresh()->status);
    }

    public function test_an_outgoing_payment_closes_its_refund_paid_less_and_paid_after_cancel(): void
    {
        $refund = Refund::factory()->create(['company_id' => $this->annualClient->id, 'amount' => 500_000, 'external_1c_id' => 'RQ-1', 'sync_state' => SyncState::Synced]);
        $cancelled = Refund::factory()->cancelled()->create(['company_id' => $this->annualClient->id, 'amount' => 300_000]);

        $this->import([
            $this->record('OUT1', 450_000, ['direction' => 'outgoing', 'basis_external_id' => 'RQ-1']),
            $this->record('OUT2', 300_000, ['direction' => 'outgoing', 'purpose' => "Vozvrat po {$cancelled->number}"]),
            $this->record('OUT3', 100_000, ['direction' => 'outgoing', 'purpose' => 'Prochee']),
        ]);

        $refund->refresh();
        $this->assertSame(RefundStatus::Paid, $refund->status);
        $this->assertEquals(450_000, (float) $refund->paid_amount);
        $this->assertSame($this->paymentByOneC('OUT1')->id, $refund->payment_id);
        $this->assertSame(RefundStatus::Paid, $cancelled->fresh()->status);
        $this->assertTrue($cancelled->statusHistory()->get()->contains(fn ($row) => ($row->meta['paid_after_cancel'] ?? false) === true));
        $this->assertTrue(Payment::query()->unlinkedOutgoing()->where('external_1c_id', 'OUT3')->exists());
    }

    public function test_part_b_qa_m4_the_other_company_flag_is_logged(): void
    {
        $foreign = $this->issued($this->perOrderClient);

        $this->import([$this->record('P11', 1_000_000, ['purpose' => "Za {$foreign->number}"])]);

        $entry = $this->paymentByOneC('P11')->statusHistory()->where('event', DocumentHistoryEvent::ChangedInOneC)->sole();
        $this->assertSame(PaymentReviewFlag::OtherCompanyInvoice->value, $entry->meta['flag']);
        $this->assertSame($foreign->number, $entry->meta['invoice']);
    }

    public function test_a_1c_cancel_of_the_outgoing_payment_puts_the_refund_back_to_requested(): void
    {
        Payment::factory()->confirmed()->create(['company_id' => $this->annualClient->id, 'amount' => 1_000_000, 'unallocated_amount' => 1_000_000, 'auto_matched_at' => now()]);
        $refund = Refund::factory()->create(['company_id' => $this->annualClient->id, 'amount' => 400_000, 'external_1c_id' => 'RQ-7', 'sync_state' => SyncState::Synced]);

        $this->import([$this->record('OUT7', 400_000, ['direction' => 'outgoing', 'basis_external_id' => 'RQ-7'])]);
        $this->assertSame(RefundStatus::Paid, $refund->fresh()->status);
        $this->assertEquals(600_000, CreditPosition::credit($this->annualClient->id));

        $this->import([$this->record('OUT7', 400_000, ['direction' => 'outgoing', 'basis_external_id' => 'RQ-7', 'status' => 'deleted'])]);

        $refund->refresh();
        $payment = $this->paymentByOneC('OUT7');
        $this->assertSame(RefundStatus::Requested, $refund->status);
        $this->assertNull($refund->payment_id);
        $this->assertNull($refund->paid_amount);
        $this->assertEquals(600_000, CreditPosition::credit($this->annualClient->id), 'Held again by the requested refund.');
        $this->assertSame(PaymentReviewFlag::CancelledInOneC, $payment->review_flag);
        $this->assertTrue($refund->statusHistory()->get()->contains(fn ($row) => $row->from_status === 'paid' && $row->to_status === 'requested' && ($row->meta['payment_cancelled_in_1c'] ?? false)));
        $this->assertSame($refund->number, $payment->statusHistory()->where('event', DocumentHistoryEvent::ChangedInOneC)->latest('id')->first()->meta['refund']);

        // Posted again: the refund is paid again.
        $this->import([$this->record('OUT7', 400_000, ['direction' => 'outgoing', 'basis_external_id' => 'RQ-7'])]);
        $this->assertSame(RefundStatus::Paid, $refund->fresh()->status);
    }

    public function test_a_1c_cancel_of_a_payment_that_paid_a_cancelled_refund_puts_it_back_to_cancelled(): void
    {
        Payment::factory()->confirmed()->create(['company_id' => $this->annualClient->id, 'amount' => 1_000_000, 'unallocated_amount' => 1_000_000, 'auto_matched_at' => now()]);
        $refund = Refund::factory()->cancelled()->create(['company_id' => $this->annualClient->id, 'amount' => 300_000]);

        $this->import([$this->record('OUT8', 300_000, ['direction' => 'outgoing', 'purpose' => "Vozvrat {$refund->number}"])]);
        $this->assertSame(RefundStatus::Paid, $refund->fresh()->status);
        $this->assertEquals(700_000, CreditPosition::credit($this->annualClient->id));

        $this->import([$this->record('OUT8', 300_000, ['direction' => 'outgoing', 'purpose' => "Vozvrat {$refund->number}", 'status' => 'deleted'])]);

        $this->assertSame(RefundStatus::Cancelled, $refund->fresh()->status);
        $this->assertEquals(1_000_000, CreditPosition::credit($this->annualClient->id), 'Back to credit.');
        $this->assertSame(PaymentReviewFlag::CancelledInOneC, $this->paymentByOneC('OUT8')->review_flag);
    }

    public function test_finding_3_a_failed_record_is_fetched_again_next_run(): void
    {
        $this->configurePayments();
        config(['one_c.endpoints.payments.since_param' => 'since', 'one_c.endpoints.payments.cursor_field' => 'changed']);
        $this->fakeOneC([
            $this->record('OK1', 100, ['changed' => '2026-11-01T10:00:00']),
            $this->record('BAD', 100, ['changed' => '2026-11-01T11:00:00', 'amount' => 'x']),
            $this->record('OK2', 100, ['changed' => '2026-11-01T12:00:00']),
        ]);

        $result = app(PaymentsImporter::class)->run(config('one_c.endpoints.payments'), null);

        $this->assertSame(1, $result->failed);
        $this->assertSame('2026-11-01T10:00:00', $result->nextCursor, 'Stops before the failed record.');

        $this->fakeOneC([$this->record('BAD', 100, ['changed' => '2026-11-01T11:00:00', 'amount' => 'x'])]);
        $this->assertNull(app(PaymentsImporter::class)->run(config('one_c.endpoints.payments'), '2026-11-01T10:00:00')->nextCursor, 'Never moves past it while it keeps failing.');
    }

    public function test_finding_3_start_time_cursors_do_not_move_after_a_failure(): void
    {
        config(['one_c.endpoints.stock.since_param' => 'since', 'one_c.endpoints.stock.method' => 'GET', 'one_c.endpoints.stock.path' => '/stock', 'one_c.base_url' => 'https://1c.test/hs/crm', 'one_c.token' => 'x', 'one_c.retries' => 0]);
        Http::fake(['1c.test/*' => Http::response([['product_external_id' => 'NOPE', 'warehouse_external_id' => 'W', 'quantity' => 1]])]);

        $result = app(StockImporter::class)->run(config('one_c.endpoints.stock'), '2026-01-01T00:00:00');

        $this->assertGreaterThan(0, $result->failed);
        $this->assertNull($result->nextCursor);
    }
}
