<?php

namespace Tests\Feature\PurchaseOrders;

use App\Enums\DocumentHistoryEvent;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SyncState;
use App\Models\Company;
use App\Models\Setting;
use App\Models\User;
use App\Services\Documents\PurchaseOrderView;
use App\Services\Documents\PurchaseOrderWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\OneC\PurchaseOrderSync;
use App\Services\Telegram\NavBadges;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * QA additions (S12 part A): submitter-only ownership, header edits after approval never re-queue 1C, a cancelled
 * queued PO is never pushed, threshold edges, money keys absent for every non-money role, the admin badge.
 */
class PurchaseOrderQaTest extends TestCase
{
    use PurchaseOrderFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPurchaseOrders();
        Queue::fake();
    }

    public function test_an_admin_who_only_submitted_a_po_cannot_approve_it_but_another_admin_can(): void
    {
        $submitter = User::factory()->create()->assignRole('admin');
        $draft = $this->largeDraft($this->purchaser);
        $pending = $this->workflow()->submit($draft, $submitter);

        try {
            $this->workflow()->approve($pending, $submitter);
            $this->fail('The submitter approved their own PO.');
        } catch (TransitionNotAllowed $exception) {
            $this->assertSame(__('purchase_orders.errors.own_po'), $exception->getMessage());
        }

        $approved = $this->workflow()->approve($pending, $this->admin);
        $this->assertSame(PurchaseOrderStatus::Approved, $approved->status);
        $this->assertFalse($approved->self_approved);
        $this->assertSame(DocumentHistoryEvent::Approved, $approved->statusHistory()->latest('id')->first()->event);
    }

    public function test_threshold_edges_equal_one_above_and_empty(): void
    {
        $equal = $this->workflow()->submit($this->draft([[$this->printer, 1, 10_000_000]]), $this->purchaser);
        $this->assertSame(PurchaseOrderStatus::Approved, $equal->status);
        $this->assertNull($equal->approved_by);
        $this->assertTrue($equal->isAutoApproved());
        $this->assertSame(DocumentHistoryEvent::AutoApproved, $equal->statusHistory()->latest('id')->first()->event);

        $above = $this->workflow()->submit($this->draft([[$this->labels, 1, 10_000_001]]), $this->purchaser);
        $this->assertSame(PurchaseOrderStatus::PendingApproval, $above->status);
        $this->assertSame(DocumentHistoryEvent::SubmittedForApproval, $above->statusHistory()->latest('id')->first()->event);

        Setting::where('key', PurchaseOrderWorkflow::THRESHOLD_SETTING)->sole()->update(['value' => null]);
        $tiny = $this->workflow()->submit($this->draft([[$this->printer, 1, 1]]), $this->purchaser);
        $this->assertSame(PurchaseOrderStatus::PendingApproval, $tiny->status, 'Empty threshold: every PO needs approval.');
    }

    public function test_header_edits_after_approval_are_logged_and_never_requeue_1c(): void
    {
        $approved = $this->approved();
        $version = $approved->sync_version;

        $updated = $this->workflow()->update($approved, $this->purchaser, ['supplier_ref' => 'ZK-77', 'notes' => 'ichki']);

        $this->assertSame($version, $updated->sync_version);
        $this->assertSame(PurchaseOrderStatus::Approved, $updated->status);
        $changes = $updated->statusHistory()->where('event', DocumentHistoryEvent::FieldChanged->value)->get();
        $this->assertCount(1, $changes, 'supplier_ref logged, the internal note not.');
        $this->assertSame('supplier_ref', $changes->first()->meta['field']);

        $this->expectException(TransitionNotAllowed::class);
        $this->workflow()->update($approved, $this->purchaser, [], [['product_id' => $this->printer->id, 'qty' => 5, 'unit_price' => 1]]);
    }

    public function test_a_po_cancelled_while_its_push_is_queued_is_never_sent(): void
    {
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm', 'one_c.token' => 'secret', 'one_c.retries' => 0,
            'one_c.endpoints.purchase_orders.method' => 'POST', 'one_c.endpoints.purchase_orders.path' => '/purchase-orders',
        ]);
        Http::fake();

        $approved = $this->approved();
        $cancelled = $this->workflow()->cancel($approved, $this->purchaser, 'Supplier out of stock');

        $this->assertNull($cancelled->sync_state);
        $this->assertFalse($cancelled->needsManualOneCCancel());
        $this->assertSame('skipped', app(PurchaseOrderSync::class)->push($approved->id));
        $this->assertFalse(PurchaseOrderSync::hasDue());
        Http::assertNothingSent();
    }

    public function test_money_keys_are_absent_for_every_role_without_the_right(): void
    {
        $purchaseOrder = $this->approved();

        foreach ([$this->operator, $this->technician, $this->salesManager] as $viewer) {
            $data = PurchaseOrderView::for($purchaseOrder->fresh(), $viewer);
            $this->assertFalse($data['money_visible']);
            foreach (PurchaseOrderView::MONEY_KEYS as $key) {
                $this->assertArrayNotHasKey($key, $data);
            }
            foreach (PurchaseOrderView::LINE_MONEY_KEYS as $key) {
                $this->assertArrayNotHasKey($key, $data['lines'][0]);
            }
            $this->assertStringNotContainsString('4000000', json_encode($data));
        }

        foreach ([$this->admin, $this->purchaser, $this->finance] as $viewer) {
            $data = PurchaseOrderView::for($purchaseOrder->fresh(), $viewer);
            $this->assertSame(8_000_000.0, $data['total']);
            $this->assertSame(4_000_000.0, $data['lines'][0]['unit_price']);
        }
    }

    public function test_the_approval_badge_is_for_admins_only(): void
    {
        $this->pending();

        $this->assertSame(1, app(NavBadges::class)->for($this->admin)['purchase-orders'] ?? null);
        foreach ([$this->purchaser, $this->finance, $this->operator, $this->salesManager] as $user) {
            $this->assertArrayNotHasKey('purchase-orders', app(NavBadges::class)->for($user));
        }
    }

    public function test_waiting_for_the_supplier_is_pending_not_failed(): void
    {
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm', 'one_c.token' => 'secret', 'one_c.retries' => 0,
            'one_c.endpoints.purchase_orders.method' => 'POST', 'one_c.endpoints.purchase_orders.path' => '/purchase-orders',
        ]);
        Http::fake();
        $domestic = Company::factory()->supplier()->create(['tax_id' => '301112223', 'external_1c_id' => null]);
        $purchaseOrder = $this->workflow()->submit($this->draft([[$this->printer, 1, 1_000]], null, $domestic), $this->purchaser);

        $this->assertSame('skipped', app(PurchaseOrderSync::class)->push($purchaseOrder->id));
        $fresh = $purchaseOrder->fresh();
        $this->assertSame(SyncState::Pending, $fresh->sync_state);
        $this->assertTrue($fresh->awaitsSupplierInOneC());
        $this->assertFalse($fresh->supplierNeedsManualOneCLink(), 'A domestic supplier with STIR is created by STIR.');
        $this->assertNotNull($fresh->sync_next_attempt_at);
        Http::assertNothingSent();
    }
}
