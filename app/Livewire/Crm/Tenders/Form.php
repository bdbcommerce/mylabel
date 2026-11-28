<?php

namespace App\Livewire\Crm\Tenders;

use App\Enums\TenderStatus;
use App\Livewire\Crm\Tenders\Concerns\TenderCommands;
use App\Models\Company;
use App\Models\Tender;
use App\Models\User;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Search\SearchTerm;
use App\Services\Tenders\TenderWorkflow;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Throwable;

/**
 * New tender (/crm/tenders/create) and edit (/crm/tenders/{id}/edit): one page, one step (S15 spec screen 3, D6).
 * Create → preparing, manager = the client's manager (with tenders.view) else the creator, then the tender page.
 * The client is locked once an offer is linked or the tender left preparing; a final tender edits only the portal
 * contract no. and the notes. A past deadline warns (role=status), never blocks. Every save goes through
 * TenderWorkflow (TenderPolicy: 404 out of scope, 403 without tenders.manage).
 */
#[Layout('layouts::crm')]
class Form extends Component
{
    use TenderCommands;

    public ?int $tenderId = null;

    public ?int $companyId = null;

    public string $clientSearch = '';

    public string $title = '';

    public string $platform = '';

    public string $externalRef = '';

    public string $deadlineDate = '';

    public string $deadlineTime = '';

    public string $amount = '';

    public string $portalContractRef = '';

    public string $notes = '';

    /** @var array<string, mixed> */
    public array $original = [];

    /**
     * Field names in form order (also the error summary's order).
     *
     * @var list<string>
     */
    public const FIELDS = ['companyId', 'title', 'platform', 'externalRef', 'deadlineDate', 'deadlineTime', 'amount', 'portalContractRef', 'notes'];

    /**
     * TenderWorkflow field → form field.
     *
     * @var array<string, string>
     */
    private const FIELD_MAP = [
        'company_id' => 'companyId', 'title' => 'title', 'platform' => 'platform', 'external_ref' => 'externalRef',
        'deadline_at' => 'deadlineDate', 'amount' => 'amount', 'portal_contract_ref' => 'portalContractRef', 'notes' => 'notes',
    ];

    public function mount(?Tender $tender = null): void
    {
        if ($tender === null || ! $tender->exists) {
            $this->authorize('create', Tender::class);

            if (ctype_digit((string) request()->query('client'))) {
                $this->selectClient((int) request()->query('client'));
            }
        } else {
            $this->authorize('view', $tender);
            $this->authorize('update', $tender);
            $this->tenderId = $tender->id;
            $at = $tender->deadline_at?->copy()->setTimezone((string) config('app.timezone'));
            $this->companyId = $tender->company_id;
            $this->title = (string) $tender->title;
            $this->platform = (string) $tender->platform;
            $this->externalRef = (string) $tender->external_ref;
            $this->deadlineDate = $at?->format('Y-m-d') ?? '';
            $this->deadlineTime = $at?->format('H:i') ?? '';
            $this->amount = $tender->amount === null ? '' : number_format((float) $tender->amount, 0, '', ' ');
            $this->portalContractRef = (string) $tender->portal_contract_ref;
            $this->notes = (string) $tender->notes;
        }

        $this->original = $this->values();
    }

    #[Computed]
    public function tender(): ?Tender
    {
        return $this->tenderId === null ? null : Tender::query()->with(['manager:id,name', 'offer' => fn ($query) => $query->withTrashed()->with('manager:id,name')])->find($this->tenderId);
    }

    protected function panelTender(): ?Tender
    {
        return $this->tender;
    }

    protected function afterTenderCommand(): void
    {
        unset($this->tender);
    }

    #[Computed]
    public function company(): ?Company
    {
        return $this->companyId === null ? null : Company::withTrashed()->with('manager:id,name')->find($this->companyId);
    }

    /**
     * Active clients matching the search (name or STIR), from 3 characters, at most 20.
     *
     * @return Collection<int, Company>
     */
    #[Computed]
    public function clients(): Collection
    {
        if (! SearchTerm::isLongEnough($this->clientSearch)) {
            return collect();
        }

        $query = Company::query()->activeClient();
        SearchTerm::apply($query, $this->clientSearch, function (Builder $query, string $term): void {
            SearchTerm::like($query, 'legal_name', $term);
            SearchTerm::like($query, 'short_name', $term, or: true);
            SearchTerm::like($query, 'tax_id', $term, or: true);
        });

        return $query->with('manager:id,name')->orderBy('legal_name')->limit(SearchTerm::LIMIT)->get(['id', 'legal_name', 'short_name', 'tax_id', 'manager_id']);
    }

    /**
     * Platforms already used on tenders (≤ 20 most used, D7).
     *
     * @return list<string>
     */
    #[Computed]
    public function platforms(): array
    {
        return Tender::withTrashed()->whereNotNull('platform')->where('platform', '!=', '')
            ->select('platform')->groupBy('platform')->orderByRaw('count(*) desc')->orderBy('platform')->limit(20)
            ->pluck('platform')->all();
    }

    /**
     * Whether the client may still change: create, or preparing with no offer linked.
     */
    public function clientEditable(): bool
    {
        $tender = $this->tender;

        return $tender === null || ($tender->offer_id === null && $tender->status === TenderStatus::Preparing);
    }

    public function isFinal(): bool
    {
        return (bool) $this->tender?->isFinal();
    }

    public function selectClient(int $companyId): void
    {
        if (! $this->clientEditable()) {
            return;
        }

        $company = Company::query()->activeClient()->find($companyId);

        if ($company === null) {
            return;
        }

        $this->companyId = $company->id;
        $this->clientSearch = '';
        unset($this->company);
        $this->resetErrorBag('companyId');
    }

    public function changeClient(): void
    {
        if ($this->clientEditable()) {
            $this->companyId = null;
            unset($this->company);
        }
    }

    /**
     * The manager the tender gets (create) or keeps: the client's manager when they hold tenders.view, else me.
     */
    public function managerPreview(): ?User
    {
        if ($this->tender !== null && ! $this->clientEditable()) {
            return $this->tender->manager;
        }

        $manager = $this->company?->manager;

        return $manager !== null && $manager->isStaff() && $manager->can('tenders.view') ? $manager : auth()->user();
    }

    /**
     * The deadline when both parts parse and it has passed (the role=status warning), else null.
     */
    #[Computed]
    public function pastDeadline(): ?Carbon
    {
        $at = $this->deadline();

        return $at !== null && $at->lt(now()) ? $at : null;
    }

    public function isDirty(): bool
    {
        return $this->values() !== $this->original;
    }

    public function save(TenderWorkflow $workflow): void
    {
        $this->resetErrorBag();
        $final = $this->isFinal();

        if (! $final) {
            if ($this->companyId === null) {
                $this->addError('companyId', __('crm.offer_editor.errors.client_required'));
            }

            if (trim($this->title) === '') {
                $this->addError('title', __('tenders.errors.title_required'));
            }

            $this->checkDeadline();
        }

        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }

        try {
            if ($this->tender === null) {
                $tender = $workflow->create(auth()->user(), $this->payload());
                session()->flash('status', __('tenders_ui.form.created'));
            } else {
                $tender = $workflow->update($this->tender, auth()->user(), $final
                    ? ['portal_contract_ref' => $this->portalContractRef, 'notes' => $this->notes]
                    : [...$this->payload(), ...($this->clientEditable() ? [] : ['company_id' => $this->tender->company_id])]);
                session()->flash('status', __('tenders_ui.form.saved'));
            }
        } catch (TransitionNotAllowed $exception) {
            $this->addError(self::FIELD_MAP[$exception->field ?? ''] ?? 'transition', $exception->getMessage());

            return;
        }

        $this->original = $this->values();
        $this->dispatch('crm-guard-clean');
        $this->redirectRoute('crm.tenders.show', $tender);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'company_id' => (int) $this->companyId,
            'title' => $this->title,
            'platform' => $this->platform,
            'external_ref' => $this->externalRef,
            'deadline_at' => $this->deadline() ?? '',
            'amount' => $this->amount,
            'notes' => $this->notes,
            ...($this->tender === null ? [] : ['portal_contract_ref' => $this->portalContractRef]),
        ];
    }

    private function checkDeadline(): void
    {
        if (trim($this->deadlineDate) === '' || trim($this->deadlineTime) === '') {
            $this->addError(trim($this->deadlineDate) === '' ? 'deadlineDate' : 'deadlineTime', __('tenders.errors.deadline_required'));

            return;
        }

        if ($this->deadline() === null) {
            $this->addError('deadlineDate', __('tenders.errors.deadline_invalid'));
        }
    }

    private function deadline(): ?Carbon
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->deadlineDate) !== 1 || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $this->deadlineTime) !== 1) {
            return null;
        }

        try {
            $at = Carbon::createFromFormat('Y-m-d H:i', $this->deadlineDate.' '.$this->deadlineTime, (string) config('app.timezone'));
        } catch (Throwable) {
            return null;
        }

        return $at !== false && $at !== null && $at->format('Y-m-d H:i') === $this->deadlineDate.' '.$this->deadlineTime ? $at : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function values(): array
    {
        return collect(self::FIELDS)->mapWithKeys(fn (string $field): array => [$field => $this->{$field}])->all();
    }

    public function render(): View
    {
        $tender = $this->tender;

        return view('livewire.crm.tenders.form', [
            'tender' => $tender,
            'final' => $this->isFinal(),
            'clientEditable' => $this->clientEditable(),
            'manager' => $this->managerPreview(),
        ])->title($tender === null ? __('tenders_ui.form.title_new') : __('tenders_ui.form.title_edit'));
    }
}
