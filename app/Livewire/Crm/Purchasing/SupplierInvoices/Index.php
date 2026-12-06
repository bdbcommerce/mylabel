<?php

namespace App\Livewire\Crm\Purchasing\SupplierInvoices;

use App\Enums\SupplierInvoiceParseState;
use App\Livewire\Crm\Concerns\FiltersBySyncState;
use App\Models\Company;
use App\Models\PurchaseOrder;
use App\Models\SupplierInvoice;
use App\Services\Documents\SupplierInvoiceQueues;
use App\Services\Search\SearchTerm;
use App\Services\SupplierInvoices\InvoiceIntake;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * /crm/supplier-invoices (S13 Part C spec §3.1): search from 3 characters (SINV number, the supplier's number, supplier
 * name / STIR, PO number), one chip at a time (?f=, queue chips oldest first), rows open the page (no quick view, no
 * create button: invoices come only from the intake group). Polls every 30 s while a row is being read. 404 without
 * supplier-invoices.view.
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    use FiltersBySyncState, WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'f', except: '')]
    public string $filter = '';

    public function mount(): void
    {
        abort_unless(auth()->user()->can('viewAny', SupplierInvoice::class), 404);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function toggleFilter(string $filter): void
    {
        $this->filter = $this->filter === $filter || ! in_array($filter, SupplierInvoiceQueues::FILTERS, true) ? '' : $filter;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'filter');
        $this->resetPage();
    }

    /**
     * @return LengthAwarePaginator<int, SupplierInvoice>
     */
    #[Computed]
    public function invoices(): LengthAwarePaginator
    {
        abort_unless(auth()->user()->can('viewAny', SupplierInvoice::class), 404);
        $search = SearchTerm::clean($this->search);
        $filter = in_array($this->filter, SupplierInvoiceQueues::FILTERS, true) ? $this->filter : '';

        return SupplierInvoiceQueues::filtered(SupplierInvoice::query(), $filter)
            ->with([
                'company' => fn ($query) => $query->withTrashed()->select('id', 'legal_name', 'short_name', 'tax_id', 'is_foreign', 'country'),
                'submitter:id,name',
                'items:id,supplier_invoice_id,line_type,product_id,purchase_order_item_id,match_state',
                'items.purchaseOrderItem:id,purchase_order_id',
                'items.purchaseOrderItem.purchaseOrder:id,number',
            ])
            ->when(SearchTerm::isLongEnough($search), fn (Builder $query) => SearchTerm::apply($query, $search, fn (Builder $query, string $term) => $query->where(fn (Builder $query) => $query
                ->where('number', 'like', "%{$term}%")
                ->orWhere('supplier_number', 'like', "%{$term}%")
                ->orWhere('supplier_tax_id', 'like', "%{$term}%")
                ->orWhereIn('company_id', Company::query()->withTrashed()->search($term)->select('id'))
                ->orWhereIn('purchase_order_id', PurchaseOrder::query()->where('number', 'like', "%{$term}%")->select('id'))
                ->orWhereHas('items.purchaseOrderItem.purchaseOrder', fn (Builder $po) => $po->where('number', 'like', "%{$term}%")))))
            ->when(in_array($filter, SupplierInvoiceQueues::OLDEST_FIRST, true), fn (Builder $query) => $query->oldest(), fn (Builder $query) => $query->latest())
            ->tap(fn ($query) => $this->applySyncFilter($query))->paginate(20);
    }

    /**
     * Counts of the chips that are queues (shown on the chip and in the phone select).
     *
     * @return array<string, int>
     */
    #[Computed]
    public function filterCounts(): array
    {
        return collect(['review', 'unlinked', 'exceptions', 'waiting'])->mapWithKeys(fn (string $filter): array => [$filter => SupplierInvoiceQueues::filtered(SupplierInvoice::query(), $filter)->count()])->all();
    }

    public function isReading(): bool
    {
        return $this->invoices->getCollection()->contains(fn (SupplierInvoice $invoice): bool => in_array($invoice->parse_state, [SupplierInvoiceParseState::Queued, SupplierInvoiceParseState::Parsing], true));
    }

    public function render(): View
    {
        return view('livewire.crm.purchasing.supplier-invoices.index', [
            'filters' => SupplierInvoiceQueues::FILTERS,
            'groupMissing' => auth()->user()->can('supplier-invoices.override') && InvoiceIntake::groupId() === null,
            'searchTooShort' => SearchTerm::clean($this->search) !== '' && ! SearchTerm::isLongEnough($this->search),
        ])->title(__('crm.nav.supplier-invoices'));
    }
}
