<?php

namespace App\Livewire\Crm\Refunds;

use App\Enums\RefundStatus;
use App\Livewire\Crm\Concerns\FiltersBySyncState;
use App\Models\Company;
use App\Models\Refund;
use App\Services\OneC\DocumentSyncStatus;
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
 * /crm/refunds (S11 spec §3.9, admin + finance): search from 3 characters (number, client, STIR, 1C number), status
 * chips plus 1C problem / Waiting for 1C; columns number · client · amount · bank account (bank + last 4) · reason ·
 * created by · status · 1C. Newest first; a row opens the refund page. Refunds are created from credit (Moliya tab,
 * payment page), never here.
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    use FiltersBySyncState, WithPagination;

    public const FILTERS = ['1c_problem', '1c_waiting'];

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(as: 'f', except: '')]
    public string $filter = '';

    public function mount(): void
    {
        $this->authorize('viewAny', Refund::class);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function filterByStatus(string $status): void
    {
        $this->status = RefundStatus::tryFrom($status)?->value ?? '';
        $this->resetPage();
    }

    public function toggleFilter(string $filter): void
    {
        $this->filter = $this->filter === $filter || ! in_array($filter, self::FILTERS, true) ? '' : $filter;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'status', 'filter');
        $this->resetPage();
    }

    /**
     * @param  Builder<Refund>  $query
     */
    private static function applyFilter(Builder $query, string $filter): void
    {
        match ($filter) {
            '1c_problem' => DocumentSyncStatus::filter($query, 'problem'),
            '1c_waiting' => DocumentSyncStatus::filter($query, 'waiting'),
            default => null,
        };
    }

    /**
     * @return LengthAwarePaginator<int, Refund>
     */
    #[Computed]
    public function refunds(): LengthAwarePaginator
    {
        $search = SearchTerm::clean($this->search);

        return Refund::query()
            ->with(['company:id,legal_name,short_name,tax_id', 'creator:id,name'])
            ->when(SearchTerm::isLongEnough($search), fn (Builder $query) => SearchTerm::apply($query, $search, fn (Builder $query, string $term) => $query->where(fn (Builder $query) => $query
                ->where('number', 'like', "%{$term}%")
                ->orWhere(fn (Builder $query) => SearchTerm::like($query, 'external_1c_number', $term))
                ->orWhereIn('company_id', Company::query()->search($term)->select('id')))))
            ->when(RefundStatus::tryFrom($this->status), fn (Builder $query, RefundStatus $status) => $query->where('status', $status))
            ->when($this->filter !== '', fn (Builder $query) => self::applyFilter($query, $this->filter))
            ->latest()
            ->orderByDesc('id')
            ->tap(fn ($query) => $this->applySyncFilter($query))->paginate(20);
    }

    /**
     * @return array<string, int>
     */
    #[Computed]
    public function filterCounts(): array
    {
        return collect(self::FILTERS)->mapWithKeys(fn (string $filter): array => [$filter => Refund::query()->tap(fn (Builder $query) => self::applyFilter($query, $filter))->count()])->all();
    }

    /**
     * ?sync= from the sync page opens this list's own 1C chip (pressed, and it clears it).
     *
     * @return array<string, array<string, string>>
     */
    protected function syncAliases(): array
    {
        return ['problem' => ['filter' => '1c_problem'], 'waiting' => ['filter' => '1c_waiting']];
    }

    public function render(): View
    {
        return view('livewire.crm.refunds.index', [
            'statuses' => RefundStatus::cases(),
            'searchTooShort' => SearchTerm::clean($this->search) !== '' && ! SearchTerm::isLongEnough($this->search),
        ])->title(__('crm.nav.refunds'));
    }
}
