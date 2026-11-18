<?php

namespace App\Livewire\Crm\Clients;

use App\Enums\CompanyType;
use App\Enums\ContactRole;
use App\Enums\ContractType;
use App\Models\Company;
use App\Models\CompanyRegistration;
use App\Models\PriceType;
use App\Services\Companies\CompanyDuplicates;
use App\Services\Companies\CompanyManager;
use App\Services\Pricing\DefaultPriceType;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * New company (S8 spec §3, screen 3): Tax number · Company · Selling · First contact. The STIR (9 or 14 digits) is
 * checked against every company, archived ones and pending registrations included, as soon as it is complete and
 * again on submit under a lock: a duplicate stops the form with a link; an admin may still create it as a branch
 * (reason required, logged). Foreign suppliers (Q1) give country + registration number instead. Purchase managers
 * create suppliers only (Q2). Approved at once; a sales-manager creator is its manager; queued for 1C create-by-STIR.
 */
#[Layout('layouts::crm')]
class Create extends Component
{
    public string $taxId = '';

    public bool $isForeign = false;

    public string $country = '';

    public string $foreignRegistrationNo = '';

    public string $legalName = '';

    public string $shortName = '';

    public string $vatCode = '';

    public string $phone = '';

    public string $email = '';

    /**
     * @var array<string, bool>
     */
    public array $types = [];

    public string $priceTypeId = '';

    public string $contractType = '';

    public string $managerId = '';

    /**
     * @var array{phone: string, name: string, email: string, contact_role: string, position: string}
     */
    public array $contact = ['phone' => '', 'name' => '', 'email' => '', 'contact_role' => 'other', 'position' => ''];

    #[Locked]
    public bool $asSupplier = false;

    public function mount(): void
    {
        $this->authorize('create', Company::class);
        $user = auth()->user();
        // Supplier mode (S8 QA D2, pm 2026-11-06) only for suppliers.manage holders; anyone else's ?as=supplier is ignored.
        $this->asSupplier = $user->can('suppliers.manage') && (request()->query('as') === 'supplier' || ! $user->can('customers.manage'));

        $this->types = collect(CompanyType::general())->mapWithKeys(fn (CompanyType $type): array => [$type->value => false])->all();
        $this->types[$this->asSupplier ? CompanyType::Supplier->value : CompanyType::Buyer->value] = true;
        $this->priceTypeId = (string) (DefaultPriceType::forNewClient()?->id ?? '');
    }

    public function canGiveBuyer(): bool
    {
        return auth()->user()->can('customers.manage');
    }

    public function picksManager(): bool
    {
        return auth()->user()->hasAnyRole(config('crm.company_edit_all', []));
    }

    /**
     * The live duplicate check (debounced input, 9 or 14 digits; foreign: both fields filled).
     *
     * @return array{kind: string, company: ?Company, registration: ?CompanyRegistration}|null
     */
    #[Computed]
    public function duplicate(): ?array
    {
        if ($this->isForeign) {
            return app(CompanyDuplicates::class)->forForeign(strtoupper(trim($this->country)), $this->foreignRegistrationNo);
        }

        $stir = CompanyDuplicates::normalizeStir($this->taxId);

        return CompanyDuplicates::isStirShaped($stir) ? app(CompanyDuplicates::class)->forStir($stir) : null;
    }

    /**
     * @return Collection<int, PriceType>
     */
    #[Computed]
    public function priceTypes(): Collection
    {
        return PriceType::orderBy('id')->get(['id', 'code', 'name']);
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $clientChosen = (bool) ($this->types[CompanyType::Buyer->value] ?? false);

        return [
            'taxId' => $this->isForeign ? ['nullable'] : ['required', 'regex:/^\s*(\d[\s-]*){9}$|^\s*(\d[\s-]*){14}$/'],
            'country' => $this->isForeign ? ['required', 'string', 'size:2', 'alpha'] : ['nullable'],
            'foreignRegistrationNo' => $this->isForeign ? ['required', 'string', 'max:64'] : ['nullable'],
            'legalName' => ['required', 'string', 'max:255'],
            'shortName' => ['nullable', 'string', 'max:255'],
            'vatCode' => ['nullable', 'string', 'max:20'],
            'phone' => ['nullable', 'regex:/^[\d\s()+-]{7,20}$/'],
            'email' => ['nullable', 'email', 'max:255'],
            'priceTypeId' => $clientChosen ? ['nullable', Rule::exists('price_types', 'id')] : ['nullable'],
            'contractType' => ['nullable', Rule::enum(ContractType::class)],
            'managerId' => ['nullable'],
            'contact.phone' => ['nullable', 'regex:/^[\d\s()+-]{9,20}$/', 'required_with:contact.name'],
            'contact.name' => ['nullable', 'string', 'max:255'],
            'contact.email' => ['nullable', 'email', 'max:255'],
            'contact.contact_role' => ['required', Rule::enum(ContactRole::class)],
            'contact.position' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return collect(['taxId' => 'stir', 'country' => 'country', 'foreignRegistrationNo' => 'foreign_registration_no', 'legalName' => 'legal_name', 'shortName' => 'short_name', 'vatCode' => 'vat_code', 'phone' => 'phone', 'email' => 'email', 'contact.phone' => 'contact_phone', 'contact.name' => 'contact_name', 'contact.email' => 'contact_email'])
            ->map(fn (string $key): string => __('companies.fields.'.$key))->all();
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return ['taxId.regex' => __('companies.create.errors.stir_format')];
    }

    /**
     * Create company (Ctrl/⌘+S). $branchNote: the admin's "Create as a branch…" confirm. Returns the card URL, or
     * null with errors on the form.
     */
    public function createCompany(CompanyManager $companies, ?string $branchNote = null): ?string
    {
        $this->authorize('create', Company::class);
        $this->validate();

        // A branch gets the branch text in its short name when none was typed ("Baraka Market — Chilonzor", spec §3).
        if (filled($branchNote) && trim($this->shortName) === '') {
            $base = $this->duplicate['company']?->displayName() ?? $this->legalName;
            $this->shortName = mb_substr(trim($base).' — '.trim((string) $branchNote), 0, 255);
        }

        try {
            $company = $companies->create(auth()->user(), [
                'tax_id' => $this->taxId,
                'is_foreign' => $this->isForeign,
                'country' => strtoupper(trim($this->country)),
                'foreign_registration_no' => $this->foreignRegistrationNo,
                'legal_name' => $this->legalName,
                'short_name' => $this->shortName,
                'vat_code' => $this->vatCode,
                'phone' => $this->phone,
                'email' => $this->email,
                'types' => array_keys(array_filter($this->types)),
                'price_type_id' => filled($this->priceTypeId) ? (int) $this->priceTypeId : null,
                'contract_type' => $this->contractType,
                'manager_id' => filled($this->managerId) ? (int) $this->managerId : null,
                'contact' => filled($this->contact['phone']) || filled($this->contact['name']) ? $this->contact : null,
            ], $branchNote);
        } catch (ValidationException $exception) {
            unset($this->duplicate);

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $key): array => [self::fieldFor($key) => $messages])->all());
        }

        session()->flash('status', __('companies.create.created', ['name' => $company->displayName()]));

        return route('crm.clients.show', $company);
    }

    /**
     * Restore an archived duplicate (admin): opens its card.
     */
    public function restoreDuplicate(CompanyManager $companies): ?string
    {
        $duplicate = $this->duplicate;

        if (($duplicate['kind'] ?? null) !== CompanyDuplicates::ARCHIVED || $duplicate['company'] === null) {
            return null;
        }

        $companies->restore($duplicate['company'], auth()->user());
        session()->flash('status', __('companies.archive.restored'));

        return route('crm.clients.show', $duplicate['company']);
    }

    public function isTouched(): bool
    {
        return trim($this->taxId.$this->legalName.$this->shortName.$this->phone.$this->email.$this->contact['phone'].$this->contact['name'].$this->foreignRegistrationNo) !== '';
    }

    private static function fieldFor(string $key): string
    {
        return match ($key) {
            'tax_id' => 'taxId',
            'foreign_registration_no' => 'foreignRegistrationNo',
            'is_foreign' => 'isForeign',
            'price_type_id' => 'priceTypeId',
            'manager_id' => 'managerId',
            'legal_name' => 'legalName',
            default => $key,
        };
    }

    public function render(): View
    {
        return view('livewire.crm.clients.create', [
            'managers' => CompanyManager::managers(),
            'contactRoles' => ContactRole::cases(),
            'isAdmin' => auth()->user()->hasRole('admin'),
        ])->title($this->asSupplier ? __('companies.list.new_supplier') : __('companies.list.new_company'));
    }
}
