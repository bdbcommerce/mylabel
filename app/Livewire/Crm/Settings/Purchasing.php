<?php

namespace App\Livewire\Crm\Settings;

use App\Models\Setting;
use App\Services\Documents\PurchaseOrderWorkflow;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Settings → Purchasing (S12 Q8 A, settings.manage = admin): the purchase order approval threshold in whole sums incl.
 * VAT (G9, G10). Spaces are allowed and grouped while typing; decimals, letters and minus are refused; empty = every PO
 * needs approval, 0 = also every PO. A change applies to later submissions only (G13).
 */
#[Layout('layouts::crm')]
class Purchasing extends Component
{
    public string $threshold = '';

    public ?string $saved = null;

    public function mount(): void
    {
        $this->authorize('settings.manage');
        $this->threshold = self::format(PurchaseOrderWorkflow::threshold());
    }

    public function save(): void
    {
        $this->authorize('settings.manage');
        $this->resetErrorBag();
        $this->saved = null;
        $typed = preg_replace('/[\s\x{00A0}]+/u', '', $this->threshold) ?? '';

        if ($typed !== '' && (! ctype_digit($typed) || strlen($typed) > 15)) {
            $this->addError('threshold', __('purchase_orders.settings.invalid'));

            return;
        }

        $value = $typed === '' ? null : (int) $typed;

        if ($value !== PurchaseOrderWorkflow::threshold()) {
            Setting::query()->updateOrCreate(['key' => PurchaseOrderWorkflow::THRESHOLD_SETTING], ['value' => $value, 'updated_by' => auth()->id()]);
        }

        $this->threshold = self::format($value);
        $this->saved = __('crm.settings.saved');
    }

    private static function format(?int $value): string
    {
        return $value === null ? '' : number_format($value, 0, '', ' ');
    }

    public function render(): View
    {
        return view('livewire.crm.settings.purchasing')->title(__('purchase_orders.settings.page_title'));
    }
}
