<?php

namespace Tests\Feature\Crm;

use App\Livewire\Crm\Settings\Stock;
use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\StockReservation;
use App\Models\Warehouse;
use App\Services\Documents\OrderWorkflow;
use App\Services\Pricing\StockAvailability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Orders\OrderFixtures;
use Tests\TestCase;

/**
 * QA probes for Settings → Ombor (user 2026-12-05): admin only also through direct Livewire calls, the lookup cache
 * follows a save, and order accept reserves in the chosen warehouse.
 */
class DefaultWarehouseSettingQaTest extends TestCase
{
    use OrderFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
    }

    public function test_no_other_role_opens_or_saves_the_page_even_by_a_direct_call(): void
    {
        $second = Warehouse::factory()->create(['code' => 'SAM-01', 'is_active' => true]);

        foreach ([$this->salesManager, $this->operator, $this->finance, $this->courier] as $user) {
            $this->actingAs($user)->get(route('crm.settings.stock'))->assertForbidden();
            Livewire::actingAs($user)->test(Stock::class)->assertForbidden();
        }

        // Mounted by the admin, then the session changes hands: the action itself refuses.
        $component = Livewire::actingAs($this->admin)->test(Stock::class)->assertOk();
        $this->actingAs($this->operator);
        $component->set('warehouseId', (string) $second->id)->call('save')->assertForbidden();
        $this->assertSame($this->warehouse->id, (int) Setting::lookup(Stock::SETTING));
    }

    public function test_validation_cache_and_order_accept_follow_the_chosen_warehouse(): void
    {
        $second = Warehouse::factory()->create(['code' => 'SAM-01', 'is_active' => true]);
        $inactive = Warehouse::factory()->create(['code' => 'OLD-01', 'is_active' => false]);
        StockBalance::factory()->create(['product_id' => $this->printer->id, 'warehouse_id' => $second->id, 'on_hand' => 9]);

        // Warm the cache with the old value first.
        $this->assertSame($this->warehouse->id, app(StockAvailability::class)->defaultWarehouseId());

        foreach ([(string) $inactive->id, '999999', 'abc', '-1', $second->id.'abc', ' '.$second->id] as $bad) {
            Livewire::actingAs($this->admin)->test(Stock::class)->set('warehouseId', $bad)->call('save')->assertHasErrors('warehouseId');
            $this->assertSame($this->warehouse->id, (int) Setting::lookup(Stock::SETTING), $bad);
        }

        Livewire::actingAs($this->admin)->test(Stock::class)->set('warehouseId', (string) $second->id)->call('save')->assertHasNoErrors();
        $this->assertSame($second->id, app(StockAvailability::class)->defaultWarehouseId(), 'The cached lookup follows the save.');

        $this->assertSame(0, StockReservation::query()->count());
        app(OrderWorkflow::class)->accept($this->newOrder($this->annualClient, [[$this->printer, 2]]), $this->operator);
        $this->assertSame([$second->id], StockReservation::query()->pluck('warehouse_id')->unique()->values()->all());

        // Empty deletes the setting; with two active warehouses there is no default any more.
        Livewire::actingAs($this->admin)->test(Stock::class)->set('warehouseId', '')->call('save')->assertHasNoErrors();
        $this->assertNull(Setting::query()->where('key', Stock::SETTING)->first());
        $this->assertNull(app(StockAvailability::class)->defaultWarehouseId());
    }
}
