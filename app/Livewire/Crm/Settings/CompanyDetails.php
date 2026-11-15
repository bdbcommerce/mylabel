<?php

namespace App\Livewire\Crm\Settings;

use App\Models\User;
use App\Services\Settings\CompanyDetails as CompanyDetailsSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Settings → Company details (settings.manage): our one legal entity, shown on every offer document and customer
 * link, sent ones included (always current, user 2026-10-18).
 */
#[Layout('layouts::crm')]
class CompanyDetails extends Component
{
    use WithFileUploads;

    /**
     * @var array<string, ?string>
     */
    public array $details = [];

    public ?TemporaryUploadedFile $logo = null;

    public bool $removeLogo = false;

    public ?string $saved = null;

    public function mount(): void
    {
        $this->authorize('settings.manage');
        $this->fillFromSettings();
    }

    public function save(): void
    {
        $this->authorize('settings.manage');

        foreach (['tax_id', 'bank_account', 'bank_mfo', 'phone'] as $digitsField) {
            if (filled($this->details[$digitsField] ?? null)) {
                $this->details[$digitsField] = User::normalizePhone((string) $this->details[$digitsField]);
            }
        }

        $this->validate([
            'details.legal_name' => ['required', 'string', 'max:255'],
            'details.address' => ['nullable', 'string', 'max:500'],
            'details.tax_id' => ['nullable', 'digits:9'],
            'details.vat_code' => ['nullable', 'string', 'max:20'],
            'details.oked' => ['nullable', 'string', 'max:10'],
            'details.director_name' => ['nullable', 'string', 'max:255'],
            'details.bank_name' => ['nullable', 'string', 'max:255'],
            'details.bank_account' => ['nullable', 'digits:20'],
            'details.bank_mfo' => ['nullable', 'digits:5'],
            'details.phone' => ['nullable', 'digits_between:9,15'],
            'details.email' => ['nullable', 'email', 'max:255'],
            'details.website' => ['nullable', 'string', 'max:255'],
            'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg', 'max:2048'],
        ], [], $this->attributeNames());

        $values = $this->details;
        $current = CompanyDetailsSettings::current()->get('logo_path');

        if ($this->logo !== null) {
            $values['logo_path'] = $this->logo->store('company', 'public');
        } elseif ($this->removeLogo) {
            $values['logo_path'] = null;
        } else {
            $values['logo_path'] = $current;
        }

        if ($current !== null && $values['logo_path'] !== $current) {
            Storage::disk('public')->delete($current);
        }

        CompanyDetailsSettings::save($values, auth()->user());

        $this->reset('logo', 'removeLogo');
        $this->fillFromSettings();
        $this->saved = __('crm.settings.saved');
        $this->dispatch('settings-clean');
    }

    public function discard(): void
    {
        $this->reset('logo', 'removeLogo', 'saved');
        $this->resetValidation();
        $this->fillFromSettings();
        $this->dispatch('settings-clean');
    }

    /**
     * @return array<string, string>
     */
    private function attributeNames(): array
    {
        return collect(CompanyDetailsSettings::FIELDS)->keys()
            ->mapWithKeys(fn (string $field): array => ["details.{$field}" => __("crm.settings.company.fields.{$field}")])
            ->put('logo', __('crm.settings.company.fields.logo'))
            ->all();
    }

    private function fillFromSettings(): void
    {
        $current = CompanyDetailsSettings::current();
        $this->details = collect(CompanyDetailsSettings::FIELDS)->except('logo_path')
            ->map(fn (int $max, string $field): string => (string) $current->get($field))
            ->all();
    }

    public function render(): View
    {
        $logoPath = CompanyDetailsSettings::current()->get('logo_path');

        return view('livewire.crm.settings.company-details', [
            'logoUrl' => $logoPath !== null && Storage::disk('public')->exists($logoPath) ? Storage::disk('public')->url($logoPath) : null,
        ])->title(__('crm.settings.nav.company'));
    }
}
