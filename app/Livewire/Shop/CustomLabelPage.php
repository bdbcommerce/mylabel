<?php

namespace App\Livewire\Shop;

use App\Enums\LabelMaterial;
use App\Enums\LeadKind;
use App\Livewire\Shop\Concerns\SendsWebsiteLead;
use App\Services\Shop\ConsumablesFinder;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Custom-label printing page (/custom, per language; S5, user 2026-11-04; mockup section 9b): the label widget
 * (x-shop.label-widget variant "form": roll width, label height, labels across, core, material, live preview) plus
 * quantity, company, comment and the contact fields → a Lead "custom label" (WebsiteLeadIntake checks the size as the
 * widget does). The widget's "Order a custom print" opens this page with the size it holds
 * (?roll=&h=&cols=&core=&mat=); unknown or out-of-range values are just shown and checked on sending.
 */
#[Layout('layouts::shop')]
class CustomLabelPage extends Component
{
    use SendsWebsiteLead;

    public string $roll_width = '61';

    public string $label_height = '40';

    public string $columns = '1';

    public string $core = '';

    public string $material = '';

    public string $quantity = '';

    public string $company = '';

    public string $comment = '';

    public function mount(): void
    {
        $query = request()->query();
        $text = fn (string $key, int $max = 10): ?string => is_string($query[$key] ?? null) && $query[$key] !== '' ? mb_substr(trim($query[$key]), 0, $max) : null;

        $this->roll_width = $text('roll') ?? $this->roll_width;
        $this->label_height = $text('h') ?? $this->label_height;
        $this->columns = $text('cols', 2) ?? $this->columns;
        $this->core = $text('core') ?? '';
        $this->material = LabelMaterial::tryFrom((string) $text('mat', 40))?->value ?? LabelMaterial::Thermal->value;
    }

    public function submit(): void
    {
        $this->sendLead(LeadKind::CustomLabel);
    }

    protected function leadFields(): array
    {
        return [
            'roll_width' => $this->roll_width,
            'label_height' => $this->label_height,
            'columns' => $this->columns,
            'core' => $this->core,
            'material' => $this->material,
            'quantity' => $this->quantity,
            'company' => $this->company,
            'comment' => $this->comment,
        ];
    }

    protected function formId(): string
    {
        return 'cl';
    }

    protected function resettableFields(): array
    {
        return ['quantity', 'comment'];
    }

    public function render(ConsumablesFinder $finder): View
    {
        return view('livewire.shop.custom-label-page', [
            'cores' => $finder->coreOptions(),
        ])->title(__('forms.custom.title'))
            ->layoutData(['seo' => [
                'description' => __('forms.custom.meta'),
                'canonical' => route('shop.custom'),
                'robots' => request()->query() === [] ? 'index, follow' : 'noindex, follow',
            ]]);
    }
}
