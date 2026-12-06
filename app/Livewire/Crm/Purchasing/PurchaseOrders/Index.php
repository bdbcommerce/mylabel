<?php

namespace App\Livewire\Crm\Purchasing\PurchaseOrders;

use App\Enums\PurchaseOrderStatus;
use App\Livewire\Crm\Concerns\FiltersBySyncState;
use App\Livewire\Crm\Purchasing\Concerns\PurchaseOrderPanelActions;
use App\Models\Company;
use App\Models\PurchaseOrder;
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
 * /crm/purchase-orders (S12 spec §3.1): search from 3 characters (PO / 1C number, supplier ref, supplier name or
 * STIR), status chips plus Auto-approved (money roles), 1C problem and Waiting for 1C, all in the URL; newest first,
 * the approval queue oldest first. A row opens the quick view ?po= with the same commands as the page. Everyone with
 * purchase-orders.view sees every PO; money only for D2 roles (no total column otherwise).
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    use FiltersBySyncState, PurchaseOrderPanelActions;
    use WithPagination;

    public const FILTERS = ['auto', 'sync_failed', 'sync_waiting'];

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(as: 'f', except: '')]
    public string $filter = '';

    #[Url(as: 'po', history: true, except: '')]
    public string $selected = '';

    public function mount(): void
    {
        $this->authorize('viewAny', PurchaseOrder::class);
    }

    /**
     * @return list<string>
     */
    public function filters(): array
    {
        return auth()->user()->can('viewMoney', PurchaseOrder::class) ? self::FILTERS : array_values(array_diff(self::FILTERS, ['auto']));
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function filterByStatus(string $status): void
    {
        $this->status = PurchaseOrderStatus::tryFrom($status)?->value ?? '';
        $this->resetPage();
    }

    public function toggleFilter(string $filter): void
    {
        $this->filter = $this->filter === $filter || ! in_array($filter, $this->filters(), true) ? '' : $filter;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'status', 'filter');
        $this->resetPage();
    }

    public function openPurchaseOrder(string $id): void
    {
        $this->selected = $id;
        $this->notice = null;
        $this->resetErrorBag('transition');
        unset($this->selectedPurchaseOrder);
    }

    public function closeQuickView(): void
    {
        $this->selected = '';
        $this->notice = null;
        unset($this->selectedPurchaseOrder);
    }

    #[Computed]
    public function selectedPurchaseOrder(): ?PurchaseOrder
    {
        return $this->selected === '' ? null : PurchaseOrder::query()->with(Show::relations())->find($this->selected);
    }

    protected function panelPurchaseOrder(): ?PurchaseOrder
    {
        return $this->selectedPurchaseOrder;
    }

    protected function afterPanelAction(): void
    {
        unset($this->selectedPurchaseOrder, $this->purchaseOrders);
    }

    /**
     * @return LengthAwarePaginator<int, PurchaseOrder>
     */
    #[Computed]
    public function purchaseOrders(): LengthAwarePaginator
    {
        $search = SearchTerm::clean($this->search);
        $status = PurchaseOrderStatus::tryFrom($this->status);
        $filter = in_array($this->filter, $this->filters(), true) ? $this->filter : '';

        return self::filtered(PurchaseOrder::query(), $filter)
            ->with(['company' => fn ($query) => $query->withTrashed()->select('id', 'legal_name', 'short_name', 'tax_id', 'external_1c_id', 'is_foreign'), 'goodsReceipts:id,purchase_order_id,status,submitted_at'])
            ->withCount('items')
            ->when(SearchTerm::isLongEnough($search), fn (Builder $query) => SearchTerm::apply($query, $search, fn (Builder $query, string $term) => $query->where(fn (Builder $query) => $query
                ->where('number', 'like', "%{$term}%")
                ->orWhere('external_1c_number', 'like', "%{$term}%")
                ->orWhere(fn (Builder $query) => SearchTerm::like($query, 'supplier_ref', $term))
                ->orWhereIn('company_id', Company::query()->withTrashed()->search($term)->select('id')))))
            ->when($status, fn (Builder $query, PurchaseOrderStatus $status) => $query->where('status', $status))
            ->when($status === PurchaseOrderStatus::PendingApproval, fn (Builder $query) => $query->orderBy('submitted_at'), fn (Builder $query) => $query->latest())
            ->tap(fn ($query) => $this->applySyncFilter($query))->paginate(15);
    }

    /**
     * @param  Builder<PurchaseOrder>  $query
     * @return Builder<PurchaseOrder>
     */
    public static function filtered(Builder $query, string $filter): Builder
    {
        return match ($filter) {
            'auto' => $query->whereNotNull('approved_at')->whereNull('approved_by')->where('status', '!=', PurchaseOrderStatus::Cancelled),
            'sync_failed' => $query->oneCProblem(),
            'sync_waiting' => DocumentSyncStatus::filter($query, 'waiting'),
            default => $query,
        };
    }

    /**
     * @return array<string, int>
     */
    #[Computed]
    public function filterCounts(): array
    {
        return collect($this->filters())->mapWithKeys(fn (string $filter): array => [$filter => self::filtered(PurchaseOrder::query(), $filter)->count()])->all();
    }

    /**
     * ?sync= from the sync page opens this list's own 1C chip (pressed, and it clears it).
     *
     * @return array<string, array<string, string>>
     */
    protected function syncAliases(): array
    {
        return ['problem' => ['filter' => 'sync_failed'], 'waiting' => ['filter' => 'sync_waiting']];
    }

    public function render(): View
    {
        unset($this->selectedPurchaseOrder);

        return view('livewire.crm.purchasing.purchase-orders.index', [
            'statuses' => PurchaseOrderStatus::cases(),
            'money' => auth()->user()->can('viewMoney', PurchaseOrder::class),
            'searchTooShort' => SearchTerm::clean($this->search) !== '' && ! SearchTerm::isLongEnough($this->search),
        ])->title(__('crm.nav.purchase-orders'));
    }
}
