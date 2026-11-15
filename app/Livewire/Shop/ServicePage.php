<?php

namespace App\Livewire\Shop;

use App\Enums\LeadKind;
use App\Livewire\Shop\Concerns\SendsWebsiteLead;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Service center page (/service, per language; S5, user 2026-11-04; mockup section 9): what the service does, how a
 * repair goes, and the repair request form — name, phone, device model, serial (optional), fault, consent; no photos
 * → a Lead "repair" (WebsiteLeadIntake). Service tickets come in S14.
 */
#[Layout('layouts::shop')]
class ServicePage extends Component
{
    use SendsWebsiteLead;

    public string $device_model = '';

    public string $serial = '';

    public string $fault = '';

    public function submit(): void
    {
        $this->sendLead(LeadKind::Repair);
    }

    protected function leadFields(): array
    {
        return ['device_model' => $this->device_model, 'serial' => $this->serial, 'fault' => $this->fault];
    }

    protected function formId(): string
    {
        return 'rp';
    }

    protected function resettableFields(): array
    {
        return ['device_model', 'serial', 'fault'];
    }

    public function render(): View
    {
        return view('livewire.shop.service-page')
            ->title(__('forms.service.title'))
            ->layoutData(['seo' => [
                'description' => __('forms.service.meta'),
                'canonical' => route('shop.service'),
                'robots' => 'index, follow',
            ]]);
    }
}
