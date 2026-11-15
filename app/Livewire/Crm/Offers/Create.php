<?php

namespace App\Livewire\Crm\Offers;

use App\Livewire\Crm\Offers\Concerns\EditsOfferHeader;
use App\Models\Offer;
use App\Models\OfferTemplate;
use App\Models\Setting;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * New offer, step 1 "Offer header" (user decisions 2026-10-18…20): a plain form, no document panel. Every field is
 * defaulted, so usually only the client is picked. "Continue to lines" validates, creates the numbered draft (no
 * lines yet; abandoned drafts are cleaned by offers:prune-drafts) and returns its edit URL: the page replaces the
 * create URL in the history and opens step 2 (Form), so Back returns to this draft, never to a blank form.
 */
#[Layout('layouts::crm')]
class Create extends Component
{
    use EditsOfferHeader;

    public function mount(): void
    {
        $this->authorize('create', Offer::class);

        $this->validUntil = OfferWorkflow::defaultValidUntil()->toDateString();
        $this->templateId = OfferTemplate::defaultTemplate()?->id;

        // From the company card's "New offer" (S8): the client filled in (ignored unless an active client).
        if (ctype_digit((string) request()->query('company'))) {
            $this->selectClient((int) request()->query('company'));
        }
    }

    /**
     * Validate step 1 and create the draft. Returns the draft's edit URL (step 2), or null when refused.
     */
    public function continueToLines(OfferWorkflow $workflow): ?string
    {
        $this->authorize('create', Offer::class);
        $this->validate($this->headerRules());

        try {
            $offer = $workflow->create(auth()->user(), $this->headerForWorkflow(), []);
        } catch (TransitionNotAllowed $exception) {
            $this->addError('transition', $exception->getMessage());

            return null;
        }

        session()->flash('offer_created', $offer->number);

        return route('crm.offers.edit', $offer);
    }

    /**
     * Whether a field differs from its default: only then does leaving ask "Discard this new offer?".
     */
    public function isTouched(): bool
    {
        return $this->companyId !== null
            || $this->languageChosen
            || trim($this->notes) !== ''
            || $this->validUntil !== OfferWorkflow::defaultValidUntil()->toDateString()
            || $this->templateId !== OfferTemplate::defaultTemplate()?->id;
    }

    public function render(): View
    {
        return view('livewire.crm.offers.create', [
            'validityDays' => (int) Setting::lookup('offers.default_validity_days', 14),
        ])->title(__('crm.offers.new'));
    }
}
