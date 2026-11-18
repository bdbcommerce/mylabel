<?php

namespace Tests\Feature\Investments;

use App\Enums\DocumentHistoryEvent;
use App\Enums\GoodsReceiptStatus;
use App\Enums\InvestmentAgreementStatus;
use App\Enums\InvestmentPayoutStatus;
use App\Enums\InvestmentSettlementStatus;
use App\Models\Company;
use App\Models\CompanyBankAccount;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentCarryItem;
use App\Models\InvestmentContribution;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\User;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Investments\InvestmentPayoutWorkflow;
use App\Services\Investments\InvestmentPool;
use App\Services\Investments\InvestmentSettlementWorkflow;
use App\Services\Investments\InvestmentWriteoffs;
use App\Services\Payments\PaymentAllocations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Payments\PaymentFixtures;
use Tests\TestCase;

/**
 * QA (S12b Part B): segregation of duties when one admin does the finance step (confirm, request, propose), the
 * sole-admin exception and its log, a hand-recomputed settlement, and the file route for non-investment roles.
 *
 * Hand calculation: pool 5 printers × 1 120 000 incl. 12% VAT = 5 × 1 000 000 net; contribution 2 500 000 →
 * fraction 0,5. Two printers sold at 6 900 000 incl. VAT, invoice fully paid: revenue 2 × 6 160 714 = 12 321 428
 * (6 900 000 × 100/112 = 6 160 714,29 per unit, rounded per line: 13 800 000 × 100/112 = 12 321 428,57 → 12 321 429).
 */
class SettlementPartBQaTest extends TestCase
{
    use PaymentFixtures, RefreshDatabase;

    private User $secondAdmin;

    private User $purchaseManager;

    private Company $investor;

    private InvestmentAgreement $agreement;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        Queue::fake();
        $this->printer->stockBalances()->update(['on_hand' => 50]);
        $this->secondAdmin = User::factory()->create()->assignRole('admin');
        $this->purchaseManager = User::factory()->create()->assignRole('purchase-manager');
        $this->investor = Company::factory()->investorOnly()->create();

        $this->agreement = InvestmentAgreement::factory()->active()->create([
            'company_id' => $this->investor->id, 'starts_on' => today()->subMonths(6)->toDateString(), 'ends_on' => today()->toDateString(),
            'profit_share_pct' => 50,
        ]);
        $purchaseOrder = PurchaseOrder::factory()->create(['company_id' => Company::factory()->supplier()]);
        app(InvestmentPool::class)->tag($this->agreement, $purchaseOrder, $this->finance);
        $poItem = PurchaseOrderItem::factory()->create(['purchase_order_id' => $purchaseOrder->id, 'product_id' => $this->printer->id, 'qty' => 5, 'unit_price' => 1_120_000]);
        $receipt = GoodsReceipt::factory()->create(['purchase_order_id' => $purchaseOrder->id, 'status' => GoodsReceiptStatus::Posted,
            'received_at' => now()->subDays(10), 'approved_at' => now()->subDays(10)]);
        GoodsReceiptItem::factory()->create(['goods_receipt_id' => $receipt->id, 'purchase_order_item_id' => $poItem->id, 'qty_received' => 5]);
        $payment = Payment::factory()->confirmed()->create(['company_id' => $this->investor->id, 'amount' => 2_500_000, 'unallocated_amount' => 2_500_000, 'auto_matched_at' => now()]);
        InvestmentContribution::factory()->create(['investment_agreement_id' => $this->agreement->id, 'payment_id' => $payment->id, 'amount' => 2_500_000]);
        $payment->forceFill(['investment_agreement_id' => $this->agreement->id])->save();
        $this->agreement->forceFill(['status' => InvestmentAgreementStatus::Ended, 'ended_at' => now()])->save();
        $this->agreement->refresh();

        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 2]]);
        $invoice = $this->issuedInvoice($this->deliver($order, $this->printer, 2));
        $clientPayment = $this->confirmedPayment((float) $invoice->total);
        app(PaymentAllocations::class)->allocate($clientPayment, $this->finance, [$invoice->id => (float) $invoice->total]);
    }

    private function settlements(): InvestmentSettlementWorkflow
    {
        return app(InvestmentSettlementWorkflow::class);
    }

    public function test_hand_recomputed_settlement_and_an_admin_cannot_approve_what_they_confirmed(): void
    {
        $settlement = $this->settlements()->start($this->agreement, $this->admin);

        $this->assertEquals(5_000_000, (float) $settlement->pool_landed_cost);
        $this->assertEquals(0.5, (float) $settlement->funded_fraction);
        $this->assertEquals(12_321_429, (float) $settlement->revenue_net);
        $this->assertEquals(2_000_000, (float) $settlement->cost_of_sales);
        $this->assertEquals(10_321_429, (float) $settlement->gross_margin);
        // Tied: 3 unsold × 1 000 000 × 0,5; released 2 500 000 − 1 500 000.
        $this->assertEquals(1_500_000, (float) $settlement->principal_tied);
        $this->assertEquals(1_000_000, (float) $settlement->principal_released);

        // The admin plays finance and confirms; final profit after tax 8 000 000 → base 4 000 000 → share 2 000 000.
        $this->settlements()->saveInputs($settlement, $this->admin, ['final_profit' => '8 000 000']);
        $confirmed = $this->settlements()->confirm($settlement->fresh(), $this->admin);
        $this->assertEquals(4_000_000, (float) $confirmed->investor_base);
        $this->assertEquals(2_000_000, (float) $confirmed->investor_share);

        try {
            $this->settlements()->approve($confirmed, $this->admin);
            $this->fail('The confirming admin must not approve while another admin exists.');
        } catch (TransitionNotAllowed) {
            $this->assertSame(InvestmentSettlementStatus::Confirmed, $confirmed->fresh()->status);
        }

        $approved = $this->settlements()->approve($confirmed->fresh(), $this->secondAdmin);
        $this->assertFalse((bool) $approved->self_approved);
    }

    public function test_a_sole_admin_may_approve_their_own_steps_and_it_is_logged(): void
    {
        $this->secondAdmin->removeRole('admin');
        $this->secondAdmin->assignRole('finance');

        $settlement = $this->settlements()->start($this->agreement, $this->admin);
        $this->settlements()->saveInputs($settlement, $this->admin, ['final_profit' => '8 000 000']);
        $approved = $this->settlements()->approve($this->settlements()->confirm($settlement->fresh(), $this->admin), $this->admin);

        $this->assertTrue((bool) $approved->self_approved);
        $this->assertTrue($approved->statusHistory()->where('event', DocumentHistoryEvent::SelfApproved)->exists());

        $account = CompanyBankAccount::factory()->create(['company_id' => $this->investor->id]);
        $payout = app(InvestmentPayoutWorkflow::class)->request($this->agreement->fresh(), $this->admin, ['type' => 'profit_share', 'amount' => '1 000 000', 'company_bank_account_id' => $account->id]);
        $payout = app(InvestmentPayoutWorkflow::class)->approve($payout, $this->admin);
        $this->assertSame(InvestmentPayoutStatus::Approved, $payout->status);
        $this->assertTrue((bool) $payout->self_approved);
        $this->assertTrue($payout->statusHistory()->where('event', DocumentHistoryEvent::SelfApproved)->exists());

        $writeoff = app(InvestmentWriteoffs::class)->propose(InvestmentCarryItem::query()->firstOrFail(), $this->admin, 'dead_stock');
        $writeoff = app(InvestmentWriteoffs::class)->approve($writeoff, $this->admin);
        $this->assertTrue((bool) $writeoff->self_approved);
    }

    public function test_an_admin_cannot_approve_their_own_payout_request_while_another_admin_exists(): void
    {
        $settlement = $this->settlements()->start($this->agreement, $this->finance);
        $this->settlements()->saveInputs($settlement, $this->finance, ['final_profit' => '8 000 000']);
        $this->settlements()->approve($this->settlements()->confirm($settlement->fresh(), $this->finance), $this->admin);
        $account = CompanyBankAccount::factory()->create(['company_id' => $this->investor->id]);

        $payout = app(InvestmentPayoutWorkflow::class)->request($this->agreement->fresh(), $this->admin, ['type' => 'profit_share', 'amount' => '2 000 000', 'company_bank_account_id' => $account->id]);

        try {
            app(InvestmentPayoutWorkflow::class)->approve($payout, $this->admin);
            $this->fail('Own request.');
        } catch (TransitionNotAllowed) {
            $this->assertSame(InvestmentPayoutStatus::Requested, $payout->fresh()->status);
        }

        // Cap: the whole share is taken by the request.
        try {
            app(InvestmentPayoutWorkflow::class)->request($this->agreement->fresh(), $this->finance, ['type' => 'profit_share', 'amount' => '1', 'company_bank_account_id' => $account->id]);
            $this->fail('Over the cap.');
        } catch (TransitionNotAllowed $exception) {
            $this->assertSame('amount', $exception->field);
        }

        $this->assertSame(InvestmentPayoutStatus::Approved, app(InvestmentPayoutWorkflow::class)->approve($payout, $this->secondAdmin)->status);
    }

    public function test_investment_files_are_404_for_sales_manager_purchase_manager_and_operator(): void
    {
        Storage::fake('local');
        $settlement = $this->settlements()->start($this->agreement, $this->finance);
        $file = $this->settlements()->uploadFile($settlement, $this->finance, UploadedFile::fake()->create('foyda.pdf', 100, 'application/pdf'));

        foreach ([$this->salesManager, $this->purchaseManager, $this->operator, $this->courier] as $user) {
            $this->actingAs($user)->get(route('crm.investments.files.show', $file->id))->assertNotFound();
        }

        $this->actingAs($this->admin)->get(route('crm.investments.files.show', $file->id))->assertOk();
    }
}
