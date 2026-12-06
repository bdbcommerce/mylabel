<?php

namespace App\Livewire\Crm\Service\Tickets;

use App\Livewire\Crm\Concerns\CreatesClientInvoices;
use App\Livewire\Crm\Concerns\FiltersBySyncState;
use App\Livewire\Crm\Service\Concerns\ServiceTicketActions;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\Equipment;
use App\Models\Product;
use App\Models\ServiceTicket;
use App\Models\User;
use App\Services\Search\CrmSearch;
use App\Services\Search\SearchTerm;
use App\Services\ServiceTickets\ServiceQueues;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * /crm/service-tickets (S14 spec screen 2): chips (toggle buttons, ?f=, one at a time; default C8: technical service
 * "Mening", others "Ochiq"), search from 3 characters (SRV number, serial, product / SKU, client / STIR, contact phone
 * when phone-like), cards below 56rem of list width, a quick view (?ticket=) with facts and the next command, and a
 * 30 s refresh while an open chip is shown (C23). Sales managers see their own clients' tickets (scope).
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    use CreatesClientInvoices, FiltersBySyncState;
    use ServiceTicketActions;
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'f')]
    public string $filter = '';

    #[Url(as: 'ticket', history: true, except: '')]
    public string $selected = '';

    public function mount(): void
    {
        abort_unless(auth()->user()->can('viewAny', ServiceTicket::class), 404);

        if (! in_array($this->filter, ServiceQueues::chipsFor(auth()->user()), true)) {
            $this->filter = ServiceQueues::defaultChip(auth()->user());
        }
    }

    /**
     * A 1C state shows closed tickets too (only a closed ticket's parts go to 1C): the queue chip moves to "All".
     */
    protected function syncSelected(string $sync): void
    {
        $this->filter = 'all';
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function setFilter(string $filter): void
    {
        $this->filter = in_array($filter, ServiceQueues::chipsFor(auth()->user()), true) ? $filter : ServiceQueues::defaultChip(auth()->user());
        $this->resetPage();
    }

    public function openTicket(string $ticketId): void
    {
        $this->selected = $ticketId;
        $this->notice = null;
        $this->resetErrorBag('transition');
        unset($this->selectedTicket);
    }

    public function closeTicket(): void
    {
        $this->selected = '';
        $this->notice = null;
        unset($this->selectedTicket);
    }

    #[Computed]
    public function selectedTicket(): ?ServiceTicket
    {
        if ($this->selected === '') {
            return null;
        }

        return ServiceTicket::query()->visibleTo(auth()->user())
            ->with(['company' => fn ($query) => $query->withTrashed(), 'contact', 'technician', 'equipment.product', 'items', 'sourceGoodsReceipt'])
            ->find($this->selected);
    }

    protected function panelTicket(): ?ServiceTicket
    {
        return $this->selectedTicket;
    }

    protected function afterPanelAction(): void
    {
        unset($this->selectedTicket, $this->tickets);
    }

    /**
     * @return LengthAwarePaginator<int, ServiceTicket>
     */
    #[Computed]
    public function tickets(): LengthAwarePaginator
    {
        $user = auth()->user();
        $search = SearchTerm::clean($this->search);
        $query = ServiceTicket::query()->visibleTo($user)
            ->with([
                'company' => fn ($query) => $query->withTrashed()->select('id', 'legal_name', 'short_name', 'tax_id', 'status', 'external_1c_id'),
                'contact:id,name,phone', 'technician:id,name', 'creator:id,name', 'equipment.product:id,name,sku', 'items:id,service_ticket_id,short_since',
                'sourceGoodsReceipt:id,number',
            ])
            ->when(SearchTerm::isLongEnough($search), fn (Builder $query) => self::search($query, $search));

        return $this->applySyncFilter(ServiceQueues::order(ServiceQueues::chip($query, $this->filter, $user), $this->filter))->paginate(20);
    }

    /**
     * @param  Builder<ServiceTicket>  $query
     */
    public static function search(Builder $query, string $search): void
    {
        $phone = CrmSearch::looksLikePhone($search) ? preg_replace('/\D+/', '', $search) : null;

        SearchTerm::apply($query, $search, fn (Builder $query, string $term) => $query->where(fn (Builder $query) => $query
            ->where('number', 'like', "%{$term}%")
            ->orWhereIn('equipment_id', Equipment::query()->where(function (Builder $units) use ($term): void {
                SearchTerm::like($units, 'serial_normalized', mb_strtolower($term));
                SearchTerm::like($units, 'model_text', $term, or: true);
                $units->orWhereIn('product_id', Product::query()->where(function (Builder $products) use ($term): void {
                    SearchTerm::like($products, 'name', $term);
                    SearchTerm::like($products, 'sku', $term, or: true);
                })->select('id'));
            })->select('id'))
            ->orWhereIn('company_id', Company::query()->withTrashed()->search($term)->select('id'))
            ->when($phone !== null && strlen($phone) >= 5, fn (Builder $query) => $query->orWhereIn('contact_id', User::query()->where('phone', 'like', "%{$phone}%")->select('id')))));
    }

    /**
     * Companies with an overdue invoice among the page's tickets (the "Muddati oʻtgan qarz" flag), one query.
     *
     * @return list<int>
     */
    #[Computed]
    public function overdueCompanies(): array
    {
        $ids = $this->tickets->getCollection()->pluck('company_id')->filter()->unique()->values()->all();

        return $ids === [] ? [] : ClientInvoice::query()->overdue()->whereIn('company_id', $ids)->distinct()->pluck('company_id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * @return array<string, int>
     */
    #[Computed]
    public function chipCounts(): array
    {
        $user = auth()->user();

        return collect(['mine', 'unassigned', 'approval', 'parts_old', 'ready', 'to_invoice', 'overrides'])
            ->filter(fn (string $chip): bool => in_array($chip, ServiceQueues::chipsFor($user), true))
            ->mapWithKeys(fn (string $chip): array => [$chip => ServiceQueues::chip(ServiceTicket::query()->visibleTo($user), $chip, $user)->count()])
            ->all();
    }

    public function render(): View
    {
        $user = auth()->user();

        return view('livewire.crm.service.tickets.index', [
            'chips' => ServiceQueues::chipsFor($user),
            'refresh' => ! in_array($this->filter, ['closed', 'cancelled', 'all'], true),
            'searchTooShort' => SearchTerm::clean($this->search) !== '' && ! SearchTerm::isLongEnough($this->search),
        ])->title(__('crm.nav.service-tickets'));
    }
}
