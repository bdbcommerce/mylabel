<?php

namespace Tests\Feature\Investments;

use App\Enums\DocumentHistoryEvent;
use App\Enums\GoodsReceiptStatus;
use App\Enums\InvestmentAgreementStatus;
use App\Enums\PurchaseOrderStatus;
use App\Models\Company;
use App\Models\GoodsReceipt;
use App\Models\InvestmentAgreement;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Investments\InvestmentPool;
use App\Services\OneC\PurchaseOrderSync;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * S12b G10, G11: the pool = POs tagged to an active agreement by admin or finance, until a receipt of the PO is
 * approved; one agreement per PO; never visible to purchase managers, 1C or the Mini App.
 */
class InvestmentPoolTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $finance;

    private User $purchaseManager;

    private InvestmentAgreement $agreement;

    private PurchaseOrder $purchaseOrder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create()->assignRole('admin');
        $this->finance = User::factory()->create()->assignRole('finance');
        $this->purchaseManager = User::factory()->create()->assignRole('purchase-manager');
        $this->agreement = InvestmentAgreement::factory()->active()->create();
        $this->purchaseOrder = PurchaseOrder::factory()->create([
            'status' => PurchaseOrderStatus::Sent, 'company_id' => Company::factory()->supplier(), 'created_by' => $this->purchaseManager->id,
        ]);
    }

    private function pool(): InvestmentPool
    {
        return app(InvestmentPool::class);
    }

    public function test_admin_and_finance_tag_and_untag_a_po_logged_on_the_agreement_only(): void
    {
        $updatedAt = $this->purchaseOrder->updated_at;
        $this->travel(5)->minutes();

        $this->pool()->tag($this->agreement, $this->purchaseOrder, $this->finance);

        $fresh = $this->purchaseOrder->fresh();
        $this->assertSame($this->agreement->id, $fresh->investment_agreement_id);
        $this->assertSame($this->finance->id, $fresh->investment_tagged_by);
        $this->assertTrue($fresh->updated_at->equalTo($updatedAt), 'Tagging must not bump the PO (edit conflicts would reveal it).');
        $this->assertTrue($this->agreement->statusHistory()->where('event', DocumentHistoryEvent::PurchaseOrderTagged)->where('meta->purchase_order', $fresh->number)->exists());
        $this->assertSame(0, $fresh->statusHistory()->count());
        $this->assertSame([$fresh->id], $this->agreement->purchaseOrders()->pluck('id')->all());

        $this->pool()->untag($fresh, $this->admin);

        $this->assertNull($this->purchaseOrder->fresh()->investment_agreement_id);
        $this->assertTrue($this->agreement->statusHistory()->where('event', DocumentHistoryEvent::PurchaseOrderUntagged)->exists());
    }

    public function test_a_purchase_manager_cannot_tag_and_gets_404(): void
    {
        try {
            $this->pool()->tag($this->agreement, $this->purchaseOrder, $this->purchaseManager);
            $this->fail('A purchase manager must not tag.');
        } catch (AuthorizationException $exception) {
            $this->assertSame(404, $exception->status());
        }

        $this->assertNull($this->purchaseOrder->fresh()->investment_agreement_id);
    }

    public function test_the_tag_is_locked_once_a_receipt_of_the_po_is_approved(): void
    {
        $receipt = GoodsReceipt::factory()->create([
            'purchase_order_id' => $this->purchaseOrder->id, 'company_id' => $this->purchaseOrder->company_id, 'status' => GoodsReceiptStatus::Draft,
        ]);
        $this->pool()->tag($this->agreement, $this->purchaseOrder, $this->finance);

        $receipt->forceFill(['status' => GoodsReceiptStatus::Posted, 'approved_at' => now()])->save();

        $this->expectException(TransitionNotAllowed::class);
        $this->expectExceptionMessage(__('investments.errors.po_receipt_approved', ['number' => $this->purchaseOrder->number]));
        $this->pool()->untag($this->purchaseOrder->fresh(), $this->finance);
    }

    public function test_a_cancelled_approved_receipt_still_locks_the_tag(): void
    {
        GoodsReceipt::factory()->create([
            'purchase_order_id' => $this->purchaseOrder->id, 'company_id' => $this->purchaseOrder->company_id,
            'status' => GoodsReceiptStatus::Cancelled, 'approved_at' => now()->subDay(), 'cancelled_at' => now(),
        ]);

        $this->expectException(TransitionNotAllowed::class);
        $this->pool()->tag($this->agreement, $this->purchaseOrder, $this->finance);
    }

    public function test_one_agreement_per_po_and_only_active_agreements_take_pos(): void
    {
        $other = InvestmentAgreement::factory()->active()->create();
        $this->pool()->tag($other, $this->purchaseOrder, $this->finance);

        try {
            $this->pool()->tag($this->agreement, $this->purchaseOrder->fresh(), $this->finance);
            $this->fail('A PO belongs to one agreement.');
        } catch (TransitionNotAllowed $exception) {
            $this->assertSame(__('investments.errors.po_in_other_agreement', ['number' => $other->number]), $exception->getMessage());
        }

        $ended = InvestmentAgreement::factory()->status(InvestmentAgreementStatus::Ended)->create();
        $this->expectException(AuthorizationException::class);
        $this->pool()->tag($ended, PurchaseOrder::factory()->create(), $this->finance);
    }

    public function test_cancelled_pos_are_not_tagged(): void
    {
        $this->purchaseOrder->forceFill(['status' => PurchaseOrderStatus::Cancelled])->save();

        $this->expectException(TransitionNotAllowed::class);
        $this->pool()->tag($this->agreement, $this->purchaseOrder, $this->finance);
    }

    public function test_the_tag_never_leaves_the_po_in_arrays_or_1c_payloads(): void
    {
        $this->pool()->tag($this->agreement, $this->purchaseOrder, $this->finance);
        $purchaseOrder = $this->purchaseOrder->fresh(['items', 'company', 'warehouse']);

        $this->assertArrayNotHasKey('investment_agreement_id', $purchaseOrder->toArray());
        $this->assertStringNotContainsString($this->agreement->id, $purchaseOrder->toJson());

        $payload = PurchaseOrderSync::payload($purchaseOrder, ['fields' => [], 'line_fields' => []]);
        $this->assertStringNotContainsString($this->agreement->id, (string) json_encode($payload));
        $this->assertStringNotContainsString($this->agreement->number, (string) json_encode($payload));
    }
}
