<?php

namespace App\Livewire\Crm\Leads;

use App\Models\Company;
use App\Models\CompanyRegistration;
use App\Models\Lead;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\Leads\LeadWorkflow;
use App\Services\Search\SearchTerm;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Lead page (user, 2026-10-23; telegram-intake mockup screen 2, built minimal since no lead page existed): the
 * Telegram conversation on the left (ConversationLog, every chat of the person), the lead, the person and the history
 * in the right panel, with the commands: Take / Assign, Open registration, Create company from lead, Link to existing
 * company, Mark as lost. Visibility is Lead::visibleTo() (admin all; sales manager own + unassigned), else 404.
 */
#[Layout('layouts::crm')]
class Show extends Component
{
    public Lead $lead;

    /**
     * Which company form is open in the panel: '', 'create' or 'link'.
     */
    public string $companyForm = '';

    public string $companyName = '';

    public string $taxId = '';

    public string $companySearch = '';

    public ?int $linkCompanyId = null;

    public ?string $notice = null;

    public function mount(Lead $lead): void
    {
        $this->authorize('leads.view');
        abort_unless($lead->isVisibleTo(auth()->user()), 404);

        $this->lead = $lead;
        $this->companyName = (string) ($lead->company_name ?? '');
    }

    public function take(): void
    {
        $this->run(fn () => app(LeadWorkflow::class)->take($this->lead, auth()->user()), __('leads.notices.taken'));
    }

    /**
     * Admin: give the lead to a sales manager or admin (from the confirm dialog). Returns an error for the dialog.
     */
    public function assign(int|string|null $managerId): ?string
    {
        $manager = User::find((int) $managerId);

        if ($manager === null) {
            return __('leads.errors.manager');
        }

        return $this->run(fn () => app(LeadWorkflow::class)->assign($this->lead, auth()->user(), $manager), __('leads.notices.assigned', ['name' => $manager->name]));
    }

    /**
     * From the confirm dialog (reason required). Returns an error for the dialog, or null.
     */
    public function markLost(?string $reason): ?string
    {
        return $this->run(fn () => app(LeadWorkflow::class)->markLost($this->lead, auth()->user(), (string) $reason), __('leads.notices.lost'));
    }

    public function openCompanyForm(string $form): void
    {
        $this->companyForm = in_array($form, ['create', 'link'], true) && $this->companyForm !== $form ? $form : '';
        $this->resetErrorBag();
    }

    public function createCompany(): void
    {
        $this->validate([
            'companyName' => ['required', 'string', 'min:2', 'max:255'],
            'taxId' => ['nullable', 'regex:/^\d{9}$/'],
        ], ['taxId.regex' => __('leads.errors.stir_format')], [
            'companyName' => __('leads.fields.company_name'),
            'taxId' => __('leads.fields.stir'),
        ]);

        $this->run(fn () => app(LeadWorkflow::class)->createCompany($this->lead, auth()->user(), ['legal_name' => $this->companyName, 'tax_id' => $this->taxId]), __('leads.notices.company_created'));
    }

    public function linkCompany(): void
    {
        $this->validate(['linkCompanyId' => ['required', 'integer', 'exists:companies,id']], [], ['linkCompanyId' => __('leads.fields.company')]);

        $company = Company::query()->visibleTo(auth()->user())->findOrFail($this->linkCompanyId);

        $this->run(fn () => app(LeadWorkflow::class)->linkCompany($this->lead, auth()->user(), $company), __('leads.notices.company_linked', ['company' => $company->displayName()]));
    }

    #[Computed]
    public function account(): ?TelegramAccount
    {
        return $this->lead->telegramAccount()->with(['user', 'lead'])->first();
    }

    /**
     * @return list<int>
     */
    #[Computed]
    public function conversationIds(): array
    {
        return $this->account?->conversations()->orderBy('id')->pluck('id')->all() ?? [];
    }

    #[Computed]
    public function pendingRegistration(): ?CompanyRegistration
    {
        return $this->lead->pendingRegistration();
    }

    /**
     * Approved companies matching the search (from 3 characters; name or STIR), at most 20.
     *
     * @return Collection<int, Company>
     */
    #[Computed]
    public function companyResults(): Collection
    {
        if (! SearchTerm::isLongEnough($this->companySearch)) {
            return collect();
        }

        $query = Company::query()->visibleTo(auth()->user())->where('registration_status', 'approved');

        SearchTerm::apply($query, $this->companySearch, function (Builder $query, string $term): void {
            SearchTerm::like($query, 'legal_name', $term);
            SearchTerm::like($query, 'short_name', $term, or: true);
            SearchTerm::like($query, 'tax_id', $term, or: true);
        });

        return $query->orderBy('legal_name')->limit(SearchTerm::LIMIT)->get();
    }

    /**
     * Who an admin can give the lead to.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function managers(): Collection
    {
        return User::role(['admin', 'sales-manager'])->orderBy('name')->get(['id', 'name']);
    }

    /**
     * Run a workflow command: refresh on success; a validation message becomes the notice error (and is returned
     * for confirm dialogs).
     *
     * @param  callable(): mixed  $command
     */
    private function run(callable $command, string $success): ?string
    {
        try {
            $command();
        } catch (ValidationException $exception) {
            $message = (string) collect($exception->errors())->flatten()->first();
            $field = array_key_first($exception->errors());
            $this->addError(in_array($field, ['taxId', 'companyId'], true) ? ($field === 'companyId' ? 'linkCompanyId' : $field) : 'lead', $message);
            $this->lead->refresh();

            return $message;
        } catch (AuthorizationException) {
            abort(403);
        }

        $this->lead->refresh();
        $this->reset('companyForm', 'companySearch', 'linkCompanyId');
        unset($this->account, $this->pendingRegistration);
        $this->notice = $success;

        return null;
    }

    public function render(): View
    {
        return view('livewire.crm.leads.show', [
            'history' => $this->lead->statusHistory()->with('user')->oldest('created_at')->oldest('id')->get(),
            'canManage' => auth()->user()->can('leads.manage'),
            'isAdmin' => auth()->user()->hasRole('admin'),
        ])->title($this->lead->name);
    }
}
