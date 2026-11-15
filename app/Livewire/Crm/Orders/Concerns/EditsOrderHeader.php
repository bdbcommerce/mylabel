<?php

namespace App\Livewire\Crm\Orders\Concerns;

use App\Enums\CompanyStatus;
use App\Enums\ContractType;
use App\Enums\RegistrationStatus;
use App\Models\Company;
use App\Models\CompanyAddress;
use App\Models\PriceAgreement;
use App\Models\PriceType;
use App\Models\SalesContract;
use App\Models\User;
use App\Services\Documents\OrderWorkflow;
use App\Services\Documents\SalesContracts;
use App\Services\Pricing\PriceResolver;
use App\Services\Search\SearchTerm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;

/**
 * The order header fields (user decisions 2026-10-21), shared by step 1 of a new order (Create) and the header
 * editor in a new order's panel (Form): client (step 1 only: it is fixed once the order and its contract exist),
 * recipient (the default contact pre-selected), internal price type (from the client card; required when the card
 * has none), document language (follows the recipient until changed by hand), payment terms in days (from the
 * card), delivery address (the default delivery address, or pickup), internal note, and the contract type when the
 * client card has none yet (saved to the card on Continue).
 */
trait EditsOrderHeader
{
    public ?int $companyId = null;

    public ?int $contactUserId = null;

    public ?int $priceTypeId = null;

    public string $language = 'uz';

    public bool $languageChosen = false;

    /**
     * Whole days; '' = not stated, 0 = prepayment.
     */
    public string $paymentTermsDays = '';

    /**
     * One of the client's addresses; null = pickup from our warehouse.
     */
    public ?int $deliveryAddressId = null;

    public string $notes = '';

    /**
     * Asked only when the client card has no contract type yet.
     */
    public ?string $contractType = null;

    public string $clientSearch = '';

    /**
     * The header field names, in form order (also the order of the error summary).
     *
     * @var list<string>
     */
    public const HEADER_FIELDS = ['companyId', 'contractType', 'contactUserId', 'priceTypeId', 'language', 'paymentTermsDays', 'deliveryAddressId', 'notes'];

    #[Computed]
    public function company(): ?Company
    {
        return $this->companyId === null ? null : Company::withTrashed()->with(['priceType:id,name', 'manager:id,name'])->find($this->companyId);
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

        return $query->with(['priceType:id,name', 'manager:id,name'])
            ->withCount('contacts')
            ->orderBy('legal_name')
            ->limit(SearchTerm::LIMIT)
            ->get(['id', 'legal_name', 'short_name', 'tax_id', 'price_type_id', 'manager_id', 'contract_type']);
    }

    /**
     * @return Collection<int, User>
     */
    #[Computed]
    public function contacts(): Collection
    {
        if ($this->company === null) {
            return collect();
        }

        $defaultId = $this->company->default_contact_user_id;

        return $this->company->contacts()->orderBy('name')->get(['users.id', 'users.name', 'users.phone', 'users.locale'])
            ->sortBy(fn (User $contact): int => $contact->id === $defaultId ? 0 : 1)
            ->values();
    }

    /**
     * The client's addresses; delivery addresses first, the default one on top.
     *
     * @return Collection<int, CompanyAddress>
     */
    #[Computed]
    public function addresses(): Collection
    {
        if ($this->company === null) {
            return collect();
        }

        return $this->company->addresses()->get()
            ->sortBy(fn (CompanyAddress $address): string => ($address->type->value === 'delivery' ? '0' : '1').($address->is_default ? '0' : '1').$address->id)
            ->values();
    }

    /**
     * @return Collection<int, PriceType>
     */
    #[Computed]
    public function priceTypes(): Collection
    {
        return PriceType::query()->orderByDesc('is_default')->orderBy('name')->get(['id', 'name']);
    }

    #[Computed]
    public function clientAgreement(): ?PriceAgreement
    {
        return $this->company === null ? null : app(PriceResolver::class)->activeAgreement($this->company);
    }

    /**
     * Step 1's read-only contract box: the annual contract that will be reused, or the next number (a hint).
     *
     * @return array{type: ?ContractType, existing: ?SalesContract, next: string}|null
     */
    #[Computed]
    public function contractPreview(): ?array
    {
        if ($this->company === null) {
            return null;
        }

        return app(SalesContracts::class)->preview($this->company, $this->company->contract_type ?? ContractType::tryFrom((string) $this->contractType));
    }

    /**
     * Picking a client resets every field to that client's defaults.
     */
    public function selectClient(int $companyId): void
    {
        $company = Company::query()->activeClient()->find($companyId);

        if ($company === null) {
            return;
        }

        $this->companyId = $company->id;
        $this->clientSearch = '';
        unset($this->company, $this->contacts, $this->clientAgreement, $this->addresses, $this->contractPreview);

        $this->priceTypeId = $company->price_type_id;
        $this->contactUserId = $company->recipientContact()?->id;
        $this->paymentTermsDays = $company->payment_terms_days === null ? '' : (string) $company->payment_terms_days;
        $this->deliveryAddressId = OrderWorkflow::defaultDeliveryAddressId($company);
        $this->contractType = null;
        $this->languageChosen = false;
        $this->followContactLanguage();
        $this->resetErrorBag(['companyId', 'priceTypeId', 'contactUserId', 'contractType']);
    }

    public function changeClient(): void
    {
        $this->companyId = null;
        $this->contactUserId = null;
        $this->deliveryAddressId = null;
        $this->contractType = null;
        unset($this->company, $this->contacts, $this->clientAgreement, $this->addresses, $this->contractPreview);
    }

    public function updatedContactUserId(): void
    {
        $this->followContactLanguage();
    }

    public function updatedContractType(): void
    {
        unset($this->contractPreview);
    }

    public function updatedLanguage(): void
    {
        if (! in_array($this->language, config('crm.locales'), true)) {
            $this->language = 'uz';
        }

        $this->languageChosen = true;
    }

    /**
     * Whether a missing card contract type is asked here (step 1 only: an existing order already has its contract).
     */
    protected function asksContractType(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    protected function headerRules(): array
    {
        $companyId = $this->companyId;

        return [
            'companyId' => ['required', 'integer', Rule::exists('companies', 'id')->where('is_client', true)->where('status', CompanyStatus::Active->value)->where('registration_status', RegistrationStatus::Approved->value)->whereNull('deleted_at')],
            'contractType' => [$this->asksContractType() && $this->company !== null && $this->company->contract_type === null ? 'required' : 'nullable', Rule::enum(ContractType::class)],
            'contactUserId' => ['nullable', 'integer'],
            'priceTypeId' => ['required', 'integer', Rule::exists('price_types', 'id')],
            'language' => ['required', Rule::in(config('crm.locales'))],
            'paymentTermsDays' => ['nullable', 'integer', 'between:0,365'],
            'deliveryAddressId' => ['nullable', 'integer', Rule::exists('company_addresses', 'id')->where('company_id', $companyId)],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'companyId.required' => __('crm.offer_editor.errors.client_required'),
            'companyId.exists' => __('crm.offers.errors.client_inactive'),
            'contractType.required' => __('orders.errors.contract_type_required'),
            'priceTypeId.required' => __('orders.errors.price_type_required'),
            'priceTypeId.exists' => __('orders.errors.price_type_required'),
            'paymentTermsDays.integer' => __('orders.errors.payment_terms'),
            'paymentTermsDays.between' => __('orders.errors.payment_terms'),
            'deliveryAddressId.exists' => __('orders.errors.address_not_client'),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'companyId' => __('crm.offers.form.client'),
            'contractType' => __('orders.contract.label'),
            'contactUserId' => __('crm.offer_ui.recipient'),
            'priceTypeId' => __('crm.offer_ui.price_type'),
            'language' => __('orders.header.language'),
            'paymentTermsDays' => __('orders.header.payment_terms'),
            'deliveryAddressId' => __('orders.header.delivery'),
            'notes' => __('crm.offer_ui.notes_internal'),
            'lines.*.product_id' => __('crm.documents.product'),
            'lines.*.qty' => __('crm.documents.qty'),
            'lines.*.discount_pct' => __('crm.offers.form.discount_pct'),
            'lines.*.unit_price' => __('crm.documents.unit_price'),
        ];
    }

    /**
     * The header as OrderWorkflow takes it.
     *
     * @param  array<string, mixed>|null  $fields
     * @return array{company_id: int, contact_user_id: ?int, price_type_id: ?int, language: string, payment_terms_days: ?int, delivery_address_id: ?int, notes: ?string, contract_type: ?string}
     */
    protected function headerForWorkflow(?array $fields = null): array
    {
        $fields ??= $this->headerFields();

        return [
            'company_id' => (int) $fields['companyId'],
            'contact_user_id' => $fields['contactUserId'],
            'price_type_id' => $fields['priceTypeId'],
            'language' => $fields['language'],
            'payment_terms_days' => $fields['paymentTermsDays'] === '' || $fields['paymentTermsDays'] === null ? null : (int) $fields['paymentTermsDays'],
            'delivery_address_id' => $fields['deliveryAddressId'],
            'notes' => trim((string) $fields['notes']) === '' ? null : trim((string) $fields['notes']),
            'contract_type' => $fields['contractType'] ?? null,
        ];
    }

    /**
     * @return array{companyId: ?int, contactUserId: ?int, priceTypeId: ?int, language: string, languageChosen: bool, paymentTermsDays: string, deliveryAddressId: ?int, notes: string, contractType: ?string}
     */
    protected function headerFields(): array
    {
        return [
            'companyId' => $this->companyId,
            'contactUserId' => $this->contactUserId,
            'priceTypeId' => $this->priceTypeId,
            'language' => $this->language,
            'languageChosen' => $this->languageChosen,
            'paymentTermsDays' => $this->paymentTermsDays,
            'deliveryAddressId' => $this->deliveryAddressId,
            'notes' => $this->notes,
            'contractType' => $this->contractType,
        ];
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    protected function fillHeaderFields(array $fields): void
    {
        $this->companyId = $fields['companyId'];
        $this->contactUserId = $fields['contactUserId'];
        $this->priceTypeId = $fields['priceTypeId'];
        $this->language = $fields['language'];
        $this->languageChosen = $fields['languageChosen'];
        $this->paymentTermsDays = (string) $fields['paymentTermsDays'];
        $this->deliveryAddressId = $fields['deliveryAddressId'];
        $this->notes = $fields['notes'];
        $this->contractType = $fields['contractType'] ?? null;
        $this->clientSearch = '';
        unset($this->company, $this->contacts, $this->clientAgreement, $this->addresses, $this->contractPreview);
    }

    private function followContactLanguage(): void
    {
        if ($this->languageChosen) {
            return;
        }

        $locale = $this->contactUserId === null ? null : User::query()->whereKey($this->contactUserId)->value('locale');
        $this->language = in_array($locale, config('crm.locales'), true) ? $locale : 'uz';
    }
}
