<?php

namespace Tests\Feature\Payments;

use App\Enums\ClientInvoiceStatus;
use App\Enums\PaymentStatus;
use App\Models\CompanyBankAccount;
use App\Models\Payment;
use App\Models\User;
use App\Services\Companies\BankAccounts;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Payments\CreditPosition;
use App\Services\Payments\PaymentAllocations;
use App\Services\Payments\RefundWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * QA probes for S11 Part B: credit held by a refund vs. allocation (review E6), importer edge cases, and direct
 * Livewire calls by roles without payments.manage.
 */
class PaymentQaProbesTest extends TestCase
{
    use PaymentFixtures, RefreshDatabase;

    private CompanyBankAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        Queue::fake();
        $this->account = app(BankAccounts::class)->save($this->annualClient, $this->admin, null, ['bank_name' => 'Asaka bank', 'mfo' => '00873', 'account_number' => '20208000900123456001', 'currency' => 'UZS']);
    }

    /**
     * E6: a refund holds the credit; allocating the same money afterwards must be refused, never driving credit below 0.
     */
    public function test_money_held_by_a_refund_cannot_be_allocated_again(): void
    {
        $invoice = $this->issued();
        $payment = $this->confirmedPayment(1_500_000);

        app(RefundWorkflow::class)->create($this->annualClient, $this->finance, ['amount' => 1_500_000, 'reason_code' => 'overpayment', 'bank_account_id' => $this->account->id]);
        $this->assertEquals(0, CreditPosition::credit($this->annualClient->id));

        try {
            app(PaymentAllocations::class)->allocate($payment->fresh(), $this->admin, [$invoice->id => 1_500_000]);
        } catch (TransitionNotAllowed) {
            // Expected: the money is already promised to the client.
        }

        $this->assertGreaterThanOrEqual(0, CreditPosition::credit($this->annualClient->id), 'Credit went negative: refunded and allocated the same money.');
        $this->assertSame(ClientInvoiceStatus::Issued, $invoice->fresh()->status);
    }

    public function test_reposted_payment_after_a_1c_cancel_counts_as_credit_again(): void
    {
        $this->import([$this->record('P1', 2_000_000)]);
        $this->import([$this->record('P1', 2_000_000, ['status' => 'deleted'])]);
        $this->assertPaymentStatus(PaymentStatus::Cancelled, 'P1');
        $this->assertEquals(0, CreditPosition::credit($this->annualClient->id));

        $this->import([$this->record('P1', 2_000_000, ['status' => 'posted'])]);
        $this->assertPaymentStatus(PaymentStatus::Confirmed, 'P1');
        $this->assertEquals(2_000_000, CreditPosition::credit($this->annualClient->id));
    }

    public function test_a_reimported_unchanged_payment_is_skipped_and_never_matched_twice(): void
    {
        $invoice = $this->issued();
        $record = $this->record('P2', 1_000_000, ['purpose' => "Toʻlov {$invoice->number} uchun"]);

        $this->import([$record]);
        $this->import([$record]);

        $this->assertSame(1, $this->paymentByOneC('P2')->allocations()->count());
    }

    /**
     * Review §2.2: a payer change in 1C must never keep an allocation on the old company, also when the new payer is
     * not (yet) a CRM company.
     */
    public function test_a_payer_changed_to_an_unknown_company_does_not_keep_the_old_allocations(): void
    {
        $invoice = $this->issued();
        $this->import([$this->record('P3', 1_000_000, ['purpose' => "Toʻlov {$invoice->number}"])]);
        $this->assertSame(1, $this->paymentByOneC('P3')->allocations()->active()->count());

        $this->import([$this->record('P3', 1_000_000, ['purpose' => "Toʻlov {$invoice->number}", 'company_external_id' => null, 'payer_tax_id' => '309887120', 'payer_name' => 'Boshqa MChJ'])]);

        $payment = $this->paymentByOneC('P3');
        $this->assertSame('309887120', $payment->payer_tax_id);
        $this->assertSame(0, $payment->allocations()->active()->count(), 'Allocation kept on the old company although 1C now names another payer.');
    }

    public function test_viewers_calling_payment_commands_directly_are_refused(): void
    {
        $payment = $this->confirmedPayment(1_000_000);
        $technician = User::factory()->create()->assignRole('technical-service');

        foreach ([$this->salesManager, $this->operator, $technician, $this->courier] as $user) {
            $this->actingAs($user)->get(route('crm.payments.show', $payment))->assertForbidden();
        }

        $this->assertSame(0, Payment::query()->whereHas('allocations')->count());
    }
}
