<?php

namespace App\Livewire\Crm\Investments;

use App\Enums\InvestmentCarryKind;
use App\Enums\InvestmentCarryStatus;
use App\Livewire\Crm\Investments\Concerns\RunsInvestmentActions;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentCarryItem;
use App\Models\InvestmentCarryWriteoff;
use App\Services\Investments\InvestmentQueues;
use App\Services\Investments\InvestmentWriteoffs;
use App\Services\Search\SearchTerm;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Attributes\Validate;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * /crm/investments/carry-items (S12b spec §3.4, Q8): every carry item across investors. Chips: open · aged (finance's
 * queue) · write-off waiting (admin's queue) · recognised · written off · taken over; kind select; search by product
 * name / SKU or IA number. Row ⋮: propose a write-off (finance, open items), approve / reject (admin, not own
 * proposal); the waiting proposal takes an optional document.
 */
#[Layout('layouts::crm')]
class CarryItems extends Component
{
    use RunsInvestmentActions, WithFileUploads, WithPagination;

    public const CHIPS = ['open', 'aged', 'proposed', 'recognised', 'written_off', 'taken_over'];

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'f', except: '')]
    public string $chip = '';

    #[Url(except: '')]
    public string $kind = '';

    #[Url(as: 'ia', except: '')]
    public string $agreementFilter = '';

    /**
     * One upload slot per waiting proposal (design review Minor 5), keyed by write-off id.
     *
     * @var array<int|string, TemporaryUploadedFile|null>
     */
    #[Validate(['documents.*' => 'nullable|file|max:10240'])]
    public array $documents = [];

    public function mount(): void
    {
        $this->guardInvestments();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function filterBy(string $chip): void
    {
        $this->chip = $this->chip === $chip || ! in_array($chip, self::CHIPS, true) ? '' : $chip;
        $this->resetPage();
    }

    public function propose(InvestmentWriteoffs $writeoffs, int $itemId, string $reason = '', string $text = ''): ?string
    {
        $item = InvestmentCarryItem::query()->findOrFail($itemId);

        return $this->attempt(function () use ($writeoffs, $item, $reason, $text): string {
            $writeoffs->propose($item, auth()->user(), $reason, $text);

            return __('investments_ui.flash.proposed');
        });
    }

    public function approveWriteoff(InvestmentWriteoffs $writeoffs, int $writeoffId): ?string
    {
        $writeoff = InvestmentCarryWriteoff::query()->findOrFail($writeoffId);

        return $this->attempt(fn (): string => tap(__('investments_ui.flash.writeoff_approved'), fn () => $writeoffs->approve($writeoff, auth()->user())));
    }

    public function rejectWriteoff(InvestmentWriteoffs $writeoffs, int $writeoffId, string $reason = ''): ?string
    {
        $writeoff = InvestmentCarryWriteoff::query()->findOrFail($writeoffId);

        return $this->attempt(fn (): string => tap(__('investments_ui.flash.writeoff_rejected'), fn () => $writeoffs->reject($writeoff, auth()->user(), $reason)));
    }

    public function saveDocument(InvestmentWriteoffs $writeoffs, int $writeoffId): ?string
    {
        $this->validateOnly("documents.{$writeoffId}");
        $writeoff = InvestmentCarryWriteoff::query()->findOrFail($writeoffId);
        $file = $this->documents[$writeoffId] ?? null;

        if (! $file instanceof TemporaryUploadedFile) {
            return null;
        }

        return $this->attempt(function () use ($writeoffs, $writeoff, $file, $writeoffId): string {
            $writeoffs->attachDocument($writeoff, auth()->user(), $file);
            unset($this->documents[$writeoffId]);

            return __('investments_ui.flash.file_saved');
        });
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'chip', 'kind', 'agreementFilter');
        $this->resetPage();
    }

    /**
     * Agreements holding or having held carry items (the agreement / investor select).
     *
     * @return Collection<int, InvestmentAgreement>
     */
    #[Computed]
    public function agreements(): Collection
    {
        return InvestmentAgreement::query()->whereIn('id', InvestmentCarryItem::query()->select('from_agreement_id'))
            ->with('company:id,legal_name,short_name')->orderBy('number')->get(['id', 'number', 'company_id']);
    }

    /**
     * @param  Builder<InvestmentCarryItem>  $query
     */
    private static function applyChip(Builder $query, string $chip): void
    {
        match ($chip) {
            'open' => $query->where('status', InvestmentCarryStatus::Open),
            'aged' => InvestmentQueues::agedWithoutProposal($query),
            'proposed' => InvestmentQueues::proposed($query),
            'recognised' => $query->where('status', InvestmentCarryStatus::Recognised),
            'written_off' => $query->where('status', InvestmentCarryStatus::WrittenOff),
            'taken_over' => $query->where('status', InvestmentCarryStatus::TakenOver),
            default => null,
        };
    }

    /**
     * @return LengthAwarePaginator<int, InvestmentCarryItem>
     */
    #[Computed]
    public function items(): LengthAwarePaginator
    {
        $search = SearchTerm::clean($this->search);

        return InvestmentCarryItem::query()
            ->with(['product:id,name,sku', 'fromAgreement:id,number,company_id', 'fromAgreement.company:id,legal_name,short_name', 'toAgreement:id,number',
                'writeoffs' => fn ($query) => $query->latest('id'), 'clientInvoice:id,number,due_date,status'])
            ->when(SearchTerm::isLongEnough($search), fn (Builder $query) => SearchTerm::apply($query, $search, fn (Builder $query, string $term) => $query->where(fn (Builder $query) => $query
                ->whereHas('product', fn (Builder $query) => $query->where(fn (Builder $query) => SearchTerm::like($query, 'name', $term))->orWhere('sku', 'like', "%{$term}%"))
                ->orWhereHas('fromAgreement', fn (Builder $query) => $query->where('number', 'like', "%{$term}%"))
                ->orWhereHas('toAgreement', fn (Builder $query) => $query->where('number', 'like', "%{$term}%")))))
            ->when($this->chip !== '', fn (Builder $query) => self::applyChip($query, $this->chip))
            ->when(InvestmentCarryKind::tryFrom($this->kind), fn (Builder $query, InvestmentCarryKind $kind) => $query->where('kind', $kind))
            ->when($this->agreementFilter !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query->where('from_agreement_id', $this->agreementFilter)->orWhere('to_agreement_id', $this->agreementFilter)))
            ->when(in_array($this->chip, ['aged', 'proposed'], true), fn (Builder $query) => $query->oldest('received_at'), fn (Builder $query) => $query->latest('id'))
            ->paginate(25);
    }

    /**
     * @return array<string, int>
     */
    #[Computed]
    public function counts(): array
    {
        return collect(self::CHIPS)->mapWithKeys(fn (string $chip): array => [$chip => InvestmentCarryItem::query()->tap(fn ($query) => self::applyChip($query, $chip))->count()])->all();
    }

    protected function afterInvestmentAction(): void
    {
        unset($this->items, $this->counts);
    }

    public function render(): View
    {
        return view('livewire.crm.investments.carry-items')->title(__('investments_ui.subnav.carry'));
    }
}
