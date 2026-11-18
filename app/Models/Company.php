<?php

namespace App\Models;

use App\Enums\CompanyStatus;
use App\Enums\CompanyType;
use App\Enums\ContactStatus;
use App\Enums\ContractType;
use App\Enums\InvestmentAgreementStatus;
use App\Enums\PriceAgreementStatus;
use App\Enums\RegistrationStatus;
use Database\Factories\CompanyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A legal entity. One row can be a client and a supplier at the same time (is_client / is_supplier).
 */
#[Fillable([
    'legal_name', 'short_name', 'tax_id', 'vat_code', 'is_client', 'is_supplier', 'price_type_id',
    'payment_terms_days', 'credit_limit', 'manager_id', 'status', 'email', 'phone', 'default_contact_user_id', 'notes',
    'external_1c_id', 'contract_type', 'is_transport', 'is_other', 'registration_status', 'registration_reviewed_by',
    'registration_reviewed_at', 'is_foreign', 'country', 'foreign_registration_no', 'blocked_at', 'blocked_by', 'block_reason',
])]
class Company extends Model
{
    /** @use HasFactory<CompanyFactory> */
    use HasFactory, SoftDeletes;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_client' => 'boolean',
            'is_supplier' => 'boolean',
            'is_transport' => 'boolean',
            'is_other' => 'boolean',
            'is_investor' => 'boolean',
            'is_foreign' => 'boolean',
            'blocked_at' => 'datetime',
            'credit_limit' => 'decimal:2',
            'status' => CompanyStatus::class,
            'contract_type' => ContractType::class,
            'registration_status' => RegistrationStatus::class,
            'registration_reviewed_at' => 'datetime',
        ];
    }

    /**
     * Approved, i.e. not a Mini App registration waiting for review (or rejected). A model built in memory without
     * the column counts as approved, the column's default.
     */
    public function isRegistrationApproved(): bool
    {
        return ($this->registration_status ?? RegistrationStatus::Approved) === RegistrationStatus::Approved;
    }

    /**
     * The general company types whose flag is set (buyer = is_client, supplier, transport, other). The investor flag
     * is never listed here: it has its own permission (S12b G2) and is read with $company->is_investor.
     *
     * @return list<CompanyType>
     */
    public function types(): array
    {
        return array_values(array_filter(CompanyType::general(), fn (CompanyType $type): bool => (bool) $this->getAttribute($type->column())));
    }

    /**
     * An investor with no general type (not client, supplier, transport or other): hidden from users without
     * investments.view (S12b, user 2026-11-18).
     */
    public function isInvestorOnly(): bool
    {
        return (bool) $this->is_investor && $this->types() === [];
    }

    /**
     * Leave out investor-only companies unless $user has investments.view (lists, counts, pickers, search).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, ?User $user): void
    {
        if ($user?->can('investments.view')) {
            return;
        }

        $query->where(fn (Builder $query) => $query->where($query->qualifyColumn('is_investor'), false)
            ->orWhere($query->qualifyColumn('is_client'), true)
            ->orWhere($query->qualifyColumn('is_supplier'), true)
            ->orWhere($query->qualifyColumn('is_transport'), true)
            ->orWhere($query->qualifyColumn('is_other'), true));
    }

    /**
     * Investment agreements with this company as the investor (S12b).
     *
     * @return HasMany<InvestmentAgreement, $this>
     */
    public function investmentAgreements(): HasMany
    {
        return $this->hasMany(InvestmentAgreement::class);
    }

    /**
     * Whether this company has an agreement whose money is still coming in (draft or active): its incoming 1C
     * payments are held back as "Investor payment?" instead of being matched to invoices (S12b G9).
     */
    public static function hasAgreementAcceptingContributions(int $companyId): bool
    {
        return InvestmentAgreement::query()
            ->where('company_id', $companyId)
            ->whereIn('status', InvestmentAgreementStatus::acceptingContributions())
            ->exists();
    }

    /**
     * Registrations (Telegram Mini App) that created or joined this company.
     *
     * @return HasMany<CompanyRegistration, $this>
     */
    public function registrations(): HasMany
    {
        return $this->hasMany(CompanyRegistration::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function registrationReviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registration_reviewed_by');
    }

    /**
     * Sales contracts issued to this client (by its orders), newest first.
     *
     * @return HasMany<SalesContract, $this>
     */
    public function salesContracts(): HasMany
    {
        return $this->hasMany(SalesContract::class)->orderByDesc('year')->orderByDesc('seq');
    }

    /**
     * Clients a new sales document may be made for: is_client, active, registration approved, not soft-deleted.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function activeClient(Builder $query): void
    {
        $query->where('is_client', true)
            ->where('status', CompanyStatus::Active)
            ->where('registration_status', RegistrationStatus::Approved);
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function search(Builder $query, string $term): void
    {
        $query->where(fn (Builder $query) => $query
            ->where('legal_name', 'like', "%{$term}%")
            ->orWhere('short_name', 'like', "%{$term}%")
            ->orWhere('tax_id', 'like', "%{$term}%"));
    }

    /**
     * The customers / suppliers list search (S8): the search() fields, plus the company phone and its contacts'
     * phones when the term has at least 3 digits (digits only, so "+998 90 123" matches "99890123…").
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function searchWithPhones(Builder $query, string $term, string $digits): void
    {
        $query->where(function (Builder $query) use ($term, $digits): void {
            $query->search($term);

            if (strlen($digits) >= 3) {
                $query->orWhere('phone', 'like', "%{$digits}%")
                    ->orWhereIn('id', CompanyUser::query()->select('company_id')
                        ->whereIn('user_id', User::query()->select('id')->where('phone', 'like', "%{$digits}%")->orWhere('work_phone', 'like', "%{$digits}%")));
            }
        });
    }

    /**
     * Linked to 1C (has its 1C id): the 1C-owned details are read-only in the CRM from then on (S8).
     */
    public function isLinkedToOneC(): bool
    {
        return filled($this->external_1c_id);
    }

    /**
     * The one agreement in force today (status active, today within its dates), for list rows.
     *
     * @return HasOne<PriceAgreement, $this>
     */
    public function agreementInForce(): HasOne
    {
        return $this->hasOne(PriceAgreement::class)->ofMany(['valid_from' => 'max'], function (Builder $query): void {
            $query->where('status', PriceAgreementStatus::Active)
                ->where('valid_from', '<', today()->addDay()->toDateString())
                ->where('valid_to', '>=', today()->toDateString());
        });
    }

    /**
     * Who blocked the company (S8), while it is blocked.
     *
     * @return BelongsTo<User, $this>
     */
    public function blocker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blocked_by');
    }

    /**
     * The company's change log (S8): created, field_changed, contacts, block, archive, 1C events.
     *
     * @return MorphMany<DocumentStatusHistory, $this>
     */
    public function statusHistory(): MorphMany
    {
        return $this->morphMany(DocumentStatusHistory::class, 'documentable');
    }

    public function isActiveClient(): bool
    {
        return $this->is_client && $this->status === CompanyStatus::Active && $this->isRegistrationApproved() && ! $this->trashed();
    }

    public function displayName(): string
    {
        return $this->short_name ?: $this->legal_name;
    }

    /**
     * @return BelongsTo<PriceType, $this>
     */
    public function priceType(): BelongsTo
    {
        return $this->belongsTo(PriceType::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    /**
     * @return HasMany<CompanyAddress, $this>
     */
    public function addresses(): HasMany
    {
        return $this->hasMany(CompanyAddress::class);
    }

    /**
     * @return HasMany<CompanyBankAccount, $this>
     */
    public function bankAccounts(): HasMany
    {
        return $this->hasMany(CompanyBankAccount::class);
    }

    /**
     * Active contacts only: a person registered through the Mini App is a pending link until approved.
     *
     * @return BelongsToMany<User, $this>
     */
    public function contacts(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->using(CompanyUser::class)
            ->withPivot(['id', 'contact_role', 'position', 'is_primary', 'can_order', 'status'])
            ->wherePivot('status', ContactStatus::Active->value)
            ->withTimestamps();
    }

    /**
     * Every contact link, pending ones included.
     *
     * @return HasMany<CompanyUser, $this>
     */
    public function contactLinks(): HasMany
    {
        return $this->hasMany(CompanyUser::class);
    }

    /**
     * The one default contact for offers (pre-selected recipient).
     *
     * @return BelongsTo<User, $this>
     */
    public function defaultContact(): BelongsTo
    {
        return $this->belongsTo(User::class, 'default_contact_user_id');
    }

    /**
     * Make one of the company's contacts the default contact for offers.
     */
    public function makeDefaultContact(User $contact): void
    {
        if (! $this->contacts()->whereKey($contact->getKey())->exists()) {
            throw new \InvalidArgumentException('The default contact must be one of the company contacts.');
        }

        $this->forceFill(['default_contact_user_id' => $contact->getKey()])->save();
    }

    /**
     * The default contact if still linked, else the first contact by name.
     */
    public function recipientContact(): ?User
    {
        $contacts = $this->contacts()->orderBy('name')->get();

        return $contacts->firstWhere('id', $this->default_contact_user_id) ?? $contacts->first();
    }

    /**
     * @return HasMany<Lead, $this>
     */
    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }

    /**
     * @return HasMany<Tender, $this>
     */
    public function tenders(): HasMany
    {
        return $this->hasMany(Tender::class);
    }

    /**
     * @return HasMany<PriceAgreement, $this>
     */
    public function priceAgreements(): HasMany
    {
        return $this->hasMany(PriceAgreement::class);
    }

    /**
     * @return HasMany<Offer, $this>
     */
    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class);
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * @return HasMany<Delivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }

    /**
     * @return HasMany<ClientInvoice, $this>
     */
    public function clientInvoices(): HasMany
    {
        return $this->hasMany(ClientInvoice::class);
    }

    /**
     * @return HasMany<PurchaseOrder, $this>
     */
    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    /**
     * @return HasMany<GoodsReceipt, $this>
     */
    public function goodsReceipts(): HasMany
    {
        return $this->hasMany(GoodsReceipt::class);
    }

    /**
     * @return HasMany<SupplierInvoice, $this>
     */
    public function supplierInvoices(): HasMany
    {
        return $this->hasMany(SupplierInvoice::class);
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * @return HasMany<Equipment, $this>
     */
    public function equipment(): HasMany
    {
        return $this->hasMany(Equipment::class);
    }

    /**
     * @return HasMany<ServiceTicket, $this>
     */
    public function serviceTickets(): HasMany
    {
        return $this->hasMany(ServiceTicket::class);
    }
}
