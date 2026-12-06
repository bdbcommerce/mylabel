<?php

namespace App\Livewire\Crm\Offers;

use App\Enums\OfferSource;
use App\Enums\OfferStatus;
use App\Livewire\Crm\Concerns\FiltersByCompany;
use App\Livewire\Crm\Concerns\FiltersBySyncState;
use App\Livewire\Crm\Offers\Concerns\OfferPanelActions;
use App\Models\Offer;
use App\Services\Search\SearchTerm;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Offers list: only the offers the signed-in user may see (Offer::visibleTo()). Archived drafts are left
 * out unless the "Archived" filter (status=archived; not an offer status) is chosen. A row opens the offer in a
 * quick-view panel over the dimmed list (?offer=ULID, user 2026-10-18): the full page's panel with the same
 * commands and checks (OfferPanelActions), no editing, the last history event only. An unknown or out-of-scope
 * ULID opens nothing.
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    use FiltersByCompany, FiltersBySyncState;
    use OfferPanelActions;
    use WithPagination;

    public const ARCHIVED_FILTER = 'archived';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(as: 'offer', history: true, except: '')]
    public string $selected = '';

    /**
     * "From website" filter (S4): 'website' or '' (all sources).
     */
    #[Url(except: '')]
    public string $source = '';

    public function mount(): void
    {
        $this->authorize('viewAny', Offer::class);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /**
     * The phone-width status dropdown binds `status` directly, so it resets paging like the chips do.
     */
    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function filterByStatus(string $status): void
    {
        $this->status = $status;
        $this->resetPage();
    }

    public function toggleWebsite(): void
    {
        $this->source = $this->source === OfferSource::Website->value ? '' : OfferSource::Website->value;
        $this->resetPage();
    }

    public function updatedSource(): void
    {
        $this->source = $this->source === OfferSource::Website->value ? $this->source : '';
        $this->resetPage();
    }

    public function openOffer(string $offerId): void
    {
        $this->selected = $offerId;
        $this->notice = null;
        $this->resetErrorBag('transition');
        unset($this->selectedOffer);
    }

    public function closeOffer(): void
    {
        $this->selected = '';
        $this->notice = null;
        unset($this->selectedOffer);
    }

    /**
     * The quick-view offer, only when the user may see it (else no panel, no error).
     */
    #[Computed]
    public function selectedOffer(): ?Offer
    {
        if ($this->selected === '') {
            return null;
        }

        $offer = Offer::query()->visibleTo(auth()->user())->find($this->selected);

        $offer?->load([
            'company', 'contact', 'manager', 'creator', 'priceAgreement', 'priceType', 'template', 'items.product', 'order',
            'statusHistory' => fn ($query) => $query->with('user:id,name')->oldest('created_at')->oldest('id'),
        ]);

        return $offer;
    }

    protected function panelOffer(): ?Offer
    {
        return $this->selectedOffer;
    }

    /**
     * @return LengthAwarePaginator<int, Offer>
     */
    #[Computed]
    public function offers(): LengthAwarePaginator
    {
        $search = trim($this->search);

        return Offer::query()
            ->visibleTo(auth()->user())
            ->with(['company:id,legal_name,short_name,registration_status,external_1c_id', 'manager:id,name'])
            ->when($this->source === OfferSource::Website->value, fn (Builder $query) => $query->fromWebsite())
            // Every spelling of the term (SearchTerm::variants), the same match as the top-bar search (S9).
            ->when($search !== '', fn (Builder $query) => SearchTerm::apply($query, $search, fn (Builder $query, string $term) => $query->listSearch($term)))
            ->when(
                $this->status === self::ARCHIVED_FILTER,
                fn (Builder $query) => $query->archived(),
                fn (Builder $query) => $query->notArchived()
                    ->when(OfferStatus::tryFrom($this->status), fn (Builder $query, OfferStatus $status) => $query->where('status', $status)),
            )
            ->tap(fn (Builder $query) => $this->applyCompanyFilter($query))
            ->latest()
            ->tap(fn ($query) => $this->applySyncFilter($query))->paginate(15);
    }

    public function render(): View
    {
        // A command may have changed the offer: show it fresh in both the panel and the row.
        unset($this->selectedOffer);

        return view('livewire.crm.offers.index', [
            'statuses' => OfferStatus::cases(),
            'archivedFilter' => self::ARCHIVED_FILTER,
            // A sales-manager sees only their own offers, so the Manager column says nothing to them.
            'showManager' => auth()->user()->hasAnyRole(config('crm.document_visibility.offers', [])),
            // Unassigned website requests are visible only to the roles that see every offer (admin, operator).
            'unassignedWebsite' => Offer::query()->visibleTo(auth()->user())->unassignedWebsiteDraft()->count(),
        ])->title(__('crm.nav.offers'));
    }
}
