<?php

namespace Tests\Feature\SupplierInvoices;

use App\Enums\OneCSyncType;
use App\Enums\PaymentReviewFlag;
use App\Enums\StatusChangeSource;
use App\Enums\SupplierInvoiceStatus;
use App\Models\Payment;
use App\Models\SupplierInvoice;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\OneC\Handlers\PaymentsImporter;
use App\Services\Payments\SupplierInvoicePayments;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * S13 review §7: confirmed outgoing 1C payments pay approved supplier invoices by sure keys only (1C basis id, our SINV
 * number, the supplier's own number); the rest stays unallocated. 1C cancel / lower amount follow; finance allocates
 * by hand.
 */
class SupplierInvoicePaymentsTest extends TestCase
{
    use RefreshDatabase, SupplierInvoiceFixtures;

    /** @var list<array<string, mixed>> */
    private array $records = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupplierInvoices();
        Queue::fake();
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm',
            'one_c.token' => 'secret',
            'one_c.retries' => 0,
            'one_c.endpoints.payments.method' => 'GET',
            'one_c.endpoints.payments.path' => '/payments',
        ]);
        Http::fake(['1c.test/*' => fn () => Http::response($this->records)]);
    }

    /**
     * @param  list<array<string, mixed>>  $records
     */
    private function import(array $records): void
    {
        $this->records = $records;
        app(PaymentsImporter::class)->run(OneCSyncType::Payments->endpoint(), null);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function outgoing(string $id, float $amount, array $overrides = []): array
    {
        return $overrides + [
            'external_1c_id' => $id, 'status' => 'posted', 'company_external_id' => 'sup-1', 'payer_tax_id' => $this->supplier->tax_id,
            'direction' => 'outgoing', 'amount' => $amount, 'currency' => 'UZS', 'paid_at' => now()->toDateTimeString(), 'purpose' => '',
        ];
    }

    /**
     * An approved invoice for the 100 received label rolls (1 000 000).
     */
    private function approvedInvoice(string $supplierNumber = '1452'): SupplierInvoice
    {
        $po = $this->receivedPo();
        $invoice = $this->keyedIn($po, [[1, 100, 1_000_000]], ['supplier_number' => $supplierNumber]);

        return $this->invoices()->approve($this->invoices()->confirmMatch($invoice, $this->purchaser), $this->finance);
    }

    public function test_our_number_in_the_purpose_pays_it_partly_then_in_full(): void
    {
        $invoice = $this->approvedInvoice();

        $this->import([$this->outgoing('pp-1', 400_000, ['purpose' => "Toʻlov {$invoice->number} boʻyicha"])]);
        $invoice->refresh();
        $this->assertSame(SupplierInvoiceStatus::PartiallyPaid, $invoice->status);
        $this->assertEquals(400_000, $invoice->paid_total);
        $this->assertSame(StatusChangeSource::OneC, $invoice->statusHistory()->latest('id')->first()->source);

        $this->import([$this->outgoing('pp-2', 900_000, ['purpose' => "Qolgan qismi {$invoice->number}"])]);
        $this->assertSame(SupplierInvoiceStatus::Paid, $invoice->refresh()->status);
        $this->assertEquals(600_000, Payment::where('external_1c_id', 'pp-2')->sole()->allocations()->sole()->amount, 'Capped at what remains.');
        $this->assertEquals(300_000, Payment::where('external_1c_id', 'pp-2')->sole()->unallocated_amount, 'The rest is a supplier advance.');
    }

    public function test_the_basis_document_or_the_suppliers_own_number_also_match_nothing_else_does(): void
    {
        $invoice = $this->approvedInvoice('SF-0198');
        $invoice->forceFill(['external_1c_id' => 'sinv-1c-9'])->save();

        $this->import([$this->outgoing('pp-0', 100_000, ['purpose' => 'Yetkazib berilgan tovar uchun'])]);
        $this->assertSame(0, Payment::where('external_1c_id', 'pp-0')->sole()->allocations()->count(), 'No oldest-first fallback for outgoing money.');
        $this->assertTrue(Payment::query()->unlinkedOutgoing()->where('external_1c_id', 'pp-0')->exists());

        $this->import([$this->outgoing('pp-1', 100_000, ['basis_external_id' => 'sinv-1c-9'])]);
        $this->import([$this->outgoing('pp-2', 100_000, ['purpose' => 'Hisob-faktura № SF-0198, 2026'])]);
        $this->import([$this->outgoing('pp-3', 100_000, ['purpose' => 'Hisob-faktura № SF-01980'])]);

        $this->assertEquals(200_000, $invoice->refresh()->paid_total);
        $this->assertSame(0, Payment::where('external_1c_id', 'pp-3')->sole()->allocations()->count(), 'A longer number is not a match.');
    }

    public function test_only_approved_invoices_of_the_payee_are_paid(): void
    {
        $po = $this->receivedPo();
        $matched = $this->invoices()->confirmMatch($this->keyedIn($po, [[1, 100, 1_000_000]]), $this->purchaser);

        $this->import([$this->outgoing('pp-1', 100_000, ['purpose' => $matched->number])]);
        $this->assertSame(0, Payment::where('external_1c_id', 'pp-1')->sole()->allocations()->count(), 'Paid before approval: a supplier advance.');

        $this->import([$this->outgoing('pp-2', 100_000, ['purpose' => $matched->number, 'direction' => 'incoming'])]);
        $this->assertEquals(0, $matched->refresh()->paid_total);
    }

    public function test_a_1c_cancel_or_lower_amount_puts_the_invoice_back(): void
    {
        $invoice = $this->approvedInvoice();
        $this->import([$this->outgoing('pp-1', 1_000_000, ['purpose' => $invoice->number])]);
        $this->assertSame(SupplierInvoiceStatus::Paid, $invoice->refresh()->status);

        $this->import([$this->outgoing('pp-1', 600_000, ['purpose' => $invoice->number])]);
        $payment = Payment::where('external_1c_id', 'pp-1')->sole();
        $this->assertSame(PaymentReviewFlag::AmountChanged, $payment->review_flag);
        $this->assertSame(SupplierInvoiceStatus::Approved, $invoice->refresh()->status);
        $this->assertEquals(0, $invoice->paid_total);

        app(SupplierInvoicePayments::class)->allocate($payment, $this->finance, [$invoice->id => '600 000']);
        $this->assertSame(SupplierInvoiceStatus::PartiallyPaid, $invoice->refresh()->status);

        $this->import([$this->outgoing('pp-1', 600_000, ['purpose' => $invoice->number, 'status' => 'deleted'])]);
        $this->assertSame(PaymentReviewFlag::CancelledInOneC, $payment->refresh()->review_flag);
        $this->assertSame(SupplierInvoiceStatus::Approved, $invoice->refresh()->status);
        $this->assertSame(0, $payment->allocations()->active()->count());
    }

    public function test_manual_allocation_is_for_finance_and_outgoing_payments_only(): void
    {
        $invoice = $this->approvedInvoice();
        $payment = Payment::factory()->outgoing()->confirmed()->create(['company_id' => $this->supplier->id, 'amount' => 300_000, 'unallocated_amount' => 300_000, 'currency' => 'UZS']);

        try {
            app(SupplierInvoicePayments::class)->allocate($payment, $this->purchaser, [$invoice->id => 100_000]);
            $this->fail('Purchase managers never allocate payments (SoD).');
        } catch (AuthorizationException) {
        }

        try {
            app(SupplierInvoicePayments::class)->allocate($payment, $this->finance, [$invoice->id => 400_000]);
            $this->fail('More than the payment holds.');
        } catch (TransitionNotAllowed) {
        }

        app(SupplierInvoicePayments::class)->allocate($payment, $this->finance, [$invoice->id => 300_000]);
        $this->assertEquals(300_000, $invoice->refresh()->paid_total);
        $this->assertEquals(0, $payment->refresh()->unallocated_amount);

        $incoming = Payment::factory()->confirmed()->create(['company_id' => $this->supplier->id, 'amount' => 100_000, 'unallocated_amount' => 100_000, 'currency' => 'UZS']);
        $this->expectException(TransitionNotAllowed::class);
        app(SupplierInvoicePayments::class)->allocate($incoming, $this->finance, [$invoice->id => 100_000]);
    }
}
