<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RolesAndPermissionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_creates_every_staff_and_participant_role(): void
    {
        $this->seed(RolePermissionSeeder::class);

        $this->assertSame(
            ['admin', 'customer', 'delivery', 'finance', 'operator', 'purchase-manager', 'sales-manager', 'supplier', 'technical-service'],
            Role::pluck('name')->sort()->values()->all()
        );
    }

    public function test_admin_role_receives_every_permission(): void
    {
        $this->seed(RolePermissionSeeder::class);

        $admin = Role::findByName('admin');

        $this->assertSame(Permission::count(), $admin->permissions->count());
    }

    public function test_finance_role_cannot_manage_products_or_orders(): void
    {
        $this->seed(RolePermissionSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('finance');

        $this->assertTrue($user->can('orders.view'));
        $this->assertTrue($user->can('payments.manage'));
        $this->assertTrue($user->can('client-invoices.view'));
        $this->assertTrue($user->can('client-invoices.manage'));
        $this->assertTrue($user->can('supplier-invoices.approve'));
        $this->assertFalse($user->can('supplier-invoices.manage'));
        $this->assertFalse($user->can('purchase-orders.manage'));
        $this->assertFalse($user->can('products.manage'));
        $this->assertFalse($user->can('orders.manage'));
    }

    public function test_only_admin_and_finance_hold_the_e_document_permissions(): void
    {
        $this->seed(RolePermissionSeeder::class);

        foreach (['admin', 'finance'] as $roleName) {
            $user = User::factory()->create()->assignRole($roleName);
            $this->assertTrue($user->can('e-documents.view'), $roleName);
            $this->assertTrue($user->can('e-documents.manage'), $roleName);
        }

        foreach (['sales-manager', 'operator', 'delivery', 'technical-service', 'purchase-manager'] as $roleName) {
            $user = User::factory()->create()->assignRole($roleName);
            $this->assertFalse($user->can('e-documents.view'), $roleName);
            $this->assertFalse($user->can('e-documents.manage'), $roleName);
        }
    }

    public function test_invoices_permissions_are_renamed_to_client_invoices(): void
    {
        $this->seed(RolePermissionSeeder::class);

        $this->assertFalse(Permission::where('name', 'like', 'invoices.%')->exists());
        $this->assertTrue(Permission::where('name', 'client-invoices.manage')->exists());
    }

    public function test_rerunning_the_seeder_renames_legacy_invoice_permissions_in_place(): void
    {
        $legacy = Permission::findOrCreate('invoices.manage', 'web');
        $user = User::factory()->create();
        $user->givePermissionTo($legacy);

        $this->seed(RolePermissionSeeder::class);

        $this->assertSame($legacy->id, Permission::findByName('client-invoices.manage')->id);
        $this->assertTrue($user->fresh()->hasDirectPermission('client-invoices.manage'));
        $this->assertFalse(Permission::where('name', 'like', 'invoices.%')->exists());
    }

    public function test_seeder_is_idempotent(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $permissionCount = Permission::count();
        $financeGrants = Role::findByName('finance')->permissions->pluck('name')->sort()->values()->all();

        $this->seed(RolePermissionSeeder::class);

        $this->assertSame($permissionCount, Permission::count());
        $this->assertSame($financeGrants, Role::findByName('finance')->fresh()->permissions->pluck('name')->sort()->values()->all());
    }

    public function test_technical_service_gets_exactly_its_approved_permissions(): void
    {
        $this->seed(RolePermissionSeeder::class);

        $this->assertSame([
            'categories.view',
            'client-invoices.view',
            'crm.access',
            'customers.view',
            'equipment.manage',
            'equipment.view',
            'kpi.view',
            'products.view',
            'purchase-orders.view',
            'service-tickets.assign',
            'service-tickets.manage',
            'service-tickets.view',
            'stock.reserve',
            'stock.view',
            'suppliers.view',
            'tasks.manage',
            'tasks.view',
        ], Role::findByName('technical-service')->permissions->pluck('name')->sort()->values()->all());
    }

    public function test_purchase_manager_gets_exactly_its_approved_permissions(): void
    {
        $this->seed(RolePermissionSeeder::class);

        $this->assertSame([
            'categories.view',
            'crm.access',
            'equipment.view',
            'goods-receipts.manage',
            'goods-receipts.view',
            'kpi.view',
            'products.view',
            'purchase-orders.manage',
            'purchase-orders.view',
            'stock.view',
            'supplier-invoices.manage',
            'supplier-invoices.view',
            'suppliers.manage',
            'suppliers.view',
            'tasks.manage',
            'tasks.view',
        ], Role::findByName('purchase-manager')->permissions->pluck('name')->sort()->values()->all());
    }

    public function test_whoever_orders_from_a_supplier_cannot_approve_or_pay_them(): void
    {
        $this->seed(RolePermissionSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('purchase-manager');

        $this->assertTrue($user->can('purchase-orders.manage'));
        $this->assertFalse($user->can('purchase-orders.approve'));
        $this->assertFalse($user->can('supplier-invoices.approve'));
        $this->assertFalse($user->can('payments.manage'));
        $this->assertFalse($user->can('payments.view'));
    }

    public function test_only_admin_holds_admin_only_permissions(): void
    {
        $this->seed(RolePermissionSeeder::class);

        foreach (['purchase-orders.approve', 'brands.manage', 'price-types.view', 'website.view', 'website.manage', 'investments.approve', 'supplier-invoices.override'] as $permission) {
            $this->assertSame(['admin'], Role::permission($permission)->pluck('name')->all(), "{$permission} should be admin-only");
        }
    }

    public function test_only_admin_and_sales_manager_handle_registrations_and_telegram_conversations(): void
    {
        $this->seed(RolePermissionSeeder::class);

        foreach (['registrations.approve', 'telegram-conversations.view'] as $permission) {
            $this->assertEqualsCanonicalizing(['admin', 'sales-manager'], Role::permission($permission)->pluck('name')->all(), $permission);
        }

        // S4: operators see the registrations queue (website requests) but never approve.
        $this->assertEqualsCanonicalizing(['admin', 'operator', 'sales-manager'], Role::permission('registrations.view')->pluck('name')->all());
    }

    public function test_permission_counts_per_role(): void
    {
        $this->seed(RolePermissionSeeder::class);

        $this->assertSame(68, Permission::count());
        $this->assertSame(
            ['admin' => 68, 'sales-manager' => 29, 'operator' => 26, 'finance' => 25, 'delivery' => 6, 'technical-service' => 17, 'purchase-manager' => 16],
            collect(config('crm.staff_roles'))->mapWithKeys(fn (string $role): array => [$role => Role::findByName($role)->permissions()->count()])->all(),
        );
    }

    public function test_delivery_role_is_limited_to_delivery_status_updates(): void
    {
        $this->seed(RolePermissionSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('delivery');

        $this->assertTrue($user->can('deliveries.update-status'));
        $this->assertFalse($user->can('orders.view'));
        $this->assertFalse($user->can('products.manage'));
    }

    public function test_every_staff_role_has_tasks_and_only_admin_and_sales_managers_have_tenders(): void
    {
        $this->seed(RolePermissionSeeder::class);

        foreach (['tasks.view', 'tasks.manage'] as $permission) {
            $this->assertEqualsCanonicalizing(config('crm.staff_roles'), Role::permission($permission)->pluck('name')->all(), $permission);
        }

        foreach (['tenders.view', 'tenders.manage'] as $permission) {
            $this->assertEqualsCanonicalizing(['admin', 'sales-manager'], Role::permission($permission)->pluck('name')->all(), $permission);
        }
    }

    public function test_kpi_view_for_every_staff_role_plans_for_admin_and_month_close_for_admin_and_finance(): void
    {
        $this->seed(RolePermissionSeeder::class);

        $this->assertEqualsCanonicalizing(config('crm.staff_roles'), Role::permission('kpi.view')->pluck('name')->all());
        $this->assertSame(['admin'], Role::permission('kpi.manage')->pluck('name')->all());
        $this->assertEqualsCanonicalizing(['admin', 'finance'], Role::permission('kpi.close')->pluck('name')->all());
        $this->assertFalse(Role::findByName('customer')->hasPermissionTo('kpi.view'));
    }

    public function test_user_with_no_role_is_denied_every_permission(): void
    {
        $this->seed(RolePermissionSeeder::class);

        $user = User::factory()->create();

        $this->assertFalse($user->can('orders.view'));
        $this->assertFalse($user->can('products.manage'));
        $this->assertCount(0, $user->getAllPermissions());
    }

    public function test_only_staff_roles_carry_crm_access(): void
    {
        $this->seed(RolePermissionSeeder::class);

        foreach (config('crm.staff_roles') as $roleName) {
            $this->assertTrue(Role::findByName($roleName)->hasPermissionTo('crm.access'), "{$roleName} should have crm.access");
        }

        foreach (config('crm.participant_roles') as $roleName) {
            $this->assertCount(0, Role::findByName($roleName)->permissions, "{$roleName} should have no permissions");
        }
    }

    public function test_a_user_cannot_mix_staff_and_participant_roles(): void
    {
        $this->seed(RolePermissionSeeder::class);

        $operator = User::factory()->create();
        $operator->assignRole('operator');

        $this->expectException(InvalidArgumentException::class);

        $operator->assignRole('customer');
    }

    public function test_sync_roles_also_rejects_a_staff_and_participant_mix(): void
    {
        $this->seed(RolePermissionSeeder::class);

        $this->expectException(InvalidArgumentException::class);

        User::factory()->create()->syncRoles(['supplier', 'finance']);
    }

    public function test_a_participant_can_be_switched_to_staff_with_sync_roles(): void
    {
        $this->seed(RolePermissionSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('customer');
        $user->syncRoles(['operator']);

        $this->assertSame(['operator'], $user->getRoleNames()->all());
    }
}
