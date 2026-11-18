<?php

namespace Tests\Feature\Investments;

use App\Enums\OrderStatus;
use App\Enums\PaymentReviewFlag;
use App\Livewire\Crm\Clients\Show as CompanyShow;
use App\Livewire\Crm\Payments\Show as PaymentShow;
use App\Models\Company;
use App\Models\InvestmentAgreement;
use App\Models\PaymentAllocation;
use App\Services\Documents\CreditBlocked;
use App\Services\Documents\OrderWorkflow;
use App\Services\Investments\InvestmentContributions;
use App\Services\Payments\CreditPosition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Payments\PaymentFixtures;
use Tests\TestCase;

/**
 * QA (S12b Part A): the investor-payment guard through the real Livewire actions of the Payments page, the credit
 * block for a client that is also an investor, and direct Livewire access to an investor-only company card.
 */
class InvestmentPartAQaTest extends TestCase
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

    public function test_livewire_allocate_is_refused_while_flagged_and_works_after_mark_reviewed(): void
    {
        $invoice = $this->issued();
        $payment = $this->confirmedPayment(2_000_000);
        $payment->forceFill(['review_flag' => PaymentReviewFlag::InvestorPayment])->save();

        $component = Livewire::actingAs($this->finance)->test(PaymentShow::class, ['payment' => $payment])
            ->set('amounts', [$invoice->id => '1 000 000']);

        $this->assertSame(['error' => __('payments.allocate.refused.investor_payment')], $component->call('prepareAllocate')->effects['returns'][0]);
        $this->assertSame(__('payments.allocate.refused.investor_payment'), $component->call('allocate')->effects['returns'][0]);
        $this->assertSame(0, PaymentAllocation::query()->count());

        $component->call('markReviewed');
        $this->assertNull($payment->fresh()->review_flag);

        $component->set('amounts', [$invoice->id => '1 000 000'])->call('allocate');
        $this->assertSame(1, PaymentAllocation::query()->active()->count());
        $this->assertSame(1_000_000.0, CreditPosition::credit($this->annualClient->id));
    }

    public function test_livewire_allocate_is_refused_for_a_linked_contribution(): void
    {
        $invoice = $this->issued();
        $payment = $this->confirmedPayment(5_000_000);
        app(InvestmentContributions::class)->link($this->agreement, $payment, $this->finance);

        $component = Livewire::actingAs($this->admin)->test(PaymentShow::class, ['payment' => $payment->fresh()])
            ->set('amounts', [$invoice->id => '1 000 000'])
            ->call('allocate');

        $this->assertSame(__('payments.allocate.refused.investment'), $component->effects['returns'][0]);
        $this->assertSame(0, PaymentAllocation::query()->count());
        // markReviewed has nothing to clear on a linked contribution and leaves it out of credit.
        $component->call('markReviewed');
        $this->assertSame(0.0, CreditPosition::credit($this->annualClient->id));
    }

    public function test_a_flagged_investor_payment_does_not_lift_the_credit_block_until_reviewed(): void
    {
        $this->annualClient->forceFill(['credit_limit' => 0])->save();
        $payment = $this->confirmedPayment(1_290_000);
        $payment->forceFill(['review_flag' => PaymentReviewFlag::InvestorPayment])->save();
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]]);

        try {
            app(OrderWorkflow::class)->accept($order, $this->operator);
            $this->fail('Held investor money must not prepay an order.');
        } catch (CreditBlocked $blocked) {
            $this->assertTrue($blocked->check['no_credit']);
        }

        Livewire::actingAs($this->finance)->test(PaymentShow::class, ['payment' => $payment])->call('markReviewed');

        $this->assertSame(OrderStatus::Accepted, app(OrderWorkflow::class)->accept($order->fresh(), $this->operator)->status);
    }

    public function test_an_investor_only_card_is_404_through_livewire_for_staff_without_investments_view(): void
    {
        $investor = Company::factory()->investorOnly()->create();

        foreach ([$this->salesManager, $this->operator] as $user) {
            Livewire::actingAs($user)->test(CompanyShow::class, ['company' => $investor])->assertNotFound();
        }

        Livewire::actingAs($this->finance)->test(CompanyShow::class, ['company' => $investor])->assertOk();
        Livewire::actingAs($this->admin)->test(CompanyShow::class, ['company' => $investor])->assertOk();
    }
}
