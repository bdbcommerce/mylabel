<?php

namespace App\Livewire\Crm\Payments;

use App\Enums\PaymentDirection;
use App\Enums\PaymentReviewFlag;
use App\Enums\PaymentStatus;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\Payment;
use App\Models\PaymentAllocation;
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
 * /crm/payments (S11 spec §5, admin + finance): every payment comes from 1C (no "New"). Search from 3 characters
 * (number, 1C number, bank reference, payer name / STIR, company, purpose, an allocated invoice's number), status
 * chips, direction, and the dashed filters Queue · Unallocated (only while the company's credit is above 0, Q12) ·
 * Unknown payer · Needs review · Unlinked outgoing. A row opens the payment page (no quick view, Q11). Newest first.
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    use WithPagination;

    public const FILTERS = ['queue', 'unallocated', 'unknown', 'review', 'unlinked', 'investor'];

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(as: 'dir', except: '')]
    public string $direction = '';

    #[Url(as: 'f', except: '')]
    public string $filter = '';

    #[Url(as: 'company', except: '')]
    public string $company = '';

    public function mount(): void
    {
        $this->authorize('viewAny', Payment::class);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function filterByStatus(string $status): void
    {
        $this->status = PaymentStatus::tryFrom($status)?->value ?? '';
        $this->resetPage();
    }

    public function filterByDirection(string $direction): void
    {
        $this->direction = PaymentDirection::tryFrom($direction)?->value ?? '';
        $this->resetPage();
    }

    public function toggleFilter(string $filter): void
    {
        $this->filter = $this->filter === $filter || ! in_array($filter, self::FILTERS, true) ? '' : $filter;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'status', 'direction', 'filter', 'company');
        $this->resetPage();
    }

    /**
     * @param  Builder<Payment>  $query
     */
    private function applyFilter(Builder $query, string $filter): void
    {
        match ($filter) {
            'queue' => $query->queue(),
            'unallocated' => $query->unallocated(),
            'unknown' => $query->unknownPayer(),
            'review' => $query->needsReview(),
            'unlinked' => $query->unlinkedOutgoing(),
            // S12b spec §3.8: held by the import as "Investor payment?".
            'investor' => $query->where($query->qualifyColumn('review_flag'), PaymentReviewFlag::InvestorPayment),
            default => null,
        };
    }

    /**
     * @return Builder<Payment>
     */
    private function baseQuery(): Builder
    {
        return Payment::query()->when(ctype_digit($this->company), fn (Builder $query) => $query->where('company_id', (int) $this->company));
    }

    /**
     * @return LengthAwarePaginator<int, Payment>
     */
    #[Computed]
    public function payments(): LengthAwarePaginator
    {
        $search = SearchTerm::clean($this->search);

        return $this->baseQuery()
            ->with(['company:id,legal_name,short_name,tax_id', 'refund:id,number,payment_id'])
            ->when(SearchTerm::isLongEnough($search), fn (Builder $query) => SearchTerm::apply($query, $search, fn (Builder $query, string $term) => $query->where(fn (Builder $query) => $query
                ->where('number', 'like', "%{$term}%")
                ->orWhere(fn (Builder $query) => SearchTerm::like($query, 'external_1c_number', $term))
                ->orWhere(fn (Builder $query) => SearchTerm::like($query, 'reference', $term))
                ->orWhere(fn (Builder $query) => SearchTerm::like($query, 'payer_name', $term))
                ->orWhere(fn (Builder $query) => SearchTerm::like($query, 'payer_tax_id', $term))
                ->orWhere(fn (Builder $query) => SearchTerm::like($query, 'purpose', $term))
                ->orWhereIn('company_id', Company::query()->search($term)->select('id'))
                ->orWhereIn('id', PaymentAllocation::query()->where('allocatable_type', (new ClientInvoice)->getMorphClass())
                    ->whereIn('allocatable_id', ClientInvoice::query()->where('number', 'like', "%{$term}%")->select('id'))->select('payment_id')))))
            ->when(PaymentStatus::tryFrom($this->status), fn (Builder $query, PaymentStatus $status) => $query->where('status', $status))
            ->when(PaymentDirection::tryFrom($this->direction), fn (Builder $query, PaymentDirection $direction) => $query->where('direction', $direction))
            ->when($this->filter !== '', fn (Builder $query) => $this->applyFilter($query, $this->filter))
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->paginate(20);
    }

    /**
     * @return array<string, int>
     */
    #[Computed]
    public function filterCounts(): array
    {
        return collect(self::FILTERS)->mapWithKeys(fn (string $filter): array => [$filter => $this->baseQuery()->tap(fn (Builder $query) => $this->applyFilter($query, $filter))->count()])->all();
    }

    public function render(): View
    {
        return view('livewire.crm.payments.index', [
            'statuses' => PaymentStatus::cases(),
            'searchTooShort' => SearchTerm::clean($this->search) !== '' && ! SearchTerm::isLongEnough($this->search),
        ])->title(__('crm.nav.payments'));
    }
}
