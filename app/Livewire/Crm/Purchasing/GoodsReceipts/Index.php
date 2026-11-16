<?php

namespace App\Livewire\Crm\Purchasing\GoodsReceipts;

use App\Enums\GoodsReceiptStatus;
use App\Enums\SyncState;
use App\Models\Company;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\PurchaseOrder;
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
 * /crm/goods-receipts (S12 spec §3.8): search from 3 characters (receipt / PO / 1C number, supplier, serial), status
 * chips plus Waiting for approval (oldest first), Returned, 1C problem and Waiting for 1C, all in the URL. Rows open
 * the page (no quick view, Q12). The expenses column and the provider-wait flag only for money roles.
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    use WithPagination;

    public const FILTERS = ['waiting', 'returned', 'sync_failed', 'sync_waiting'];

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(as: 'f', except: '')]
    public string $filter = '';

    public function mount(): void
    {
        $this->authorize('viewAny', GoodsReceipt::class);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function filterByStatus(string $status): void
    {
        $this->status = GoodsReceiptStatus::tryFrom($status)?->value ?? '';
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
     * @param  Builder<GoodsReceipt>  $query
     * @return Builder<GoodsReceipt>
     */
    public static function filtered(Builder $query, string $filter): Builder
    {
        return match ($filter) {
            'waiting' => $query->waitingForApproval(),
            'returned' => $query->where('status', GoodsReceiptStatus::Draft)->whereNull('submitted_at')->whereNotNull('returned_at'),
            'sync_failed' => $query->where('sync_state', SyncState::Failed),
            'sync_waiting' => $query->where('sync_state', SyncState::Pending)->where('status', GoodsReceiptStatus::Posted),
            default => $query,
        };
    }

    /**
     * @return LengthAwarePaginator<int, GoodsReceipt>
     */
    #[Computed]
    public function receipts(): LengthAwarePaginator
    {
        $search = SearchTerm::clean($this->search);
        $filter = in_array($this->filter, self::FILTERS, true) ? $this->filter : '';

        return self::filtered(GoodsReceipt::query(), $filter)
            ->with(['purchaseOrder:id,number,external_1c_id', 'company' => fn ($query) => $query->withTrashed()->select('id', 'legal_name', 'short_name', 'tax_id'), 'receiver:id,name', 'items:id,goods_receipt_id,qty_received,qty_rejected'])
            ->withSum(['expenses as expenses_total' => fn ($query) => $query->whereNull('cancelled_at')], 'amount')
            ->withExists(['expenses as provider_waiting' => fn ($query) => $query->whereNull('cancelled_at')->where('sync_state', SyncState::Pending)->whereNotNull('provider_company_id')->whereHas('provider', fn ($provider) => $provider->whereNull('external_1c_id'))])
            ->when(SearchTerm::isLongEnough($search), fn (Builder $query) => SearchTerm::apply($query, $search, fn (Builder $query, string $term) => $query->where(fn (Builder $query) => $query
                ->where('number', 'like', "%{$term}%")
                ->orWhere('external_1c_number', 'like', "%{$term}%")
                ->orWhereIn('purchase_order_id', PurchaseOrder::query()->where('number', 'like', "%{$term}%")->select('id'))
                ->orWhereIn('company_id', Company::query()->withTrashed()->search($term)->select('id'))
                ->orWhereIn('id', GoodsReceiptItem::query()->where(fn (Builder $items) => SearchTerm::like($items, 'serials', $term))->select('goods_receipt_id')))))
            ->when(GoodsReceiptStatus::tryFrom($this->status), fn (Builder $query, GoodsReceiptStatus $status) => $query->where('status', $status))
            ->when($filter === 'waiting', fn (Builder $query) => $query->orderBy('submitted_at'), fn (Builder $query) => $query->latest())
            ->paginate(15);
    }

    /**
     * @return array<string, int>
     */
    #[Computed]
    public function filterCounts(): array
    {
        return collect(self::FILTERS)->mapWithKeys(fn (string $filter): array => [$filter => self::filtered(GoodsReceipt::query(), $filter)->count()])->all();
    }

    public function render(): View
    {
        return view('livewire.crm.purchasing.goods-receipts.index', [
            'statuses' => GoodsReceiptStatus::cases(),
            'money' => auth()->user()->can('viewMoney', GoodsReceipt::class),
            'searchTooShort' => SearchTerm::clean($this->search) !== '' && ! SearchTerm::isLongEnough($this->search),
        ])->title(__('crm.nav.goods-receipts'));
    }
}
