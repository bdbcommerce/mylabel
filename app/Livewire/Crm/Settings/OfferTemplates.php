<?php

namespace App\Livewire\Crm\Settings;

use App\Enums\OfferStatus;
use App\Models\OfferTemplate;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Settings → Offer templates (settings.manage): one row per template with its language completeness, accent and
 * usage. A template used by any offer can't be deleted, only hidden from the picker (user, 2026-10-18).
 */
#[Layout('layouts::crm')]
class OfferTemplates extends Component
{
    public ?string $notice = null;

    public function mount(): void
    {
        $this->authorize('settings.manage');
    }

    /**
     * @return Collection<int, OfferTemplate>
     */
    #[Computed]
    public function templates(): Collection
    {
        return OfferTemplate::query()
            ->withCount([
                'offers' => fn ($query) => $query->withTrashed(),
                'offers as sent_offers_count' => fn ($query) => $query->withTrashed()->where('status', '!=', OfferStatus::Draft),
            ])
            ->orderByDesc('is_default')->orderByDesc('is_active')->orderBy('sort_order')->orderBy('name')
            ->get();
    }

    public function duplicate(int $templateId): void
    {
        $this->authorize('settings.manage');
        $template = OfferTemplate::findOrFail($templateId);

        $copy = $template->replicate(['is_default']);
        $copy->forceFill([
            'name' => mb_substr($template->name.' '.__('crm.settings.templates.copy_suffix'), 0, 120),
            'is_default' => false,
            'created_by' => auth()->id(),
            'updated_by' => auth()->id(),
        ])->save();

        $this->notice = __('crm.settings.templates.flash.duplicated');
        unset($this->templates);
    }

    public function makeDefault(int $templateId): void
    {
        $this->authorize('settings.manage');
        OfferTemplate::findOrFail($templateId)->makeDefault();

        $this->notice = __('crm.settings.templates.flash.default');
        unset($this->templates);
    }

    public function setActive(int $templateId, bool $active): void
    {
        $this->authorize('settings.manage');
        $template = OfferTemplate::findOrFail($templateId);
        $template->forceFill(['is_active' => $active, 'is_default' => $active && $template->is_default, 'updated_by' => auth()->id()])->save();

        $this->notice = __($active ? 'crm.settings.templates.flash.shown' : 'crm.settings.templates.flash.hidden');
        unset($this->templates);
    }

    /**
     * Delete an unused template; one in use (by any offer, deleted ones too) is refused.
     */
    public function delete(int $templateId): ?string
    {
        $this->authorize('settings.manage');
        $template = OfferTemplate::findOrFail($templateId);

        if ($template->offers()->withTrashed()->exists()) {
            return __('crm.settings.templates.flash.in_use');
        }

        $template->delete();
        $this->notice = __('crm.settings.templates.flash.deleted');
        unset($this->templates);

        return null;
    }

    public function render(): View
    {
        return view('livewire.crm.settings.offer-templates')->title(__('crm.settings.nav.offer_templates'));
    }
}
