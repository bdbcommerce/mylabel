<?php

namespace App\Livewire\Crm\Settings;

use App\Models\Setting;
use App\Models\Warehouse;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Settings → Warehouse (settings.manage = admin, user 2026-12-05): the default warehouse (setting
 * stock.default_warehouse_id) that order accept reserves in and the shop / CRM read stock from. A select of the active
 * warehouses (they come from the 1C sync, there is no warehouse screen); empty removes the setting, so
 * StockAvailability falls back to the only active warehouse. Saved through the Setting model (the lookup cache).
 */
#[Layout('layouts::crm')]
class Stock extends Component
{
    public const SETTING = 'stock.default_warehouse_id';

    public string $warehouseId = '';

    public ?string $saved = null;

    public function mount(): void
    {
        $this->authorize('settings.manage');
        $this->warehouseId = (string) (Setting::lookup(self::SETTING) ?? '');
    }

    public function save(): void
    {
        $this->authorize('settings.manage');
        $this->resetErrorBag();
        $this->saved = null;

        if ($this->warehouseId !== '' && (! ctype_digit($this->warehouseId) || ! $this->warehouses()->contains('id', (int) $this->warehouseId))) {
            $this->addError('warehouseId', __('crm.settings.stock.invalid'));

            return;
        }

        $setting = Setting::query()->where('key', self::SETTING)->first();

        if ($this->warehouseId === '') {
            $setting?->delete();
        } elseif ((int) ($setting?->value ?? 0) !== (int) $this->warehouseId) {
            Setting::query()->updateOrCreate(['key' => self::SETTING], ['value' => (int) $this->warehouseId, 'updated_by' => auth()->id()]);
        }

        $this->saved = __('crm.settings.saved');
    }

    /**
     * @return Collection<int, Warehouse>
     */
    private function warehouses(): Collection
    {
        return Warehouse::query()->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']);
    }

    public function render(): View
    {
        $warehouses = $this->warehouses();
        $stored = Setting::lookup(self::SETTING);

        return view('livewire.crm.settings.stock', [
            'warehouses' => $warehouses,
            'isStale' => $stored !== null && ! $warehouses->contains('id', (int) $stored),
        ])->title(__('crm.settings.stock.page_title'));
    }
}
