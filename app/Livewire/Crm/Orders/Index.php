<?php

namespace App\Livewire\Crm\Orders;

use App\Enums\OrderStatus;
use App\Livewire\Crm\Concerns\CreatesClientInvoices;
use App\Livewire\Crm\Concerns\FiltersByCompany;
use App\Livewire\Crm\Concerns\FiltersBySyncState;
use App\Livewire\Crm\Orders\Concerns\OrderPanelActions;
use App\Models\Order;
use App\Models\SalesContract;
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
 * Orders list (user decisions 2026-10-21): only the orders the user may see (Order::visibleTo()). Search from 3
 * characters (order number, client name or STIR, contract number, 1C number), status chips plus the Backorder and
 * "1C problem" filters, and ?contract= (the client card's link). A row opens the order in a quick view over the
 * dimmed list (?order=ULID): the page's panel with the same commands and checks (OrderPanelActions), no line
 * editing, the last history event only. An unknown or out-of-scope ULID opens nothing.
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    use CreatesClientInvoices, FiltersBySyncState;
    use FiltersByCompany;
    use OrderPanelActions;
    use WithPagination;

    public const BACKORDER_FILTER = 'backorder';

    public const ONE_C_PROBLEM_FILTER = '1c-problem';

    /** S10: accepted orders with at least one completed delivery ("Partly delivered n/m"). */
    public const PARTLY_DELIVERED_FILTER = 'partly-delivered';

    /** S11 Part C (admin, finance): open credit approval requests / accepted over the credit block. */
    public const CREDIT_ASKED_FILTER = 'credit-asked';

    public const OVER_CREDIT_FILTER = 'over-credit';

    /** S13b: a current e-document of a delivery or invoice rejected by the client. */
    public const E_REJECTED_FILTER = 'e-rejected';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: '')]
    public string $contract = '';

    #[Url(as: 'order', history: true, except: '')]
    public string $selected = '';

    public function mount(): void
    {
        $this->authorize('viewAny', Order::class);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function filterByStatus(string $status): void
    {
        $this->status = $status;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'status', 'contract', 'company');
        $this->resetPage();
    }

    public function openOrder(string $orderId): void
    {
        $this->selected = $orderId;
        $this->notice = null;
        $this->resetErrorBag('transition');
        unset($this->selectedOrder);
    }

    public function closeOrder(): void
    {
        $this->selected = '';
        $this->notice = null;
        unset($this->selectedOrder);
    }

    #[Computed]
    public function selectedOrder(): ?Order
    {
        if ($this->selected === '') {
            return null;
        }

        $order = Order::query()->visibleTo(auth()->user())->find($this->selected);

        $order?->load([
            'company', 'contact', 'manager', 'creator', 'priceAgreement', 'priceType', 'salesContract', 'deliveryAddress', 'offer',
            'items.product', 'items.reservations.warehouse',
            'statusHistory' => fn ($query) => $query->with('user:id,name')->oldest('created_at')->oldest('id'),
        ]);

        return $order;
    }

    protected function panelOrder(): ?Order
    {
        return $this->selectedOrder;
    }

    #[Computed]
    public function contractFilter(): ?SalesContract
    {
        return ctype_digit($this->contract) ? SalesContract::find((int) $this->contract) : null;
    }

    /**
     * @return LengthAwarePaginator<int, Order>
     */
    #[Computed]
    public function orders(): LengthAwarePaginator
    {
        $search = SearchTerm::clean($this->search);

        return Order::query()
            ->visibleTo(auth()->user())
            ->with(['company:id,legal_name,short_name,tax_id', 'manager:id,name', 'salesContract:id,number,type,year', 'deliveries:id,order_id,number', 'deliveries.currentEDocuments', 'clientInvoices:id,order_id,number,delivery_id,status', 'clientInvoices.currentEDocuments'])
            ->withCount(['items as short_lines_count' => fn (Builder $items) => $items->where('is_backorder', true)])
            ->withExists(['deliveries as completed_deliveries_exist' => fn (Builder $deliveries) => $deliveries->completed()])
            // Every spelling of the term (SearchTerm::variants: case, oʻ/gʻ apostrophes, ё=е), so "зк-000379" finds "ЗК-000379".
            ->when(SearchTerm::isLongEnough($search), fn (Builder $query) => SearchTerm::apply($query, $search, fn (Builder $query, string $term) => $query->listSearch($term)))
            ->when($this->contractFilter, fn (Builder $query, SalesContract $contract) => $query->where('sales_contract_id', $contract->id))
            ->when($this->status === self::BACKORDER_FILTER, fn (Builder $query) => $query->backordered())
            ->when($this->status === self::ONE_C_PROBLEM_FILTER, fn (Builder $query) => $query->oneCProblem())
            ->when($this->status === self::PARTLY_DELIVERED_FILTER, fn (Builder $query) => $query->partlyDelivered())
            ->when($this->status === self::E_REJECTED_FILTER, fn (Builder $query) => $query->eDocumentRejected())
            ->when($this->status === self::CREDIT_ASKED_FILTER && $this->showCreditChips(), fn (Builder $query) => $query->creditApprovalAsked())
            ->when($this->status === self::OVER_CREDIT_FILTER && $this->showCreditChips(), fn (Builder $query) => $query->acceptedOverCredit())
            ->when(OrderStatus::tryFrom($this->status), fn (Builder $query, OrderStatus $status) => $query->where('status', $status))
            ->tap(fn (Builder $query) => $this->applyCompanyFilter($query))
            ->latest()
            ->tap(fn ($query) => $this->applySyncFilter($query))->paginate(15);
    }

    public function showCreditChips(): bool
    {
        return auth()->user()->hasAnyRole(['admin', 'finance']);
    }

    /**
     * ?sync= from the sync page opens this list's own 1C chip (pressed, and it clears it).
     *
     * @return array<string, array<string, string>>
     */
    protected function syncAliases(): array
    {
        return ['problem' => ['status' => self::ONE_C_PROBLEM_FILTER]];
    }

    public function render(): View
    {
        unset($this->selectedOrder);

        return view('livewire.crm.orders.index', [
            'statuses' => OrderStatus::cases(),
            'backorderFilter' => self::BACKORDER_FILTER,
            'problemFilter' => self::ONE_C_PROBLEM_FILTER,
            'partlyFilter' => self::PARTLY_DELIVERED_FILTER,
            'eRejectedFilter' => self::E_REJECTED_FILTER,
            'creditChips' => $this->showCreditChips() ? [self::CREDIT_ASKED_FILTER => __('credit.list.asked'), self::OVER_CREDIT_FILTER => __('credit.list.over_credit')] : [],
            // A sales-manager sees only their own orders, so the Manager column says nothing to them.
            'showManager' => auth()->user()->hasAnyRole(config('crm.document_visibility.orders', [])),
            'searchTooShort' => SearchTerm::clean($this->search) !== '' && ! SearchTerm::isLongEnough($this->search),
        ])->title(__('crm.nav.orders'));
    }
}
