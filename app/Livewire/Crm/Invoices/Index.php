<?php

namespace App\Livewire\Crm\Invoices;

use App\Enums\ClientInvoiceStatus;
use App\Livewire\Crm\Concerns\CreatesClientInvoices;
use App\Livewire\Crm\Concerns\FiltersBySyncState;
use App\Livewire\Crm\Invoices\Concerns\InvoicePanelActions;
use App\Models\ClientInvoice;
use App\Services\Documents\InvoiceBilling;
use App\Services\Search\SearchTerm;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * /crm/invoices (S11 spec §1, §3.1): search from 3 characters (CRM / 1C number, client name or STIR, order and
 * delivery number), status chips plus the Overdue / 1C problem / Waiting for 1C filters, and for admin / finance the
 * "To be invoiced" queue (?f=to_bill, Q2) with Create invoice per row. Drafts first (newest), then by issue date,
 * newest first; the quick view ?invoice= reuses the page panel. Scope: ClientInvoice::visibleTo().
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    use CreatesClientInvoices, FiltersBySyncState;
    use InvoicePanelActions;
    use WithPagination;

    public const FILTERS = ['overdue', '1c_problem', '1c_waiting', 'e_rejected'];

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(as: 'f', except: '')]
    public string $filter = '';

    #[Url(as: 'company', except: '')]
    public string $company = '';

    #[Url(as: 'invoice', history: true, except: '')]
    public string $selected = '';

    public function mount(): void
    {
        $this->authorize('viewAny', ClientInvoice::class);

        if ($this->filter === 'to_bill' && ! $this->canManage()) {
            $this->filter = '';
        }
    }

    #[Computed]
    public function canManage(): bool
    {
        return auth()->user()->can('client-invoices.manage');
    }

    /**
     * @return list<string>
     */
    public function filters(): array
    {
        return $this->canManage() ? ['to_bill', ...self::FILTERS] : self::FILTERS;
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function filterByStatus(string $status): void
    {
        $this->status = ClientInvoiceStatus::tryFrom($status)?->value ?? '';

        if ($this->filter === 'to_bill') {
            $this->filter = '';
        }

        $this->resetPage();
    }

    public function toggleFilter(string $filter): void
    {
        $this->filter = $this->filter === $filter || ! in_array($filter, $this->filters(), true) ? '' : $filter;

        if ($this->filter === 'to_bill') {
            $this->status = '';
        }

        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'status', 'filter', 'company');
        $this->resetPage();
    }

    public function openInvoice(string $invoiceId): void
    {
        $this->selected = $invoiceId;
        $this->notice = null;
        $this->resetErrorBag('transition');
        unset($this->selectedInvoice);
    }

    public function closeInvoice(): void
    {
        $this->selected = '';
        $this->notice = null;
        unset($this->selectedInvoice);
    }

    #[Computed]
    public function selectedInvoice(): ?ClientInvoice
    {
        if ($this->selected === '') {
            return null;
        }

        return ClientInvoice::query()->visibleTo(auth()->user())->with([...Show::RELATIONS, 'allocations.payment', 'allocations.creator', 'statusHistory.user:id,name'])->find($this->selected);
    }

    protected function panelInvoice(): ?ClientInvoice
    {
        return $this->selectedInvoice;
    }

    protected function afterInvoiceAction(): void
    {
        unset($this->selectedInvoice, $this->invoices);
    }

    protected function afterInvoiceDeleted(ClientInvoice $invoice): void
    {
        $this->selected = '';
        $this->notice = __('invoices.delete.flash');
        unset($this->selectedInvoice, $this->invoices);
    }

    /**
     * @return Builder<ClientInvoice>
     */
    private function baseQuery(): Builder
    {
        return ClientInvoice::query()->visibleTo(auth()->user())
            ->when(ctype_digit($this->company), fn (Builder $query) => $query->where('company_id', (int) $this->company));
    }

    /**
     * @return LengthAwarePaginator<int, ClientInvoice>
     */
    #[Computed]
    public function invoices(): LengthAwarePaginator
    {
        $search = SearchTerm::clean($this->search);

        return $this->baseQuery()
            // payment_terms_days of both: a draft's due date is projected from them (ClientInvoice::effectiveDueDate()).
            ->with(['company:id,legal_name,short_name,tax_id,payment_terms_days', 'order:id,number,manager_id,created_by,payment_terms_days,external_1c_id', 'delivery:id,number,external_1c_id,assigned_user_id,status,delivered_at,cancelled_at', 'delivery.currentEDocuments', 'currentEDocuments', 'serviceTicket:id,number,manager_id,created_by,company_id,external_1c_id,sync_state'])
            ->when(SearchTerm::isLongEnough($search), fn (Builder $query) => SearchTerm::apply($query, $search, fn (Builder $query, string $term) => $query->listSearch($term)))
            ->when(ClientInvoiceStatus::tryFrom($this->status), fn (Builder $query, ClientInvoiceStatus $status) => $query->where('status', $status))
            ->when($this->filter === 'overdue', fn (Builder $query) => $query->overdue())
            ->when($this->filter === '1c_problem', fn (Builder $query) => $query->oneCProblem())
            ->when($this->filter === '1c_waiting', fn (Builder $query) => $query->oneCWaiting())
            ->when($this->filter === 'e_rejected', fn (Builder $query) => $query->eDocumentRejected())
            ->orderByRaw("case when status = 'draft' then 0 else 1 end")
            ->orderByRaw('coalesce(issued_at, created_at) desc')
            ->orderByDesc('id')
            ->tap(fn ($query) => $this->applySyncFilter($query))->paginate(15);
    }

    /**
     * @return array<string, int>
     */
    #[Computed]
    public function filterCounts(): array
    {
        $counts = [
            'overdue' => $this->baseQuery()->overdue()->count(),
            '1c_problem' => $this->baseQuery()->oneCProblem()->count(),
            '1c_waiting' => $this->baseQuery()->oneCWaiting()->count(),
            'e_rejected' => $this->baseQuery()->eDocumentRejected()->count(),
        ];

        return $this->canManage() ? ['to_bill' => $this->queue->count(), ...$counts] : $counts;
    }

    /**
     * The "To be invoiced" queue (admin, finance).
     *
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function queue(): Collection
    {
        return $this->canManage() ? app(InvoiceBilling::class)->queue() : collect();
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
        unset($this->selectedInvoice);

        return view('livewire.crm.invoices.index', [
            'statuses' => ClientInvoiceStatus::cases(),
            'searchTooShort' => SearchTerm::clean($this->search) !== '' && ! SearchTerm::isLongEnough($this->search),
            'showQueue' => $this->filter === 'to_bill' && $this->canManage(),
        ])->title(__('crm.nav.invoices'));
    }
}
