<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Seeds every role in the system and the permission matrix confirmed for
 * this project. All participants (staff, customers, suppliers) are rows in
 * `users`; roles tell them apart. Staff roles get `crm.access` (entry to
 * /crm); participant roles (customer, supplier) never do. A user can't mix
 * staff and participant roles — see User::assignRole().
 *
 * Resources without a table yet still get their permission strings now —
 * Spatie permissions are just rows, and the actual authorization wiring
 * for each resource lands when that model is built.
 *
 * "Delivery can only see orders/deliveries assigned to them" is a query-scope
 * concern (filter by assigned user), not a permission — Spatie only grants
 * or denies the action, it doesn't restrict to a subset of records.
 *
 * The matrix follows .claude/reviews/2026-10-15-supply-chain-review.md §3
 * (approved 2026-10-17). Its segregation-of-duties rules are deliberate:
 * purchase-manager never gets payments.manage or supplier-invoices.approve,
 * and purchase-orders.approve is admin-only (the "not your own PO" check is
 * enforced in the service layer, not here).
 */
class RolePermissionSeeder extends Seeder
{
    /**
     * @var array<string, list<string>>
     */
    private const PERMISSIONS = [
        'crm' => ['access'],
        'leads' => ['view', 'manage'],
        'categories' => ['view', 'manage'],
        'products' => ['view', 'manage'],
        'brands' => ['manage'],
        'price-types' => ['view'],
        'stock' => ['view', 'reserve'],
        'customers' => ['view', 'manage'],
        'suppliers' => ['view', 'manage'],
        // activate (S8, user 2026-11-04): admin only; the agreement's creator can't activate it (sole admin excepted).
        'price-agreements' => ['view', 'manage', 'activate'],
        'offers' => ['view', 'manage'],
        'orders' => ['view', 'manage', 'assign', 'cancel'],
        'deliveries' => ['view', 'manage', 'update-status'],
        'purchase-orders' => ['view', 'manage', 'approve'],
        // approve (S12 addendum §2, user 2026-11-16): admin only; approving a receipt posts it with its expenses. Not
        // for the receipt's creator or submitter unless they are the sole admin (policy).
        'goods-receipts' => ['view', 'manage', 'approve'],
        // override (S13, user U1 + U3 2026-11-20): admin only — "Approve anyway" past mismatches, and prepayments
        // against the PO alone; never for the invoice's creator / sender / matcher unless the sole admin (policy).
        // Finance (approve) approves clean invoices only.
        'supplier-invoices' => ['view', 'manage', 'approve', 'override'],
        'client-invoices' => ['view', 'manage'],
        'payments' => ['view', 'manage'],
        'refunds' => ['view', 'manage'],
        'service-tickets' => ['view', 'manage', 'assign'],
        'equipment' => ['view', 'manage'],
        // S15 (user 2026-11-26/27): tenders for admin + sales managers only; tasks for every staff role (scope in the
        // policies: own tenders, own tasks = assignee or author; admin all).
        'tenders' => ['view', 'manage'],
        'tasks' => ['view', 'manage'],
        'integrations' => ['view'],
        'users' => ['manage'],
        'settings' => ['manage'],
        // Telegram Mini App registrations (user, 2026-10-21): admin and sales-manager review them.
        'registrations' => ['view', 'approve'],
        // Read-only Telegram conversations and their on-demand files (main account + assistant bot).
        'telegram-conversations' => ['view'],
        // CRM Website group (S6, user 2026-11-04): banners, posts, pages, shop theme. Admin only.
        'website' => ['view', 'manage'],
        // S12b G23 (user, 2026-11-18): investors, investment agreements, contributions, PO tags, settlements and
        // payouts. view + manage: admin and finance; approve (activate, amend, end early, cancel, approve
        // settlements / write-offs / payouts): admin only, never their own unless the sole admin (policy).
        'investments' => ['view', 'manage', 'approve'],
        // S13b (user 2026-11-22, review §3): e-documents read from Didox / Hippo / Soliq. view = the e-documents list
        // and the totals / amount note; manage = link / unlink by hand and "Check now". Admin and finance.
        'e-documents' => ['view', 'manage'],
        // S15a (user 2026-12-02): employee KPI. view = every staff role (own figures; admin + finance see everyone,
        // crm.document_visibility.kpi); manage = plans (admin); close = month close + export (finance, admin).
        'kpi' => ['view', 'manage', 'close'],
    ];

    /**
     * Permissions renamed in place (old => new), so roles and users already
     * holding the old name keep the grant. `invoices.*` became
     * `client-invoices.*` once supplier invoices became their own document.
     *
     * @var array<string, string>
     */
    private const RENAMED_PERMISSIONS = [
        'invoices.view' => 'client-invoices.view',
        'invoices.manage' => 'client-invoices.manage',
    ];

    /**
     * Permissions granted to each non-admin role, as "resource.action" strings.
     * admin always gets every permission and isn't listed here; brands.manage,
     * price-types.view, purchase-orders.approve, goods-receipts.approve and supplier-invoices.override are held by
     * admin only.
     *
     * sales-manager works their own leads/clients/documents end to end;
     * "only their own records" is a query scope added with each model, not
     * a permission.
     *
     * @var array<string, list<string>>
     */
    private const ROLE_PERMISSIONS = [
        'sales-manager' => [
            'crm.access',
            'leads.view', 'leads.manage',
            'categories.view',
            'products.view',
            'stock.view', 'stock.reserve',
            'customers.view', 'customers.manage',
            'price-agreements.view', 'price-agreements.manage',
            'offers.view', 'offers.manage',
            'orders.view', 'orders.manage', 'orders.assign', 'orders.cancel',
            'purchase-orders.view',
            'client-invoices.view',
            'service-tickets.view',
            'equipment.view',
            'tenders.view', 'tenders.manage',
            'tasks.view', 'tasks.manage',
            'registrations.view', 'registrations.approve',
            'telegram-conversations.view',
            'kpi.view',
        ],
        'operator' => [
            'crm.access',
            'categories.view',
            'products.view', 'products.manage',
            'stock.view', 'stock.reserve',
            'customers.view', 'customers.manage',
            // S4 (user, 2026-10-31): operators see website registrations in the queue but hand approval over.
            'registrations.view',
            'offers.view', 'offers.manage',
            'orders.view', 'orders.manage', 'orders.assign', 'orders.cancel',
            'deliveries.view', 'deliveries.manage',
            'purchase-orders.view',
            'goods-receipts.view',
            'client-invoices.view',
            'service-tickets.view', 'service-tickets.manage',
            'equipment.view',
            'tasks.view', 'tasks.manage',
            'kpi.view',
        ],
        'finance' => [
            'crm.access',
            'stock.view',
            'customers.view',
            'suppliers.view',
            'price-agreements.view',
            'orders.view',
            'purchase-orders.view',
            'goods-receipts.view',
            'supplier-invoices.view', 'supplier-invoices.approve',
            'client-invoices.view', 'client-invoices.manage',
            'payments.view', 'payments.manage',
            'refunds.view', 'refunds.manage',
            'service-tickets.view',
            'investments.view', 'investments.manage',
            'e-documents.view', 'e-documents.manage',
            'tasks.view', 'tasks.manage',
            'kpi.view', 'kpi.close',
        ],
        'delivery' => [
            'crm.access',
            'deliveries.view', 'deliveries.update-status',
            'tasks.view', 'tasks.manage',
            'kpi.view',
        ],
        'technical-service' => [
            'crm.access',
            'categories.view',
            'products.view',
            'stock.view', 'stock.reserve',
            'customers.view',
            'suppliers.view',
            'purchase-orders.view',
            'client-invoices.view',
            'service-tickets.view', 'service-tickets.manage', 'service-tickets.assign',
            'equipment.view', 'equipment.manage',
            'tasks.view', 'tasks.manage',
            'kpi.view',
        ],
        'purchase-manager' => [
            'crm.access',
            'categories.view',
            'products.view',
            'stock.view',
            'suppliers.view', 'suppliers.manage',
            'purchase-orders.view', 'purchase-orders.manage',
            'goods-receipts.view', 'goods-receipts.manage',
            'supplier-invoices.view', 'supplier-invoices.manage',
            // S14 review default 8: read-only on the equipment register (receipts create units via goods-receipts.manage).
            'equipment.view',
            'tasks.view', 'tasks.manage',
            'kpi.view',
        ],
        'customer' => [],
        'supplier' => [],
    ];

    public function run(): void
    {
        $guard = 'web';

        foreach (self::RENAMED_PERMISSIONS as $from => $to) {
            $this->renamePermission($from, $to, $guard);
        }

        $permissions = collect(self::PERMISSIONS)
            ->flatMap(fn (array $actions, string $resource) => collect($actions)
                ->map(fn (string $action) => "{$resource}.{$action}"))
            ->values();

        $permissions->each(fn (string $name) => Permission::findOrCreate($name, $guard));

        $this->renameRole('manager', 'sales-manager', $guard);

        $admin = Role::findOrCreate('admin', $guard);
        $admin->syncPermissions(Permission::where('guard_name', $guard)->get());

        foreach (self::ROLE_PERMISSIONS as $roleName => $rolePermissions) {
            $role = Role::findOrCreate($roleName, $guard);
            $role->syncPermissions($rolePermissions);
        }
    }

    /**
     * Rename a permission in place so roles and users already holding it keep
     * it. If both names already exist (a half-applied earlier run), the old
     * one is dropped; the role grants are re-synced in run() regardless.
     */
    private function renamePermission(string $from, string $to, string $guard): void
    {
        $existing = Permission::where(['name' => $from, 'guard_name' => $guard])->first();

        if ($existing === null) {
            return;
        }

        if (Permission::where(['name' => $to, 'guard_name' => $guard])->exists()) {
            $existing->delete();
        } else {
            $existing->update(['name' => $to]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Rename a role in place so users already holding it keep it.
     */
    private function renameRole(string $from, string $to, string $guard): void
    {
        $existing = Role::where(['name' => $from, 'guard_name' => $guard])->first();

        if ($existing !== null && ! Role::where(['name' => $to, 'guard_name' => $guard])->exists()) {
            $existing->update(['name' => $to]);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }
}
