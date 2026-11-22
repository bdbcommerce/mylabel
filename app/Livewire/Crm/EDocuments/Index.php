<?php

namespace App\Livewire\Crm\EDocuments;

use App\Enums\EDocumentStatus;
use App\Models\ClientInvoice;
use App\Models\Delivery;
use App\Models\EDocument;
use App\Services\Search\SearchTerm;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * /crm/e-documents (S13b review §3, admin + finance): e-documents read from the operator. Chips Unmatched (default) /
 * Rejected / Waiting / Tracking stopped / All, search from 3 characters (number, buyer STIR or name, company). Rows
 * show number, type, date, buyer STIR + company, total, status and the host; a row opens the e-document page, where
 * it is linked or unlinked.
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    use WithPagination;

    public const CHIPS = ['unmatched', 'rejected', 'waiting', 'stopped', 'all'];

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'f', except: 'unmatched')]
    public string $chip = 'unmatched';

    public function mount(): void
    {
        $this->authorize('viewAny', EDocument::class);

        if (! in_array($this->chip, self::CHIPS, true)) {
            $this->chip = 'unmatched';
        }
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function choose(string $chip): void
    {
        $this->chip = in_array($chip, self::CHIPS, true) ? $chip : 'unmatched';
        $this->resetPage();
    }

    /**
     * @param  Builder<EDocument>  $query
     */
    private static function applyChip(Builder $query, string $chip): void
    {
        match ($chip) {
            'unmatched' => $query->unmatched()->where('status', '!=', EDocumentStatus::Cancelled),
            'rejected' => $query->where('status', EDocumentStatus::Rejected),
            'waiting' => $query->tracked(),
            'stopped' => $query->trackingStopped(),
            default => null,
        };
    }

    /**
     * @return LengthAwarePaginator<int, EDocument>
     */
    #[Computed]
    public function documents(): LengthAwarePaginator
    {
        $search = SearchTerm::clean($this->search);

        return EDocument::query()
            ->with(['company:id,legal_name,short_name,tax_id', 'linkable' => fn (MorphTo $morphTo) => $morphTo->morphWith([
                Delivery::class => ['activeInvoice' => fn ($query) => $query->withCount('items')],
                ClientInvoice::class => [],
            ])->morphWithCount([ClientInvoice::class => ['items']])])
            ->when(SearchTerm::isLongEnough($search), fn (Builder $query) => SearchTerm::apply($query, $search, fn (Builder $query, string $term) => $query->listSearch($term)))
            ->tap(fn (Builder $query) => self::applyChip($query, $this->chip))
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->paginate(20);
    }

    /**
     * @return array<string, int>
     */
    #[Computed]
    public function chipCounts(): array
    {
        return collect(self::CHIPS)->reject(fn (string $chip): bool => $chip === 'all')
            ->mapWithKeys(fn (string $chip): array => [$chip => EDocument::query()->tap(fn (Builder $query) => self::applyChip($query, $chip))->count()])
            ->all();
    }

    public function render(): View
    {
        return view('livewire.crm.e-documents.index', [
            'searchTooShort' => SearchTerm::clean($this->search) !== '' && ! SearchTerm::isLongEnough($this->search),
        ])->title(__('crm.nav.e-documents'));
    }
}
