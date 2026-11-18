<?php

namespace Tests\Feature\Investments;

use App\Enums\DocumentHistoryEvent;
use App\Enums\GoodsReceiptStatus;
use App\Enums\InvestmentAgreementStatus;
use App\Enums\InvestmentCarryKind;
use App\Enums\InvestmentCarryStatus;
use App\Enums\InvestmentPayoutStatus;
use App\Enums\InvestmentPayoutType;
use App\Enums\InvestmentPrincipalTerms;
use App\Enums\InvestmentSettlementKind;
use App\Enums\InvestmentSettlementStatus;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\CompanyBankAccount;
use App\Models\Delivery;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptExpense;
use App\Models\GoodsReceiptExpenseAllocation;
use App\Models\GoodsReceiptItem;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentCarryItem;
use App\Models\InvestmentContribution;
use App\Models\InvestmentPayout;
use App\Models\InvestmentSettlement;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\User;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Investments\InvestmentAccounts;
use App\Services\Investments\InvestmentAgreementWorkflow;
use App\Services\Investments\InvestmentPayoutWorkflow;
use App\Services\Investments\InvestmentPool;
use App\Services\Investments\InvestmentSettlementWorkflow;
use App\Services\Investments\InvestmentWriteoffs;
use App\Services\Payments\PaymentAllocations;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Payments\PaymentFixtures;
use Tests\TestCase;

/**
 * S12b Part B: the estimate, settlements, carry-over, the loss ledger, write-offs, run-off and payouts
 * (review §2.1, §2.2, §8.2–§8.9, G13–G18; spec §3.3–§3.5).
 *
 * The pool: 4 printers at 1 000 000 net each (PO price 1 120 000 incl. 12% VAT) = 4 000 000; contributions
 * 3 200 000 → funded fraction 0,8. Sales: the printer at 6 900 000 incl. VAT = 6 160 714 net.
 */
class SettlementEngineTest extends TestCase
{
    use PaymentFixtures, RefreshDatabase;

    private User $secondAdmin;

    private Company $investor;

    private InvestmentAgreement $agreement;

    private const NET_SALE = 6_160_714.0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        Queue::fake();
        $this->printer->stockBalances()->update(['on_hand' => 50]);
        $this->secondAdmin = User::factory()->create(['name' => 'Malika Admin'])->assignRole('admin');
        $this->investor = Company::factory()->investorOnly()->create(['legal_name' => 'Karimov Akmal Rustamovich']);
        $this->agreement = $this->agreementWithPool($this->investor, 4, 3_200_000);
    }

    private function settlements(): InvestmentSettlementWorkflow
    {
        return app(InvestmentSettlementWorkflow::class);
    }

    private function payouts(): InvestmentPayoutWorkflow
    {
        return app(InvestmentPayoutWorkflow::class);
    }

    /**
     * An active agreement (ends today) with a tagged PO, a posted receipt of $printers printers 10 days ago and one
     * contribution; then ended.
     */
    private function agreementWithPool(Company $investor, int $printers, float $contribution, bool $end = true): InvestmentAgreement
    {
        $agreement = InvestmentAgreement::factory()->active()->create([
            'company_id' => $investor->id, 'starts_on' => today()->subMonths(6)->toDateString(), 'ends_on' => today()->toDateString(),
        ]);
        $purchaseOrder = PurchaseOrder::factory()->create(['company_id' => Company::factory()->supplier()]);
        app(InvestmentPool::class)->tag($agreement, $purchaseOrder, $this->finance);
        $poItem = PurchaseOrderItem::factory()->create(['purchase_order_id' => $purchaseOrder->id, 'product_id' => $this->printer->id, 'qty' => $printers, 'unit_price' => 1_120_000]);
        $receipt = GoodsReceipt::factory()->create(['purchase_order_id' => $purchaseOrder->id, 'status' => GoodsReceiptStatus::Posted,
            'received_at' => now()->subDays(10), 'approved_at' => now()->subDays(10)]);
        GoodsReceiptItem::factory()->create(['goods_receipt_id' => $receipt->id, 'purchase_order_item_id' => $poItem->id, 'qty_received' => $printers]);
        $payment = Payment::factory()->confirmed()->create(['company_id' => $investor->id, 'amount' => $contribution, 'unallocated_amount' => $contribution, 'auto_matched_at' => now()]);
        InvestmentContribution::factory()->create(['investment_agreement_id' => $agreement->id, 'payment_id' => $payment->id, 'amount' => $contribution]);
        $payment->forceFill(['investment_agreement_id' => $agreement->id])->save();

        if ($end) {
            $agreement->forceFill(['status' => InvestmentAgreementStatus::Ended, 'ended_at' => now()])->save();
        }

        return $agreement->fresh();
    }

    /**
     * Sell $qty printers to the client on one delivery; invoice it; pay it in full when $paid.
     */
    private function sell(int $qty, bool $paid, ?Company $client = null): Delivery
    {
        $order = $this->acceptedOrder($client ?? $this->annualClient, [[$this->printer, $qty]]);
        $delivery = $this->deliver($order, $this->printer, $qty);
        $invoice = $this->issuedInvoice($delivery);

        if ($paid) {
            $payment = $this->confirmedPayment((float) $invoice->total, $client);
            app(PaymentAllocations::class)->allocate($payment, $this->finance, [$invoice->id => (float) $invoice->total]);
        }

        return $delivery;
    }

    private function confirmed(InvestmentAgreement $agreement, int $finalProfit): InvestmentSettlement
    {
        $settlement = $this->settlements()->start($agreement, $this->finance);
        $this->settlements()->saveInputs($settlement, $this->finance, ['final_profit' => (string) $finalProfit]);

        return $this->settlements()->confirm($settlement->fresh(), $this->finance);
    }

    private function approved(InvestmentAgreement $agreement, int $finalProfit): InvestmentSettlement
    {
        return $this->settlements()->approve($this->confirmed($agreement, $finalProfit), $this->admin);
    }

    // The estimate

    public function test_the_estimate_recognises_only_fully_paid_sales_and_carries_the_rest(): void
    {
        $this->sell(1, paid: true);
        $this->sell(1, paid: false);

        $settlement = $this->settlements()->start($this->agreement, $this->finance);

        $this->assertSame(InvestmentSettlementKind::Period, $settlement->kind);
        $this->assertEquals(4_000_000, (float) $settlement->pool_landed_cost);
        $this->assertEquals(0.8, (float) $settlement->funded_fraction);
        $this->assertEquals(self::NET_SALE, (float) $settlement->revenue_net, 'Revenue is net of VAT, paid sales only.');
        $this->assertEquals(1_000_000, (float) $settlement->cost_of_sales);
        $this->assertEquals(self::NET_SALE - 1_000_000, (float) $settlement->gross_margin);
        $this->assertSame(1, $settlement->lines()->count());

        $snapshot = $settlement->snapshot;
        $this->assertCount(1, $snapshot['pending']);
        $this->assertSame('unpaid', $snapshot['pending'][0]['reason']);
        $this->assertEquals(2, $snapshot['unsold'][0]['qty']);
        // Tied: (pending 1 + unsold 2) × 1 000 000 × 0,8; released: 3 200 000 − 2 400 000.
        $this->assertEquals(2_400_000, (float) $settlement->principal_tied);
        $this->assertEquals(800_000, (float) $settlement->principal_released);
        $this->assertEquals(self::NET_SALE, (float) $settlement->pending_sales_value);
    }

    public function test_consumed_and_carried_costs_add_up_to_the_pool_landed_cost_exactly(): void
    {
        // 3 printers at 2 000 000 incl. VAT: a pool cost that doesn't split evenly into thirds.
        $agreement = $this->agreementWithPool(Company::factory()->investorOnly()->create(), 3, 6_000_000);
        PurchaseOrderItem::query()->whereIn('purchase_order_id', $agreement->purchaseOrders()->select('id'))->update(['unit_price' => 2_000_000]);
        // A landed-cost expense of 100 sums on the line: 3 units never split evenly.
        $receiptItem = GoodsReceiptItem::query()->whereHas('goodsReceipt', fn ($query) => $query->whereIn('purchase_order_id', $agreement->purchaseOrders()->select('id')))->sole();
        $expense = GoodsReceiptExpense::factory()->create(['goods_receipt_id' => $receiptItem->goods_receipt_id, 'amount' => 100, 'vat_rate' => 0, 'vat_amount' => 0]);
        GoodsReceiptExpenseAllocation::factory()->create(['goods_receipt_expense_id' => $expense->id, 'goods_receipt_item_id' => $receiptItem->id, 'amount' => 100, 'net_amount' => 100]);
        $this->agreement->purchaseOrders()->update(['investment_agreement_id' => null]);
        $this->sell(1, paid: true);
        $this->sell(1, paid: false);

        $settlement = $this->approved($agreement, 0);

        $pool = (float) $settlement->pool_landed_cost;
        $carried = (float) InvestmentCarryItem::query()->where('from_agreement_id', $agreement->id)->sum('cost_total');
        $this->assertNotEquals(0.0, fmod($pool, 3));
        $this->assertEquals($pool, (float) $settlement->cost_of_sales + $carried, 'Sold + carried = pool, to the sum.');
        $this->assertLessThanOrEqual($pool, (float) $settlement->principal_tied, 'Tied principal never exceeds the pool at fraction 1.');

        // Carried on through a run-off settlement: the split item keeps the total too.
        $before = $carried;
        $runOff = $this->settlements()->start($agreement->fresh(), $this->finance);
        $this->assertEquals($before, (float) $runOff->carry_in_value);
    }

    public function test_a_sale_paid_after_the_cut_off_is_pending(): void
    {
        $delivery = $this->sell(1, paid: true);
        Payment::query()->whereHas('allocations')->update(['paid_at' => now()->addDay()]);

        $settlement = $this->settlements()->start($this->agreement, $this->finance);

        $this->assertEquals(0, (float) $settlement->revenue_net);
        $this->assertSame('paid_after_cut_off', $settlement->snapshot['pending'][0]['reason']);
        $this->assertSame($delivery->items->sole()->id, $settlement->snapshot['pending'][0]['delivery_item_id']);
    }

    public function test_two_investors_never_count_the_same_sale(): void
    {
        $other = $this->agreementWithPool(Company::factory()->investorOnly()->create(), 2, 2_000_000);
        $this->sell(1, paid: true);

        $this->approved($this->agreement, 1_000_000);
        $second = $this->settlements()->start($other, $this->finance);

        $this->assertEquals(0, (float) $second->revenue_net, 'The only sale was taken by the first pool.');
        $this->assertCount(0, $second->snapshot['sales']);
    }

    // Confirm / approve, ledger, carry-over

    public function test_confirm_needs_the_final_figure_and_approval_needs_another_admin(): void
    {
        $settlement = $this->settlements()->start($this->agreement, $this->finance);

        try {
            $this->settlements()->confirm($settlement, $this->finance);
            $this->fail('The final result is required.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('final_profit', $exception->errors());
        }

        $this->settlements()->saveInputs($settlement, $this->admin, ['final_profit' => '1 000 000']);
        $confirmed = $this->settlements()->confirm($settlement->fresh(), $this->admin);

        try {
            $this->settlements()->approve($confirmed, $this->admin);
            $this->fail('The confirming admin must not approve.');
        } catch (TransitionNotAllowed $exception) {
            $this->assertSame(__('investments.settlements.errors.own_confirmation'), $exception->getMessage());
        }

        $back = $this->settlements()->sendBack($confirmed, $this->secondAdmin, 'Soliqni qayta tekshiring');
        $this->assertSame(InvestmentSettlementStatus::Draft, $back->status);

        $this->expectException(AuthorizationException::class);
        $this->settlements()->confirm($back, $this->salesManager);
    }

    public function test_approval_moves_carry_over_to_the_renewal_and_the_share_becomes_payable(): void
    {
        $this->sell(1, paid: true);
        $this->sell(1, paid: false);
        $renewal = app(InvestmentAgreementWorkflow::class)->renew($this->agreement, $this->finance);

        $settlement = $this->approved($this->agreement, 2_000_000);

        // Base = 2 000 000 × 0,8; share = 50%.
        $this->assertEquals(1_600_000, (float) $settlement->investor_base);
        $this->assertEquals(800_000, (float) $settlement->investor_share);
        $this->assertSame(InvestmentAgreementStatus::Settled, $this->agreement->fresh()->status);

        $carried = InvestmentCarryItem::where('to_agreement_id', $renewal->id)->get();
        $this->assertSame([InvestmentCarryKind::Unsold, InvestmentCarryKind::PendingSale], $carried->sortBy('kind')->pluck('kind')->sortBy(fn ($kind) => $kind->value === 'unsold' ? 0 : 1)->values()->all());
        $this->assertEquals(2, (float) $carried->firstWhere('kind', InvestmentCarryKind::Unsold)->qty);
        $this->assertEquals(0.8, (float) $carried->first()->funded_fraction);
        $this->assertEquals(800_000, InvestmentAccounts::profitCap($this->agreement->fresh()));
        $this->assertEquals(800_000, InvestmentAccounts::principalCap($this->agreement->fresh()));
    }

    public function test_without_a_renewal_the_agreement_goes_into_run_off_every_three_months(): void
    {
        $this->sell(1, paid: false);

        $this->approved($this->agreement, 0);

        $agreement = $this->agreement->fresh();
        $this->assertSame(InvestmentAgreementStatus::RunOff, $agreement->status);
        $this->assertSame(today()->addMonthsNoOverflow(3)->toDateString(), $agreement->run_off_next_settlement_on->toDateString());
        $this->assertSame(2, InvestmentCarryItem::where('from_agreement_id', $agreement->id)->whereNull('to_agreement_id')->count());
    }

    public function test_a_run_off_settlement_recognises_a_pending_sale_once_paid_and_releases_its_principal(): void
    {
        $delivery = $this->sell(1, paid: false);
        $this->approved($this->agreement, 0);
        $invoice = ClientInvoice::where('delivery_id', $delivery->id)->sole();
        $payment = $this->confirmedPayment((float) $invoice->total);
        app(PaymentAllocations::class)->allocate($payment, $this->finance, [$invoice->id => (float) $invoice->total]);

        $runOff = $this->settlements()->start($this->agreement->fresh(), $this->finance);

        $this->assertSame(InvestmentSettlementKind::RunOff, $runOff->kind);
        $this->assertEquals(self::NET_SALE, (float) $runOff->revenue_net);
        $this->assertEquals(0.8, (float) $runOff->funded_fraction);
        // Held: 3 unsold + 1 pending = 3 200 000 tied; still tied after: the 3 unsold = 2 400 000.
        $this->assertEquals(800_000, (float) $runOff->principal_released);

        $this->settlements()->saveInputs($runOff, $this->finance, ['final_profit' => '4 000 000']);
        $this->settlements()->approve($this->settlements()->confirm($runOff->fresh(), $this->finance), $this->admin);

        $this->assertSame(InvestmentCarryStatus::Recognised, InvestmentCarryItem::where('kind', InvestmentCarryKind::PendingSale)->sole()->status);
        $this->assertSame(today()->addMonthsNoOverflow(6)->toDateString(), $this->agreement->fresh()->run_off_next_settlement_on->toDateString());
    }

    public function test_the_loss_is_carried_forward_and_offset_before_the_share(): void
    {
        $renewal = app(InvestmentAgreementWorkflow::class)->renew($this->agreement, $this->finance);
        $first = $this->approved($this->agreement, -1_000_000);

        $this->assertEquals(-800_000, (float) $first->investor_base);
        $this->assertEquals(0, (float) $first->investor_share);
        $this->assertEquals(800_000, (float) $first->loss_carried_forward);

        $renewal->forceFill(['status' => InvestmentAgreementStatus::Ended, 'ends_on' => today()])->save();
        $this->sell(1, paid: true);
        $second = $this->approved($renewal->fresh(), 3_000_000);

        // Carried-in printers (fraction 0,8) sold: base 2 400 000 − 800 000 brought forward = 1 600 000 → share 800 000.
        $this->assertEquals(800_000, (float) $second->loss_brought_forward);
        $this->assertEquals(800_000, (float) $second->loss_used);
        $this->assertEquals(1_600_000, (float) $second->adjusted_base);
        $this->assertEquals(800_000, (float) $second->investor_share);
        $this->assertEquals(0, (float) $second->loss_carried_forward);
    }

    public function test_a_later_settlement_of_the_chain_waits_for_the_earlier_one(): void
    {
        $renewal = app(InvestmentAgreementWorkflow::class)->renew($this->agreement, $this->finance);
        $this->confirmed($this->agreement, 0);
        $renewal->forceFill(['status' => InvestmentAgreementStatus::Ended, 'ends_on' => today()])->save();
        $later = $this->settlements()->start($renewal->fresh(), $this->finance);
        $this->settlements()->saveInputs($later, $this->finance, ['final_profit' => '0']);

        $this->expectException(TransitionNotAllowed::class);
        $this->settlements()->confirm($later->fresh(), $this->finance);
    }

    public function test_the_loss_balance_lapses_when_the_chain_closes(): void
    {
        $settlement = $this->approved($this->agreement, -1_000_000);
        $this->settlements()->endRunOffByAgreement($this->agreement->fresh(), $this->admin, 'Investor bilan kelishildi');
        $this->assertSame(InvestmentAgreementStatus::Settled, $this->agreement->fresh()->status);

        $account = CompanyBankAccount::factory()->create(['company_id' => $this->investor->id]);
        $payout = $this->payouts()->request($this->agreement->fresh(), $this->finance, ['type' => 'principal_return', 'amount' => (string) InvestmentAccounts::principalCap($this->agreement->fresh()), 'company_bank_account_id' => $account->id]);
        $this->payouts()->approve($payout, $this->admin);
        $outgoing = Payment::factory()->confirmed()->outgoing()->create(['company_id' => $this->investor->id, 'amount' => (float) $payout->net_amount]);
        $this->payouts()->linkPayment($payout->fresh(), $outgoing, $this->finance);

        $agreement = $this->agreement->fresh();
        $this->assertSame(InvestmentAgreementStatus::Closed, $agreement->status);
        $last = InvestmentSettlement::where('investment_agreement_id', $agreement->id)->latest('id')->first();
        $this->assertEquals(800_000, (float) $last->loss_lapsed, 'Lapsed, never charged to principal.');
        $this->assertTrue($agreement->statusHistory()->where('event', DocumentHistoryEvent::LossLapsed)->exists());
        $this->assertNotNull($settlement);
    }

    // Reopen

    public function test_reopen_undoes_the_carry_over_and_is_refused_once_a_payout_exists(): void
    {
        $this->sell(1, paid: false);
        $settlement = $this->approved($this->agreement, 1_000_000);
        $this->assertSame(2, InvestmentCarryItem::count());

        $reopened = $this->settlements()->reopen($settlement, $this->admin, 'Soliq summasi notoʻgʻri');

        $this->assertSame(InvestmentSettlementStatus::Draft, $reopened->status);
        $this->assertSame(0, InvestmentCarryItem::count());
        $this->assertSame(InvestmentAgreementStatus::Ended, $this->agreement->fresh()->status);

        $again = $this->settlements()->approve($this->settlements()->confirm($reopened, $this->finance), $this->admin);
        $account = CompanyBankAccount::factory()->create(['company_id' => $this->investor->id]);
        $this->payouts()->request($this->agreement->fresh(), $this->finance, ['type' => 'profit_share', 'amount' => '100 000', 'company_bank_account_id' => $account->id]);

        $this->expectException(TransitionNotAllowed::class);
        $this->expectExceptionMessage(__('investments.settlements.errors.paid_out'));
        $this->settlements()->reopen($again->fresh(), $this->admin, 'Yana');
    }

    // Write-offs and run-off actions

    public function test_a_write_off_counts_against_the_investor_and_releases_the_tied_principal(): void
    {
        $this->approved($this->agreement, 0);
        $item = InvestmentCarryItem::sole();

        $writeoff = app(InvestmentWriteoffs::class)->propose($item, $this->finance, 'dead_stock');

        try {
            app(InvestmentWriteoffs::class)->approve($writeoff, $this->finance);
            $this->fail('Finance cannot approve.');
        } catch (AuthorizationException) {
            $this->assertNull($writeoff->fresh()->approved_at);
        }

        app(InvestmentWriteoffs::class)->approve($writeoff->fresh(), $this->admin);
        $this->assertSame(InvestmentCarryStatus::WrittenOff, $item->fresh()->status);

        $runOff = $this->settlements()->start($this->agreement->fresh(), $this->finance);
        $this->assertEquals(4_000_000, (float) $runOff->writeoff_cost);
        $this->assertEquals(-4_000_000, (float) $runOff->gross_margin);
        $this->assertEquals(3_200_000, (float) $runOff->principal_released, 'Principal is released in full (U3).');
        $this->assertTrue($runOff->is_final);

        $this->settlements()->saveInputs($runOff, $this->finance, ['final_profit' => '-4 000 000']);
        $approved = $this->settlements()->approve($this->settlements()->confirm($runOff->fresh(), $this->finance), $this->admin);
        $this->assertEquals(3_200_000, (float) $approved->loss_carried_forward);
        $this->assertSame(InvestmentAgreementStatus::Settled, $this->agreement->fresh()->status);
    }

    public function test_an_admin_rejects_a_write_off_with_a_comment_and_cannot_approve_their_own(): void
    {
        $this->approved($this->agreement, 0);
        $item = InvestmentCarryItem::sole();

        $mine = app(InvestmentWriteoffs::class)->propose($item, $this->admin, 'other', 'Omborda topilmadi');

        try {
            app(InvestmentWriteoffs::class)->approve($mine, $this->admin);
            $this->fail('Own proposal.');
        } catch (TransitionNotAllowed $exception) {
            $this->assertSame(__('investments.writeoffs.errors.own_proposal'), $exception->getMessage());
        }

        app(InvestmentWriteoffs::class)->reject($mine, $this->secondAdmin, 'Avval inventarizatsiya qiling');
        $this->assertSame(InvestmentCarryStatus::Open, $item->fresh()->status);
        $this->assertSame(1, $item->statusHistory()->where('event', DocumentHistoryEvent::WriteoffRejected)->count());
    }

    public function test_skip_quarter_only_when_nothing_would_be_recognised(): void
    {
        $delivery = $this->sell(1, paid: false);
        $this->approved($this->agreement, 0);
        $next = $this->agreement->fresh()->run_off_next_settlement_on;

        $this->settlements()->skipQuarter($this->agreement->fresh(), $this->finance);
        $this->assertSame($next->copy()->addMonthsNoOverflow(3)->toDateString(), $this->agreement->fresh()->run_off_next_settlement_on->toDateString());

        $invoice = ClientInvoice::where('delivery_id', $delivery->id)->sole();
        app(PaymentAllocations::class)->allocate($this->confirmedPayment((float) $invoice->total), $this->finance, [$invoice->id => (float) $invoice->total]);

        $this->expectException(TransitionNotAllowed::class);
        $this->settlements()->skipQuarter($this->agreement->fresh(), $this->finance);
    }

    public function test_end_run_off_by_agreement_takes_the_items_over_and_releases_principal(): void
    {
        $this->approved($this->agreement, 0);

        $settlement = $this->settlements()->endRunOffByAgreement($this->agreement->fresh(), $this->admin, 'Investor chiqishni soʻradi');

        $this->assertSame(InvestmentCarryStatus::TakenOver, InvestmentCarryItem::sole()->status);
        $this->assertEquals(3_200_000, (float) $settlement->principal_released);
        $this->assertEquals(0, (float) $settlement->investor_share);
        $this->assertEquals(3_200_000, InvestmentAccounts::principalCap($this->agreement->fresh()));
        $this->assertTrue(app(Gate::class)->forUser($this->finance)->denies('endRunOff', $this->agreement->fresh()));
    }

    public function test_move_carry_over_to_a_renewal_made_during_run_off(): void
    {
        $this->approved($this->agreement, 0);
        $renewal = app(InvestmentAgreementWorkflow::class)->renew($this->agreement->fresh(), $this->finance);

        $this->settlements()->moveCarryOver($this->agreement->fresh(), $this->admin);

        $this->assertSame($renewal->id, InvestmentCarryItem::sole()->to_agreement_id);
        // Nothing held and nothing owed any more: closed; the loss balance stays with the chain (no lapse).
        $this->assertSame(InvestmentAgreementStatus::Closed, $this->agreement->fresh()->status);
        $this->assertFalse($this->agreement->statusHistory()->where('event', DocumentHistoryEvent::LossLapsed)->exists());
    }

    // Payouts

    public function test_no_profit_payout_before_an_approved_settlement_and_never_above_the_cap(): void
    {
        $account = CompanyBankAccount::factory()->create(['company_id' => $this->investor->id]);

        try {
            $this->payouts()->request($this->agreement, $this->finance, ['type' => 'profit_share', 'amount' => '1', 'company_bank_account_id' => $account->id]);
            $this->fail('G18: nothing before an approved settlement.');
        } catch (AuthorizationException) {
            $this->assertSame(0, InvestmentPayout::count());
        }

        $this->sell(1, paid: true);
        $renewal = app(InvestmentAgreementWorkflow::class)->renew($this->agreement, $this->finance);
        $this->approved($this->agreement, 2_000_000);

        $this->expectException(TransitionNotAllowed::class);
        $this->payouts()->request($this->agreement->fresh(), $this->finance, ['type' => 'profit_share', 'amount' => '800 001', 'company_bank_account_id' => $account->id]);
        $this->assertNotNull($renewal);
    }

    public function test_payout_request_approve_and_paid_by_the_1c_payment(): void
    {
        $this->sell(1, paid: true);
        app(InvestmentAgreementWorkflow::class)->renew($this->agreement, $this->finance);
        $this->approved($this->agreement, 2_000_000);
        $account = CompanyBankAccount::factory()->create(['company_id' => $this->investor->id]);
        $foreignAccount = CompanyBankAccount::factory()->create();

        try {
            $this->payouts()->request($this->agreement->fresh(), $this->finance, ['type' => 'profit_share', 'amount' => '500 000', 'company_bank_account_id' => $foreignAccount->id]);
            $this->fail('B11: only the investor\'s own accounts.');
        } catch (TransitionNotAllowed $exception) {
            $this->assertSame('company_bank_account_id', $exception->field);
        }

        $payout = $this->payouts()->request($this->agreement->fresh(), $this->finance, [
            'type' => 'profit_share', 'amount' => '800 000', 'tax_withheld' => '40 000', 'company_bank_account_id' => $account->id,
        ]);

        $this->assertMatchesRegularExpression('/^IPY-\d{4}-\d{6}$/', $payout->number);
        $this->assertEquals(760_000, (float) $payout->net_amount);
        $this->assertSame($account->account_number, $payout->bank_account_snapshot['account_number']);
        $this->assertEquals(0, InvestmentAccounts::profitCap($this->agreement->fresh()));

        try {
            $this->payouts()->approve($payout, $this->finance);
            $this->fail('Finance cannot approve.');
        } catch (AuthorizationException) {
            $this->assertSame(InvestmentPayoutStatus::Requested, $payout->fresh()->status);
        }

        $this->payouts()->approve($payout, $this->admin);

        // 1C pays it, naming the IPY number.
        $this->investor->forceFill(['external_1c_id' => 'INVESTOR-1'])->save();
        $this->import([$this->record('OUT-1', 700_000, ['direction' => 'outgoing', 'company_external_id' => 'INVESTOR-1', 'payer_tax_id' => $this->investor->tax_id, 'purpose' => "Foyda ulushi {$payout->number}"])]);

        $paid = $payout->fresh();
        $this->assertSame(InvestmentPayoutStatus::Paid, $paid->status);
        $this->assertEquals(700_000, (float) $paid->paid_amount);
        $this->assertSame($this->agreement->id, $this->paymentByOneC('OUT-1')->investment_agreement_id);
        // Paid less: 60 000 is free to request again.
        $this->assertEquals(60_000, InvestmentAccounts::profitCap($this->agreement->fresh()));

        // 1C cancels the payment: back to approved.
        $this->import([$this->record('OUT-1', 700_000, ['direction' => 'outgoing', 'company_external_id' => 'INVESTOR-1', 'payer_tax_id' => $this->investor->tax_id, 'purpose' => "Foyda ulushi {$payout->number}", 'status' => 'deleted'])]);
        $this->assertSame(InvestmentPayoutStatus::Approved, $payout->fresh()->status);
        $this->assertNull($payout->fresh()->payment_id);
    }

    public function test_the_30_day_bank_account_rule_and_cancel_rights(): void
    {
        $this->approved($this->agreement, 0);
        $this->settlements()->endRunOffByAgreement($this->agreement->fresh(), $this->admin, 'Kelishildi');
        $changed = CompanyBankAccount::factory()->create(['company_id' => $this->investor->id, 'changed_by' => $this->finance->id, 'changed_at' => now()->subDays(5)]);
        $account = CompanyBankAccount::factory()->create(['company_id' => $this->investor->id]);

        try {
            $this->payouts()->request($this->agreement->fresh(), $this->finance, ['type' => 'principal_return', 'amount' => '1 000 000', 'company_bank_account_id' => $changed->id]);
            $this->fail('D5 applies to payouts.');
        } catch (TransitionNotAllowed $exception) {
            $this->assertSame('company_bank_account_id', $exception->field);
        }

        $payout = $this->payouts()->request($this->agreement->fresh(), $this->finance, ['type' => 'principal_return', 'amount' => '1 000 000', 'company_bank_account_id' => $account->id]);
        $this->payouts()->approve($payout, $this->admin);

        $this->assertTrue(app(Gate::class)->forUser($this->finance)->denies('cancel', $payout->fresh()), 'Finance cancels only while requested.');
        $this->payouts()->cancel($payout->fresh(), $this->admin, 'Bank rekvizitlari xato');
        $this->assertEquals(3_200_000, InvestmentAccounts::principalCap($this->agreement->fresh()));
    }

    public function test_free_principal_rolls_over_into_the_active_renewal(): void
    {
        $this->agreement->forceFill(['principal_terms' => InvestmentPrincipalTerms::RollOver])->save();
        $renewal = app(InvestmentAgreementWorkflow::class)->renew($this->agreement, $this->finance);
        $renewal->forceFill(['status' => InvestmentAgreementStatus::Active])->save();
        $this->sell(1, paid: true);

        $this->approved($this->agreement->fresh(), 0);

        $rollover = InvestmentPayout::where('type', InvestmentPayoutType::Rollover)->sole();
        $this->assertSame(InvestmentPayoutStatus::Paid, $rollover->status);
        $this->assertEquals(800_000, (float) $rollover->amount);
        $this->assertEquals(800_000, (float) $renewal->contributions()->where('source', 'rollover')->sum('amount'));
        $this->assertEquals(0, InvestmentAccounts::principalCap($this->agreement->fresh()));
    }

    public function test_users_without_investments_view_get_404_on_settlements_and_payouts(): void
    {
        $settlement = $this->settlements()->start($this->agreement, $this->finance);

        try {
            $this->settlements()->recompute($settlement, $this->salesManager);
            $this->fail('404 expected.');
        } catch (AuthorizationException $exception) {
            $this->assertSame(404, $exception->status());
        }

        $this->assertEquals(DocumentTotals::wholeSum(0), (float) $settlement->revenue_net);
    }
}
