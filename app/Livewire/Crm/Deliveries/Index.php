<?php

namespace App\Livewire\Crm\Deliveries;

use App\Enums\DeliveryMethod;
use App\Enums\DeliveryStatus;
use App\Livewire\Crm\Concerns\CreatesClientInvoices;
use App\Livewire\Crm\Concerns\FiltersBySyncState;
use App\Livewire\Crm\Deliveries\Concerns\DeliveryPanelActions;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\Order;
use App\Services\Search\SearchTerm;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * /crm/deliveries (S10, spec .claude/crm/deliveries.html §3.1/§3.2). Staff with deliveries.manage get the list:
 * search from 3 characters (delivery / order number, client name or STIR, tracking), status chips, the No courier /
 * Today / 1C problem filters (all in the URL), sorted by planned date (none last) then newest; a row opens the
 * quick view ?delivery=. A courier (no deliveries.manage) gets the courier layout of the same route: their pending
 * deliveries first, then those completed or cancelled in the last 30 days (Delivery::visibleTo()). No money.
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    use CreatesClientInvoices, FiltersBySyncState;
    use DeliveryPanelActions;
    use WithPagination;

    public const FILTERS = ['no_courier', 'today', '1c_problem', 'e_rejected'];

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(as: 'f', except: '')]
    public string $filter = '';

    #[Url(as: 'delivery', history: true, except: '')]
    public string $selected = '';

    public function mount(): void
    {
        $this->authorize('viewAny', Delivery::class);
    }

    #[Computed]
    public function isCourier(): bool
    {
        return ! auth()->user()->can('deliveries.manage');
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function filterByStatus(string $status): void
    {
        $this->status = DeliveryStatus::tryFrom($status)?->value ?? '';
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

    public function openDelivery(string $deliveryId): void
    {
        $this->selected = $deliveryId;
        $this->notice = null;
        $this->resetErrorBag('transition');
        unset($this->selectedDelivery);
    }

    public function closeDelivery(): void
    {
        $this->selected = '';
        $this->notice = null;
        unset($this->selectedDelivery);
    }

    #[Computed]
    public function selectedDelivery(): ?Delivery
    {
        if ($this->selected === '' || $this->isCourier) {
            return null;
        }

        return Delivery::query()->visibleTo(auth()->user())->with(Show::RELATIONS)->find($this->selected);
    }

    protected function panelDelivery(): ?Delivery
    {
        return $this->selectedDelivery;
    }

    /**
     * @return LengthAwarePaginator<int, Delivery>
     */
    #[Computed]
    public function deliveries(): LengthAwarePaginator
    {
        $search = SearchTerm::clean($this->search);

        return Delivery::query()
            ->visibleTo(auth()->user())
            ->with(['order:id,number,external_1c_id', 'company:id,legal_name,short_name,tax_id', 'courier', 'currentEDocuments'])
            ->when(SearchTerm::isLongEnough($search), fn (Builder $query) => SearchTerm::apply($query, $search, fn (Builder $query, string $term) => $query->where(fn (Builder $query) => $query
                ->where('number', 'like', "%{$term}%")
                ->orWhere(fn (Builder $query) => SearchTerm::like($query, 'tracking_no', $term))
                ->orWhereIn('order_id', Order::query()->where('number', 'like', "%{$term}%")->select('id'))
                ->orWhereIn('company_id', Company::query()->search($term)->select('id')))))
            ->when(DeliveryStatus::tryFrom($this->status), fn (Builder $query, DeliveryStatus $status) => $query->where('status', $status))
            ->when($this->filter === 'no_courier', fn (Builder $query) => self::withoutCourier($query))
            ->when($this->filter === 'today', fn (Builder $query) => $query->where('status', DeliveryStatus::Pending)->where('planned_at', '<', today()->addDay()))
            ->when($this->filter === '1c_problem', fn (Builder $query) => $query->oneCProblem())
            ->when($this->filter === 'e_rejected', fn (Builder $query) => $query->withRejectedEDocument())
            ->orderByRaw('case when planned_at is null then 1 else 0 end')
            ->orderBy('planned_at')
            ->latest()
            ->tap(fn ($query) => $this->applySyncFilter($query))->paginate(15);
    }

    /**
     * Own-courier or carrier deliveries still pending with no courier, or a courier who lost the delivery role (F21).
     *
     * @param  Builder<Delivery>  $query
     */
    public static function withoutCourier(Builder $query): void
    {
        $query->where('status', DeliveryStatus::Pending)
            ->where('method', '!=', DeliveryMethod::Pickup)
            ->where(fn (Builder $query) => $query->whereNull('assigned_user_id')
                ->orWhereDoesntHave('courier', fn (Builder $users) => $users->permission('deliveries.update-status')));
    }

    /**
     * The courier layout: pending first (planned date, then created), then the last 30 days' completed / cancelled.
     *
     * @return array{pending: Collection<int, Delivery>, recent: Collection<int, Delivery>}
     */
    #[Computed]
    public function courierDeliveries(): array
    {
        $all = Delivery::query()->visibleTo(auth()->user())->with(['company:id,legal_name,short_name', 'items.orderItem:id,unit'])->get();

        return [
            'pending' => $all->where('status', DeliveryStatus::Pending)
                ->sortBy(fn (Delivery $delivery): string => ($delivery->planned_at?->format('YmdHi') ?? '9').$delivery->created_at->format('YmdHis'))->values(),
            'recent' => $all->where('status', '!=', DeliveryStatus::Pending)
                ->sortByDesc(fn (Delivery $delivery): string => ($delivery->delivered_at ?? $delivery->cancelled_at ?? $delivery->updated_at)->format('YmdHis'))->values(),
        ];
    }

    /**
     * @return array<string, int>
     */
    #[Computed]
    public function filterCounts(): array
    {
        $base = fn (): Builder => Delivery::query()->visibleTo(auth()->user());

        return [
            'no_courier' => $base()->tap(fn (Builder $query) => self::withoutCourier($query))->count(),
            'today' => $base()->where('status', DeliveryStatus::Pending)->where('planned_at', '<', today()->addDay())->count(),
            '1c_problem' => $base()->oneCProblem()->count(),
            'e_rejected' => $base()->withRejectedEDocument()->count(),
        ];
    }

    protected function afterPanelAction(): void
    {
        unset($this->selectedDelivery, $this->deliveries);
    }

    /**
     * ?sync= from the sync page opens this list's own 1C chip (pressed, and it clears it).
     *
     * @return array<string, array<string, string>>
     */
    protected function syncAliases(): array
    {
        return ['problem' => ['filter' => '1c_problem', 'status' => '']];
    }

    public function render(): View
    {
        unset($this->selectedDelivery);

        return view($this->isCourier ? 'livewire.crm.deliveries.courier' : 'livewire.crm.deliveries.index', [
            'statuses' => DeliveryStatus::cases(),
            'searchTooShort' => SearchTerm::clean($this->search) !== '' && ! SearchTerm::isLongEnough($this->search),
        ])->title($this->isCourier ? __('deliveries.ui.courier_title') : __('crm.nav.deliveries'));
    }
}
