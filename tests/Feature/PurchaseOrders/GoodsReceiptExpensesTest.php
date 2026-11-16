<?php

namespace Tests\Feature\PurchaseOrders;

use App\Enums\CompanyStatus;
use App\Enums\ExpenseAllocationMethod;
use App\Enums\SyncState;
use App\Models\Company;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptExpense;
use App\Models\PurchaseOrder;
use App\Services\Documents\GoodsReceiptView;
use App\Services\Documents\OfferDocument;
use App\Services\Documents\ReceiptExpenseAllocator;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * S12 Q15–Q19 and the addendum §3–§5: receipt expenses, their split (net-of-VAT value basis, whole sums by largest
 * remainders, weight refused when a weight is missing, by-hand shares must add up) and the landed cost.
 *
 * The receipt used: 2 printers (PO 3 000 000 incl. 12% VAT → 2 678 571 net) and 100 label rolls (10 000 → 8 929 net):
 * value bases 5 357 142 and 892 900.
 */
class GoodsReceiptExpensesTest extends TestCase
{
    use GoodsReceiptFixtures, RefreshDatabase;

    private PurchaseOrder $po;

    private GoodsReceipt $receipt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPurchaseOrders();
        Queue::fake();
        $this->po = $this->orderedPo();
        $this->receipt = $this->waiting($this->po);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function add(array $input): GoodsReceiptExpense
    {
        return $this->receipts()->addExpense($this->receipt, $this->admin, $input + ['type' => 'delivery', 'provider_name' => 'Haydovchi Alisher', 'amount' => 560_000])['expense'];
    }

    public function test_the_split_function_uses_largest_remainders_and_is_never_negative(): void
    {
        $this->assertSame([34, 33, 33], ReceiptExpenseAllocator::split(100, [1, 1, 1]), 'Tie: the first line.');
        $this->assertSame(['a' => 3, 'b' => 2, 'c' => 5], ReceiptExpenseAllocator::split(10, ['a' => 1, 'b' => 1, 'c' => 2]), 'Exact 2.5 / 2.5 / 5: the left-over sum to the first .5.');
        $this->assertSame([33, 67], ReceiptExpenseAllocator::split(100, [1, 2]));
        $this->assertSame(100, array_sum(ReceiptExpenseAllocator::split(100, [0.333, 0.333, 0.334])));
        // QA m2: a tiny total over many lines never goes negative.
        $this->assertSame([1, 1, 0, 0], ReceiptExpenseAllocator::split(2, [1, 1, 1, 1]));
        $this->assertSame([0, 0, 1], ReceiptExpenseAllocator::split(1, [1, 1, 5]), 'The largest fraction gets the left-over sum.');
        foreach ([[3, [1, 1, 1, 1, 1, 1, 1]], [5, [0.001, 1000, 0.001, 3]], [1, [2, 2]]] as [$total, $bases]) {
            $shares = ReceiptExpenseAllocator::split($total, $bases);
            $this->assertSame($total, array_sum($shares));
            $this->assertGreaterThanOrEqual(0, min($shares));
        }
    }

    public function test_by_value_spreads_the_net_amount_over_net_line_values_and_is_stored_at_approval(): void
    {
        $expense = $this->add([]);
        $this->assertSame(['560000.00', '12.00', '60000.00'], [$expense->amount, $expense->vat_rate, $expense->vat_amount]);
        $this->assertSame(0, $expense->allocations()->count(), 'Nothing stored before approval.');

        $this->receipts()->approve($this->receipt, $this->admin);

        $rows = $expense->allocations()->orderBy('goods_receipt_item_id')->get();
        $this->assertSame(['5357142.000', '892900.000'], $rows->pluck('basis')->all());
        $this->assertSame(['428568.00', '71432.00'], $rows->pluck('net_amount')->all());
        $this->assertSame(['479997.00', '80003.00'], $rows->pluck('amount')->all());
        $this->assertSame(SyncState::Pending, $expense->fresh()->sync_state);

        $landed = app(GoodsReceiptView::class)->landedCost($this->receipt->fresh());
        $this->assertSame([2_678_571.0, 214_284.0, 2_892_855.0, 5_785_710.0], [$landed['lines'][0]['unit_net'], $landed['lines'][0]['expense_per_unit'], $landed['lines'][0]['landed_unit'], $landed['lines'][0]['landed_total']]);
        $this->assertSame([8_929.0, 714.0, 9_643.0, 964_332.0], [$landed['lines'][1]['unit_net'], $landed['lines'][1]['expense_per_unit'], $landed['lines'][1]['landed_unit'], $landed['lines'][1]['landed_total']]);
        $this->assertSame(500_000.0, $landed['total']['expenses']);
    }

    public function test_by_qty_warns_about_mixed_units_and_by_weight_is_refused_without_weights(): void
    {
        $result = $this->receipts()->addExpense($this->receipt, $this->admin, ['type' => 'insurance', 'provider_name' => 'Kafolat', 'amount' => 500_000, 'vat_rate' => 0, 'allocation_method' => 'qty']);
        $this->assertContains(__('goods_receipts.warnings.mixed_units'), $result['warnings']);

        $this->assertRefused(fn () => $this->add(['allocation_method' => 'weight']), __('goods_receipts.errors.weight_missing', ['products' => 'ZD421, ML-58']));

        $this->printer->update(['weight' => 2.5]);
        $this->labels->update(['weight' => 0.4]);
        $weight = $this->add(['allocation_method' => 'weight', 'amount' => 90_000, 'vat_rate' => 0]);

        $this->receipts()->approve($this->receipt, $this->admin);

        $this->assertSame(['9804.00', '490196.00'], $result['expense']->allocations()->orderBy('goods_receipt_item_id')->pluck('net_amount')->all());
        // Weights 2 × 2.5 = 5 and 100 × 0.4 = 40: 90 000 × 5/45 and × 40/45.
        $this->assertSame(['10000.00', '80000.00'], $weight->allocations()->orderBy('goods_receipt_item_id')->pluck('net_amount')->all());
    }

    public function test_a_weight_that_disappears_before_approval_refuses_the_approval(): void
    {
        $this->printer->update(['weight' => 2.5]);
        $this->labels->update(['weight' => 0.4]);
        $this->add(['allocation_method' => 'weight']);
        $this->labels->update(['weight' => null]);

        $this->assertRefused(fn () => $this->receipts()->approve($this->receipt, $this->admin), __('goods_receipts.errors.weight_missing', ['products' => 'ML-58']));
        $this->assertTrue($this->receipt->fresh()->isWaiting());
    }

    public function test_by_hand_shares_must_add_up_and_the_net_follows_them(): void
    {
        [$printerLine, $labelsLine] = [$this->po->items[0]->id, $this->po->items[1]->id];

        $this->assertRefused(fn () => $this->add(['allocation_method' => 'manual', 'manual_shares' => [$printerLine => 400_000, $labelsLine => 100_000]]),
            __('goods_receipts.errors.manual_sum', ['sum' => OfferDocument::money(500_000), 'amount' => OfferDocument::money(560_000)]));
        $this->assertRefused(fn () => $this->add(['allocation_method' => 'manual', 'manual_shares' => [$printerLine => '-5']]), __('goods_receipts.errors.manual_share'));

        $expense = $this->add(['allocation_method' => 'manual', 'manual_shares' => [$printerLine => '400 000', $labelsLine => 160_000]]);
        $this->receipts()->approve($this->receipt, $this->admin);

        $rows = $expense->allocations()->orderBy('goods_receipt_item_id')->get();
        $this->assertSame(['400000.00', '160000.00'], $rows->pluck('amount')->all());
        $this->assertSame(['357143.00', '142857.00'], $rows->pluck('net_amount')->all());
    }

    public function test_after_a_return_a_by_hand_split_that_no_longer_fits_blocks_the_approval(): void
    {
        [$printerLine, $labelsLine] = [$this->po->items[0]->id, $this->po->items[1]->id];
        $this->add(['allocation_method' => 'manual', 'manual_shares' => [$printerLine => 400_000, $labelsLine => 160_000]]);

        $returned = $this->receipts()->returnToDraft($this->receipt, $this->admin, 'Yorliqlar kelmadi');
        $this->assertSame(1, $returned->expenses()->count(), 'Expenses stay on a return.');
        $this->receipts()->update($returned, $this->purchaser, [], $this->lines($this->po, 2, ['SN-1', 'SN-2'], 0));
        $waiting = $this->receipts()->submit($returned, $this->purchaser);

        $this->assertRefused(fn () => $this->receipts()->approve($waiting, $this->admin), __('goods_receipts.errors.manual_line_not_accepted'));
    }

    public function test_expense_fields_providers_and_warnings(): void
    {
        $this->assertRefused(fn () => $this->add(['vat_rate' => 15]), __('goods_receipts.errors.expense_vat'));
        $this->assertRefused(fn () => $this->add(['amount' => 1000.5]), __('goods_receipts.errors.expense_amount'));
        $this->assertRefused(fn () => $this->add(['type' => 'other']), __('goods_receipts.errors.expense_type_text'));
        $this->assertRefused(fn () => $this->add(['document_date' => today()->addDay()->toDateString()]), __('goods_receipts.errors.expense_future_date'));
        $this->assertRefused(fn () => $this->add(['provider_company_id' => $this->supplier->id]), __('goods_receipts.errors.provider_one'));

        $client = Company::factory()->client()->create();
        $this->assertRefused(fn () => $this->add(['provider_name' => null, 'provider_company_id' => $client->id]), __('goods_receipts.errors.provider_invalid'));
        $archived = Company::factory()->transport()->create();
        $archived->delete();
        $this->assertRefused(fn () => $this->add(['provider_name' => null, 'provider_company_id' => $archived->id]), __('goods_receipts.errors.provider_invalid'));

        $carrier = Company::factory()->transport()->create(['legal_name' => 'Ipak Yoʻli Logistika', 'status' => CompanyStatus::Blocked, 'external_1c_id' => null]);
        $result = $this->receipts()->addExpense($this->receipt, $this->admin, ['type' => 'delivery', 'provider_company_id' => $carrier->id, 'amount' => 300_000, 'document_number' => 'TTN-1']);
        $this->assertSame([__('goods_receipts.warnings.provider_blocked', ['name' => 'Ipak Yoʻli Logistika']), __('goods_receipts.warnings.provider_not_in_1c', ['name' => 'Ipak Yoʻli Logistika'])], $result['warnings']);

        $supplierBills = $this->receipts()->addExpense($this->receipt, $this->admin, ['type' => 'delivery', 'provider_company_id' => $this->supplier->id, 'amount' => 100_000, 'vat_rate' => 0]);
        $this->assertSame([], $supplierBills['warnings'], 'The supplier itself may bill freight.');

        $this->receipts()->approve($this->receipt, $this->admin);
        $next = $this->waiting($this->orderedPo(), serials: ['X-1', 'X-2']);
        $again = $this->receipts()->addExpense($next, $this->admin, ['type' => 'delivery', 'provider_company_id' => $carrier->id, 'amount' => 300_000, 'document_number' => 'TTN-1']);
        $this->assertContains(__('goods_receipts.warnings.same_document', ['number' => $this->receipt->number]), $again['warnings']);
    }

    public function test_only_an_approver_edits_expenses_and_only_while_the_receipt_waits(): void
    {
        $expense = $this->add([]);

        foreach ([$this->purchaser, $this->finance] as $user) {
            try {
                $this->receipts()->updateExpense($expense, $user, ['type' => 'delivery', 'provider_name' => 'X', 'amount' => 1]);
                $this->fail('A non-approver changed an expense.');
            } catch (AuthorizationException) {
            }
        }

        $updated = $this->receipts()->updateExpense($expense, $this->admin, ['type' => 'customs_fee', 'provider_name' => 'Bojxona', 'amount' => 75_000, 'vat_rate' => 0])['expense'];
        $this->assertSame(['customs_fee', '0.00'], [$updated->type->value, $updated->vat_amount]);

        $this->receipts()->deleteExpense($updated, $this->admin);
        $this->assertSame(0, GoodsReceiptExpense::count());

        $kept = $this->add([]);
        $this->receipts()->approve($this->receipt, $this->admin);
        $this->assertRefused(fn () => $this->receipts()->deleteExpense($kept, $this->admin), __('crm.documents.errors.wrong_status', ['status' => $this->receipt->fresh()->status->label()]));
    }

    public function test_landed_cost_and_expenses_are_left_out_for_viewers_without_money(): void
    {
        $this->add([]);
        $view = app(GoodsReceiptView::class);

        foreach (['admin' => $this->admin, 'purchase-manager' => $this->purchaser, 'finance' => $this->finance] as $role => $user) {
            $data = $view->for($this->receipt->fresh(), $user);
            $this->assertTrue($data['money_visible'], $role);
            $this->assertCount(1, $data['expenses'], $role);
            $this->assertSame(500_000.0, $data['landed_cost']['total']['expenses'], "{$role} sees the preview");
        }

        $operator = $view->for($this->receipt->fresh(), $this->operator);
        $this->assertFalse($operator['money_visible']);
        $this->assertArrayNotHasKey('expenses', $operator);
        $this->assertArrayNotHasKey('landed_cost', $operator);
        $this->assertSame(['SN-1', 'SN-2'], $operator['lines'][0]['serials']);
        $this->assertStringNotContainsString('560000', json_encode($operator));
        $this->assertSame(ExpenseAllocationMethod::Value, GoodsReceiptExpense::sole()->allocation_method);
    }

    private function assertRefused(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail("Not refused: {$message}");
        } catch (TransitionNotAllowed $exception) {
            $this->assertSame($message, $exception->getMessage());
        }
    }
}
