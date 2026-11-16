<?php

namespace Tests\Feature\PurchaseOrders;

use App\Enums\OneCSyncType;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SyncState;
use App\Enums\SyncTrigger;
use App\Jobs\PushGoodsReceiptExpenseToOneC;
use App\Models\Company;
use App\Models\Equipment;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptExpense;
use App\Models\GoodsReceiptExpenseAllocation;
use App\Models\User;
use App\Services\Documents\GoodsReceiptWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\OneC\SyncRunner;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * QA (S12 part B): role refusals on every workflow call, PO actions blocked by an open receipt, serial matching as
 * printed (trim + case only), rejected qty staying open, VAT 12/0 only, net-of-VAT value basis with mixed line VAT,
 * received-date rules, expenses released by the companies import, morph aliases.
 */
class GoodsReceiptQaTest extends TestCase
{
    use GoodsReceiptFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPurchaseOrders();
        Queue::fake();
    }

    public function test_roles_without_manage_cannot_create_and_only_admins_decide(): void
    {
        $po = $this->orderedPo();

        foreach ([$this->operator, $this->finance, $this->salesManager, $this->technician, $this->courier] as $user) {
            $this->assertDenied(fn () => $this->counted($po, by: $user), "{$user->name} created a receipt.");
        }

        $receipt = $this->waiting($po);

        foreach ([$this->purchaser, $this->operator, $this->finance, $this->salesManager] as $user) {
            $this->assertDenied(fn () => $this->receipts()->approve($receipt, $user), "{$user->name} approved.");
            $this->assertDenied(fn () => $this->receipts()->returnToDraft($receipt, $user, 'x'), "{$user->name} returned.");
            $this->assertDenied(fn () => $this->receipts()->addExpense($receipt, $user, ['type' => 'delivery', 'provider_name' => 'X', 'amount' => 1000]), "{$user->name} added an expense.");
        }

        $otherPurchaser = User::factory()->create()->assignRole('purchase-manager');
        $this->assertDenied(fn () => $this->receipts()->withdraw($receipt, $otherPurchaser), 'Another purchaser withdrew it.');

        $posted = $this->receipts()->approve($receipt, $this->admin)['receipt'];

        foreach ([$this->purchaser, $this->finance, $this->operator] as $user) {
            $this->assertDenied(fn () => $this->receipts()->cancel($posted, $user, 'x'), "{$user->name} cancelled.");
        }

        $this->assertTrue(User::find($this->admin->id)->can('goods-receipts.approve'));
        $this->assertFalse($this->purchaser->can('goods-receipts.approve'));
    }

    public function test_po_cancel_close_and_reopen_are_refused_while_a_receipt_is_open(): void
    {
        $po = $this->orderedPo();
        $this->waiting($po);

        $this->assertRefused(fn () => $this->workflow()->cancel($po, $this->admin, 'x'), __('purchase_orders.errors.draft_receipt'));
        $this->assertRefused(fn () => $this->workflow()->reopen($po, $this->admin, 'x'), __('purchase_orders.errors.has_receipts'));
    }

    public function test_serials_match_as_printed_trim_and_case_only(): void
    {
        $po = $this->orderedPo();

        $this->assertRefused(fn () => $this->counted($po, 2, ['SN-1', ' sn-1 ']), __('goods_receipts.errors.serial_duplicate', ['serial' => 'sn-1']));

        $posted = $this->receipts()->approve($this->receipts()->submit($this->counted($po, 2, ['SN-1', 'SN1']), $this->purchaser), $this->admin)['receipt'];
        $this->assertSame(['SN-1', 'SN1'], Equipment::query()->orderBy('serial_number')->pluck('serial_number')->all());

        $this->assertRefused(fn () => $this->counted($po, 1, ['sn1'], 0), __('goods_receipts.errors.serial_taken', ['serial' => 'sn1', 'number' => $posted->number, 'status' => 'in_stock']));
    }

    public function test_rejected_qty_on_a_posted_receipt_stays_open(): void
    {
        $po = $this->orderedPo();
        $receipt = $this->receipts()->submit($this->counted($po, 2, ['A-1', 'A-2'], 90, labelsRejected: 10), $this->purchaser);
        $this->receipts()->approve($receipt, $this->admin);

        $po->refresh()->load('items');
        $open = $this->receipts()->openQuantities($po, $po->items, null);
        $this->assertSame([1000, 10000], array_values($open), '1 printer and the 10 rejected rolls are open.');
        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $po->status);
    }

    public function test_expense_vat_is_12_or_0_and_a_future_document_date_is_refused(): void
    {
        $receipt = $this->waiting($this->orderedPo());
        $base = ['type' => 'customs_duty', 'provider_name' => 'Toshkent bojxona posti', 'amount' => 300_000];

        $this->assertRefused(fn () => $this->receipts()->addExpense($receipt, $this->admin, $base + ['vat_rate' => 15]), __('goods_receipts.errors.expense_vat'));
        $this->assertRefused(fn () => $this->receipts()->addExpense($receipt, $this->admin, $base + ['vat_rate' => 5]), __('goods_receipts.errors.expense_vat'));
        $this->assertRefused(fn () => $this->receipts()->addExpense($receipt, $this->admin, ['amount' => 100.5] + $base), __('goods_receipts.errors.expense_amount'));
        $this->assertRefused(fn () => $this->receipts()->addExpense($receipt, $this->admin, ['amount' => 0] + $base), __('goods_receipts.errors.expense_amount'));
        $this->assertRefused(fn () => $this->receipts()->addExpense($receipt, $this->admin, $base + ['vat_rate' => 0, 'document_date' => today()->addDay()->toDateString()]), __('goods_receipts.errors.expense_future_date'));
        $this->assertRefused(fn () => $this->receipts()->addExpense($receipt, $this->admin, ['type' => 'other', 'provider_name' => 'X', 'amount' => 1000]), __('goods_receipts.errors.expense_type_text'));
        $this->assertRefused(fn () => $this->receipts()->addExpense($receipt, $this->admin, ['type' => 'delivery', 'amount' => 1000]), __('goods_receipts.errors.provider_one'));
        $this->assertRefused(fn () => $this->receipts()->addExpense($receipt, $this->admin, ['type' => 'delivery', 'amount' => 1000, 'provider_name' => 'X', 'provider_company_id' => $this->supplier->id]), __('goods_receipts.errors.provider_one'));

        $client = Company::factory()->create(['is_client' => true, 'is_supplier' => false, 'is_transport' => false, 'is_other' => false]);
        $this->assertRefused(fn () => $this->receipts()->addExpense($receipt, $this->admin, ['type' => 'delivery', 'amount' => 1000, 'provider_company_id' => $client->id]), __('goods_receipts.errors.provider_invalid'));

        $zero = $this->receipts()->addExpense($receipt, $this->admin, $base + ['vat_rate' => 0, 'document_number' => 'BD-17', 'document_date' => today()->toDateString()])['expense'];
        $this->assertSame(['300000.00', '0.00', '0.00'], [$zero->amount, $zero->vat_rate, $zero->vat_amount]);
    }

    public function test_value_basis_is_net_of_each_lines_own_vat(): void
    {
        $this->labels->update(['vat_rate' => 0]);
        $po = $this->orderedPo();
        $this->assertSame('0.00', (string) $po->items[1]->vat_rate);
        $receipt = $this->waiting($po);
        $expense = $this->receipts()->addExpense($receipt, $this->admin, ['type' => 'delivery', 'provider_name' => 'Haydovchi', 'amount' => 1_120_000])['expense'];

        $this->receipts()->approve($receipt, $this->admin);

        $rows = $expense->allocations()->orderBy('goods_receipt_item_id')->get();
        // Bases: 2 × 2 678 571 (12% line) and 100 × 10 000 (0% line); net 1 000 000 split 5 357 142 : 1 000 000.
        $this->assertSame(['5357142.000', '1000000.000'], $rows->pluck('basis')->all());
        $this->assertSame(1_000_000.0, (float) $rows->sum('net_amount'));
        $this->assertSame(1_120_000.0, (float) $rows->sum('amount'));
        $this->assertSame(round(1_000_000 * 5_357_142 / 6_357_142), (float) $rows[0]->net_amount);
    }

    public function test_received_date_defaults_to_now_and_is_never_in_the_future(): void
    {
        $po = $this->orderedPo();
        $this->travelTo(now()->setSeconds(0));
        $draft = $this->counted($po);
        $this->assertLessThan(2, abs($draft->received_at->diffInSeconds(now())));

        $this->assertRefused(fn () => $this->receipts()->update($draft, $this->purchaser, ['received_at' => now()->addMinutes(5)->toDateTimeString()]), __('goods_receipts.errors.future_date'));

        $back = $this->receipts()->update($draft, $this->purchaser, ['received_at' => now()->subDays(2)->setTime(9, 30)->toDateTimeString()]);
        $this->assertSame('09:30', $back->received_at->format('H:i'));
        $this->assertNull(GoodsReceiptWorkflow::backdatedWarning($back));

        $old = $this->receipts()->update($draft, $this->purchaser, ['received_at' => now()->subDays(10)->toDateTimeString()]);
        $this->assertNotNull(GoodsReceiptWorkflow::backdatedWarning($old));
    }

    public function test_the_companies_import_releases_expenses_waiting_for_their_provider(): void
    {
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm',
            'one_c.token' => 'secret',
            'one_c.retries' => 0,
            'one_c.endpoints.goods_receipt_expenses.method' => 'POST',
            'one_c.endpoints.goods_receipt_expenses.path' => '/receipt-expenses',
            'one_c.endpoints.companies.method' => 'GET',
            'one_c.endpoints.companies.path' => '/companies',
            'one_c.endpoints.companies.records_path' => 'items',
        ]);
        $carrier = Company::factory()->create(['legal_name' => 'Tez Yetkaz MChJ', 'tax_id' => '305111222', 'is_client' => false, 'is_transport' => true, 'external_1c_id' => null]);
        $receipt = $this->waiting($this->orderedPo());
        $expense = $this->receipts()->addExpense($receipt, $this->admin, ['type' => 'delivery', 'provider_company_id' => $carrier->id, 'amount' => 560_000])['expense'];
        $this->receipts()->approve($receipt, $this->admin);
        GoodsReceiptExpense::whereKey($expense->id)->update(['sync_next_attempt_at' => now()->addHour()]);
        Queue::fake();

        Http::fake(['1c.test/*' => Http::response(['items' => [['external_1c_id' => 'car-1', 'tax_id' => '305111222', 'legal_name' => 'Tez Yetkaz MChJ']]])]);
        app(SyncRunner::class)->run(OneCSyncType::Companies, SyncTrigger::Manual, $this->admin);

        $this->assertSame('car-1', $carrier->fresh()->external_1c_id);
        $this->assertSame(SyncState::Pending, $expense->fresh()->sync_state);
        $this->assertTrue($expense->fresh()->sync_next_attempt_at->lte(now()));
        Queue::assertPushed(PushGoodsReceiptExpenseToOneC::class);
    }

    public function test_morph_aliases_for_the_new_models(): void
    {
        $this->assertSame(GoodsReceiptExpense::class, Relation::getMorphedModel('goods_receipt_expense'));
        $this->assertSame(GoodsReceiptExpenseAllocation::class, Relation::getMorphedModel('goods_receipt_expense_allocation'));
        $this->assertSame('goods_receipt', (new GoodsReceipt)->getMorphClass());
    }

    private function assertDenied(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail($message);
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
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
