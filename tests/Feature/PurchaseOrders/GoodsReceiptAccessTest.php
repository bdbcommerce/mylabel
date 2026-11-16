<?php

namespace Tests\Feature\PurchaseOrders;

use App\Enums\GoodsReceiptStatus;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * S12 addendum §2 / G38: the goods receipt permission table for every role, and goods-receipts.approve (admin only).
 */
class GoodsReceiptAccessTest extends TestCase
{
    use GoodsReceiptFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPurchaseOrders();
        Queue::fake();
    }

    public function test_goods_receipts_approve_is_an_admin_only_permission(): void
    {
        $this->assertTrue(Permission::where('name', 'goods-receipts.approve')->exists());
        $this->assertSame(['admin'], User::permission('goods-receipts.approve')->get()->flatMap->getRoleNames()->unique()->values()->all());
    }

    public function test_the_permission_table_for_every_role(): void
    {
        $po = PurchaseOrder::factory()->sent()->create(['company_id' => $this->supplier->id]);
        $draft = GoodsReceipt::factory()->create(['purchase_order_id' => $po->id, 'created_by' => $this->purchaser->id]);
        $waiting = GoodsReceipt::factory()->create(['purchase_order_id' => $po->id, 'created_by' => $this->purchaser->id, 'submitted_by' => $this->purchaser->id, 'submitted_at' => now()]);
        $posted = GoodsReceipt::factory()->posted()->create(['purchase_order_id' => $po->id, 'created_by' => $this->purchaser->id]);

        $roles = [
            'admin' => $this->admin, 'purchase-manager' => $this->purchaser, 'finance' => $this->finance, 'operator' => $this->operator,
            'technical-service' => $this->technician, 'sales-manager' => $this->salesManager, 'delivery' => $this->courier,
            'customer' => User::factory()->create()->assignRole('customer'), 'supplier' => User::factory()->create()->assignRole('supplier'),
        ];

        // [view, money, create, edit draft, submit, withdraw own waiting, approve, return, expenses, cancel posted]
        $expected = [
            'admin' => [true, true, true, true, true, true, true, true, true, true],
            'purchase-manager' => [true, true, true, true, true, true, false, false, false, false],
            'finance' => [true, true, false, false, false, false, false, false, false, false],
            'operator' => [true, false, false, false, false, false, false, false, false, false],
            'technical-service' => [false, false, false, false, false, false, false, false, false, false],
            'sales-manager' => [false, false, false, false, false, false, false, false, false, false],
            'delivery' => [false, false, false, false, false, false, false, false, false, false],
            'customer' => [false, false, false, false, false, false, false, false, false, false],
            'supplier' => [false, false, false, false, false, false, false, false, false, false],
        ];

        foreach ($roles as $role => $user) {
            $gate = Gate::forUser($user);
            $actual = [
                $gate->allows('viewAny', GoodsReceipt::class) && $gate->allows('view', $draft),
                $gate->allows('viewMoney', $draft),
                $gate->allows('create', [GoodsReceipt::class, $po]),
                $gate->allows('update', $draft),
                $gate->allows('submit', $draft),
                $gate->allows('withdraw', $waiting),
                $gate->allows('approve', $waiting),
                $gate->allows('returnToDraft', $waiting),
                $gate->allows('manageExpenses', $waiting),
                $gate->allows('cancel', $posted),
            ];

            $this->assertSame($expected[$role], $actual, "Permission row for {$role}.");
        }
    }

    public function test_status_rules_pick_the_actions(): void
    {
        $po = PurchaseOrder::factory()->sent()->create(['company_id' => $this->supplier->id]);
        $gate = Gate::forUser($this->admin);
        $waiting = GoodsReceipt::factory()->create(['purchase_order_id' => $po->id, 'created_by' => $this->purchaser->id, 'submitted_at' => now()]);
        $cancelled = GoodsReceipt::factory()->status(GoodsReceiptStatus::Cancelled)->create(['purchase_order_id' => $po->id]);

        $this->assertFalse($gate->allows('update', $waiting), 'A waiting receipt is read-only.');
        $this->assertFalse($gate->allows('delete', $waiting));
        $this->assertTrue($gate->allows('approve', $waiting));
        $this->assertFalse($gate->allows('cancel', $waiting));
        $this->assertFalse($gate->allows('cancel', $cancelled));
        $this->assertFalse($gate->allows('approve', $cancelled));

        foreach (['draft', 'pending_approval', 'received', 'closed', 'cancelled'] as $status) {
            $other = PurchaseOrder::factory()->create(['company_id' => $this->supplier->id, 'status' => $status]);
            $this->assertFalse($gate->allows('create', [GoodsReceipt::class, $other]), "Receiving on a {$status} PO.");
        }
    }
}
