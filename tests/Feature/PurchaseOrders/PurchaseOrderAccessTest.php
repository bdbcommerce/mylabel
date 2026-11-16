<?php

namespace Tests\Feature\PurchaseOrders;

use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\Documents\PurchaseOrderView;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * S12 review G38 permission table and D2 money visibility, for every role.
 */
class PurchaseOrderAccessTest extends TestCase
{
    use PurchaseOrderFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPurchaseOrders();
        Queue::fake();
    }

    /**
     * @return array<string, User>
     */
    private function roles(): array
    {
        return [
            'admin' => $this->admin, 'purchase-manager' => $this->purchaser, 'finance' => $this->finance, 'operator' => $this->operator,
            'technical-service' => $this->technician, 'sales-manager' => $this->salesManager, 'delivery' => $this->courier,
            'customer' => User::factory()->create()->assignRole('customer'), 'supplier' => User::factory()->create()->assignRole('supplier'),
        ];
    }

    public function test_the_permission_table_for_every_role(): void
    {
        $draft = PurchaseOrder::factory()->create(['company_id' => $this->supplier->id, 'created_by' => $this->purchaser->id]);
        $pending = PurchaseOrder::factory()->pendingApproval()->create(['company_id' => $this->supplier->id, 'created_by' => $this->purchaser->id, 'submitted_by' => $this->purchaser->id]);
        $approved = PurchaseOrder::factory()->approved()->create(['company_id' => $this->supplier->id]);
        $sent = PurchaseOrder::factory()->sent()->create(['company_id' => $this->supplier->id]);
        $partial = PurchaseOrder::factory()->partiallyReceived()->create(['company_id' => $this->supplier->id]);

        // [view, money, create, update draft lines, submit, approve, return, mark sent, reopen, close, cancel]
        $expected = [
            'admin' => [true, true, true, true, true, true, true, true, true, true, true],
            'purchase-manager' => [true, true, true, true, true, false, false, true, true, true, true],
            'finance' => [true, true, false, false, false, false, false, false, false, false, false],
            'operator' => [true, false, false, false, false, false, false, false, false, false, false],
            'technical-service' => [true, false, false, false, false, false, false, false, false, false, false],
            'sales-manager' => [true, false, false, false, false, false, false, false, false, false, false],
            'delivery' => [false, false, false, false, false, false, false, false, false, false, false],
            'customer' => [false, false, false, false, false, false, false, false, false, false, false],
            'supplier' => [false, false, false, false, false, false, false, false, false, false, false],
        ];

        foreach ($this->roles() as $role => $user) {
            $gate = Gate::forUser($user);
            $actual = [
                $gate->allows('viewAny', PurchaseOrder::class) && $gate->allows('view', $draft),
                $gate->allows('viewMoney', $draft),
                $gate->allows('create', PurchaseOrder::class),
                $gate->allows('updateLines', $draft),
                $gate->allows('submit', $draft),
                $gate->allows('approve', $pending),
                $gate->allows('returnToDraft', $pending),
                $gate->allows('markSent', $approved),
                $gate->allows('reopen', $sent),
                $gate->allows('closeRemaining', $partial),
                $gate->allows('cancel', $sent),
            ];

            $this->assertSame($expected[$role], $actual, "Permission row for {$role}.");
        }
    }

    public function test_status_rules_pick_the_actions(): void
    {
        $gate = Gate::forUser($this->admin);

        foreach (PurchaseOrderStatus::cases() as $status) {
            $purchaseOrder = PurchaseOrder::factory()->status($status)->create(['company_id' => $this->supplier->id, 'created_by' => $this->purchaser->id]);

            $this->assertSame($status === PurchaseOrderStatus::Draft, $gate->allows('updateLines', $purchaseOrder), "updateLines in {$status->value}");
            $this->assertSame($status !== PurchaseOrderStatus::Cancelled, $gate->allows('update', $purchaseOrder), "update in {$status->value}");
            $this->assertSame($status === PurchaseOrderStatus::PendingApproval, $gate->allows('approve', $purchaseOrder), "approve in {$status->value}");
            $this->assertSame(in_array($status, [PurchaseOrderStatus::Approved, PurchaseOrderStatus::Sent], true), $gate->allows('reopen', $purchaseOrder), "reopen in {$status->value}");
            $this->assertSame($status === PurchaseOrderStatus::PartiallyReceived, $gate->allows('closeRemaining', $purchaseOrder), "close in {$status->value}");
            $this->assertSame(in_array($status, [PurchaseOrderStatus::Draft, PurchaseOrderStatus::PendingApproval, PurchaseOrderStatus::Approved, PurchaseOrderStatus::Sent], true), $gate->allows('cancel', $purchaseOrder), "cancel in {$status->value}");
        }
    }

    public function test_own_po_rules_for_approve_and_withdraw(): void
    {
        $secondAdmin = User::factory()->create()->assignRole('admin');
        $byAdmin = PurchaseOrder::factory()->pendingApproval()->create(['company_id' => $this->supplier->id, 'created_by' => $this->admin->id, 'submitted_by' => $this->admin->id]);

        $this->assertTrue(Gate::forUser($this->admin)->allows('decide', $byAdmin));
        $this->assertFalse(Gate::forUser($this->admin)->allows('approve', $byAdmin), 'Two admins: not their own.');
        $this->assertTrue(Gate::forUser($secondAdmin)->allows('approve', $byAdmin));
        $this->assertTrue(Gate::forUser($this->admin)->allows('withdraw', $byAdmin));
        $this->assertFalse(Gate::forUser($secondAdmin)->allows('withdraw', $byAdmin));

        $secondAdmin->removeRole('admin');
        $this->assertTrue(Gate::forUser($this->admin->fresh())->allows('approve', $byAdmin), 'Sole admin may approve their own.');
    }

    public function test_money_is_left_out_for_viewers_without_the_right(): void
    {
        $purchaseOrder = $this->smallDraft();

        foreach (['admin' => true, 'purchase-manager' => true, 'finance' => true, 'operator' => false, 'technical-service' => false, 'sales-manager' => false] as $role => $sees) {
            $view = PurchaseOrderView::for($purchaseOrder->fresh(), $this->roles()[$role]);
            $line = $view['lines'][0];

            $this->assertSame($sees, $view['money_visible'], $role);
            $this->assertSame($sees, array_key_exists('total', $view), "{$role} total");
            $this->assertSame($sees, array_key_exists('unit_price', $line), "{$role} price");
            $this->assertSame($sees, array_key_exists('line_total', $line), "{$role} line total");
            $this->assertSame([1, 'Zebra ZD421', 2.0], [$line['line_no'], $line['name'], $line['qty']], "{$role} still sees the lines");

            if ($sees) {
                $this->assertSame([8_000_000.0, 4_000_000.0], [$view['total'], $line['unit_price']]);
            } else {
                $this->assertStringNotContainsString('4000000', json_encode($view), "{$role} sees no amount anywhere");
            }
        }
    }
}
