<?php

namespace App\Livewire\Crm\Offers;

use App\Enums\TenderStatus;
use App\Livewire\Crm\Offers\Concerns\EditsOfferHeader;
use App\Models\Offer;
use App\Models\OfferTemplate;
use App\Models\Setting;
use App\Models\Tender;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Tenders\TenderWorkflow;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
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

    /**
     * "Tender uchun taklif yaratish" (S15 D35): ?client=&tender= — the client is the tender's (locked) and the new
     * draft is linked to the tender on Continue (TenderWorkflow::createOffer()).
     */
    #[Locked]
    public ?int $tenderId = null;

    public function mount(): void
    {
        $this->authorize('create', Offer::class);

        $this->validUntil = OfferWorkflow::defaultValidUntil()->toDateString();
        $this->templateId = OfferTemplate::defaultTemplate()?->id;

        // From the company card's "New offer" (S8): the client filled in (ignored unless an active client).
        if (ctype_digit((string) request()->query('tender'))) {
            $tender = Tender::query()->find((int) request()->query('tender'));
            abort_if($tender === null, 404);
            $this->authorize('view', $tender);
            $this->authorize('update', $tender);

            if ($tender->status === TenderStatus::Preparing && $tender->offer_id === null) {
                $this->selectClient((int) $tender->company_id);
                $this->tenderId = $tender->id;
            }
        }

        $company = request()->query('client') ?? request()->query('company');

        if ($this->tenderId === null && ctype_digit((string) $company)) {
            $this->selectClient((int) $company);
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
            $tender = $this->tenderId === null ? null : Tender::query()->find($this->tenderId);
            $offer = $tender === null
                ? $workflow->create(auth()->user(), $this->headerForWorkflow(), [])
                : app(TenderWorkflow::class)->createOffer($tender, auth()->user(), $this->headerForWorkflow(), []);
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
    /**
     * A tender's offer keeps the tender's client.
     */
    public function lockedClientId(): ?int
    {
        return $this->tenderId === null ? null : Tender::query()->whereKey($this->tenderId)->value('company_id');
    }

    #[Computed]
    public function tender(): ?Tender
    {
        return $this->tenderId === null ? null : Tender::query()->find($this->tenderId);
    }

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
