<?php

namespace App\Livewire\Crm\PriceAgreements;

use App\Enums\PriceAgreementStatus;
use App\Models\PriceAgreement;
use App\Services\PriceAgreements\AgreementPricing;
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
 * Price agreements list (S8 spec §8, screen 5). Everyone with price-agreements.view sees every agreement. Search
 * from 3 characters (number, client name, STIR); single-choice status chips over the derived labels (Waiting for
 * activation, Scheduled) plus "Ending within 30 days", and a separate Mine toggle (manager or creator = me). Admins
 * land on Waiting when something waits. Order: waiting first (oldest submitted first), then drafts, active by end
 * date, then the rest by last change.
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    use WithPagination;

    public const FILTERS = ['waiting', 'draft', 'active', 'scheduled', 'ending', 'expired', 'cancelled'];

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $filter = '';

    #[Url(except: false)]
    public bool $mine = false;

    public function mount(): void
    {
        $this->authorize('viewAny', PriceAgreement::class);

        if (! in_array($this->filter, self::FILTERS, true)) {
            $this->filter = '';
        }

        if ($this->filter === '' && ! request()->has('q') && auth()->user()->can('price-agreements.activate') && PriceAgreement::query()->waiting()->exists()) {
            $this->filter = 'waiting';
        }
    }

    public function updated(string $property): void
    {
        $this->resetPage();
    }

    public function setFilter(string $filter): void
    {
        $this->filter = in_array($filter, self::FILTERS, true) ? $filter : '';
        $this->resetPage();
    }

    /**
     * @param  Builder<PriceAgreement>  $query
     */
    private function applyFilter(Builder $query): void
    {
        $today = today()->toDateString();

        match ($this->filter) {
            'waiting' => $query->waiting(),
            'draft' => $query->where('status', PriceAgreementStatus::Draft)->whereNull('submitted_at'),
            'active' => $query->where('status', PriceAgreementStatus::Active)->where('valid_from', '<', today()->addDay()->toDateString()),
            'scheduled' => $query->where('status', PriceAgreementStatus::Active)->where('valid_from', '>=', today()->addDay()->toDateString()),
            'ending' => $query->where('status', PriceAgreementStatus::Active)->where('valid_to', '>=', $today)->where('valid_to', '<', today()->addDays(PriceAgreement::ENDING_SOON_DAYS + 1)->toDateString()),
            'expired' => $query->where('status', PriceAgreementStatus::Expired),
            'cancelled' => $query->where('status', PriceAgreementStatus::Cancelled),
            default => null,
        };
    }

    /**
     * @return LengthAwarePaginator<int, PriceAgreement>
     */
    #[Computed]
    public function agreements(): LengthAwarePaginator
    {
        $search = SearchTerm::clean($this->search);
        $query = PriceAgreement::query()
            ->with(['company' => fn ($query) => $query->withTrashed()->select('id', 'legal_name', 'short_name', 'price_type_id'), 'manager:id,name'])
            ->withCount('items');

        $this->applyFilter($query);

        return $query
            ->when($this->mine, fn (Builder $query) => $query->where(fn (Builder $query) => $query->where('manager_id', auth()->id())->orWhere('created_by', auth()->id())))
            ->when(SearchTerm::isLongEnough($search), fn (Builder $query) => SearchTerm::apply($query, $search, fn (Builder $query, string $term) => $query->listSearch($term)))
            ->orderByRaw("case when status = 'draft' and submitted_at is not null then 0 when status = 'draft' then 1 when status = 'active' then 2 else 3 end")
            ->orderByRaw("case when status = 'draft' and submitted_at is not null then submitted_at end")
            ->orderByRaw("case when status = 'active' then valid_to end")
            ->orderByDesc('updated_at')
            ->paginate(25);
    }

    /**
     * @return array<string, int>
     */
    #[Computed]
    public function flagged(): array
    {
        return app(AgreementPricing::class)->flaggedCounts(collect($this->agreements->items()));
    }

    public function render(): View
    {
        return view('livewire.crm.price-agreements.index', [
            'searchTooShort' => SearchTerm::clean($this->search) !== '' && ! SearchTerm::isLongEnough($this->search),
        ])->title(__('crm.nav.price-agreements'));
    }
}
