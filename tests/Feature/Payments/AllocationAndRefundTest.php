<?php

namespace Tests\Feature\Payments;

use App\Enums\ClientInvoiceStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\OneCSyncType;
use App\Enums\PaymentReviewFlag;
use App\Enums\RefundStatus;
use App\Enums\SyncState;
use App\Jobs\PushRefundToOneC;
use App\Livewire\Crm\Payments\Show;
use App\Models\CompanyBankAccount;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Refund;
use App\Services\Companies\BankAccounts;
use App\Services\Companies\CompanyManager;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\OneC\RefundSync;
use App\Services\Payments\CreditPosition;
use App\Services\Payments\PaymentAllocations;
use App\Services\Payments\PaymentChanged;
use App\Services\Payments\RefundCreditChanged;
use App\Services\Payments\RefundWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S11 Part B: manual allocation (locks, derived status, removal, review flags) and refunds (credit, D5, push,
 * cancel), plus the archive check (finding 11).
 */
class AllocationAndRefundTest extends TestCase
{
    use PaymentFixtures, RefreshDatabase;

    private CompanyBankAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        Queue::fake();
        // Added by the admin, so finance may refund to it (D5).
        $this->account = app(BankAccounts::class)->save($this->annualClient, $this->admin, null, ['bank_name' => 'Asaka bank', 'mfo' => '00873', 'account_number' => '20208000900123456001', 'currency' => 'UZS']);
    }

    private function allocations(): PaymentAllocations
    {
        return app(PaymentAllocations::class);
    }

    private function refunds(): RefundWorkflow
    {
        return app(RefundWorkflow::class);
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

    public function test_manual_part_allocations_derive_the_invoice_status(): void
    {
        $invoice = $this->issued();
        $payment = $this->confirmedPayment(10_000_000);

        $this->allocations()->allocate($payment, $this->finance, [$invoice->id => '4 000 000']);
        $this->assertSame(ClientInvoiceStatus::PartiallyPaid, $invoice->fresh()->status);
        $this->assertEquals(6_000_000, (float) $payment->fresh()->unallocated_amount);

        $this->allocations()->allocate($payment, $this->finance, [$invoice->id => 2_900_000]);
        $this->assertSame(ClientInvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertEquals(6_900_000, (float) $invoice->fresh()->paid_total);
        $this->assertSame(['issued', 'partially_paid', 'paid'], $invoice->statusHistory()->whereNull('event')->orderBy('id')->pluck('to_status')->slice(1)->values()->all());
        $this->assertSame($this->finance->id, $payment->allocations()->first()->created_by);
        $this->assertSame(2, $payment->statusHistory()->where('event', DocumentHistoryEvent::Allocated)->count());

        // Removing one: back to partly paid, money back to credit, row kept.
        $allocation = $payment->allocations()->latest('id')->first();
        $this->allocations()->remove($allocation, $this->finance, 'Wrong invoice');
        $this->assertSame(ClientInvoiceStatus::PartiallyPaid, $invoice->fresh()->status);
        $this->assertEquals(6_000_000, CreditPosition::credit($this->annualClient->id));
        $this->assertSame('Wrong invoice', $allocation->fresh()->removed_reason);
        $this->assertSame(2, PaymentAllocation::count());
    }

    public function test_never_over_allocate_a_payment_or_an_invoice_or_cross_companies(): void
    {
        $invoice = $this->issued();
        $other = $this->issued($this->perOrderClient);
        $payment = $this->confirmedPayment(1_000_000);

        $this->refused(fn () => $this->allocations()->allocate($payment, $this->finance, [$invoice->id => 2_000_000]),
            __('payments.allocate.errors.over_payment', ['amount' => '1'."\u{202F}".'000'."\u{202F}".'000']));
        $this->refused(fn () => $this->allocations()->allocate($payment, $this->finance, [$other->id => 500_000]), __('payments.allocate.errors.other_company'));

        $big = $this->confirmedPayment(20_000_000);
        $this->refused(fn () => $this->allocations()->allocate($big, $this->finance, [$invoice->id => 7_000_000]),
            __('payments.allocate.errors.over_invoice', ['number' => $invoice->number, 'amount' => '6'."\u{202F}".'900'."\u{202F}".'000']));
    }

    public function test_part_b_qa_m5_negative_or_invalid_amounts_are_refused(): void
    {
        $invoice = $this->issued();
        $payment = $this->confirmedPayment(1_000_000);

        foreach (['-500', '12.5', 'abc'] as $amount) {
            $this->refused(fn () => $this->allocations()->allocate($payment, $this->finance, [$invoice->id => $amount]), __('payments.allocate.errors.invalid'));
        }

        $this->assertSame(0, PaymentAllocation::count());
    }

    public function test_part_b_qa_m1_the_page_caps_amounts_at_the_company_credit(): void
    {
        $invoice = $this->issued();
        $payment = $this->confirmedPayment(1_500_000);
        $this->refunds()->create($this->annualClient, $this->finance, ['amount' => 800_000, 'reason_code' => 'overpayment', 'bank_account_id' => $this->account->id]);

        $this->assertEquals(700_000, PaymentAllocations::available($payment->fresh()));
        $this->refused(fn () => $this->allocations()->allocate($payment->fresh(), $this->finance, [$invoice->id => 1_500_000]),
            __('payments.allocate.errors.over_payment', ['amount' => '700'."\u{202F}".'000']));

        Livewire::actingAs($this->finance)->test(Show::class, ['payment' => $payment->fresh()])
            ->call('fillRemaining', $invoice->id)
            ->assertSet('amounts.'.$invoice->id, '700000')
            ->set('amounts.'.$invoice->id, '-5')
            ->assertSee(__('payments.allocate.errors.invalid'));

        $this->allocations()->allocate($payment->fresh(), $this->finance, [$invoice->id => 700_000]);
        $this->assertEquals(0, CreditPosition::credit($this->annualClient->id));
    }

    public function test_a_stale_dialog_is_refused_with_fresh_numbers(): void
    {
        $invoice = $this->issued();
        $payment = $this->confirmedPayment(5_000_000);
        $preview = $this->allocations()->preview($payment, [$invoice->id => 3_000_000]);

        // Someone else allocates meanwhile.
        $this->allocations()->allocate($payment, $this->admin, [$invoice->id => 1_000_000]);

        try {
            $this->allocations()->allocate($payment->fresh(), $this->finance, [$invoice->id => 3_000_000], $preview['signature']);
            $this->fail('Stale signature accepted');
        } catch (PaymentChanged $exception) {
            $this->assertEquals(4_000_000, $exception->preview['unallocated']);
        }

        $this->assertEquals(1_000_000, (float) $invoice->fresh()->paid_total);
    }

    public function test_only_confirmed_incoming_uzs_payments_with_a_company_are_allocatable(): void
    {
        $invoice = $this->issued();
        $unknown = Payment::factory()->confirmed()->create(['company_id' => null, 'payer_tax_id' => '1', 'amount' => 100, 'unallocated_amount' => 100]);
        $usd = Payment::factory()->confirmed()->create(['company_id' => $this->annualClient->id, 'currency' => 'USD', 'amount' => 100, 'unallocated_amount' => 100]);
        $pending = Payment::factory()->create(['company_id' => $this->annualClient->id, 'amount' => 100, 'unallocated_amount' => 100]);

        $this->refused(fn () => $this->allocations()->allocate($unknown, $this->finance, [$invoice->id => 100]), __('payments.allocate.refused.unknown'));
        $this->refused(fn () => $this->allocations()->allocate($usd, $this->finance, [$invoice->id => 100]), __('payments.allocate.refused.foreign'));
        $this->refused(fn () => $this->allocations()->allocate($pending, $this->finance, [$invoice->id => 100]), __('payments.allocate.refused.pending'));
    }

    public function test_only_payments_manage_allocates_and_reviews(): void
    {
        $invoice = $this->issued();
        $payment = $this->confirmedPayment(1_000_000);
        $payment->update(['review_flag' => PaymentReviewFlag::AmountChanged]);

        foreach ([$this->operator, $this->salesManager] as $user) {
            try {
                $this->allocations()->allocate($payment, $user, [$invoice->id => 100]);
                $this->fail('allowed');
            } catch (AuthorizationException) {
                $this->assertTrue(true);
            }
        }

        $this->allocations()->markReviewed($payment, $this->finance);
        $this->assertNull($payment->fresh()->review_flag);
        $this->assertTrue($payment->statusHistory()->where('event', DocumentHistoryEvent::Reviewed)->exists());
    }

    public function test_a_refund_holds_credit_and_is_pushed_to_1c(): void
    {
        $this->confirmedPayment(1_500_000);
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm', 'one_c.token' => 'x', 'one_c.retries' => 0, 'one_c.idempotency_header' => 'Idempotency-Key',
            'one_c.endpoints.refunds.method' => 'POST', 'one_c.endpoints.refunds.path' => '/refunds', 'one_c.endpoints.refunds.response_id_path' => 'guid',
        ]);

        $refund = $this->refunds()->create($this->annualClient, $this->finance, ['amount' => '1 000 000', 'reason_code' => 'overpayment', 'bank_account_id' => $this->account->id]);

        $this->assertSame(RefundStatus::Requested, $refund->status);
        $this->assertMatchesRegularExpression('/^RFD-\d{4}-\d{6}$/', $refund->number);
        $this->assertSame('20208000900123456001', $refund->bank_account_snapshot['account_number']);
        $this->assertEquals(500_000, CreditPosition::credit($this->annualClient->id));
        Queue::assertPushed(PushRefundToOneC::class);

        Http::fake(['1c.test/*' => Http::response(['guid' => 'RQ-1', 'number' => 'ЗВ-1'])]);
        $this->assertSame('created', app(RefundSync::class)->push($refund->id));
        Http::assertSent(fn (Request $request): bool => $request->header('Idempotency-Key')[0] === "refund:{$refund->id}" && (float) $request['amount'] === 1_000_000.0 && $request['bank_account'] === '20208000900123456001');
        $this->assertSame(SyncState::Synced, $refund->fresh()->sync_state);
        $this->assertSame('* * * * *', OneCSyncType::Refunds->schedule());

        // Over the remaining credit.
        $this->refused(fn () => $this->refunds()->create($this->annualClient, $this->finance, ['amount' => 600_000, 'reason_code' => 'overpayment', 'bank_account_id' => $this->account->id]),
            __('refunds.errors.over_credit', ['amount' => '500'."\u{202F}".'000']));
    }

    public function test_e6_a_credit_that_changed_since_the_dialog_is_reported(): void
    {
        $invoice = $this->issued();
        $payment = $this->confirmedPayment(1_500_000);
        $credit = CreditPosition::credit($this->annualClient->id);
        $this->allocations()->allocate($payment, $this->admin, [$invoice->id => 600_000]);

        try {
            $this->refunds()->create($this->annualClient, $this->finance, ['amount' => 1_500_000, 'reason_code' => 'overpayment', 'bank_account_id' => $this->account->id, 'expected_credit' => $credit]);
            $this->fail('created');
        } catch (RefundCreditChanged $exception) {
            $this->assertEquals(900_000, $exception->credit);
        }
    }

    public function test_d5_reason_text_and_roles(): void
    {
        $this->confirmedPayment(1_000_000);
        $mine = app(BankAccounts::class)->save($this->annualClient, $this->finance, null, ['bank_name' => 'Kapitalbank', 'mfo' => '01088', 'account_number' => '20208000900123456999', 'currency' => 'UZS']);

        $this->assertNotNull(RefundWorkflow::accountRefusal($mine, $this->finance));
        $this->refused(fn () => $this->refunds()->create($this->annualClient, $this->finance, ['amount' => 100, 'reason_code' => 'overpayment', 'bank_account_id' => $mine->id]),
            __('refunds.errors.d5', ['date' => $mine->changed_at->translatedFormat('j M')]));
        $this->assertNotNull($this->refunds()->create($this->annualClient, $this->admin, ['amount' => 100, 'reason_code' => 'overpayment', 'bank_account_id' => $mine->id]));

        $this->travel(31)->days();
        $this->assertNull(RefundWorkflow::accountRefusal($mine->fresh(), $this->finance));
        $this->refused(fn () => $this->refunds()->create($this->annualClient, $this->finance, ['amount' => 100, 'reason_code' => 'other', 'bank_account_id' => $mine->id]), __('refunds.errors.text_required'));

        $this->expectException(AuthorizationException::class);
        $this->refunds()->create($this->annualClient, $this->operator, ['amount' => 100, 'reason_code' => 'overpayment', 'bank_account_id' => $this->account->id]);
    }

    public function test_cancel_returns_the_amount_and_is_never_sent(): void
    {
        $this->confirmedPayment(1_000_000);
        $refund = $this->refunds()->create($this->annualClient, $this->finance, ['amount' => 400_000, 'reason_code' => 'overpayment', 'bank_account_id' => $this->account->id]);
        $this->assertEquals(600_000, CreditPosition::credit($this->annualClient->id));

        $this->refused(fn () => $this->refunds()->cancel($refund, $this->finance, ' '), __('crm.confirm.reason_required'));
        $cancelled = $this->refunds()->cancel($refund, $this->finance, 'Client keeps it');

        $this->assertSame(RefundStatus::Cancelled, $cancelled->status);
        $this->assertNull($cancelled->sync_state);
        $this->assertEquals(1_000_000, CreditPosition::credit($this->annualClient->id));
        $this->assertFalse(RefundSync::hasDue());
    }

    public function test_finding_11_credit_refunds_and_unallocated_payments_block_archiving(): void
    {
        $manager = app(CompanyManager::class);
        $this->confirmedPayment(1_000_000);

        $open = $manager->openDocuments($this->annualClient);
        $this->assertSame(1, $open['credit']);
        $this->assertSame(1, $open['unallocated_payments']);

        $this->refunds()->create($this->annualClient, $this->finance, ['amount' => 1_000_000, 'reason_code' => 'overpayment', 'bank_account_id' => $this->account->id]);
        $open = $manager->openDocuments($this->annualClient);
        $this->assertSame(0, $open['credit']);
        $this->assertSame(1, $open['refunds']);
    }

    public function test_the_exposure_breakdown(): void
    {
        $this->annualClient->update(['credit_limit' => 10_000_000]);
        $invoice = $this->issued();
        $payment = $this->confirmedPayment(8_000_000);
        $this->allocations()->allocate($payment, $this->finance, [$invoice->id => 2_000_000]);
        $this->acceptedOrder($this->annualClient, [[$this->service, 2]]);

        $position = CreditPosition::for($this->annualClient->fresh());

        $this->assertEquals(4_900_000, $position['owed']);
        $this->assertEquals(500_000, $position['unbilled']);
        $this->assertEquals(6_000_000, $position['credit']);
        $this->assertEquals(4_900_000 + 500_000 - 6_000_000, $position['exposure']);
        $this->assertFalse($position['over_limit']);
    }
}
