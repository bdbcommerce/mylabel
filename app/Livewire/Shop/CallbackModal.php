<?php

namespace App\Livewire\Shop;

use App\Enums\LeadKind;
use App\Livewire\Shop\Concerns\SendsWebsiteLead;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * "Request a call" modal (S5, user 2026-11-04; mockup #modal-call): name, phone, an optional comment and consent →
 * a Lead "call-back" (WebsiteLeadIntake). In every shop page's layers, opened by any [data-shop-open="callback"]
 * (menu drawer, footer, "Become a dealer" without a configured bot, …). The header Call icon stays a tel: link.
 */
class CallbackModal extends Component
{
    use SendsWebsiteLead;

    public string $comment = '';

    public function submit(): void
    {
        $this->sendLead(LeadKind::Callback);
    }

    protected function leadFields(): array
    {
        return ['comment' => $this->comment];
    }

    protected function formId(): string
    {
        return 'cb';
    }

    protected function resettableFields(): array
    {
        return ['comment'];
    }

    public function render(): View
    {
        return view('livewire.shop.callback-modal');
    }
}
