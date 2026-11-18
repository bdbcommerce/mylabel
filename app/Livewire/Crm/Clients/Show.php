<?php

namespace App\Livewire\Crm\Clients;

use App\Enums\CompanyType;
use App\Enums\ContactRole;
use App\Enums\ContactStatus;
use App\Enums\ContractType;
use App\Enums\DocumentHistoryEvent;
use App\Enums\InvestmentPayoutStatus;
use App\Enums\InvestmentPayoutType;
use App\Enums\OfferStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentReviewFlag;
use App\Livewire\Crm\Concerns\CreatesRefunds;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\CompanyAddress;
use App\Models\CompanyBankAccount;
use App\Models\CompanyRegistration;
use App\Models\CompanyUser;
use App\Models\DocumentStatusHistory;
use App\Models\InvestmentAgreement;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PriceAgreement;
use App\Models\PriceType;
use App\Models\Refund;
use App\Models\SalesContract;
use App\Models\TelegramAccount;
use App\Models\TelegramConversation;
use App\Models\User;
use App\Services\Companies\BankAccounts;
use App\Services\Companies\CompanyContacts;
use App\Services\Companies\CompanyHistory;
use App\Services\Companies\CompanyManager;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Investments\InvestmentAgreementWorkflow;
use App\Services\Investments\InvestmentFigures;
use App\Services\Payments\CreditPosition;
use App\Services\PriceAgreements\PriceAgreementWorkflow;
use App\Services\Telegram\UnreadMessages;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The company card (S8 spec §4-§7, screen 4): Overview · Contacts · Price agreements · Documents · History, one card
 * for every company type; sections appear by type and by the viewer's permissions (CompanyPolicy). Each Overview card
 * edits on its own (one at a time: $editing); every action re-checks the policy here and in the services
 * (CompanyManager, CompanyContacts, BankAccounts), which also write the company's history.
 *
 * Kept from the minimal card (2026-10-21/23): the contract type radios with a confirm (setContractType), the types card
 * (saveTypes, $types), the registration card and the Telegram contacts card (now on the Contacts tab).
 */
#[Layout('layouts::crm')]
class Show extends Component
{
    use CreatesRefunds;

    public const TABS = ['overview', 'contacts', 'agreements', 'finance', 'investor', 'documents', 'history'];

    public const HISTORY_FILTERS = ['all', 'terms', 'contacts', 'status'];

    #[Locked]
    public int $companyId;

    #[Url(except: 'overview')]
    public string $tab = 'overview';

    #[Url(except: '')]
    public string $from = '';

    /**
     * The card being edited: details | terms | credit | address | bank | contact | person (one at a time).
     */
    #[Locked]
    public ?string $editing = null;

    #[Locked]
    public ?int $editingId = null;

    #[Locked]
    public ?string $loadedVersion = null;

    /**
     * Someone else saved the card while it was being edited: {name, at}.
     *
     * @var array{name: string, at: string}|null
     */
    public ?array $conflict = null;

    public ?string $saved = null;

    public ?string $savedCard = null;

    public bool $showAllContracts = false;

    /**
     * @var array<string, bool>
     */
    public array $types = [];

    public ?string $typesSaved = null;

    /**
     * @var array<string, string>
     */
    public array $details = [];

    /**
     * @var array{price_type_id: string, contract_type: string}
     */
    public array $terms = ['price_type_id' => '', 'contract_type' => ''];

    /**
     * @var array{payment_terms_days: string, credit_limit: string}
     */
    public array $credit = ['payment_terms_days' => '', 'credit_limit' => ''];

    /**
     * @var array<string, mixed>
     */
    public array $address = [];

    /**
     * @var array<string, mixed>
     */
    public array $bank = [];

    /**
     * Add contact: phone first, then the person's fields; the lookup decides new / person / staff / here.
     *
     * @var array<string, mixed>
     */
    public array $contact = [];

    /**
     * Edit person: name, phone, email, work phone (every company) + role, position, can order (this one).
     *
     * @var array<string, mixed>
     */
    public array $person = [];

    public string $historyFilter = 'all';

    public int $historyLimit = 30;

    public function mount(Company $company): void
    {
        $this->authorize('view', $company);
        $this->companyId = $company->id;

        if (! in_array($this->tab, $this->tabs(), true)) {
            $this->tab = 'overview';
        }

        $this->fillTypes();
    }

    #[Computed]
    public function company(): Company
    {
        return Company::withTrashed()->with(['manager:id,name', 'priceType:id,name', 'blocker:id,name', 'defaultContact:id,name'])->findOrFail($this->companyId);
    }

    /**
     * Tabs this viewer gets (Price agreements: a client and price-agreements.view).
     *
     * @return list<string>
     */
    public function tabs(): array
    {
        $company = $this->company;
        $user = auth()->user();

        return array_values(array_filter(self::TABS, fn (string $tab): bool => match ($tab) {
            'agreements' => $company->is_client && $user->can('seesClientSections', $company) && $user->can('price-agreements.view'),
            // Moliya (S11 Q8): every client-side viewer with client-invoices.view.
            'finance' => $company->is_client && $user->can('seesClientSections', $company) && $user->can('client-invoices.view'),
            // S12b spec §3.6 (Q11): after Moliya, investors only, investments.view only.
            'investor' => $company->is_investor && $user->can('seeInvestor', $company),
            default => true,
        }));
    }

    /**
     * The Moliya tab's figures (review §4.1 without C; display only until the credit block, Part C).
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function creditPosition(): array
    {
        return CreditPosition::for($this->company);
    }

    /**
     * Moliya tab lists: open invoices, unallocated payments (admin / finance), refunds (refunds.view).
     *
     * @return array{invoices: \Illuminate\Support\Collection<int, ClientInvoice>, payments: \Illuminate\Support\Collection<int, Payment>, refunds: \Illuminate\Support\Collection<int, Refund>}
     */
    #[Computed]
    public function finance(): array
    {
        $user = auth()->user();

        return [
            'invoices' => ClientInvoice::query()->where('company_id', $this->companyId)->whereIn('status', ClientInvoice::OPEN_STATUSES)->orderBy('due_date')->limit(20)->get(),
            'payments' => $user->can('payments.view')
                ? Payment::query()->where('company_id', $this->companyId)->creditable()->where('unallocated_amount', '>', 0)->orderBy('paid_at')->get()
                : collect(),
            'refunds' => $user->can('refunds.view') ? Refund::query()->where('company_id', $this->companyId)->latest()->limit(10)->get() : collect(),
        ];
    }

    protected function afterRefundCreated(): void
    {
        unset($this->creditPosition, $this->finance);
    }

    public function setTab(string $tab): void
    {
        $this->tab = in_array($tab, $this->tabs(), true) ? $tab : 'overview';
        $this->cancelEdit();
    }

    /**
     * Set or clear the investor flag (S12b G2, B6), investments.manage; returned string = shown in the dialog.
     */
    public function setInvestor(CompanyManager $companies, bool $isInvestor): ?string
    {
        abort_unless(auth()->user()->can('setInvestor', $this->company), 403);

        try {
            $companies->setInvestor($this->company, auth()->user(), $isInvestor);
        } catch (TransitionNotAllowed $exception) {
            return $exception->getMessage();
        }

        $this->refreshCompany();
        $this->typesSaved = $isInvestor ? __('investments_ui.company.flag_set') : __('investments_ui.company.flag_cleared');

        return null;
    }

    /**
     * "Yangi kelishuv" from the Investor tab (design review Minor 16): a draft for this company, or the refusal.
     */
    public function newInvestmentAgreement(InvestmentAgreementWorkflow $workflow): ?string
    {
        try {
            $agreement = $workflow->create($this->company, auth()->user());
        } catch (TransitionNotAllowed $exception) {
            $this->addError('investor', $exception->getMessage());

            return $exception->getMessage();
        }

        $this->redirectRoute('crm.investments.show', $agreement, navigate: false);

        return null;
    }

    /**
     * The Investor tab (spec §3.6): tiles, agreements by chain (newest chain first), payouts, held payments.
     *
     * @return array<string, mixed>
     */
    private function investorData(): array
    {
        $agreements = InvestmentAgreement::query()->where('company_id', $this->companyId)->with('payouts')->orderBy('starts_on')->get();
        $paidProfit = $agreements->flatMap->payouts->where('type', InvestmentPayoutType::ProfitShare)
            ->where('status', InvestmentPayoutStatus::Paid)->sum(fn ($payout): float => (float) $payout->paid_amount);
        $principal = $agreements->map(fn ($agreement) => InvestmentFigures::principal($agreement));

        return [
            'chains' => $agreements->groupBy(fn ($agreement) => $agreement->chainRootId())->sortByDesc(fn ($chain) => $chain->max('starts_on')),
            'contributed' => $principal->sum('contributed'),
            'tied' => $principal->sum('tied'),
            'free' => $principal->sum('free'),
            'paidProfit' => $paidProfit,
            'loss' => $agreements->map->chainRootId()->unique()->mapWithKeys(fn ($root) => [$agreements->firstWhere('id', $root)?->number ?? $root => InvestmentFigures::lossBalance($root)]),
            'payouts' => $agreements->flatMap->payouts->sortByDesc('created_at')->values(),
            'held' => Payment::query()->where('company_id', $this->companyId)->where('review_flag', PaymentReviewFlag::InvestorPayment)->latest('paid_at')->get(),
        ];
    }

    private function refreshCompany(): void
    {
        unset($this->company, $this->contacts, $this->counts, $this->history);
    }

    private function flash(string $card, string $message): void
    {
        $this->savedCard = $card;
        $this->saved = $message;
        $this->editing = null;
        $this->loadedVersion = null;
        $this->editingId = null;
        $this->resetErrorBag();
        $this->refreshCompany();
        $this->dispatch('crm-guard-clean');
    }

    /**
     * What the open card was loaded from: the company row, its history, addresses, bank accounts and contact links.
     * A different stamp at save time = someone else saved meanwhile (spec §10 save conflict, user 2026-11-06).
     */
    private function versionStamp(): string
    {
        $id = $this->companyId;

        return implode('|', [
            Company::withTrashed()->whereKey($id)->value('updated_at'),
            DocumentStatusHistory::where('documentable_type', 'company')->where('documentable_id', (string) $id)->max('id'),
            CompanyAddress::where('company_id', $id)->max('updated_at'),
            CompanyAddress::where('company_id', $id)->count(),
            CompanyBankAccount::where('company_id', $id)->max('updated_at'),
            CompanyBankAccount::where('company_id', $id)->count(),
            CompanyUser::where('company_id', $id)->max('updated_at'),
            CompanyUser::where('company_id', $id)->count(),
            User::whereIn('id', CompanyUser::where('company_id', $id)->select('user_id'))->max('updated_at'),
        ]);
    }

    /**
     * True (and $conflict set) when the card changed after this editor opened it: nothing is saved, the card offers
     * Reload.
     */
    private function changedMeanwhile(): bool
    {
        if ($this->loadedVersion === null || $this->versionStamp() === $this->loadedVersion) {
            return false;
        }

        $last = $this->company->statusHistory()->with('user:id,name')->latest('id')->first();
        $this->conflict = [
            'name' => $last?->user?->name ?? __('cms.editor.someone'),
            'at' => ($last?->created_at ?? Company::withTrashed()->find($this->companyId)?->updated_at)?->format('H:i') ?? '—',
        ];

        return true;
    }

    /**
     * "Reload the card": drop the edit and show what is saved now.
     */
    public function reloadCard(): void
    {
        $this->conflict = null;
        $this->loadedVersion = null;
        $this->cancelEdit();
        $this->refreshCompany();
        $this->fillTypes();
        $this->dispatch('crm-guard-clean');
    }

    public function cancelEdit(): void
    {
        $this->conflict = null;
        $this->loadedVersion = null;
        $this->editing = null;
        $this->editingId = null;
        $this->resetErrorBag();
    }

    // ------------------------------------------------------------------ Overview cards

    public function startEdit(string $card, ?int $id = null): void
    {
        $company = $this->company;
        $this->saved = null;
        $this->resetErrorBag();

        match ($card) {
            'details' => $this->authorize('update', $company),
            'terms' => $this->authorize('editSalesTerms', $company),
            'credit' => $this->authorize('setCreditTerms', $company),
            'address' => $this->authorize('update', $company),
            'bank' => $this->authorize('manageBankAccounts', $company),
            'contact' => $this->authorize('update', $company),
            'person' => $this->authorize('update', $company),
            default => abort(404),
        };

        $this->editing = $card;
        $this->editingId = $id;
        $this->loadedVersion = $this->versionStamp();

        // Focus moves to the card's first field (spec §11, S8 QA L3).
        $this->dispatch('crm-focus-field', id: match ($card) {
            'details' => $company->isLinkedToOneC() ? 'f-details-notes' : 'f-details-legal_name',
            'terms' => 'f-terms-price-type',
            'credit' => 'f-credit-payment_terms_days',
            'address' => 'f-address-type',
            'bank' => 'f-bank-bank_name',
            'contact' => 'f-contact-phone',
            default => 'f-person-name',
        });

        if ($card === 'details') {
            $this->details = ['legal_name' => (string) $company->legal_name, 'short_name' => (string) $company->short_name, 'vat_code' => (string) $company->vat_code, 'phone' => (string) $company->phone, 'email' => (string) $company->email, 'notes' => (string) $company->notes];
        } elseif ($card === 'terms') {
            $this->terms = ['price_type_id' => (string) $company->price_type_id, 'contract_type' => (string) $company->contract_type?->value];
        } elseif ($card === 'credit') {
            $this->credit = ['payment_terms_days' => (string) $company->payment_terms_days, 'credit_limit' => $company->credit_limit === null ? '' : (string) (int) round((float) $company->credit_limit)];
        } elseif ($card === 'address') {
            $existing = $id === null ? null : $company->addresses()->findOrFail($id);
            $this->address = ['type' => $existing?->type?->value ?? ($company->is_client ? 'delivery' : 'legal'), 'address' => (string) $existing?->address, 'city' => (string) $existing?->city, 'region' => (string) $existing?->region, 'contact_name' => (string) $existing?->contact_name, 'contact_phone' => (string) $existing?->contact_phone, 'is_default' => (bool) ($existing?->is_default ?? ! $company->addresses()->exists())];
        } elseif ($card === 'bank') {
            $existing = $id === null ? null : $company->bankAccounts()->findOrFail($id);
            $this->bank = ['bank_name' => (string) $existing?->bank_name, 'mfo' => (string) $existing?->mfo, 'swift' => (string) $existing?->swift, 'account_number' => (string) $existing?->account_number, 'currency' => $existing?->currency ?? ($company->is_foreign ? 'USD' : 'UZS'), 'is_default' => (bool) ($existing?->is_default ?? false)];
        } elseif ($card === 'contact') {
            $this->contact = ['phone' => '', 'name' => '', 'email' => '', 'contact_role' => ContactRole::Other->value, 'position' => '', 'work_phone' => '', 'can_order' => true];
        } elseif ($card === 'person') {
            $user = $this->contactUser((int) $id);
            $link = CompanyUser::where('company_id', $company->id)->where('user_id', $user->id)->firstOrFail();
            $this->person = ['name' => $user->name, 'phone' => (string) $user->phone, 'email' => (string) $user->email, 'work_phone' => (string) $user->work_phone, 'contact_role' => $link->contact_role?->value ?? ContactRole::Other->value, 'position' => (string) $link->position, 'can_order' => (bool) $link->can_order];
        }
    }

    public function saveDetails(CompanyManager $companies): void
    {
        if ($this->changedMeanwhile()) {
            return;
        }

        $this->validate([
            'details.legal_name' => [$this->company->isLinkedToOneC() ? 'nullable' : 'required', 'string', 'max:255'],
            'details.short_name' => ['nullable', 'string', 'max:255'],
            'details.vat_code' => ['nullable', 'string', 'max:20'],
            'details.phone' => ['nullable', 'regex:/^[\d\s()+-]{7,20}$/'],
            'details.email' => ['nullable', 'email', 'max:255'],
            'details.notes' => ['nullable', 'string', 'max:5000'],
        ], [], $this->attributes('details', ['legal_name', 'short_name', 'vat_code', 'phone', 'email', 'notes']));

        $companies->updateDetails($this->company, auth()->user(), $this->details);
        $this->flash('details', __('companies.saved'));
    }

    /**
     * Price type + contract type (the Sales terms card). The price-type confirm is shown before this is called.
     */
    public function saveTerms(CompanyManager $companies): void
    {
        if ($this->changedMeanwhile()) {
            return;
        }

        $this->validate([
            'terms.price_type_id' => ['nullable', Rule::exists('price_types', 'id')],
            'terms.contract_type' => ['nullable', Rule::enum(ContractType::class)],
        ]);

        $companies->saveSalesTerms(
            $this->company,
            auth()->user(),
            filled($this->terms['price_type_id']) ? (int) $this->terms['price_type_id'] : null,
            ContractType::tryFrom($this->terms['contract_type']),
        );
        $this->flash('terms', __('companies.saved'));
    }

    /**
     * The built contract-type radios (2026-10-21): a confirm, then this. Returns an error for the dialog or null.
     */
    public function setContractType(string $type, CompanyManager $companies): ?string
    {
        $this->authorize('editSalesTerms', $this->company);
        $contractType = ContractType::tryFrom($type);

        if ($contractType === null) {
            return __('orders.errors.contract_type_required');
        }

        $companies->saveSalesTerms($this->company, auth()->user(), $this->company->price_type_id, $contractType);
        $this->refreshCompany();
        $this->savedCard = 'terms';
        $this->saved = __('orders.client.saved');

        return null;
    }

    public function saveCredit(CompanyManager $companies): void
    {
        if ($this->changedMeanwhile()) {
            return;
        }

        $this->validate([
            'credit.payment_terms_days' => ['nullable', 'integer', 'between:0,365'],
            'credit.credit_limit' => ['nullable', 'integer', 'min:0', 'max:999999999999999'],
        ], [], $this->attributes('credit', ['payment_terms_days', 'credit_limit']));

        $companies->setCreditTerms(
            $this->company,
            auth()->user(),
            filled($this->credit['payment_terms_days']) ? (int) $this->credit['payment_terms_days'] : null,
            filled($this->credit['credit_limit']) ? (int) $this->credit['credit_limit'] : null,
        );
        $this->flash('credit', __('companies.saved'));
    }

    public function saveTypes(CompanyManager $companies): void
    {
        $this->authorize('update', $this->company);

        try {
            $companies->saveTypes($this->company, auth()->user(), $this->types);
        } catch (ValidationException $exception) {
            $this->addError('types', collect($exception->errors())->flatten()->first());

            return;
        }

        $this->refreshCompany();
        $this->fillTypes();
        $this->resetErrorBag('types');
        $this->typesSaved = __('crm.company_card.types_saved');
    }

    private function fillTypes(): void
    {
        $this->types = collect(CompanyType::general())->mapWithKeys(fn (CompanyType $type): array => [$type->value => (bool) $this->company->getAttribute($type->column())])->all();
    }

    public function take(CompanyManager $companies): ?string
    {
        try {
            $companies->take($this->company, auth()->user());
        } catch (TransitionNotAllowed $exception) {
            $this->refreshCompany();

            return $exception->getMessage();
        }

        $this->flash('manager', __('companies.manager.taken_self'));

        return null;
    }

    public function assignManager(?string $managerId, CompanyManager $companies): ?string
    {
        try {
            $companies->assignManager($this->company, auth()->user(), filled($managerId) ? (int) $managerId : null);
        } catch (ValidationException $exception) {
            return collect($exception->errors())->flatten()->first();
        }

        $this->flash('manager', __('companies.saved'));

        return null;
    }

    public function block(?string $reason, CompanyManager $companies): ?string
    {
        return $this->guarded(fn () => $companies->block($this->company, auth()->user(), (string) $reason), 'manager', __('companies.status.blocked_done'));
    }

    public function unblock(?string $comment, CompanyManager $companies): ?string
    {
        return $this->guarded(fn () => $companies->unblock($this->company, auth()->user(), (string) $comment), 'manager', __('companies.status.unblocked_done'));
    }

    public function archive(?string $reason, CompanyManager $companies): ?string
    {
        return $this->guarded(fn () => $companies->archive($this->company, auth()->user(), (string) $reason), 'archive', __('companies.archive.done'));
    }

    public function restoreCompany(CompanyManager $companies): ?string
    {
        return $this->guarded(fn () => $companies->restore($this->company, auth()->user()), 'archive', __('companies.archive.restored'));
    }

    public function saveAddress(CompanyManager $companies): void
    {
        if ($this->changedMeanwhile()) {
            return;
        }

        $this->validate([
            'address.type' => ['required', Rule::in(['legal', 'billing', 'delivery'])],
            'address.address' => ['required', 'string', 'max:500'],
            'address.city' => ['nullable', 'string', 'max:255'],
            'address.region' => ['nullable', 'string', 'max:255'],
            'address.contact_name' => ['nullable', 'string', 'max:255'],
            'address.contact_phone' => ['nullable', 'regex:/^[\d\s()+-]{7,20}$/'],
        ], [], $this->attributes('address', ['address', 'city', 'region', 'contact_name', 'contact_phone']));

        $companies->saveAddress($this->company, auth()->user(), $this->editingId, $this->address);
        $this->flash('address', __('companies.saved'));
    }

    public function removeAddress(int $addressId, CompanyManager $companies): ?string
    {
        $companies->removeAddress($this->company, auth()->user(), $addressId);
        $this->flash('address', __('companies.addresses.removed'));

        return null;
    }

    public function saveBank(BankAccounts $accounts): void
    {
        if ($this->changedMeanwhile()) {
            return;
        }

        try {
            $accounts->save($this->company, auth()->user(), $this->editingId, $this->bank);
        } catch (ValidationException $exception) {
            throw $exception;
        }

        $this->flash('bank', __('companies.saved'));
    }

    public function removeBank(int $accountId, BankAccounts $accounts): ?string
    {
        $accounts->remove($this->company, auth()->user(), $accountId);
        $this->flash('bank', __('companies.bank.removed'));

        return null;
    }

    // ------------------------------------------------------------------ Contacts

    /**
     * Who the typed phone / email belongs to (live, from 9 digits).
     *
     * @return array{state: string, user: ?User}|null
     */
    #[Computed]
    public function contactLookup(): ?array
    {
        if ($this->editing !== 'contact') {
            return null;
        }

        $digits = CompanyContacts::normalizePhone($this->contact['phone'] ?? '');
        $email = trim((string) ($this->contact['email'] ?? ''));

        if (strlen($digits) < 12 && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return app(CompanyContacts::class)->lookup($this->company, $digits, $email ?: null);
    }

    public function addContact(CompanyContacts $contacts): void
    {
        if ($this->changedMeanwhile()) {
            return;
        }

        $state = $this->contactLookup['state'] ?? null;

        // A staff number or someone already here: nothing to save (the form shows why).
        if (in_array($state, [CompanyContacts::STAFF, CompanyContacts::HERE], true)) {
            $this->addError('contact.phone', __($state === CompanyContacts::STAFF ? 'companies.contacts.errors.staff' : 'companies.contacts.errors.already_here'));

            return;
        }

        $known = $state === CompanyContacts::PERSON;

        $this->validate([
            'contact.phone' => ['required', 'regex:/^[\d\s()+-]{9,20}$/'],
            'contact.name' => [$known ? 'nullable' : 'required', 'string', 'max:255'],
            'contact.email' => ['nullable', 'email', 'max:255'],
            'contact.contact_role' => ['required', Rule::enum(ContactRole::class)],
            'contact.position' => ['nullable', 'string', 'max:255'],
            'contact.work_phone' => ['nullable', 'regex:/^[\d\s()+-]{7,20}$/'],
        ], [], $this->attributes('contact', ['phone', 'name', 'email', 'contact_role', 'position', 'work_phone']));

        $contacts->add($this->company, auth()->user(), $this->contact);
        $this->flash('contacts', __('companies.contacts.added'));
    }

    public function savePerson(CompanyContacts $contacts): void
    {
        if ($this->changedMeanwhile()) {
            return;
        }

        $user = $this->contactUser((int) $this->editingId);

        $this->validate([
            'person.name' => ['required', 'string', 'max:255'],
            'person.phone' => ['nullable', 'regex:/^[\d\s()+-]{9,20}$/'],
            'person.email' => ['nullable', 'email', 'max:255'],
            'person.work_phone' => ['nullable', 'regex:/^[\d\s()+-]{7,20}$/'],
            'person.contact_role' => ['required', Rule::enum(ContactRole::class)],
            'person.position' => ['nullable', 'string', 'max:255'],
        ], [], $this->attributes('person', ['name', 'phone', 'email', 'work_phone', 'contact_role', 'position']));

        $contacts->updatePerson($this->company, auth()->user(), $user, $this->person);
        $contacts->updateLink($this->company, auth()->user(), $user, $this->person);
        $this->flash('contacts', __('companies.saved'));
    }

    public function makeDefaultContact(int $userId, CompanyContacts $contacts): ?string
    {
        return $this->guarded(fn () => $contacts->makeDefault($this->company, auth()->user(), $this->contactUser($userId)), 'contacts', __('companies.contacts.default_set'));
    }

    public function makePrimaryCompany(int $userId, CompanyContacts $contacts): ?string
    {
        return $this->guarded(fn () => $contacts->makePrimary($this->company, auth()->user(), $this->contactUser($userId)), 'contacts', __('companies.contacts.primary_set'));
    }

    public function detachContact(int $userId, ?string $newDefault, CompanyContacts $contacts): ?string
    {
        return $this->guarded(fn () => $contacts->detach($this->company, auth()->user(), $this->contactUser($userId), filled($newDefault) ? (int) $newDefault : null), 'contacts', __('companies.contacts.detached'));
    }

    private function contactUser(int $userId): User
    {
        return User::whereKey($userId)->whereIn('id', CompanyUser::where('company_id', $this->companyId)->select('user_id'))->firstOrFail();
    }

    /**
     * Active contacts with their link (role, position, can order, primary) and their other companies.
     *
     * @return \Illuminate\Support\Collection<int, array{user: User, link: CompanyUser, others: list<string>, primaryElsewhere: ?string}>
     */
    #[Computed]
    public function contacts(): \Illuminate\Support\Collection
    {
        $links = CompanyUser::with('user')->where('company_id', $this->companyId)->orderBy('id')->get();
        $userIds = $links->pluck('user_id');
        $others = CompanyUser::with('company:id,legal_name,short_name')->whereIn('user_id', $userIds)->where('company_id', '!=', $this->companyId)->get()->groupBy('user_id');

        return $links->filter(fn (CompanyUser $link): bool => $link->user !== null)->map(fn (CompanyUser $link): array => [
            'user' => $link->user,
            'link' => $link,
            'others' => $others->get($link->user_id, collect())->map(fn (CompanyUser $other): string => (string) $other->company?->displayName())->values()->all(),
            'primaryElsewhere' => $link->is_primary ? null : $others->get($link->user_id, collect())->firstWhere('is_primary', true)?->company?->displayName(),
        ])->sortBy(fn (array $row): string => ($row['link']->status === ContactStatus::Pending ? '1' : '0').mb_strtolower($row['user']->name))->values();
    }

    /**
     * The Mini App registration this company came from (latest first), if any.
     */
    #[Computed]
    public function registration(): ?CompanyRegistration
    {
        return $this->company->registrations()->with(['user', 'reviewer', 'stirConfirmer'])->latest('id')->first();
    }

    /**
     * Contacts with a linked Telegram account, each with its latest conversation and the viewer's unread count.
     *
     * @return \Illuminate\Support\Collection<int, array{account: TelegramAccount, link: CompanyUser, conversation: ?TelegramConversation, unread: int, last: mixed}>
     */
    #[Computed]
    public function telegramContacts(): \Illuminate\Support\Collection
    {
        $links = CompanyUser::where('company_id', $this->companyId)->get()->keyBy('user_id');
        $accounts = TelegramAccount::with('user')->whereIn('user_id', $links->keys())->orderBy('first_name')->get();

        if ($accounts->isEmpty()) {
            return collect();
        }

        $conversations = app(UnreadMessages::class)->withUnreadCount(
            TelegramConversation::query()->whereIn('telegram_account_id', $accounts->pluck('id')),
            auth()->user(),
        )->get()->groupBy('telegram_account_id');

        return $accounts->map(function (TelegramAccount $account) use ($links, $conversations): array {
            $chats = $conversations->get($account->id, collect());

            return [
                'account' => $account,
                'link' => $links[$account->user_id],
                'conversation' => $chats->sortByDesc('last_message_at')->first(),
                'unread' => (int) $chats->sum('unread_count'),
                'last' => $chats->max('last_message_at'),
            ];
        })->values();
    }

    // ------------------------------------------------------------------ Agreements, documents, history

    /**
     * @return Collection<int, PriceAgreement>
     */
    #[Computed]
    public function agreements(): Collection
    {
        return PriceAgreement::with(['manager:id,name'])->withCount('items')->where('company_id', $this->companyId)
            ->orderByRaw("case when status = 'active' then 0 when status = 'draft' then 1 else 2 end")->orderByDesc('valid_from')->get();
    }

    public function newAgreement(PriceAgreementWorkflow $workflow): void
    {
        $agreement = $workflow->create($this->company, auth()->user());
        $this->redirectRoute('crm.price-agreements.show', $agreement);
    }

    /**
     * @return Collection<int, SalesContract>
     */
    #[Computed]
    public function contracts(): Collection
    {
        return $this->company->salesContracts()->withCount('orders')->get();
    }

    /**
     * Document tiles: totals and open counts, as far as the viewer may see them (own-records scope).
     *
     * @return array<string, array{total: int, open: int}>
     */
    #[Computed]
    public function counts(): array
    {
        $user = auth()->user();
        $counts = [];

        if ($user->can('offers.view')) {
            $offers = Offer::query()->visibleTo($user)->where('company_id', $this->companyId);
            $counts['offers'] = ['total' => (clone $offers)->count(), 'open' => (clone $offers)->whereIn('status', [OfferStatus::Draft, OfferStatus::Sent])->count()];
        }

        if ($user->can('orders.view')) {
            $orders = Order::query()->visibleTo($user)->where('company_id', $this->companyId);
            $counts['orders'] = ['total' => (clone $orders)->count(), 'open' => (clone $orders)->whereIn('status', [OrderStatus::New, OrderStatus::Accepted])->count()];
        }

        return $counts;
    }

    /**
     * The 10 newest offers and orders the viewer may open, mixed.
     *
     * @return \Illuminate\Support\Collection<int, Offer|Order>
     */
    #[Computed]
    public function latestDocuments(): \Illuminate\Support\Collection
    {
        $user = auth()->user();
        $offers = $user->can('offers.view') ? Offer::query()->visibleTo($user)->where('company_id', $this->companyId)->latest()->limit(10)->get() : collect();
        $orders = $user->can('orders.view') ? Order::query()->visibleTo($user)->where('company_id', $this->companyId)->latest()->limit(10)->get() : collect();

        return $offers->concat($orders)->sortByDesc('created_at')->take(10)->values();
    }

    /**
     * @return Collection<int, DocumentStatusHistory>
     */
    #[Computed]
    public function history(): Collection
    {
        $query = $this->company->statusHistory()->with('user:id,name')->latest('created_at')->latest('id');

        match ($this->historyFilter) {
            'terms' => $query->where('event', DocumentHistoryEvent::FieldChanged)->whereIn('meta->field', CompanyHistory::TERMS_FIELDS),
            'contacts' => $query->whereIn('event', [DocumentHistoryEvent::ContactAdded, DocumentHistoryEvent::ContactDetached, DocumentHistoryEvent::DefaultContactChanged, DocumentHistoryEvent::PrimaryCompanyChanged]),
            'status' => $query->where(fn (Builder $query) => $query->whereNull('event')->orWhereIn('event', [DocumentHistoryEvent::Archived, DocumentHistoryEvent::Restored, DocumentHistoryEvent::LinkedToOneC, DocumentHistoryEvent::KeptArchivedFromOneC, DocumentHistoryEvent::CreatedAsBranch])),
            default => null,
        };

        // S12b G2: the investor flag's changes only for users with investments.view.
        if (! auth()->user()?->can('investments.view')) {
            $query->where(fn (Builder $query) => $query->whereNull('event')
                ->orWhere('event', '!=', DocumentHistoryEvent::FieldChanged)
                ->orWhere('meta->field', '!=', 'is_investor'));
        }

        return $query->limit($this->historyLimit + 1)->get();
    }

    public function setHistoryFilter(string $filter): void
    {
        $this->historyFilter = in_array($filter, self::HISTORY_FILTERS, true) ? $filter : 'all';
        $this->historyLimit = 30;
        unset($this->history);
    }

    public function showOlderHistory(): void
    {
        $this->historyLimit += 30;
        unset($this->history);
    }

    /**
     * @return array{offers: int, orders: int, purchase_orders: int, agreements: int}
     */
    #[Computed]
    public function openDocuments(): array
    {
        return app(CompanyManager::class)->openDocuments($this->company);
    }

    /**
     * Counts for the price type confirm: the client's in-scope draft offers and new orders.
     *
     * @return array{offers: int, orders: int}
     */
    #[Computed]
    public function repricing(): array
    {
        return PriceAgreementWorkflow::repricingDocuments($this->companyId, auth()->user());
    }

    /**
     * @param  callable(): mixed  $action
     */
    private function guarded(callable $action, string $card, string $message): ?string
    {
        try {
            $action();
        } catch (ValidationException $exception) {
            return collect($exception->errors())->flatten()->first();
        } catch (TransitionNotAllowed $exception) {
            $this->refreshCompany();

            return $exception->getMessage();
        }

        $this->flash($card, $message);

        return null;
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, string>
     */
    private function attributes(string $prefix, array $fields): array
    {
        return collect($fields)->mapWithKeys(fn (string $field): array => ["{$prefix}.{$field}" => __('companies.fields.'.$field)])->all();
    }

    public function render(): View
    {
        $company = $this->company;
        $user = auth()->user();

        return view('livewire.crm.clients.show', [
            'company' => $company,
            'tabs' => $this->tabs(),
            'can' => [
                'update' => $user->can('update', $company),
                'terms' => $user->can('editSalesTerms', $company),
                'credit' => $user->can('setCreditTerms', $company),
                'block' => $user->can('block', $company),
                'archive' => $user->can('archive', $company),
                'restore' => $user->can('restore', $company),
                'assign' => $user->can('assignManager', $company),
                'take' => $user->can('take', $company),
                'bank' => $user->can('manageBankAccounts', $company),
                'bankNumbers' => $user->can('viewBankNumbers', $company),
                'client' => $user->can('seesClientSections', $company),
                'supplier' => $user->can('seesSupplierSections', $company),
                'buyerType' => $user->can('setBuyerType', $company),
                'newAgreement' => $user->can('createAgreement', $company),
                'newOffer' => $company->isActiveClient() && $user->can('create', Offer::class),
                'newOrder' => $company->isActiveClient() && $user->can('create', Order::class),
                'admin' => $user->hasRole('admin'),
                'seeInvestor' => $user->can('seeInvestor', $company),
                'setInvestor' => $user->can('setInvestor', $company),
            ],
            'investor' => $this->tab === 'investor' ? $this->investorData() : null,
            'canManage' => $user->can('editSalesTerms', $company),
            'priceTypes' => PriceType::orderBy('id')->get(['id', 'code', 'name']),
            'managers' => CompanyManager::managers(),
            'currentAnnual' => $this->contracts->first(fn (SalesContract $contract): bool => $contract->type === ContractType::Annual && $contract->year === today()->year),
        ])->title($company->displayName());
    }
}
