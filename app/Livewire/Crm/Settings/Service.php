<?php

namespace App\Livewire\Crm\Settings;

use App\Enums\ProductKind;
use App\Enums\ProductStatus;
use App\Models\Product;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\ServiceTickets\ServiceSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Settings → Xizmat (S14 R8, spec screen 15; settings.manage = admin): the diagnosis service product (active
 * service-kind products only) and the diagnosis-fee and storage-terms texts per language, printed on the intake
 * receipt. One form, one Save; language tabs with a filled / empty mark and a preview of the receipt footer.
 */
#[Layout('layouts::crm')]
class Service extends Component
{
    public string $productId = '';

    /** @var array<string, string> */
    public array $feeText = [];

    /** @var array<string, string> */
    public array $storageText = [];

    public string $tab = 'uz';

    public ?string $saved = null;

    public function mount(): void
    {
        $this->authorize('settings.manage');
        $this->productId = (string) (ServiceSettings::diagnosisProduct()?->id ?? '');
        $this->feeText = array_map(fn (?string $text): string => (string) $text, ServiceSettings::texts(ServiceSettings::FEE_TEXT));
        $this->storageText = array_map(fn (?string $text): string => (string) $text, ServiceSettings::texts(ServiceSettings::STORAGE_TEXT));
        $this->tab = (string) config('crm.default_locale');
    }

    /**
     * @return Collection<int, Product>
     */
    #[Computed]
    public function products(): Collection
    {
        return Product::query()->where('kind', ProductKind::Service)->where('status', ProductStatus::Active)->orderBy('name')->get(['id', 'name', 'sku']);
    }

    public function save(): void
    {
        $this->authorize('settings.manage');
        $this->resetErrorBag();
        $this->saved = null;

        foreach (['feeText', 'storageText'] as $field) {
            foreach ($this->{$field} as $locale => $text) {
                if (mb_strlen($text) > 600) {
                    $this->addError("{$field}.{$locale}", __('service_ui.settings.too_long'));
                    $this->tab = $locale;

                    return;
                }
            }
        }

        try {
            ServiceSettings::save(auth()->user(), [
                'diagnosis_product_id' => $this->productId !== '' ? (int) $this->productId : null,
                'fee_text' => $this->feeText,
                'storage_text' => $this->storageText,
            ]);
        } catch (TransitionNotAllowed $exception) {
            $this->addError('productId', $exception->getMessage());

            return;
        }

        $this->saved = __('crm.settings.saved');
    }

    public function render(): View
    {
        return view('livewire.crm.settings.service', ['locales' => (array) config('crm.locales')])->title(__('crm.settings.nav.service'));
    }
}
