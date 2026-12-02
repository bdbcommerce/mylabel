<?php

namespace Tests\Feature\Crm;

use App\Livewire\Crm\Auth\Login;
use App\Livewire\Crm\Users\Index as UsersIndex;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CrmAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
    }

    private function staff(?string $role): User
    {
        $user = User::factory()->create(['name' => 'Elena Kuznetsova']);

        if ($role !== null) {
            $user->assignRole($role);
        }

        return $user;
    }

    public function test_guest_is_redirected_to_the_crm_login_page(): void
    {
        $this->get(route('crm.dashboard'))->assertRedirect(route('crm.login'));
        $this->get(route('crm.orders'))->assertRedirect(route('crm.login'));
    }

    public function test_login_page_renders_for_guests(): void
    {
        $this->get(route('crm.login'))
            ->assertOk()
            ->assertSeeLivewire(Login::class);
    }

    public function test_staff_can_log_in_with_valid_credentials(): void
    {
        $user = $this->staff('operator');

        Livewire::test(Login::class)
            ->set('email', $user->email)
            ->set('password', 'password')
            ->call('authenticate')
            ->assertHasNoErrors()
            ->assertRedirect(route('crm.dashboard'));

        $this->assertAuthenticatedAs($user);
    }

    public function test_login_fails_with_wrong_password(): void
    {
        $user = $this->staff('operator');

        Livewire::test(Login::class)
            ->set('email', $user->email)
            ->set('password', 'wrong-password')
            ->call('authenticate')
            ->assertHasErrors('email');

        $this->assertGuest();
    }

    public function test_login_is_throttled_after_five_failed_attempts(): void
    {
        $user = $this->staff('operator');

        foreach (range(1, 5) as $attempt) {
            Livewire::test(Login::class)
                ->set('email', $user->email)
                ->set('password', 'wrong-password')
                ->call('authenticate');
        }

        Livewire::test(Login::class)
            ->set('email', $user->email)
            ->set('password', 'password')
            ->call('authenticate')
            ->assertHasErrors('email');

        $this->assertGuest();
    }

    public function test_authenticated_user_is_redirected_away_from_login(): void
    {
        $this->actingAs($this->staff('admin'))
            ->get(route('crm.login'))
            ->assertRedirect(route('crm.dashboard'));
    }

    public function test_logout_ends_the_session(): void
    {
        $this->actingAs($this->staff('admin'))
            ->post(route('crm.logout'))
            ->assertRedirect(route('crm.login'));

        $this->assertGuest();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function routedSections(): array
    {
        return collect(['dashboard', 'leads', 'categories', 'products', 'brands', 'price-types', 'customers',
            'price-agreements', 'offers', 'orders', 'deliveries', 'invoices', 'payments', 'refunds', 'tenders', 'tasks', 'telegram', 'users', 'settings'])
            ->mapWithKeys(fn (string $section) => [$section => [$section]])
            ->all();
    }

    #[DataProvider('routedSections')]
    public function test_admin_can_open_every_routed_section(string $section): void
    {
        $this->actingAs($this->staff('admin'))
            ->get(route("crm.{$section}"))
            ->assertOk()
            ->assertSee(__("crm.nav.{$section}"));
    }

    public function test_soon_sections_have_no_route(): void
    {
        // S11 routed Client invoicing (Part A), Payments and Refunds (Part B); any section still marked "soon" has no route.
        $this->addToAssertionCount(1);

        foreach (collect(config('crm.sections'))->filter(fn ($definition) => $definition['soon'] ?? false)->keys() as $section) {
            $this->assertFalse(app('router')->has("crm.{$section}"), "crm.{$section} should not be routed yet");
        }
    }

    public function test_operator_reaches_sales_sections_but_not_admin_or_finance_ones(): void
    {
        $operator = $this->staff('operator');

        // S15 (user 2026-11-27 T1/T4): tasks for every staff role; operators get no leads and no tenders.
        foreach (['orders', 'offers', 'deliveries', 'customers', 'products', 'categories', 'tasks'] as $section) {
            $this->actingAs($operator)->get(route("crm.{$section}"))->assertOk();
        }

        foreach (['users', 'settings', 'leads', 'price-agreements', 'telegram'] as $section) {
            $this->actingAs($operator)->get(route("crm.{$section}"))->assertForbidden();
        }

        // S15 spec §1: no tenders for operators — the list answers 404 (its existence doesn't leak), no sidebar item.
        $this->actingAs($operator)->get(route('crm.tenders'))->assertNotFound();
    }

    public function test_delivery_role_only_reaches_deliveries(): void
    {
        $courier = $this->staff('delivery');

        $this->actingAs($courier)->get(route('crm.deliveries'))->assertOk();
        $this->actingAs($courier)->get(route('crm.orders'))->assertForbidden();
        $this->actingAs($courier)->get(route('crm.products'))->assertForbidden();
        $this->actingAs($courier)->get(route('crm.purchase-orders'))->assertForbidden();
        $this->actingAs($courier)->get(route('crm.goods-receipts'))->assertForbidden();
    }

    public function test_kpi_view_for_every_staff_role_keeps_the_courier_layout(): void
    {
        // S15a: every staff role reads its own KPI (no screen yet); a courier keeps the flat courier navigation.
        foreach (config('crm.staff_roles') as $role) {
            $this->assertTrue($this->staff($role)->can('kpi.view'), $role);
        }

        $this->actingAs($this->staff('delivery'))->get(route('crm.deliveries'))->assertOk()->assertSee('data-courier-nav', false);
        $this->assertFalse($this->staff('sales-manager')->can('kpi.close'));
        $this->assertTrue($this->staff('finance')->can('kpi.close'));
        $this->assertFalse($this->staff('finance')->can('kpi.manage'));
    }

    public function test_user_without_a_role_is_kept_out_of_the_crm(): void
    {
        $user = $this->staff(null);

        $this->actingAs($user)->get(route('crm.dashboard'))->assertForbidden();
        $this->actingAs($user)->get(route('crm.orders'))->assertForbidden();
    }

    public function test_customers_and_suppliers_cannot_enter_the_crm(): void
    {
        foreach (['customer', 'supplier'] as $participantRole) {
            $this->actingAs($this->staff($participantRole))->get(route('crm.dashboard'))->assertForbidden();
        }
    }

    public function test_customer_with_valid_password_is_refused_at_crm_login(): void
    {
        $customer = $this->staff('customer');

        Livewire::test(Login::class)
            ->set('email', $customer->email)
            ->set('password', 'password')
            ->call('authenticate')
            ->assertHasErrors('email');

        $this->assertGuest();
    }

    public function test_technical_service_reaches_the_catalog_and_clients_but_not_sales_documents(): void
    {
        $technician = $this->staff('technical-service');

        foreach (['dashboard', 'products', 'categories', 'customers'] as $section) {
            $this->actingAs($technician)->get(route("crm.{$section}"))->assertOk();
        }

        foreach (['orders', 'offers', 'deliveries', 'price-agreements', 'brands', 'price-types', 'users', 'settings'] as $section) {
            $this->actingAs($technician)->get(route("crm.{$section}"))->assertForbidden();
        }
    }

    public function test_purchase_manager_reaches_the_catalog_but_not_client_or_sales_sections(): void
    {
        $buyer = $this->staff('purchase-manager');

        foreach (['dashboard', 'products', 'categories', 'suppliers', 'purchase-orders', 'goods-receipts'] as $section) {
            $this->actingAs($buyer)->get(route("crm.{$section}"))->assertOk();
        }

        foreach (['customers', 'orders', 'offers', 'deliveries', 'brands', 'price-types', 'users', 'settings'] as $section) {
            $this->actingAs($buyer)->get(route("crm.{$section}"))->assertForbidden();
        }
    }

    public function test_brands_and_price_types_are_gated_by_their_own_permissions(): void
    {
        $this->assertSame('brands.manage', config('crm.sections.brands.ability'));
        $this->assertSame('price-types.view', config('crm.sections.price-types.ability'));

        $operator = $this->staff('operator');
        $operator->givePermissionTo('price-types.view');

        $this->actingAs($operator)->get(route('crm.price-types'))->assertOk();
        $this->actingAs($operator)->get(route('crm.brands'))->assertForbidden();
    }

    public function test_client_invoicing_section_is_gated_by_client_invoices_view(): void
    {
        $this->assertSame('client-invoices.view', config('crm.sections.invoices.ability'));

        $this->actingAs($this->staff('finance'))
            ->get(route('crm.dashboard'))
            ->assertSee(__('crm.nav.invoices'));

        $this->actingAs($this->staff('delivery'))
            ->get(route('crm.deliveries'))
            ->assertDontSee(__('crm.nav.invoices'));
    }

    public function test_sales_manager_works_leads_clients_documents_and_views_the_catalog(): void
    {
        $salesManager = $this->staff('sales-manager');

        foreach (['leads', 'customers', 'price-agreements', 'offers', 'orders', 'tenders', 'tasks', 'products', 'categories', 'registrations', 'telegram'] as $section) {
            $this->actingAs($salesManager)->get(route("crm.{$section}"))->assertOk();
        }

        foreach (['deliveries', 'brands', 'price-types', 'users', 'settings'] as $section) {
            $this->actingAs($salesManager)->get(route("crm.{$section}"))->assertForbidden();
        }

        $this->assertTrue($salesManager->can('products.view'));
        $this->assertFalse($salesManager->can('products.manage'));
    }

    public function test_sidebar_hides_sections_the_role_cannot_access(): void
    {
        $this->actingAs($this->staff('finance'))
            ->get(route('crm.dashboard'))
            ->assertOk()
            ->assertSee(route('crm.orders'))
            ->assertSee(route('crm.price-agreements'))
            ->assertDontSee(route('crm.products'))
            ->assertDontSee(route('crm.users'))
            ->assertSee(__('crm.nav.payments'));
    }

    public function test_language_toggle_switches_the_interface_to_russian(): void
    {
        $admin = $this->staff('admin');

        $this->actingAs($admin)
            ->from(route('crm.dashboard'))
            ->get(route('locale', 'ru'))
            ->assertRedirect(route('crm.dashboard'))
            ->assertSessionHas('locale', 'ru');

        $this->actingAs($admin)
            ->get(route('crm.dashboard'))
            ->assertSee('Дашборд')
            ->assertSee('Заказы');
    }

    public function test_unsupported_locale_is_rejected(): void
    {
        $this->get('/locale/de')->assertNotFound();
    }

    public function test_users_page_lists_staff_and_filters_by_search_and_role(): void
    {
        $admin = $this->staff('admin');
        $courier = User::factory()->create(['name' => 'Marat Delivery', 'email' => 'marat@example.com']);
        $courier->assignRole('delivery');

        $this->actingAs($admin);

        Livewire::test(UsersIndex::class)
            ->assertSee('Marat Delivery')
            ->assertSee('Elena Kuznetsova')
            ->set('search', 'marat@')
            ->assertSee('Marat Delivery')
            ->assertDontSee('Elena Kuznetsova')
            ->set('search', '')
            ->call('filterByRole', 'admin')
            ->assertSee('Elena Kuznetsova')
            ->assertDontSee('Marat Delivery');
    }
}
