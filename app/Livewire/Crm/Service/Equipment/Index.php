<?php

namespace App\Livewire\Crm\Service\Equipment;

use App\Enums\EquipmentOrigin;
use App\Enums\EquipmentStatus;
use App\Enums\ServiceTicketStatus;
use App\Enums\ServiceTicketType;
use App\Models\Company;
use App\Models\Equipment;
use App\Models\Product;
use App\Models\ServiceTicket;
use App\Models\User;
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
 * /crm/equipment (S14 spec screen 12, Q9): the register for every equipment.view role (no own-client scope); no create
 * button (units come from receipts, deliveries and intake). Chips (?f=) + an origin filter in the URL, search from 3
 * characters (serial contains, product / SKU, owner name / STIR). Investor-only owners are hidden as everywhere.
 * "Failed test" and "Serial conflict" chips only for those who decide them (equipment.manage).
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    use WithPagination;

    public const CHIPS = ['all', 'in_stock', 'reserved', 'sold', 'under_warranty', 'warranty_ended', 'test_failed', 'test_waiting', 'conflict', 'written_off'];

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'f', except: 'all')]
    public string $filter = 'all';

    #[Url(as: 'origin', except: '')]
    public string $origin = '';

    public function mount(): void
    {
        abort_unless(auth()->user()->can('equipment.view'), 403);

        if (! in_array($this->filter, self::chipsFor(auth()->user()), true)) {
            $this->filter = 'all';
        }
    }

    /**
     * @return list<string>
     */
    public static function chipsFor(User $user): array
    {
        return array_values(array_filter(self::CHIPS, fn (string $chip): bool => ! in_array($chip, ['test_failed', 'conflict'], true) || $user->can('equipment.manage')));
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedOrigin(): void
    {
        $this->resetPage();
    }

    public function setFilter(string $filter): void
    {
        $this->filter = in_array($filter, self::chipsFor(auth()->user()), true) ? $filter : 'all';
        $this->resetPage();
    }

    /**
     * @param  Builder<Equipment>  $query
     * @return Builder<Equipment>
     */
    public static function chip(Builder $query, string $chip): Builder
    {
        $today = today()->toDateString();

        return match ($chip) {
            'in_stock' => $query->where('status', EquipmentStatus::InStock),
            'reserved' => $query->where('status', EquipmentStatus::Reserved),
            'sold' => $query->where('status', EquipmentStatus::Sold),
            'under_warranty' => $query->whereNotNull('warranty_until')->where('warranty_until', '>=', $today),
            'warranty_ended' => $query->whereNotNull('warranty_until')->where('warranty_until', '<', $today),
            'test_failed' => $query->where('status', EquipmentStatus::Reserved)->whereNotNull('test_failed_at')->whereNull('test_decision'),
            'test_waiting' => $query->whereIn('id', ServiceTicket::query()->where('type', ServiceTicketType::PreSale)->whereIn('status', ServiceTicketStatus::open())->whereNotNull('equipment_id')->select('equipment_id')),
            'conflict' => $query->whereNotNull('serial_conflict_kind'),
            'written_off' => $query->where('status', EquipmentStatus::WrittenOff),
            default => $query,
        };
    }

    /**
     * @return LengthAwarePaginator<int, Equipment>
     */
    #[Computed]
    public function units(): LengthAwarePaginator
    {
        $user = auth()->user();
        $search = SearchTerm::clean($this->search);

        return self::chip(Equipment::query(), $this->filter)
            ->where(fn (Builder $query) => $query->whereNull('company_id')->orWhereIn('company_id', Company::query()->withTrashed()->visibleTo($user)->select('id')))
            ->when(EquipmentOrigin::tryFrom($this->origin), fn (Builder $query, EquipmentOrigin $origin) => $query->where('origin', $origin))
            ->when(SearchTerm::isLongEnough($search), fn (Builder $query) => SearchTerm::apply($query, $search, fn (Builder $query, string $term) => $query->where(function (Builder $query) use ($term): void {
                SearchTerm::like($query, 'serial_normalized', mb_strtolower($term));
                SearchTerm::like($query, 'model_text', $term, or: true);
                $query->orWhereIn('product_id', Product::query()->withTrashed()->where(function (Builder $products) use ($term): void {
                    SearchTerm::like($products, 'name', $term);
                    SearchTerm::like($products, 'sku', $term, or: true);
                })->select('id'))
                    ->orWhereIn('company_id', Company::query()->withTrashed()->search($term)->select('id'));
            })))
            ->with([
                'product:id,name,sku', 'company' => fn ($query) => $query->withTrashed()->select('id', 'legal_name', 'short_name'),
                'latestServiceTicket', 'deliveryItem.delivery:id,number', 'goodsReceiptItem.goodsReceipt:id,number',
            ])
            ->latest('updated_at')
            ->paginate(25);
    }

    public function render(): View
    {
        return view('livewire.crm.service.equipment.index', [
            'chips' => self::chipsFor(auth()->user()),
            'failedCount' => auth()->user()->can('equipment.manage') ? self::chip(Equipment::query(), 'test_failed')->count() : 0,
            'origins' => EquipmentOrigin::cases(),
            'searchTooShort' => SearchTerm::clean($this->search) !== '' && ! SearchTerm::isLongEnough($this->search),
        ])->title(__('crm.nav.equipment'));
    }
}
