<?php

namespace App\Livewire\Crm\Investments;

use App\Enums\CompanyStatus;
use App\Enums\InvestmentAgreementStatus;
use App\Livewire\Crm\Investments\Concerns\RunsInvestmentActions;
use App\Models\Company;
use App\Models\InvestmentAgreement;
use App\Services\Investments\InvestmentAgreementWorkflow;
use App\Services\Investments\InvestmentFigures;
use App\Services\Investments\InvestmentQueues;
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
 * /crm/investments (S12b spec §3.1): agreements of every investor (admin, finance). Search from 3 characters (IA
 * number, paper number, investor name / STIR / PINFL); status chips incl. "waiting for activation" and run-off; dashed
 * queue chips: settlement due (finance) and awaiting approval (admin). Oldest first in a queue, else newest. "New
 * agreement" (investments.manage) picks an investor and creates the draft.
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    use RunsInvestmentActions, WithPagination;

    public const STATES = ['draft', 'waiting', 'active', 'ended', 'settled', 'run_off', 'closed', 'cancelled'];

    public const QUEUES = ['due', 'awaiting'];

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(as: 'f', except: '')]
    public string $queue = '';

    public string $newInvestor = '';

    public function mount(): void
    {
        $this->guardInvestments();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function filterByStatus(string $status): void
    {
        $this->status = in_array($status, self::STATES, true) ? $status : '';
        $this->queue = '';
        $this->resetPage();
    }

    public function toggleQueue(string $queue): void
    {
        $this->queue = $this->queue === $queue || ! in_array($queue, self::QUEUES, true) ? '' : $queue;
        $this->status = '';
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'status', 'queue');
        $this->resetPage();
    }

    public function createAgreement(InvestmentAgreementWorkflow $workflow): ?string
    {
        $this->guardInvestments();
        $investor = $this->investors()->firstWhere('id', (int) $this->newInvestor);

        if ($investor === null) {
            $this->addError('newInvestor', __('investments_ui.create.pick'));

            return __('investments_ui.create.pick');
        }

        $agreement = null;
        $error = $this->attempt(function () use ($workflow, $investor, &$agreement): void {
            $agreement = $workflow->create($investor, auth()->user());
        });

        if ($error === null && $agreement !== null) {
            $this->redirectRoute('crm.investments.show', $agreement, navigate: false);
        }

        return $error;
    }

    /**
     * Investors a new agreement may be made for: approved, active (not blocked), not archived.
     *
     * @return Collection<int, Company>
     */
    #[Computed]
    public function investors(): Collection
    {
        return Company::query()->where('is_investor', true)->where('status', CompanyStatus::Active)->where('registration_status', 'approved')
            ->orderBy('legal_name')->get(['id', 'legal_name', 'short_name', 'tax_id']);
    }

    /**
     * @param  Builder<InvestmentAgreement>  $query
     */
    private function applyState(Builder $query, string $state): void
    {
        match ($state) {
            'draft' => $query->where('status', InvestmentAgreementStatus::Draft)->whereNull('submitted_at'),
            'waiting' => $query->where('status', InvestmentAgreementStatus::Draft)->whereNotNull('submitted_at'),
            default => $query->where('status', InvestmentAgreementStatus::from($state)),
        };
    }

    /**
     * @return LengthAwarePaginator<int, InvestmentAgreement>
     */
    #[Computed]
    public function agreements(): LengthAwarePaginator
    {
        $search = SearchTerm::clean($this->search);

        return InvestmentAgreement::query()
            ->with(['company:id,legal_name,short_name,tax_id', 'settlements:id,investment_agreement_id,status'])
            ->withSum(['contributions as contributed' => fn ($query) => $query->whereNull('cancelled_at')], 'amount')
            ->when(SearchTerm::isLongEnough($search), fn (Builder $query) => SearchTerm::apply($query, $search, fn (Builder $query, string $term) => $query->where(fn (Builder $query) => $query
                ->where('number', 'like', "%{$term}%")
                ->orWhere(fn (Builder $query) => SearchTerm::like($query, 'paper_number', $term))
                ->orWhereIn('company_id', Company::query()->search($term)->select('id')))))
            ->when($this->status !== '', fn (Builder $query) => $this->applyState($query, $this->status))
            ->when($this->queue === 'due', fn (Builder $query) => InvestmentQueues::due($query))
            ->when($this->queue === 'awaiting', fn (Builder $query) => InvestmentQueues::awaiting($query))
            ->when($this->queue !== '', fn (Builder $query) => $query->oldest('updated_at'), fn (Builder $query) => $query->latest())
            ->orderByDesc('id')
            ->paginate(20);
    }

    /**
     * @return array<string, int>
     */
    #[Computed]
    public function queueCounts(): array
    {
        return [
            'due' => InvestmentAgreement::query()->tap(fn ($query) => InvestmentQueues::due($query))->count(),
            'awaiting' => InvestmentAgreement::query()->tap(fn ($query) => InvestmentQueues::awaiting($query))->count(),
        ];
    }

    public function render(InvestmentFigures $figures): View
    {
        return view('livewire.crm.investments.index', [
            'figures' => $figures,
            'searchTooShort' => SearchTerm::clean($this->search) !== '' && ! SearchTerm::isLongEnough($this->search),
            'queues' => array_values(array_filter(self::QUEUES, fn (string $queue): bool => $queue === 'due' ? auth()->user()->can('investments.manage') : auth()->user()->can('investments.approve'))),
        ])->title(__('crm.nav.investments'));
    }
}
