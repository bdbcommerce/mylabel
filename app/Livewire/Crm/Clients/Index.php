<?php

namespace App\Livewire\Crm\Clients;

use App\Enums\CompanyStatus;
use App\Enums\RegistrationStatus;
use App\Livewire\Crm\Concerns\FiltersBySyncState;
use App\Models\Company;
use App\Models\Offer;
use App\Models\Order;
use App\Models\PriceType;
use App\Models\User;
use App\Services\Companies\CompanyManager;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\OneC\CompanyConflicts;
use App\Services\Search\SearchTerm;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Customers (/crm/customers, customers.view) and suppliers (/crm/suppliers, suppliers.view) lists (S8 spec §2,
 * screens 1-2). Everyone with the view permission sees every row. Search from 3 characters over name, legal name,
 * STIR and (Q8) company/contact phones; single-choice chips (counts for the whole table, one grouped query); price
 * type / manager filters and Name A–Z / Recently active sort on customers. "All" = approved and not archived;
 * Mini App registrations waiting for review only under their own chip (Q9); archived only under Archived (Q10).
 * A sales manager can Take an unassigned client from the list (row lock).
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    use FiltersBySyncState, WithPagination;

    public const CUSTOMER_FILTERS = ['mine', 'unassigned', 'blocked', 'pending', 'archived'];

    public const SUPPLIER_FILTERS = ['blocked', 'archived'];

    #[Locked]
    public string $mode = 'customers';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $filter = '';

    #[Url(as: 'price_type', except: '')]
    public string $priceType = '';

    #[Url(except: '')]
    public string $manager = '';

    #[Url(except: '')]
    public string $sort = '';

    /**
     * ?one_c_conflict=1 (user 2026-12-07): the companies the latest 1C companies import couldn't link by STIR
     * (App\Services\OneC\CompanyConflicts), clients and suppliers, archived and pending included, within the
     * viewer's visibility; the link in finance's Telegram notice.
     */
    #[Url(as: 'one_c_conflict', except: false)]
    public bool $oneCConflict = false;

    public ?string $notice = null;

    public ?string $takeError = null;

    public function mount(string $mode = 'customers'): void
    {
        $this->mode = $mode === 'suppliers' ? 'suppliers' : 'customers';
        $this->authorize($this->isSuppliers() ? 'suppliers.view' : 'customers.view');

        // Unknown values in the URL are ignored (spec §2).
        if (! in_array($this->filter, $this->filters(), true)) {
            $this->filter = '';
        }

        if (! in_array($this->sort, ['', 'recent'], true)) {
            $this->sort = '';
        }
    }

    public function isSuppliers(): bool
    {
        return $this->mode === 'suppliers';
    }

    /**
     * @return list<string>
     */
    public function filters(): array
    {
        return $this->isSuppliers() ? self::SUPPLIER_FILTERS : self::CUSTOMER_FILTERS;
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'filter', 'priceType', 'manager', 'sort'], true)) {
            $this->resetPage();
        }
    }

    public function setFilter(string $filter): void
    {
        $this->oneCConflict = false;
        $this->filter = in_array($filter, $this->filters(), true) ? $filter : '';
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'filter', 'priceType', 'manager', 'sort', 'oneCConflict');
        $this->resetPage();
    }

    /**
     * Take an unassigned client (sales manager); "Already taken by X" if someone was faster.
     */
    public function take(int $companyId, CompanyManager $companies): void
    {
        $company = Company::query()->visibleTo(auth()->user())->findOrFail($companyId);
        $this->notice = null;
        $this->takeError = null;

        try {
            $companies->take($company, auth()->user());
            $this->notice = __('companies.manager.taken', ['name' => $company->displayName()]);
        } catch (TransitionNotAllowed $exception) {
            $this->takeError = $exception->getMessage();
        }

        unset($this->companies);
    }

    /**
     * The list's own rows: clients (and companies that are neither client nor supplier) or suppliers.
     *
     * @return Builder<Company>
     */
    private function base(): Builder
    {
        return Company::query()->visibleTo(auth()->user())->when(
            $this->isSuppliers(),
            fn (Builder $query) => $query->where('is_supplier', true),
            fn (Builder $query) => $query->where(fn (Builder $query) => $query->where('is_client', true)->orWhere('is_supplier', false)),
        );
    }

    /**
     * @param  Builder<Company>  $query
     */
    private function applyFilter(Builder $query, string $filter): void
    {
        match ($filter) {
            'archived' => $query->onlyTrashed(),
            'pending' => $query->where('registration_status', RegistrationStatus::Pending),
            'blocked' => $query->where('registration_status', RegistrationStatus::Approved)->where('status', CompanyStatus::Blocked),
            'mine' => $query->where('registration_status', RegistrationStatus::Approved)->where('manager_id', auth()->id()),
            'unassigned' => $query->where('registration_status', RegistrationStatus::Approved)->whereNull('manager_id'),
            default => $query->where('registration_status', RegistrationStatus::Approved),
        };
    }

    /**
     * Chip counts for the whole table (not the search).
     *
     * @return array<string, int>
     */
    #[Computed]
    public function counts(): array
    {
        $userId = (int) auth()->id();
        $row = $this->base()->withTrashed()->toBase()->selectRaw(
            'sum(case when deleted_at is null and registration_status = ? then 1 else 0 end) as total,'
            .' sum(case when deleted_at is null and registration_status = ? and manager_id = ? then 1 else 0 end) as mine,'
            .' sum(case when deleted_at is null and registration_status = ? and manager_id is null then 1 else 0 end) as unassigned,'
            .' sum(case when deleted_at is null and registration_status = ? and status = ? then 1 else 0 end) as blocked,'
            .' sum(case when deleted_at is null and registration_status = ? then 1 else 0 end) as pending,'
            .' sum(case when deleted_at is not null then 1 else 0 end) as archived',
            ['approved', 'approved', $userId, 'approved', 'approved', CompanyStatus::Blocked->value, 'pending'],
        )->first();

        return collect((array) $row)->map(fn (mixed $count): int => (int) $count)->all();
    }

    /**
     * @return LengthAwarePaginator<int, Company>
     */
    #[Computed]
    public function companies(): LengthAwarePaginator
    {
        $search = SearchTerm::clean($this->search);
        $digits = (string) preg_replace('/\D+/', '', $search);
        $query = $this->base();

        if ($this->oneCConflict) {
            // QA fix: on top of this list's own base (its side and every visibility rule); archived and pending conflict
            // companies included on both sides (a pending supplier is shown read-only with its badge, no Take, only here).
            $query->withTrashed()->whereIn('companies.id', CompanyConflicts::companyIds());
        } else {
            $this->applyFilter($query, $this->filter);
        }

        return $query
            ->with(['manager:id,name', 'priceType:id,name', 'agreementInForce', 'defaultContact:id,name,phone', 'bankAccounts' => fn ($query) => $query->where('is_default', true)])
            ->when(SearchTerm::isLongEnough($search), fn (Builder $query) => $query->where(fn (Builder $query) => SearchTerm::apply($query, $search, fn (Builder $query, string $term) => $query->searchWithPhones($term, $digits))))
            ->when(! $this->isSuppliers() && ctype_digit($this->priceType), fn (Builder $query) => $query->where('price_type_id', (int) $this->priceType))
            ->when(! $this->isSuppliers() && $this->manager === 'none', fn (Builder $query) => $query->whereNull('manager_id'))
            ->when(! $this->isSuppliers() && ctype_digit($this->manager), fn (Builder $query) => $query->where('manager_id', (int) $this->manager))
            ->when(
                $this->sort === 'recent',
                fn (Builder $query) => $query
                    ->orderByDesc(Order::query()->selectRaw('max(updated_at)')->whereColumn('orders.company_id', 'companies.id'))
                    ->orderByDesc(Offer::query()->selectRaw('max(updated_at)')->whereColumn('offers.company_id', 'companies.id')),
            )
            ->orderByRaw('coalesce(short_name, legal_name)')
            ->orderBy('id')
            ->tap(fn ($query) => $this->applySyncFilter($query))->paginate(25);
    }

    /**
     * @return Collection<int, PriceType>
     */
    #[Computed]
    public function priceTypes(): Collection
    {
        return PriceType::orderBy('id')->get(['id', 'name']);
    }

    /**
     * @return Collection<int, User>
     */
    #[Computed]
    public function managers(): Collection
    {
        return CompanyManager::managers();
    }

    public function render(): View
    {
        $user = auth()->user();

        return view('livewire.crm.clients.index', [
            'canCreate' => $this->isSuppliers() ? $user->can('suppliers.manage') : $user->can('customers.manage'),
            'canTake' => $user->hasRole('sales-manager') && $user->can('customers.manage'),
            'searchTooShort' => SearchTerm::clean($this->search) !== '' && ! SearchTerm::isLongEnough($this->search),
            'title' => __($this->isSuppliers() ? 'crm.nav.suppliers' : 'crm.nav.customers'),
        ])->title(__($this->isSuppliers() ? 'crm.nav.suppliers' : 'crm.nav.customers'));
    }
}
