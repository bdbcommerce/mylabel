<?php

namespace Tests\Feature\Crm;

use App\Livewire\Crm\Products\SaasPricing;
use App\Models\Company;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\User;
use App\Services\Documents\SalesLineBuilder;
use App\Services\Pricing\SaasCalculator;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * QA (S3, 2026-10-31): every SaasPricing action refuses a user who lost admin after the page loaded, guests and
 * participants never reach the form, and CRM sales lines for a calculable product keep the 1C / price-type price.
 */
class SaasPricingQaTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Product $vps;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create()->assignRole('admin');
        $this->vps = Product::factory()->saas()->create(['base_price' => 290_000]);
    }

    public function test_every_mutating_action_is_refused_after_admin_is_withdrawn(): void
    {
        $calls = [
            ['save'], ['turnOff'], ['addResource', 'range'], ['removeResource', 0], ['moveResource', 1, -1],
            ['addOption', 3], ['removeOption', 3, 0], ['addPeriod'], ['removePeriod', 1], ['addPreset'], ['removePreset', 0],
        ];

        foreach ($calls as $call) {
            $user = User::factory()->create()->assignRole('admin');
            $component = Livewire::actingAs($user)->test(SaasPricing::class, ['product' => $this->vps])->assertOk();
            $user->syncRoles(['operator']);
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $component->call(...$call)->assertForbidden();
        }

        $user = User::factory()->create()->assignRole('admin');
        $component = Livewire::actingAs($user)->test(SaasPricing::class, ['product' => $this->vps]);
        $user->syncRoles(['sales-manager']);
        $component->set('resources.0.type', 'toggle')->assertForbidden();

        $this->assertSame(190_000, $this->vps->fresh()->saas_from_price);
        $this->assertNotNull($this->vps->fresh()->saas_pricing);
    }

    public function test_guests_customers_and_role_less_users_never_reach_the_form(): void
    {
        $this->get(route('crm.products.saas-pricing', $this->vps))->assertRedirect();

        foreach (['customer', 'supplier', null] as $role) {
            $user = User::factory()->create();
            if ($role !== null) {
                $user->assignRole($role);
            }

            $status = $this->actingAs($user)->get(route('crm.products.saas-pricing', $this->vps))->status();
            $this->assertContains($status, [302, 403], (string) $role);
        }
    }

    public function test_offer_lines_for_a_calculable_product_use_the_1c_price_not_the_calculator(): void
    {
        $client = PriceType::factory()->create();
        $company = Company::factory()->create(['price_type_id' => $client->id]);

        $lines = app(SalesLineBuilder::class)->build($company, [['product_id' => $this->vps->id, 'qty' => 1]], collect());

        $this->assertSame(290_000.0, (float) $lines[0]['unit_price']);
        $this->assertNotSame(app(SaasCalculator::class)->fromPrice($this->vps), (int) $lines[0]['unit_price']);
    }
}
