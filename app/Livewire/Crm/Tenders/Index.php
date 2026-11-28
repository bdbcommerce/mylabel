<?php

namespace App\Livewire\Crm\Tenders;

use App\Enums\TenderStatus;
use App\Models\DocumentStatusHistory;
use App\Models\Order;
use App\Models\Task;
use App\Models\Tender;
use App\Services\Search\SearchTerm;
use App\Services\Tenders\TenderQueues;
use App\Services\Tenders\TenderView;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * /crm/tenders (S15 spec screen 2): chips (?f=, one at a time, default Faol = preparing + submitted by deadline, D4),
 * search from 3 characters over title, lot no., platform and client name / STIR (Tender::listSearch() with the
 * SearchTerm spellings), cards below 56rem of list width, and a quick view (?tender=, facts + Ochish only, D5).
 * Admin sees all; a sales manager the tenders they manage or created; everyone else 404.
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'f', except: 'active')]
    public string $filter = 'active';

    #[Url(as: 'tender', history: true, except: '')]
    public string $selected = '';

    public function mount(): void
    {
        abort_unless(auth()->user()->can('viewAny', Tender::class), 404);

        if (! in_array($this->filter, TenderQueues::chipsFor(auth()->user()), true)) {
            $this->filter = 'active';
        }
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function setFilter(string $filter): void
    {
        $this->filter = in_array($filter, TenderQueues::chipsFor(auth()->user()), true) ? $filter : 'active';
        $this->resetPage();
    }

    public function clearSearch(): void
    {
        $this->search = '';
        $this->resetPage();
    }

    public function openTender(string $tenderId): void
    {
        $this->selected = ctype_digit($tenderId) ? $tenderId : '';
        unset($this->selectedTender);
    }

    public function closeTender(): void
    {
        $this->selected = '';
        unset($this->selectedTender);
    }

    #[Computed]
    public function selectedTender(): ?Tender
    {
        if ($this->selected === '' || ! ctype_digit($this->selected)) {
            return null;
        }

        return Tender::query()->visibleTo(auth()->user())
            ->with(['company' => fn ($query) => $query->withTrashed(), 'manager:id,name', 'offer' => fn ($query) => $query->withTrashed()->with(['manager:id,name', 'creator:id,name'])])
            ->withCount('attachments')
            ->find((int) $this->selected);
    }

    /**
     * @return LengthAwarePaginator<int, Tender>
     */
    #[Computed]
    public function tenders(): LengthAwarePaginator
    {
        $user = auth()->user();
        $search = SearchTerm::clean($this->search);
        $query = Tender::query()->visibleTo($user)
            ->with([
                'company' => fn ($query) => $query->withTrashed()->select('id', 'legal_name', 'short_name', 'tax_id'),
                'manager' => fn ($query) => $query->select('id', 'name')->with('roles:id,name'),
                'offer' => fn ($query) => $query->withTrashed()->select('id', 'number', 'status', 'total', 'valid_until', 'manager_id', 'created_by', 'deleted_at'),
            ])
            ->when(SearchTerm::isLongEnough($search), fn (Builder $query) => SearchTerm::apply($query, $search, fn (Builder $query, string $term) => $query->listSearch($term)));

        return TenderQueues::chip($query, $this->filter, $user)->paginate(20);
    }

    /**
     * Orders of the page's offers (one query), keyed by offer id.
     *
     * @return Collection<string, Order>
     */
    #[Computed]
    public function orders(): Collection
    {
        $offerIds = $this->tenders->getCollection()->pluck('offer_id')->filter()->unique()->values()->all();

        return $offerIds === [] ? collect() : Order::withTrashed()->whereIn('offer_id', $offerIds)->get(['id', 'number', 'status', 'offer_id', 'manager_id', 'created_by', 'deleted_at'])->keyBy('offer_id');
    }

    /**
     * Won tenders of the page won after their offer expired (one query).
     *
     * @return list<int>
     */
    #[Computed]
    public function wonAfterExpiry(): array
    {
        $ids = $this->tenders->getCollection()->where('status', TenderStatus::Won)->modelKeys();

        if ($ids === []) {
            return [];
        }

        return DocumentStatusHistory::query()
            ->where('documentable_type', (new Tender)->getMorphClass())->whereIn('documentable_id', $ids)
            ->whereNull('event')->where('to_status', TenderStatus::Won->value)->get(['documentable_id', 'meta'])
            ->filter(fn ($entry): bool => (bool) ($entry->meta['won_after_expiry'] ?? false))
            ->pluck('documentable_id')->map(fn ($id): int => (int) $id)->values()->all();
    }

    /**
     * When each submitted tender of the page was marked submitted (its latest preparing → submitted row; one query).
     *
     * @return array<int, Carbon>
     */
    #[Computed]
    public function submittedAt(): array
    {
        $ids = $this->tenders->getCollection()->where('status', TenderStatus::Submitted)->modelKeys();

        if ($ids === []) {
            return [];
        }

        return DocumentStatusHistory::query()
            ->where('documentable_type', (new Tender)->getMorphClass())->whereIn('documentable_id', $ids)
            ->where('to_status', TenderStatus::Submitted->value)->orderBy('id')->get(['documentable_id', 'created_at'])
            ->mapWithKeys(fn ($entry): array => [(int) $entry->documentable_id => $entry->created_at])->all();
    }

    /**
     * @return array<string, int>
     */
    #[Computed]
    public function chipCounts(): array
    {
        $user = auth()->user();

        return collect(['active', 'due_soon', 'overdue', 'manager_inactive'])
            ->filter(fn (string $chip): bool => in_array($chip, TenderQueues::chipsFor($user), true))
            ->mapWithKeys(fn (string $chip): array => [$chip => TenderQueues::chip(Tender::query()->visibleTo($user), $chip, $user, ordered: false)->count()])
            ->all();
    }

    public function render(): View
    {
        $user = auth()->user();
        $tender = $this->selectedTender;

        return view('livewire.crm.tenders.index', [
            'chips' => TenderQueues::chipsFor($user),
            'searchTooShort' => SearchTerm::clean($this->search) !== '' && ! SearchTerm::isLongEnough($this->search),
            'searching' => SearchTerm::isLongEnough(SearchTerm::clean($this->search)),
            'quick' => $tender === null ? null : [
                'order' => $tender->offer_id === null ? null : Order::withTrashed()->where('offer_id', $tender->offer_id)->first(),
                'accepted' => TenderQueues::acceptedOrder($tender),
                'openTasks' => Task::query()->active()->where('taskable_type', $tender->getMorphClass())->where('taskable_id', (string) $tender->id)->count(),
            ],
            'view' => TenderView::class,
        ])->title(__('crm.nav.tenders'));
    }
}
