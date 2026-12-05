<?php

namespace Tests\Feature\Crm;

use App\Livewire\Crm\Settings\Stock;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Pricing\StockAvailability;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Settings → Warehouse (user 2026-12-05): the default warehouse had no screen; production seeds none, so an admin sets
 * it once 1C has sent the warehouses. settings.manage (admin) only; saved through the Setting model.
 */
class DefaultWarehouseSettingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create()->assignRole('admin');
    }

    public function test_only_admins_open_the_page_and_it_says_where_warehouses_come_from(): void
    {
        foreach (['operator', 'finance', 'purchase-manager', 'sales-manager'] as $role) {
            $this->actingAs(User::factory()->create()->assignRole($role))->get(route('crm.settings.stock'))->assertForbidden();
        }

        $this->actingAs($this->admin)->get(route('crm.settings.stock'))->assertOk()
            ->assertSee(['data-stock-warehouse-card', 'data-stock-no-warehouses', __('crm.settings.stock.no_warehouses')], false);
        $this->actingAs($this->admin)->get(route('crm.settings'))->assertOk()->assertSee(route('crm.settings.stock'));
    }

    public function test_the_default_warehouse_is_saved_cleared_and_only_active_ones_are_offered(): void
    {
        $main = Warehouse::factory()->create(['code' => 'TSH-01', 'name' => 'Asosiy', 'is_active' => true]);
        $second = Warehouse::factory()->create(['code' => 'SAM-01', 'name' => 'Samarqand', 'is_active' => true]);
        $closed = Warehouse::factory()->create(['code' => 'OLD-01', 'name' => 'Eski', 'is_active' => false]);
        $stock = app(StockAvailability::class);
        $this->assertNull($stock->defaultWarehouseId(), 'Two active warehouses and no setting: none.');

        $page = Livewire::actingAs($this->admin)->test(Stock::class)
            ->assertSet('warehouseId', '')->assertSee('TSH-01 · Asosiy')->assertDontSee('OLD-01');

        $page->set('warehouseId', (string) $second->id)->call('save')->assertHasNoErrors()->assertSet('saved', __('crm.settings.saved'));
        $this->assertSame($second->id, $stock->defaultWarehouseId(), 'The lookup cache is cleared on save.');
        $this->assertSame($this->admin->id, Setting::query()->where('key', Stock::SETTING)->sole()->updated_by);

        $page->set('warehouseId', (string) $closed->id)->call('save')->assertHasErrors('warehouseId');
        $page->set('warehouseId', '999999')->call('save')->assertHasErrors('warehouseId');
        $page->set('warehouseId', $main->id.'abc')->call('save')->assertHasErrors('warehouseId');
        $page->set('warehouseId', ' '.$main->id)->call('save')->assertHasErrors('warehouseId');
        $this->assertSame($second->id, $stock->defaultWarehouseId());

        $page->set('warehouseId', '')->call('save')->assertHasNoErrors();
        $this->assertFalse(Setting::query()->where('key', Stock::SETTING)->exists());
        $this->assertNull($stock->defaultWarehouseId());

        $second->update(['is_active' => false]);
        $this->assertSame($main->id, $stock->defaultWarehouseId(), 'Empty falls back to the only active warehouse.');
    }

    public function test_a_saved_warehouse_that_became_inactive_is_flagged(): void
    {
        $warehouse = Warehouse::factory()->create(['is_active' => true]);
        Setting::query()->create(['key' => Stock::SETTING, 'value' => $warehouse->id]);
        $warehouse->update(['is_active' => false]);

        Livewire::actingAs($this->admin)->test(Stock::class)->assertSee('data-stock-stale', false);
    }
}
