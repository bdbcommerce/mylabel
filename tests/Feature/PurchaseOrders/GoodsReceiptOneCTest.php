<?php

namespace Tests\Feature\PurchaseOrders;

use App\Enums\OneCSyncType;
use App\Enums\SyncState;
use App\Enums\SyncTrigger;
use App\Jobs\PushGoodsReceiptExpenseToOneC;
use App\Jobs\PushGoodsReceiptToOneC;
use App\Jobs\PushPurchaseOrderToOneC;
use App\Models\Company;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptExpense;
use App\Models\IntegrationLog;
use App\Models\PurchaseOrder;
use App\Services\OneC\GoodsReceiptExpenseSync;
use App\Services\OneC\GoodsReceiptSync;
use App\Services\OneC\Handlers\GoodsReceiptsPusher;
use App\Services\OneC\OneCException;
use App\Services\OneC\PurchaseOrderSync;
use App\Services\OneC\SyncRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * S12 G30, C6 and the addendum §6: the receipt goes to 1C once on approval after its PO, then each expense as its own
 * document after the receipt; a provider without a 1C id holds only its own expense; cancels never sent.
 */
class GoodsReceiptOneCTest extends TestCase
{
    use GoodsReceiptFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPurchaseOrders();
        Queue::fake();
    }

    private function configure(): void
    {
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm',
            'one_c.token' => 'secret',
            'one_c.retries' => 0,
            'one_c.idempotency_header' => 'Idempotency-Key',
            'one_c.endpoints.purchase_orders.method' => 'POST',
            'one_c.endpoints.purchase_orders.path' => '/purchase-orders',
            'one_c.endpoints.purchase_orders.response_id_path' => 'guid',
            'one_c.endpoints.goods_receipts.method' => 'POST',
            'one_c.endpoints.goods_receipts.path' => '/receipts',
            'one_c.endpoints.goods_receipts.response_id_path' => 'guid',
            'one_c.endpoints.goods_receipts.response_number_path' => 'number',
            'one_c.endpoints.goods_receipt_expenses.method' => 'POST',
            'one_c.endpoints.goods_receipt_expenses.path' => '/receipt-expenses',
            'one_c.endpoints.goods_receipt_expenses.response_id_path' => 'guid',
        ]);
    }

    private function approvedWithExpense(?Company $provider = null): GoodsReceipt
    {
        $receipt = $this->waiting($this->orderedPo());
        $receipt->update(['notes' => 'Ichki izoh: qadoq ezilgan']);
        $this->receipts()->addExpense($receipt, $this->admin, ['type' => 'delivery', 'amount' => 560_000]
            + ($provider === null ? ['provider_name' => 'Haydovchi Alisher'] : ['provider_company_id' => $provider->id]));

        return $this->receipts()->approve($receipt, $this->admin)['receipt'];
    }

    public function test_the_line_runs_every_minute_while_due_and_stays_quiet_unconfigured(): void
    {
        $this->assertSame('* * * * *', OneCSyncType::GoodsReceipts->schedule());
        $this->assertSame('goods_receipts.push', OneCSyncType::GoodsReceipts->displayOperation());

        $receipt = $this->approvedWithExpense();

        $this->assertSame(SyncState::Pending, $receipt->sync_state);
        $this->assertTrue(GoodsReceiptSync::hasDue());
        Queue::assertNotPushed(PushGoodsReceiptToOneC::class);
        $this->assertSame('skipped', app(GoodsReceiptSync::class)->push($receipt->id));
        $this->assertSame(0, IntegrationLog::count());
    }

    public function test_the_receipt_waits_for_its_po_pushes_it_first_then_its_expenses_follow(): void
    {
        $this->configure();
        Http::fake([
            '1c.test/hs/crm/purchase-orders' => Http::response(['guid' => 'po-guid']),
            '1c.test/hs/crm/receipts' => Http::response(['guid' => 'gr-guid', 'number' => 'ПТ-0001']),
            '1c.test/hs/crm/receipt-expenses' => Http::response(['guid' => 'ex-guid']),
        ]);
        $receipt = $this->receipts()->submit($this->counted($this->orderedPo(), 2, ['SN-1', 'SN-2'], 90, labelsRejected: 10), $this->purchaser);
        $receipt->items()->update(['condition' => 'used']);
        $this->receipts()->addExpense($receipt, $this->admin, ['type' => 'customs_duty', 'provider_name' => 'Bojxona', 'amount' => 300_000, 'vat_rate' => 0]);
        $receipt = $this->receipts()->approve($receipt, $this->admin)['receipt'];
        Queue::assertPushed(PushGoodsReceiptToOneC::class, fn ($job) => $job->receiptId === $receipt->id);

        $expense = GoodsReceiptExpense::sole();
        $this->assertSame('skipped', app(GoodsReceiptExpenseSync::class)->push($expense->id), 'The expense waits for the receipt.');
        $this->assertTrue($expense->fresh()->awaitsReceiptInOneC());

        $result = app(GoodsReceiptsPusher::class)->run(OneCSyncType::GoodsReceipts->endpoint(), null);

        $this->assertSame('po-guid', $receipt->purchaseOrder->fresh()->external_1c_id, 'The PO was pushed first.');
        $this->assertSame(['gr-guid', 'ПТ-0001', SyncState::Synced], [$receipt->fresh()->external_1c_id, $receipt->fresh()->external_1c_number, $receipt->fresh()->sync_state]);
        Queue::assertPushed(PushGoodsReceiptExpenseToOneC::class, fn ($job) => $job->expenseId === $expense->id);

        Http::assertSent(function (Request $request) use ($receipt): bool {
            if (! str_ends_with($request->url(), '/receipts')) {
                return false;
            }

            $body = $request->data();
            $encoded = json_encode($body);

            return $request->header('Idempotency-Key')[0] === "goods_receipt:{$receipt->id}"
                && $body['purchase_order_external_id'] === 'po-guid' && $body['company_external_id'] === 'sup-1' && $body['warehouse_external_id'] === 'wh-1'
                && count($body['lines']) === 2 && $body['lines'][0]['serials'] === ['SN-1', 'SN-2'] && $body['lines'][1]['qty'] == 90
                && $body['lines'][0]['unit_price'] == 3000000
                && ! str_contains($encoded, 'rejected') && ! str_contains($encoded, 'Ichki') && ! str_contains($encoded, 'condition') && ! str_contains($encoded, 'used');
        });

        $this->assertSame(2, $result->created, 'The same run sends the receipt, then its now-due expense.');
        $this->assertSame('skipped', app(GoodsReceiptExpenseSync::class)->push($expense->id), 'Sent once.');
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/receipt-expenses')
            && $request->header('Idempotency-Key')[0] === "goods_receipt_expense:{$expense->id}"
            && $request->data()['goods_receipt_external_id'] === 'gr-guid' && $request->data()['amount'] == 300000 && $request->data()['vat_rate'] == 0
            && $request->data()['provider_name'] === 'Bojxona' && $request->data()['allocation_method'] === 'value' && count($request->data()['lines']) === 2);
        $this->assertSame([SyncState::Synced, 'ex-guid'], [$expense->fresh()->sync_state, $expense->fresh()->external_1c_id]);
    }

    public function test_a_provider_without_a_1c_id_holds_only_its_own_expense(): void
    {
        $this->configure();
        Http::fake(['1c.test/*' => Http::response(['guid' => 'x-guid'])]);
        $carrier = Company::factory()->transport()->create(['tax_id' => null, 'is_foreign' => true, 'external_1c_id' => null]);
        $receipt = $this->approvedWithExpense($carrier);
        $receipt->purchaseOrder->update(['external_1c_id' => 'po-guid']);

        $this->assertSame('created', app(GoodsReceiptSync::class)->push($receipt->id), 'The receipt is not held.');
        $expense = GoodsReceiptExpense::sole();
        $this->assertSame('skipped', app(GoodsReceiptExpenseSync::class)->push($expense->id));
        $this->assertTrue($expense->fresh()->awaitsProviderInOneC());
        $this->assertSame(SyncState::Pending, $expense->fresh()->sync_state, 'Waiting is never flagged.');

        $carrier->update(['external_1c_id' => 'car-1']);
        app(GoodsReceiptExpenseSync::class)->companyReady($carrier->id);
        $this->assertSame('created', app(GoodsReceiptExpenseSync::class)->push($expense->id));
    }

    public function test_the_first_failure_is_flagged_and_a_cancel_is_never_sent(): void
    {
        $this->configure();
        Http::fake([
            '1c.test/hs/crm/purchase-orders' => Http::response(['guid' => 'po-guid']),
            '1c.test/hs/crm/receipts' => Http::response(['error' => 'Склад закрыт'], 422),
        ]);
        $receipt = $this->approvedWithExpense();

        try {
            app(GoodsReceiptSync::class)->push($receipt->id);
            $this->fail('No exception.');
        } catch (OneCException) {
        }

        $this->assertSame([SyncState::Failed, 1], [$receipt->fresh()->sync_state, $receipt->fresh()->sync_attempts]);
        $this->assertSame("goods_receipt:{$receipt->id}", IntegrationLog::where('operation', 'goods_receipts.push')->sole()->idempotency_key);

        $sent = Http::recorded()->count();
        $this->receipts()->cancel($receipt->fresh(), $this->admin, 'Xato');
        $this->assertFalse(GoodsReceiptSync::hasDue(), 'Nothing left to send after a cancel.');
        $this->assertSame('skipped', app(GoodsReceiptSync::class)->push($receipt->id));
        $this->assertSame($sent, Http::recorded()->count());
        $this->assertFalse($receipt->fresh()->needsManualOneCCancel(), '1C never had it.');
    }

    public function test_a_supplier_linked_by_the_companies_import_releases_its_waiting_pos(): void
    {
        $this->configure();
        config([
            'one_c.endpoints.companies.method' => 'GET',
            'one_c.endpoints.companies.path' => '/companies',
            'one_c.endpoints.companies.records_path' => 'items',
        ]);
        $this->supplier->update(['external_1c_id' => null]);
        $purchaseOrder = $this->approved();
        PurchaseOrder::whereKey($purchaseOrder->id)->update(['sync_next_attempt_at' => now()->addHour()]);
        Http::fake(['1c.test/*' => Http::response(['items' => [['external_1c_id' => 'sup-new', 'tax_id' => $this->supplier->tax_id, 'legal_name' => $this->supplier->legal_name]]])]);

        app(SyncRunner::class)->run(OneCSyncType::Companies, SyncTrigger::Manual, $this->admin);

        $this->assertSame('sup-new', $this->supplier->fresh()->external_1c_id);
        $this->assertTrue($purchaseOrder->fresh()->sync_next_attempt_at->lte(now()));
        Queue::assertPushed(PushPurchaseOrderToOneC::class, fn ($job) => $job->purchaseOrderId === $purchaseOrder->id);
    }

    public function test_the_po_push_releases_receipts_waiting_for_it(): void
    {
        $this->configure();
        Http::fake(['1c.test/*' => Http::response(['guid' => 'po-guid'])]);
        $receipt = $this->approvedWithExpense();
        GoodsReceipt::whereKey($receipt->id)->update(['sync_next_attempt_at' => now()->addHour()]);

        app(PurchaseOrderSync::class)->push($receipt->purchase_order_id);

        $this->assertTrue($receipt->fresh()->sync_next_attempt_at->lte(now()));
        Queue::assertPushed(PushGoodsReceiptToOneC::class, fn ($job) => $job->receiptId === $receipt->id);
    }
}
