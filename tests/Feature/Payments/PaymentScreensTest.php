<?php

namespace Tests\Feature\Payments;

use App\Enums\ClientInvoiceStatus;
use App\Enums\PaymentReviewFlag;
use App\Livewire\Crm\Clients\Show as ClientShow;
use App\Livewire\Crm\Payments\Index as PaymentsIndex;
use App\Livewire\Crm\Payments\Show as PaymentShow;
use App\Livewire\Crm\Refunds\Show as RefundShow;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Services\Companies\BankAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S11 Part B screens (spec §1, §2, §3.5–§3.9): who reaches payments / refunds, the list chips, the payment page
 * (allocate, remove, review), the refund dialog and page, the Moliya tab per role (Q8), the sidebar and 360px markup.
 */
class PaymentScreensTest extends TestCase
{
    use PaymentFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        Queue::fake();
    }

    public function test_only_admin_and_finance_reach_payments_and_refunds(): void
    {
        $payment = $this->confirmedPayment(1_000_000);
        $refund = Refund::factory()->create(['company_id' => $this->annualClient->id]);

        foreach ([$this->admin, $this->finance] as $user) {
            $this->actingAs($user)->get(route('crm.payments'))->assertOk();
            $this->actingAs($user)->get(route('crm.payments.show', $payment))->assertOk();
            $this->actingAs($user)->get(route('crm.refunds'))->assertOk();
            $this->actingAs($user)->get(route('crm.refunds.show', $refund))->assertOk();
        }

        $technician = User::factory()->create()->assignRole('technical-service');

        foreach ([$this->operator, $this->salesManager, $this->courier, $technician] as $user) {
            $this->actingAs($user)->get(route('crm.payments'))->assertForbidden();
            $this->actingAs($user)->get(route('crm.payments.show', $payment))->assertForbidden();
            $this->actingAs($user)->get(route('crm.refunds.show', $refund))->assertForbidden();
        }
    }

    public function test_list_chips_queue_unknown_payer_and_phone_cards(): void
    {
        $credit = $this->confirmedPayment(1_000_000);
        $unknown = Payment::factory()->confirmed()->create(['company_id' => null, 'payer_tax_id' => '309887120', 'payer_name' => 'ZARAFSHON', 'amount' => 5, 'unallocated_amount' => 5, 'review_flag' => PaymentReviewFlag::UnknownCompany]);

        Livewire::actingAs($this->finance)->test(PaymentsIndex::class)
            ->assertSee([$credit->number, $unknown->number, 'ZARAFSHON', 'data-chip="queue"', 'data-chip="unknown"', 'divide-y divide-line @4xl:hidden', 'min-h-11'], false)
            ->call('toggleFilter', 'unknown')
            ->assertSee($unknown->number)
            ->assertDontSee($credit->number)
            ->call('toggleFilter', 'unallocated')
            ->assertSee($credit->number)
            ->assertDontSee($unknown->number);

        // Q12: a payment whose company credit was refunded leaves the Unallocated chip.
        Refund::factory()->create(['company_id' => $this->annualClient->id, 'amount' => 1_000_000]);
        $this->assertSame(0, Payment::query()->unallocated()->count());
        $this->assertSame(1, Payment::query()->queue()->count(), 'Only the unknown payer stays queued.');
    }

    public function test_the_payment_page_allocates_with_fill_and_removes(): void
    {
        $invoice = $this->issued();
        $payment = $this->confirmedPayment(10_000_000);

        $page = Livewire::actingAs($this->finance)->test(PaymentShow::class, ['payment' => $payment])
            ->assertSee(['data-allocate', 'data-open-invoice="'.$invoice->number.'"'], false)
            ->call('fillRemaining', $invoice->id)
            ->assertSet('amounts.'.$invoice->id, '6900000')
            ->set('amounts.'.$invoice->id, '7000000')
            ->assertSee(__('payments.allocate.errors.row_over', ['amount' => '6'."\u{202F}".'900'."\u{202F}".'000']))
            ->call('fillOldestFirst')
            ->call('prepareAllocate')
            ->assertHasNoErrors()
            ->call('allocate', '')
            ->assertSee(__('payments.allocate.flash'));

        $this->assertSame(ClientInvoiceStatus::Paid, $invoice->fresh()->status);
        $allocation = $payment->allocations()->sole();

        $page->call('removeAllocation', $allocation->id, '')
            ->assertReturned(__('crm.confirm.reason_required'))
            ->call('removeAllocation', $allocation->id, 'Wrong')
            ->assertSee(__('payments.remove.flash'));
        $this->assertSame(ClientInvoiceStatus::Issued, $invoice->fresh()->status);
    }

    public function test_the_refund_dialog_from_the_moliya_tab(): void
    {
        $this->confirmedPayment(1_500_000);
        $account = app(BankAccounts::class)->save($this->annualClient, $this->admin, null, ['bank_name' => 'Asaka bank', 'mfo' => '00873', 'account_number' => '20208000900123456001', 'currency' => 'UZS']);
        app(BankAccounts::class)->save($this->annualClient, $this->finance, null, ['bank_name' => 'Kapitalbank', 'mfo' => '01088', 'account_number' => '20208000900123456999', 'currency' => 'UZS']);

        $component = Livewire::actingAs($this->finance)->test(ClientShow::class, ['company' => $this->annualClient])
            ->set('tab', 'finance')
            ->assertSee(['data-exposure', 'data-unallocated-payments', 'data-action="refund"'], false)
            ->call('openRefund', $this->annualClient->id)
            ->assertSet('refundForm.amount', '1500000')
            ->assertSet('refundForm.bank_account_id', (string) $account->id)
            ->assertSee(['data-refund-modal', 'data-d5'], false)
            ->set('refundForm.amount', '2000000')
            ->call('createRefund')
            ->assertSee(__('refunds.errors.over_credit', ['amount' => '1'."\u{202F}".'500'."\u{202F}".'000']))
            ->set('refundForm.amount', '1000000')
            ->call('createRefund');

        $refund = Refund::sole();
        $component->assertRedirect(route('crm.refunds.show', $refund));

        Livewire::actingAs($this->finance)->test(RefundShow::class, ['refund' => $refund])
            ->assertSee(['data-refund-movement', 'data-account-snapshot', '20208000900123456001'], false)
            ->call('cancelRefund', 'Client keeps it')
            ->assertSee(__('refunds.cancel.flash'));
    }

    public function test_the_moliya_tab_per_role(): void
    {
        $this->issued();
        $this->confirmedPayment(1_000_000);

        foreach ([$this->operator, $this->salesManager] as $user) {
            Livewire::actingAs($user)->test(ClientShow::class, ['company' => $this->annualClient])
                ->set('tab', 'finance')
                ->assertSee(['data-exposure', 'data-open-invoices'], false)
                ->assertDontSee(['data-unallocated-payments', 'data-action="refund"', 'data-refunds-card'], false);
        }

        Livewire::actingAs($this->finance)->test(ClientShow::class, ['company' => $this->annualClient])
            ->set('tab', 'finance')
            ->assertSee(['data-unallocated-payments', 'data-refunds-card'], false);
        $this->actingAs($this->courier)->get(route('crm.clients.show', ['company' => $this->annualClient, 'tab' => 'finance']))->assertForbidden();
    }

    public function test_sidebar_items_and_the_amber_payments_badge(): void
    {
        Payment::factory()->confirmed()->create(['company_id' => null, 'payer_tax_id' => '1', 'amount' => 5, 'unallocated_amount' => 5, 'review_flag' => PaymentReviewFlag::UnknownCompany]);

        $this->actingAs($this->finance)->get(route('crm.payments'))->assertOk()
            ->assertSee(['href="'.route('crm.payments').'"', 'href="'.route('crm.refunds').'"', 'data-nav-badge="payments"', 'data-nav-badge-warn'], false);

        $this->actingAs($this->operator)->get(route('crm.invoices'))->assertOk()
            ->assertDontSee('href="'.route('crm.payments').'"', false);
    }

    public function test_the_invoice_page_hints_at_unallocated_credit(): void
    {
        $invoice = $this->issued();
        $payment = $this->confirmedPayment(500_000);

        $this->actingAs($this->finance)->get(route('crm.invoices.show', $invoice))->assertOk()
            ->assertSee(['data-credit-hint', route('crm.payments.show', ['payment' => $payment, 'invoice' => $invoice->id])], false);
        $this->actingAs($this->operator)->get(route('crm.invoices.show', $invoice))->assertOk()->assertDontSee('data-credit-hint', false);

        Livewire::actingAs($this->finance)->withQueryParams(['invoice' => $invoice->id])->test(PaymentShow::class, ['payment' => $payment])
            ->assertSet('amounts.'.$invoice->id, '500000');
    }
}
