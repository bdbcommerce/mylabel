<?php

namespace Tests\Feature\PurchaseOrders;

use App\Enums\OneCSyncType;
use App\Enums\SyncState;
use App\Jobs\PushPurchaseOrderToOneC;
use App\Livewire\Crm\Integrations\OneCSync;
use App\Models\IntegrationLog;
use App\Models\PurchaseOrder;
use App\Services\OneC\Handlers\PurchaseOrdersPusher;
use App\Services\OneC\OneCException;
use App\Services\OneC\PurchaseOrderSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S12 G27–G29, C3: the dedicated purchase order push (create on approval, whole document after a re-approval,
 * versioned key, never notes / order_item_id / user ids / statuses), waiting for the supplier, first failure flagged.
 */
class PurchaseOrderOneCTest extends TestCase
{
    use PurchaseOrderFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPurchaseOrders();
    }

    private function configure(bool $update = true, bool $companyCreate = false): void
    {
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm',
            'one_c.token' => 'secret',
            'one_c.retries' => 0,
            'one_c.idempotency_header' => 'Idempotency-Key',
            'one_c.endpoints.purchase_orders.method' => 'POST',
            'one_c.endpoints.purchase_orders.path' => '/purchase-orders',
            'one_c.endpoints.purchase_orders.response_id_path' => 'guid',
            'one_c.endpoints.purchase_orders.response_number_path' => 'number',
        ]);

        if ($update) {
            config(['one_c.endpoints.purchase_orders.update' => ['method' => 'PUT', 'path' => '/purchase-orders/{external_1c_id}']]);
        }

        if ($companyCreate) {
            config([
                'one_c.endpoints.company_create.method' => 'POST',
                'one_c.endpoints.company_create.path' => '/companies',
                'one_c.endpoints.company_create.response_id_path' => 'guid',
            ]);
        }
    }

    public function test_the_line_is_outbound_every_minute_while_due_and_quiet_when_not_configured(): void
    {
        Queue::fake();
        $this->assertSame('* * * * *', OneCSyncType::PurchaseOrders->schedule());
        $this->assertSame('purchase_orders.push', OneCSyncType::PurchaseOrders->displayOperation());
        $this->assertFalse(OneCSyncType::PurchaseOrders->isConfigured());

        $purchaseOrder = $this->approved();

        $this->assertSame(SyncState::Pending, $purchaseOrder->sync_state);
        Queue::assertNotPushed(PushPurchaseOrderToOneC::class);
        $this->assertSame('skipped', app(PurchaseOrderSync::class)->push($purchaseOrder->id));
        $this->assertTrue(PurchaseOrderSync::hasDue());
        $this->assertSame(0, IntegrationLog::count());
    }

    public function test_approval_creates_it_in_1c_with_lines_and_nothing_internal(): void
    {
        $this->configure();
        Queue::fake();
        Http::fake(['1c.test/*' => Http::response(['guid' => 'po-guid', 'number' => 'ЗП-0042'])]);

        $draft = $this->draft([[$this->printer, 2, 4_000_000]]);
        $this->workflow()->update($draft, $this->purchaser, ['notes' => 'Ichki: chegirma soʻraymiz', 'supplier_ref' => 'ZK-9']);
        $draft->items()->update(['order_item_id' => null]);
        $purchaseOrder = $this->workflow()->submit($draft, $this->purchaser);

        Queue::assertPushed(PushPurchaseOrderToOneC::class, fn ($job) => $job->purchaseOrderId === $purchaseOrder->id);
        $this->assertSame('created', app(PurchaseOrderSync::class)->push($purchaseOrder->id));

        Http::assertSent(function (Request $request) use ($purchaseOrder): bool {
            $body = $request->data();
            $encoded = json_encode($body);

            return $request->method() === 'POST' && $request->url() === 'https://1c.test/hs/crm/purchase-orders'
                && $request->header('Idempotency-Key')[0] === "purchase_order:{$purchaseOrder->id}:v1"
                && $body['number'] === $purchaseOrder->number && $body['company_external_id'] === 'sup-1' && $body['warehouse_external_id'] === 'wh-1'
                && $body['currency'] === 'UZS' && $body['exchange_rate'] === null && $body['supplier_ref'] === 'ZK-9' && $body['total'] == 8000000
                && $body['lines'][0]['product_external_id'] === 'p-1' && $body['lines'][0]['qty'] == 2 && $body['lines'][0]['unit_price'] == 4000000
                && ! array_key_exists('notes', $body) && ! str_contains($encoded, 'Ichki') && ! str_contains($encoded, 'order_item_id')
                && ! str_contains($encoded, 'created_by') && ! str_contains($encoded, 'submitted_by') && ! str_contains($encoded, 'approved_by')
                && ! array_key_exists('status', $body)
                // S15a-2 P2: the expected-date snapshot at approval is never sent.
                && ! str_contains($encoded, 'expected_at_approval');
        });

        $fresh = $purchaseOrder->fresh();
        $this->assertSame(['po-guid', 'ЗП-0042', SyncState::Synced, 1], [$fresh->external_1c_id, $fresh->external_1c_number, $fresh->sync_state, $fresh->synced_version]);
        $this->assertSame('skipped', app(PurchaseOrderSync::class)->push($purchaseOrder->id), 'The same version is not sent twice.');
    }

    public function test_status_changes_are_never_sent_and_a_reapproval_sends_the_whole_document_again(): void
    {
        $this->configure();
        Queue::fake();
        Http::fake(['1c.test/*' => Http::response(['guid' => 'po-guid'])]);

        $purchaseOrder = $this->approved();
        app(PurchaseOrderSync::class)->push($purchaseOrder->id);
        $this->workflow()->markSent($purchaseOrder, $this->purchaser);
        $this->assertFalse(PurchaseOrderSync::hasDue(), 'Mark sent is not pushed.');

        $draft = $this->workflow()->reopen($purchaseOrder, $this->purchaser, 'Miqdor');
        $this->assertSame('skipped', app(PurchaseOrderSync::class)->push($draft->id), 'A draft is never pushed.');
        $this->workflow()->update($draft, $this->purchaser, [], [['product_id' => $this->printer->id, 'qty' => 1, 'unit_price' => 4_000_000]]);
        $again = $this->workflow()->submit($draft, $this->purchaser);

        $this->assertSame(2, $again->sync_version);
        $this->assertSame('updated', app(PurchaseOrderSync::class)->push($again->id));
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && $request->url() === 'https://1c.test/hs/crm/purchase-orders/po-guid'
            && $request->header('Idempotency-Key')[0] === "purchase_order:{$again->id}:v2" && $request->data()['lines'][0]['qty'] == 1
            && $request->data()['external_1c_id'] === 'po-guid');
        Http::assertSentCount(2);

        $this->workflow()->cancel($this->workflow()->reopen($again->fresh(), $this->purchaser, 'x'), $this->purchaser, 'Kerak emas');
        $this->assertFalse(PurchaseOrderSync::hasDue());
        Http::assertSentCount(2);
        $this->assertTrue($again->fresh()->needsManualOneCCancel());
    }

    public function test_a_supplier_missing_in_1c_is_created_first(): void
    {
        $this->configure(companyCreate: true);
        Queue::fake();
        $this->supplier->update(['external_1c_id' => null]);
        Http::fake([
            '1c.test/hs/crm/companies' => Http::response(['guid' => 'sup-new']),
            '1c.test/hs/crm/purchase-orders' => Http::response(['guid' => 'po-guid']),
        ]);

        $purchaseOrder = $this->approved();
        $this->assertTrue($purchaseOrder->awaitsSupplierInOneC());

        $result = app(PurchaseOrdersPusher::class)->run(OneCSyncType::PurchaseOrders->endpoint(), null);

        $this->assertSame(1, $result->created);
        $this->assertSame('sup-new', $this->supplier->fresh()->external_1c_id);
        $this->assertSame('po-guid', $purchaseOrder->fresh()->external_1c_id);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/purchase-orders') && $request->data()['company_external_id'] === 'sup-new');
    }

    public function test_a_foreign_supplier_waits_for_a_manual_link_and_is_never_flagged(): void
    {
        $this->configure(companyCreate: true);
        Queue::fake();
        Http::fake(['1c.test/*' => Http::response(['guid' => 'po-imp'])]);

        $purchaseOrder = $this->workflow()->submit($this->draft([[$this->printer, 1, 1000]], supplier: $this->foreignSupplier), $this->purchaser);

        $this->assertSame('skipped', app(PurchaseOrderSync::class)->push($purchaseOrder->id));
        Http::assertNothingSent();

        $fresh = $purchaseOrder->fresh();
        $this->assertSame(SyncState::Pending, $fresh->sync_state);
        $this->assertTrue($fresh->awaitsSupplierInOneC());
        $this->assertTrue($fresh->supplierNeedsManualOneCLink());
        $this->assertTrue($fresh->sync_next_attempt_at->isFuture(), 'Backed off while waiting.');
        $this->assertFalse($this->approved()->supplierNeedsManualOneCLink());

        // Linked by hand (or by the companies import): the waiting PO goes.
        $this->foreignSupplier->update(['external_1c_id' => 'gulf-1']);
        app(PurchaseOrderSync::class)->companyReady($this->foreignSupplier->id);
        Queue::assertPushed(PushPurchaseOrderToOneC::class, fn ($job) => $job->purchaseOrderId === $purchaseOrder->id);
        $this->assertSame('created', app(PurchaseOrderSync::class)->push($purchaseOrder->id));
    }

    public function test_the_first_failure_is_flagged_and_backed_off(): void
    {
        $this->configure();
        Queue::fake();
        Http::fake(['1c.test/*' => Http::response(['error' => 'Unknown product'], 422)]);
        $purchaseOrder = $this->approved();

        try {
            app(PurchaseOrderSync::class)->push($purchaseOrder->id);
            $this->fail('No exception.');
        } catch (OneCException) {
        }

        $fresh = $purchaseOrder->fresh();
        $this->assertSame(SyncState::Failed, $fresh->sync_state);
        $this->assertSame(1, $fresh->sync_attempts);
        $this->assertTrue($fresh->sync_next_attempt_at->gt(now()));
        $this->assertSame(1, PurchaseOrder::query()->oneCProblem()->count());
        $log = IntegrationLog::where('operation', 'purchase_orders.push')->sole();
        $this->assertSame("purchase_order:{$purchaseOrder->id}:v1", $log->idempotency_key);
        $this->assertStringNotContainsString('secret', json_encode($log->toArray()));
    }

    public function test_sync_now_makes_every_waiting_po_due(): void
    {
        $this->configure();
        Queue::fake();
        $purchaseOrder = $this->approved();
        PurchaseOrder::whereKey($purchaseOrder->id)->update(['sync_next_attempt_at' => now()->addHour()]);
        $this->assertFalse(PurchaseOrderSync::hasDue());

        Livewire::actingAs($this->admin)->test(OneCSync::class)->call('syncNow', 'purchase_orders');

        $this->assertTrue(PurchaseOrderSync::hasDue());
    }
}
