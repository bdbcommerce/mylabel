<?php

namespace App\Livewire\Crm\Offers;

use App\Enums\OfferStatus;
use App\Livewire\Crm\Offers\Concerns\OfferPanelActions;
use App\Models\Offer;
use App\Services\Documents\OfferWorkflow;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * One offer: lines on the left; the panel holds the details, customer link, totals, history and the commands
 * the user may take now (OfferPanelActions, shared with the list's quick view). Every confirmation is
 * x-crm.confirm-modal.
 */
#[Layout('layouts::crm')]
class Show extends Component
{
    use OfferPanelActions;

    public Offer $offer;

    public function mount(Offer $offer): void
    {
        $this->authorize('view', $offer);

        $this->offer = $offer;
        // Set by the draft editor's Send before it opens this page.
        $this->notice = session('status');
    }

    protected function panelOffer(): ?Offer
    {
        return $this->offer;
    }

    public function render(): View
    {
        $this->offer->loadMissing(['company', 'contact', 'manager', 'creator', 'priceAgreement', 'priceType', 'template', 'items.product']);
        $this->offer->load(['statusHistory' => fn ($query) => $query->with('user:id,name')->oldest('created_at')->oldest('id'), 'order']);

        return view('livewire.crm.offers.show', [
            'statuses' => OfferStatus::class,
            'archiveDays' => OfferWorkflow::draftArchiveDays(),
            'deleteDays' => OfferWorkflow::draftDeleteDays(),
        ])->title($this->offer->number);
    }
}
