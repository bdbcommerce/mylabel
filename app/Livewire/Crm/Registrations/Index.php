<?php

namespace App\Livewire\Crm\Registrations;

use App\Enums\RegistrationRejectReason;
use App\Enums\RegistrationStatus;
use App\Models\Company;
use App\Models\CompanyRegistration;
use App\Models\Offer;
use App\Models\PriceType;
use App\Models\User;
use App\Services\Pricing\DefaultPriceType;
use App\Services\Registrations\RegistrationReview;
use App\Services\Registrations\StirCheck;
use App\Services\Search\SearchTerm;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Mini App registrations queue (user, 2026-10-21; extras 2026-10-23 per telegram-intake mockup screen 3): admin and
 * sales-manager review requests. Pending is a queue (oldest first), the other chips newest first. A row opens the
 * quick view (?registration=) with the person, the STIR check ("Check STIR again"), the requested types and the case
 * (new company / joins an existing one). "Approve…" picks the manager (the reviewer by default), the price type for a
 * new buyer company (default "Client") and, on a join, "Also add type" ticks; "Reject…" takes an optional reason.
 * Both return an error message for the dialog (it stays open) or null on success.
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    use WithPagination;

    #[Url(except: 'pending')]
    public string $status = 'pending';

    #[Url(as: 'registration', history: true, except: '')]
    public string $selected = '';

    public ?string $notice = null;

    /**
     * The STIR field of a website request without one (S4: required before approving).
     */
    public string $stirInput = '';

    /**
     * "Belongs to existing company…": the company search (approved active clients, from 3 characters).
     */
    public string $mergeSearch = '';

    /**
     * Registrations that were pending when this viewer opened them: if someone else decides one meanwhile (seen on the
     * 30-second poll or after a refused action), the quick view says who and when, with the commands disabled.
     *
     * @var list<int>
     */
    #[Locked]
    public array $openedWhilePending = [];

    public function mount(): void
    {
        $this->authorize('registrations.view');
        $this->rememberIfPending();
    }

    private function rememberIfPending(): void
    {
        $registration = $this->selectedRegistration;

        if ($registration?->isPending() && ! in_array($registration->id, $this->openedWhilePending, true)) {
            $this->openedWhilePending[] = $registration->id;
        }
    }

    public function filterByStatus(string $status): void
    {
        $this->status = RegistrationStatus::tryFrom($status)?->value ?? '';
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function openRegistration(int $registrationId): void
    {
        $this->selected = (string) $registrationId;
        $this->notice = null;
        $this->reset('stirInput', 'mergeSearch');
        $this->resetErrorBag();
        unset($this->selectedRegistration);
        $this->rememberIfPending();
    }

    public function closeRegistration(): void
    {
        $this->selected = '';
        $this->notice = null;
    }

    /**
     * @return LengthAwarePaginator<int, CompanyRegistration>
     */
    #[Computed]
    public function registrations(): LengthAwarePaginator
    {
        $status = RegistrationStatus::tryFrom($this->status);

        return CompanyRegistration::query()
            ->with(['user', 'company.manager', 'telegramAccount', 'reviewer'])
            ->when($status, fn ($query, RegistrationStatus $status) => $query->where('status', $status))
            ->when(
                $status === RegistrationStatus::Pending,
                fn ($query) => $query->oldest('created_at')->oldest('id'),
                fn ($query) => $query->latest('created_at')->latest('id'),
            )
            ->paginate(20);
    }

    #[Computed]
    public function pendingCount(): int
    {
        return CompanyRegistration::pending()->count();
    }

    #[Computed]
    public function selectedRegistration(): ?CompanyRegistration
    {
        if (! ctype_digit($this->selected)) {
            return null;
        }

        return CompanyRegistration::with(['user', 'company.manager', 'company.priceType', 'telegramAccount.lead', 'lead', 'reviewer'])->find((int) $this->selected);
    }

    /**
     * The website drafts of the selected registration's company (S4). All are listed (number + total, user 2026-11-03,
     * S4 QA D3); the view links only those this user may open.
     *
     * @return Collection<int, Offer>
     */
    #[Computed]
    public function websiteDrafts(): Collection
    {
        $registration = $this->selectedRegistration;

        if ($registration?->company_id === null) {
            return collect();
        }

        return Offer::query()->fromWebsite()->where('company_id', $registration->company_id)->latest()->get(['id', 'number', 'status', 'total', 'company_id', 'manager_id', 'created_by']);
    }

    /**
     * Approved active clients for "Belongs to existing company…": name or STIR, from 3 characters, at most 20.
     *
     * @return Collection<int, Company>
     */
    #[Computed]
    public function mergeCompanies(): Collection
    {
        if (! SearchTerm::isLongEnough($this->mergeSearch)) {
            return collect();
        }

        $query = Company::query()->activeClient();
        SearchTerm::apply($query, $this->mergeSearch, function (Builder $query, string $term): void {
            SearchTerm::like($query, 'legal_name', $term);
            SearchTerm::like($query, 'short_name', $term, or: true);
            SearchTerm::like($query, 'tax_id', $term, or: true);
        });

        return $query->with('manager:id,name')->orderBy('legal_name')->limit(SearchTerm::LIMIT)->get(['id', 'legal_name', 'short_name', 'tax_id', 'manager_id']);
    }

    /**
     * Save the STIR of a website request and check it again (S4).
     */
    public function saveStir(int $registrationId): void
    {
        $this->authorize('registrations.approve');
        $this->resetErrorBag('stirInput');

        try {
            $registration = app(RegistrationReview::class)->setStir(CompanyRegistration::findOrFail($registrationId), auth()->user(), $this->stirInput);
        } catch (ValidationException $exception) {
            $this->addError('stirInput', collect($exception->errors())->flatten()->first());

            return;
        }

        $this->reset('stirInput');
        $this->resetErrorBag('stirInput');
        $this->notice = __('website.crm.registration.stir_saved').' '.__('crm.registrations.stir_check.notice.'.StirCheck::statusOf($registration));
        unset($this->registrations, $this->selectedRegistration);
    }

    /**
     * "Belongs to existing company…" (S4).
     *
     * @return string|null an error for the dialog, or null when moved
     */
    public function mergeInto(int $registrationId, int|string $companyId): ?string
    {
        $this->authorize('registrations.approve');

        try {
            $company = app(RegistrationReview::class)->mergeInto(CompanyRegistration::findOrFail($registrationId), auth()->user(), (int) $companyId);
        } catch (ValidationException $exception) {
            unset($this->registrations, $this->selectedRegistration);

            return collect($exception->errors())->flatten()->first();
        }

        $this->reset('mergeSearch');
        unset($this->registrations, $this->selectedRegistration, $this->pendingCount, $this->websiteDrafts);
        $this->notice = __('website.crm.registration.merged', ['company' => $company->displayName()]);

        return null;
    }

    /**
     * Who can own an approved company.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function managers(): Collection
    {
        return User::role(['admin', 'sales-manager'])->orderBy('name')->get(['id', 'name']);
    }

    /**
     * @return Collection<int, PriceType>
     */
    #[Computed]
    public function priceTypes(): Collection
    {
        // Non-admins get only the Client type (S8 decision 2: Dealer / Integrator are admin-only).
        return DefaultPriceType::assignableBy(auth()->user());
    }

    /**
     * "Check STIR again": refresh the registry badge.
     */
    public function recheckStir(int $registrationId): void
    {
        $this->authorize('registrations.approve');

        // The registry is an external API: at most 10 checks a minute per reviewer.
        if (! RateLimiter::attempt('stir-recheck:'.auth()->id(), 10, fn (): bool => true)) {
            $this->notice = __('crm.registrations.stir_check.notice.throttled', ['seconds' => RateLimiter::availableIn('stir-recheck:'.auth()->id())]);

            return;
        }

        $registration = app(StirCheck::class)->recheck(CompanyRegistration::findOrFail($registrationId));

        $this->notice = __('crm.registrations.stir_check.notice.'.StirCheck::statusOf($registration));
        unset($this->registrations, $this->selectedRegistration);
    }

    /**
     * @param  list<string>|null  $addTypes
     * @return string|null an error for the dialog, or null when approved
     */
    public function approve(int $registrationId, int|string|null $managerId = null, int|string|null $priceTypeId = null, ?array $addTypes = [], bool $stirChecked = false): ?string
    {
        $this->authorize('registrations.approve');

        try {
            app(RegistrationReview::class)->approve(
                CompanyRegistration::findOrFail($registrationId),
                auth()->user(),
                filled($managerId) ? (int) $managerId : null,
                filled($priceTypeId) ? (int) $priceTypeId : null,
                array_values(array_filter((array) $addTypes, 'is_string')),
                $stirChecked,
            );
        } catch (ValidationException $exception) {
            unset($this->registrations, $this->selectedRegistration);

            return collect($exception->errors())->flatten()->first();
        }

        unset($this->registrations, $this->selectedRegistration, $this->pendingCount);
        $this->notice = __('crm.registrations.approved');

        return null;
    }

    /**
     * From the Reject dialog: the reason code and the message the person gets (prefilled from the reason in their
     * language, edited by staff; sent as written).
     *
     * @return string|null an error for the dialog, or null when rejected
     */
    public function reject(int $registrationId, ?string $reasonCode = null, ?string $message = null): ?string
    {
        $this->authorize('registrations.approve');

        // A person without Telegram (most website requests) gets no message: staff call them (S4).
        $notifiable = RegistrationReview::canNotify(CompanyRegistration::findOrFail($registrationId));

        $validator = Validator::make(['reasonCode' => $reasonCode, 'message' => $message], [
            'reasonCode' => ['required', Rule::enum(RegistrationRejectReason::class)],
            'message' => [$notifiable ? 'required' : 'nullable', 'string', 'max:1000'],
        ], ['message.required' => __('crm.registrations.errors.message_required')], ['reasonCode' => __('crm.registrations.reject_reason'), 'message' => __('crm.registrations.reject_message_attribute')]);

        if ($validator->fails()) {
            return $validator->errors()->first();
        }

        try {
            app(RegistrationReview::class)->reject(CompanyRegistration::findOrFail($registrationId), auth()->user(), filled($message) ? trim((string) $message) : null, RegistrationRejectReason::from($reasonCode));
        } catch (ValidationException $exception) {
            unset($this->registrations, $this->selectedRegistration);

            return collect($exception->errors())->flatten()->first();
        }

        unset($this->registrations, $this->selectedRegistration, $this->pendingCount);
        $this->notice = __('crm.registrations.rejected');

        return null;
    }

    public function render(): View
    {
        return view('livewire.crm.registrations.index')->title(__('crm.nav.registrations'));
    }
}
