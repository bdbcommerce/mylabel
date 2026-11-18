<?php

namespace Tests\Feature\Investments;

use App\Enums\ClientInvoiceStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\InvestmentAgreementStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentReviewFlag;
use App\Enums\PaymentStatus;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentContribution;
use App\Models\Payment;
use App\Models\Refund;
use App\Services\Documents\CreditBlocked;
use App\Services\Documents\OfferDocument;
use App\Services\Documents\OrderWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Investments\InvestmentContributions;
use App\Services\Payments\CreditPosition;
use App\Services\Payments\PaymentAllocations;
use App\Services\Payments\PaymentMatcher;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Payments\PaymentFixtures;
use Tests\TestCase;

/**
 * S12b G9 / C1: investment money never becomes client credit, never pays invoices, never lifts the credit block,
 * also for a company that is both a client and an investor. The 1C import holds back what looks like investor money;
 * a linked contribution follows its 1C payment.
 */
class InvestorPaymentGuardTest extends TestCase
{
    use PaymentFixtures, RefreshDatabase;

    private InvestmentAgreement $agreement;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        Queue::fake();
        $this->annualClient->forceFill(['external_1c_id' => 'C-1', 'is_investor' => true])->save();
        $this->agreement = InvestmentAgreement::factory()->active()->create(['company_id' => $this->annualClient->id]);
    }

    private function contributions(): InvestmentContributions
    {
        return app(InvestmentContributions::class);
    }

    private function linkedPayment(float $amount): Payment
    {
        $payment = $this->confirmedPayment($amount);
        $this->contributions()->link($this->agreement, $payment, $this->finance);

        return $payment->fresh();
    }

    // Credit, matching, allocation

    public function test_a_linked_contribution_is_not_client_credit_and_cannot_be_allocated(): void
    {
        $invoice = $this->issued();
        $payment = $this->linkedPayment(50_000_000);

        $this->assertSame($this->agreement->id, $payment->investment_agreement_id);
        $this->assertEquals(50_000_000, (float) $payment->investmentContribution->amount);
        $this->assertSame(0.0, CreditPosition::credit($this->annualClient->id));
        $this->assertFalse(PaymentMatcher::eligible($payment->forceFill(['auto_matched_at' => null])));
        $this->assertSame(__('payments.allocate.refused.investment'), PaymentAllocations::refusal($payment));

        $this->expectException(TransitionNotAllowed::class);
        app(PaymentAllocations::class)->allocate($payment->fresh(), $this->finance, [$invoice->id => 1_000_000]);
    }

    public function test_client_money_of_the_same_company_still_counts_as_credit_next_to_a_contribution(): void
    {
        $this->linkedPayment(50_000_000);
        $this->confirmedPayment(2_000_000);

        $this->assertSame(2_000_000.0, CreditPosition::credit($this->annualClient->id));
        $this->assertSame(1, Payment::query()->creditable()->where('company_id', $this->annualClient->id)->count());
    }

    public function test_investment_money_never_lifts_the_credit_block_on_order_accept(): void
    {
        $this->annualClient->forceFill(['credit_limit' => 0])->save();
        $this->linkedPayment(50_000_000);
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]]);

        try {
            app(OrderWorkflow::class)->accept($order, $this->operator);
            $this->fail('A contribution must not cover a prepaid-only order.');
        } catch (CreditBlocked $blocked) {
            $this->assertTrue($blocked->check['no_credit']);
            $this->assertSame(0.0, $blocked->check['credit']);
        }

        // Ordinary client money still does.
        $this->confirmedPayment(1_290_000);
        $this->assertSame(OrderStatus::Accepted, app(OrderWorkflow::class)->accept($order->fresh(), $this->operator)->status);
    }

    public function test_a_payment_held_as_investor_payment_is_not_credit_until_reviewed(): void
    {
        $payment = $this->confirmedPayment(3_000_000);
        $payment->forceFill(['review_flag' => PaymentReviewFlag::InvestorPayment])->save();

        $this->assertSame(0.0, CreditPosition::credit($this->annualClient->id));
        $this->assertSame(__('payments.allocate.refused.investor_payment'), PaymentAllocations::refusal($payment));

        app(PaymentAllocations::class)->markReviewed($payment, $this->finance);

        $this->assertSame(3_000_000.0, CreditPosition::credit($this->annualClient->id));
        $this->assertNull(PaymentAllocations::refusal($payment->fresh()));
    }

    // The 1C import guard

    public function test_the_import_holds_back_payments_of_a_payer_with_an_open_agreement(): void
    {
        $invoice = $this->issued();

        $this->import([$this->record('P1', (float) $invoice->total, ['purpose' => 'Oldindan toʻlov'])]);

        $payment = $this->paymentByOneC('P1');
        $this->assertSame(PaymentReviewFlag::InvestorPayment, $payment->review_flag);
        $this->assertNotNull($payment->auto_matched_at);
        $this->assertSame(0, $payment->allocations()->count());
        $this->assertSame(ClientInvoiceStatus::Issued, $invoice->fresh()->status);
        $this->assertSame(0.0, CreditPosition::credit($this->annualClient->id));
        $this->assertSame(1, Payment::query()->needsReview()->count());

        // Reviewed as client money: credit, allocated by hand, the guard doesn't hold it again on a re-import.
        app(PaymentAllocations::class)->markReviewed($payment, $this->finance);
        $this->import([$this->record('P1', (float) $invoice->total, ['purpose' => 'Oldindan toʻlov', 'reference' => 'X'])]);
        $this->assertNull($payment->fresh()->review_flag);
        app(PaymentAllocations::class)->allocate($payment->fresh(), $this->finance, [$invoice->id => (float) $invoice->total]);
        $this->assertSame(ClientInvoiceStatus::Paid, $invoice->fresh()->status);
    }

    public function test_a_payment_naming_its_own_invoice_is_matched_even_with_an_open_agreement(): void
    {
        $byNumber = $this->issued();
        $byBasis = $this->issued();
        $byBasis->forceFill(['external_1c_id' => 'INV-1C-77'])->save();
        $foreign = $this->issued($this->perOrderClient);

        $this->import([
            $this->record('P11', (float) $byNumber->total, ['purpose' => "Oplata po schetu {$byNumber->number}"]),
            $this->record('P12', (float) $byBasis->total, ['basis_external_id' => 'INV-1C-77', 'purpose' => 'Oplata']),
            // Another company's invoice is not "its own": held.
            $this->record('P13', 1_000_000, ['purpose' => "Oplata {$foreign->number}"]),
        ]);

        $this->assertNull($this->paymentByOneC('P11')->review_flag);
        $this->assertSame(ClientInvoiceStatus::Paid, $byNumber->fresh()->status);
        $this->assertNull($this->paymentByOneC('P12')->review_flag);
        $this->assertSame(ClientInvoiceStatus::Paid, $byBasis->fresh()->status);
        $this->assertSame(PaymentReviewFlag::InvestorPayment, $this->paymentByOneC('P13')->review_flag);
    }

    public function test_an_ia_token_is_held_even_when_it_also_names_an_invoice(): void
    {
        $invoice = $this->issued();

        $this->import([$this->record('P14', (float) $invoice->total, ['purpose' => "{$invoice->number} va {$this->agreement->number} hissa"])]);

        $this->assertSame(PaymentReviewFlag::InvestorPayment, $this->paymentByOneC('P14')->review_flag);
        $this->assertSame(ClientInvoiceStatus::Issued, $invoice->fresh()->status);
    }

    public function test_the_import_holds_back_a_payment_naming_an_agreement_even_without_one(): void
    {
        $this->agreement->forceFill(['status' => InvestmentAgreementStatus::Ended])->save();
        $invoice = $this->issued($this->perOrderClient);
        $this->perOrderClient->update(['external_1c_id' => 'C-2']);

        $this->import([
            $this->record('P2', 5_000_000, ['purpose' => 'Hissa IA-2026-000001 boʻyicha']),
            $this->record('P3', (float) $invoice->total, ['company_external_id' => 'C-2', 'payer_tax_id' => $this->perOrderClient->tax_id, 'purpose' => "{$invoice->number}"]),
        ]);

        $this->assertSame(PaymentReviewFlag::InvestorPayment, $this->paymentByOneC('P2')->review_flag);
        // A plain client payment of another company: matched as before.
        $this->assertNull($this->paymentByOneC('P3')->review_flag);
        $this->assertSame(ClientInvoiceStatus::Paid, $invoice->fresh()->status);
    }

    public function test_a_client_and_investor_with_no_open_agreement_is_matched_as_before(): void
    {
        $this->agreement->forceFill(['status' => InvestmentAgreementStatus::Ended])->save();
        $invoice = $this->issued();

        $this->import([$this->record('P4', (float) $invoice->total + 100_000, ['purpose' => "Oplata {$invoice->number}"])]);

        $payment = $this->paymentByOneC('P4');
        $this->assertNull($payment->review_flag);
        $this->assertSame(ClientInvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame(100_000.0, CreditPosition::credit($this->annualClient->id));
    }

    public function test_media_or_other_words_ending_in_ia_dash_do_not_trigger_the_guard(): void
    {
        $this->agreement->forceFill(['status' => InvestmentAgreementStatus::Ended])->save();

        $this->import([$this->record('P5', 1_000_000, ['purpose' => 'MEDIA-servis uchun avans'])]);

        $this->assertNull($this->paymentByOneC('P5')->review_flag);
        $this->assertSame(1_000_000.0, CreditPosition::credit($this->annualClient->id));
    }

    // Linked payments changed in 1C

    public function test_1c_cancelling_a_linked_payment_cancels_the_contribution_and_flags_it(): void
    {
        $this->import([$this->record('P6', 40_000_000)]);
        $this->contributions()->link($this->agreement, $this->paymentByOneC('P6'), $this->finance);

        $this->import([$this->record('P6', 40_000_000, ['status' => 'deleted'])]);

        $payment = $this->paymentByOneC('P6');
        $contribution = InvestmentContribution::where('payment_id', $payment->id)->sole();
        $this->assertNotNull($contribution->cancelled_at);
        $this->assertSame(PaymentReviewFlag::CancelledInOneC, $payment->review_flag);
        $this->assertTrue($this->agreement->statusHistory()->where('event', DocumentHistoryEvent::ContributionChangedInOneC)->where('meta->change', 'cancelled')->exists());

        // Posted again: the contribution comes back.
        $this->import([$this->record('P6', 40_000_000)]);
        $this->assertNull($contribution->fresh()->cancelled_at);
        $this->assertSame(0.0, CreditPosition::credit($this->annualClient->id));
    }

    public function test_1c_lowering_a_linked_payment_lowers_the_contribution_and_flags_it(): void
    {
        $this->import([$this->record('P7', 40_000_000)]);
        $this->contributions()->link($this->agreement, $this->paymentByOneC('P7'), $this->finance);

        $this->import([$this->record('P7', 30_000_000)]);

        $payment = $this->paymentByOneC('P7');
        $this->assertEquals(30_000_000, (float) $payment->investmentContribution->amount);
        $this->assertSame(PaymentReviewFlag::AmountChanged, $payment->review_flag);
        $this->assertSame(0.0, CreditPosition::credit($this->annualClient->id));
    }

    public function test_1c_moving_a_linked_payment_to_another_payer_removes_the_link(): void
    {
        $this->perOrderClient->update(['external_1c_id' => 'C-2']);
        $this->import([$this->record('P8', 40_000_000)]);
        $this->contributions()->link($this->agreement, $this->paymentByOneC('P8'), $this->finance);

        $this->import([$this->record('P8', 40_000_000, ['company_external_id' => 'C-2', 'payer_tax_id' => $this->perOrderClient->tax_id])]);

        $payment = $this->paymentByOneC('P8');
        $this->assertNull($payment->investment_agreement_id);
        $this->assertSame(0, InvestmentContribution::count());
        $this->assertSame(PaymentReviewFlag::PayerChanged, $payment->review_flag);
    }

    // Link / unlink

    public function test_link_refusals(): void
    {
        $other = $this->confirmedPayment(1_000_000, $this->perOrderClient);
        $pending = Payment::factory()->create(['company_id' => $this->annualClient->id, 'amount' => 1_000_000, 'unallocated_amount' => 1_000_000]);
        $invoice = $this->issued();
        $allocated = $this->confirmedPayment(2_000_000);
        app(PaymentAllocations::class)->allocate($allocated, $this->finance, [$invoice->id => 1_000_000]);
        $linked = $this->linkedPayment(3_000_000);

        foreach ([
            [$other, 'other_company'], [$pending, 'not_confirmed'], [$allocated->fresh(), 'allocated'],
        ] as [$payment, $reason]) {
            $this->assertSame(__("investments.contributions.refused.{$reason}"), InvestmentContributions::refusal($this->agreement, $payment), $reason);
        }

        $this->expectException(TransitionNotAllowed::class);
        $this->contributions()->link($this->agreement, $linked, $this->finance);
    }

    public function test_link_is_refused_when_a_refund_holds_the_money(): void
    {
        $payment = $this->confirmedPayment(5_000_000);
        Refund::factory()->create(['company_id' => $this->annualClient->id, 'amount' => 4_000_000]);

        $this->expectException(TransitionNotAllowed::class);
        $this->expectExceptionMessage(__('investments.contributions.refused.held_by_refund', ['amount' => OfferDocument::money(1_000_000)]));
        $this->contributions()->link($this->agreement, $payment, $this->finance);
    }

    public function test_only_investments_manage_links_and_unlink_gives_the_money_back_to_credit(): void
    {
        $payment = $this->confirmedPayment(5_000_000);
        $payment->forceFill(['review_flag' => PaymentReviewFlag::InvestorPayment])->save();

        try {
            $this->contributions()->link($this->agreement, $payment, $this->salesManager);
            $this->fail('A sales manager must not link contributions.');
        } catch (AuthorizationException $exception) {
            $this->assertSame(404, $exception->status());
        }

        $contribution = $this->contributions()->link($this->agreement, $payment, $this->finance);
        $this->assertNull($payment->fresh()->review_flag, 'Linking clears "Investor payment?".');
        $this->assertTrue($payment->statusHistory()->where('event', DocumentHistoryEvent::InvestmentLinked)->exists());

        $this->contributions()->unlink($contribution, $this->finance, 'Mijozning oddiy oldindan toʻlovi ekan');

        $this->assertNull($payment->fresh()->investment_agreement_id);
        $this->assertSame(0, InvestmentContribution::count());
        $this->assertSame(5_000_000.0, CreditPosition::credit($this->annualClient->id));
        $this->assertTrue($this->agreement->statusHistory()->where('event', DocumentHistoryEvent::ContributionUnlinked)->exists());
    }

    public function test_contributions_are_linked_only_while_the_agreement_takes_money_in(): void
    {
        $this->agreement->forceFill(['status' => InvestmentAgreementStatus::Ended])->save();

        $this->expectException(AuthorizationException::class);
        $this->contributions()->link($this->agreement->fresh(), $this->confirmedPayment(1_000_000), $this->finance);
    }

    public function test_pending_and_cancelled_linked_payments_stay_out_of_credit(): void
    {
        $payment = $this->linkedPayment(5_000_000);
        $payment->forceFill(['status' => PaymentStatus::Cancelled])->save();

        $this->assertSame(0.0, CreditPosition::credit($this->annualClient->id));
    }
}
