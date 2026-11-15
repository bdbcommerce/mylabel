<?php

namespace App\Livewire\Crm\Offers\Concerns;

use App\Enums\CompanyStatus;
use App\Enums\RegistrationStatus;
use App\Models\Company;
use App\Models\Offer;
use App\Models\OfferTemplate;
use App\Models\PriceAgreement;
use App\Models\PriceType;
use App\Models\User;
use App\Services\Documents\OfferWorkflow;
use App\Services\Pricing\PriceResolver;
use App\Services\Search\SearchTerm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;

/**
 * The offer header fields (user decisions 2026-10-18…20), shared by step 1 of a new offer (Create) and the header
 * editor in the draft's panel (Form): client, recipient contact (the default contact pre-selected), valid until,
 * document language (follows the recipient until changed by hand), template, internal price type (from the client
 * card; required when the card has none) and the internal note. Any staff member with offers.manage may pick any
 * active client.
 */
trait EditsOfferHeader
{
    public ?int $companyId = null;

    public ?int $contactUserId = null;

    public ?int $priceTypeId = null;

    public string $language = 'uz';

    /**
     * Whether the language was picked by hand (then a recipient change no longer changes it).
     */
    public bool $languageChosen = false;

    public ?int $templateId = null;

    public string $validUntil = '';

    public string $notes = '';

    public string $clientSearch = '';

    /**
     * The header field names, in form order (also the order of the error summary).
     *
     * @var list<string>
     */
    public const HEADER_FIELDS = ['companyId', 'contactUserId', 'validUntil', 'language', 'templateId', 'priceTypeId', 'notes'];

    #[Computed]
    public function company(): ?Company
    {
        return $this->companyId === null ? null : Company::with(['priceType:id,name', 'manager:id,name'])->find($this->companyId);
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
            ->get(['id', 'legal_name', 'short_name', 'tax_id', 'price_type_id', 'manager_id']);
    }

    /**
     * The client's contacts with their role; the default contact first.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function contacts(): Collection
    {
        if ($this->company === null) {
            return collect();
        }

        $defaultId = $this->company->default_contact_user_id;

        return $this->company->contacts()->orderBy('name')->get(['users.id', 'users.name', 'users.phone', 'users.locale', 'users.telegram_chat_id'])
            ->sortBy(fn (User $contact): int => $contact->id === $defaultId ? 0 : 1)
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

    /**
     * Usable templates plus the chosen one even if it was hidden or deleted since.
     *
     * @return Collection<int, OfferTemplate>
     */
    #[Computed]
    public function templates(): Collection
    {
        $templates = OfferTemplate::query()->usable()->get();

        if ($this->templateId !== null && ! $templates->contains('id', $this->templateId)) {
            $current = OfferTemplate::withTrashed()->find($this->templateId);

            if ($current !== null) {
                $templates->push($current);
            }
        }

        return $templates;
    }

    /**
     * Why the chosen template/language pair would block sending: a warning here, never an error.
     */
    #[Computed]
    public function templateProblem(): ?string
    {
        return OfferWorkflow::templateProblem(new Offer(['offer_template_id' => $this->templateId, 'language' => $this->language]));
    }

    #[Computed]
    public function clientAgreement(): ?PriceAgreement
    {
        return $this->company === null ? null : app(PriceResolver::class)->activeAgreement($this->company);
    }

    /**
     * Picking a client resets the recipient, language and price type to that client's defaults.
     */
    public function selectClient(int $companyId): void
    {
        if ($this->lockedClientId() !== null) {
            return;
        }

        $company = Company::query()->activeClient()->find($companyId);

        if ($company === null) {
            return;
        }

        $this->companyId = $company->id;
        $this->clientSearch = '';
        unset($this->company, $this->contacts, $this->clientAgreement);

        $this->priceTypeId = $company->price_type_id;
        $this->contactUserId = $company->recipientContact()?->id;
        $this->languageChosen = false;
        $this->followContactLanguage();
        $this->resetErrorBag(['companyId', 'priceTypeId', 'contactUserId']);
    }

    public function changeClient(): void
    {
        if ($this->lockedClientId() !== null) {
            return;
        }

        $this->companyId = null;
        $this->contactUserId = null;
        unset($this->company, $this->contacts, $this->clientAgreement);
    }

    public function updatedContactUserId(): void
    {
        $this->followContactLanguage();
    }

    public function updatedLanguage(): void
    {
        if (! in_array($this->language, config('crm.locales'), true)) {
            $this->language = 'uz';
        }

        $this->languageChosen = true;
    }

    /**
     * The rules of step 1 and of the header editor (user, 2026-10-20). A missing contact and the template warning
     * don't block: sending is refused later with the reason.
     *
     * @return array<string, mixed>
     */
    protected function headerRules(): array
    {
        $lockedClientId = $this->lockedClientId();

        return [
            'companyId' => $lockedClientId !== null
                ? ['required', 'integer', Rule::in([$lockedClientId])]
                : ['required', 'integer', Rule::exists('companies', 'id')->where('is_client', true)->where('status', CompanyStatus::Active->value)->where('registration_status', RegistrationStatus::Approved->value)->whereNull('deleted_at')],
            'contactUserId' => ['nullable', 'integer'],
            'validUntil' => ['required', 'date', 'after_or_equal:today'],
            'language' => ['required', Rule::in(config('crm.locales'))],
            'templateId' => [OfferTemplate::query()->exists() ? 'required' : 'nullable', 'integer', Rule::exists('offer_templates', 'id')],
            'priceTypeId' => ['required', 'integer', Rule::exists('price_types', 'id')],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * The client that can't be changed here, or null: a website draft waiting for client verification keeps its
     * pending company (S4); approving the registration or "Belongs to existing company…" changes it.
     */
    public function lockedClientId(): ?int
    {
        return null;
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'companyId.required' => __('crm.offer_editor.errors.client_required'),
            'companyId.exists' => __('crm.offers.errors.client_inactive'),
            'companyId.in' => __('website.crm.errors.client_locked'),
            'validUntil.after_or_equal' => __('crm.offers.form.valid_until_past'),
            'priceTypeId.required' => __('crm.offers.errors.price_type_required'),
            'priceTypeId.exists' => __('crm.offers.errors.price_type_required'),
            'templateId.required' => __('crm.offers.errors.template_required'),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'companyId' => __('crm.offers.form.client'),
            'contactUserId' => __('crm.offer_ui.recipient'),
            'priceTypeId' => __('crm.offer_ui.price_type'),
            'language' => __('crm.offer_ui.language'),
            'templateId' => __('crm.offer_ui.template'),
            'validUntil' => __('crm.offers.valid_until'),
            'notes' => __('crm.offer_ui.notes_internal'),
            'lines.*.product_id' => __('crm.documents.product'),
            'lines.*.qty' => __('crm.documents.qty'),
            'lines.*.discount_pct' => __('crm.offers.form.discount_pct'),
            'lines.*.unit_price' => __('crm.documents.unit_price'),
        ];
    }

    /**
     * The header as OfferWorkflow takes it.
     *
     * @param  array<string, mixed>|null  $fields  header field values (default: the fields on screen)
     * @return array{company_id: int, contact_user_id: ?int, price_type_id: ?int, language: string, offer_template_id: ?int, valid_until: string, notes: ?string}
     */
    protected function headerForWorkflow(?array $fields = null): array
    {
        $fields ??= $this->headerFields();

        return [
            'company_id' => (int) $fields['companyId'],
            'contact_user_id' => $fields['contactUserId'],
            'price_type_id' => $fields['priceTypeId'],
            'language' => $fields['language'],
            'offer_template_id' => $fields['templateId'],
            'valid_until' => $fields['validUntil'],
            'notes' => trim((string) $fields['notes']) === '' ? null : trim((string) $fields['notes']),
        ];
    }

    /**
     * @return array{companyId: ?int, contactUserId: ?int, priceTypeId: ?int, language: string, languageChosen: bool, templateId: ?int, validUntil: string, notes: string}
     */
    protected function headerFields(): array
    {
        return [
            'companyId' => $this->companyId,
            'contactUserId' => $this->contactUserId,
            'priceTypeId' => $this->priceTypeId,
            'language' => $this->language,
            'languageChosen' => $this->languageChosen,
            'templateId' => $this->templateId,
            'validUntil' => $this->validUntil,
            'notes' => $this->notes,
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
        $this->templateId = $fields['templateId'];
        $this->validUntil = $fields['validUntil'];
        $this->notes = $fields['notes'];
        $this->clientSearch = '';
        unset($this->company, $this->contacts, $this->clientAgreement, $this->templateProblem, $this->templates);
    }

    /**
     * The document language follows the recipient's interface language until picked by hand (else uz).
     */
    private function followContactLanguage(): void
    {
        if ($this->languageChosen) {
            return;
        }

        $locale = $this->contactUserId === null ? null : User::query()->whereKey($this->contactUserId)->value('locale');
        $this->language = in_array($locale, config('crm.locales'), true) ? $locale : 'uz';
    }
}
