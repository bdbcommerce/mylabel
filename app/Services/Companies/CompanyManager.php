<?php

namespace App\Services\Companies;

use App\Enums\AddressType;
use App\Enums\ClientInvoiceStatus;
use App\Enums\CompanyStatus;
use App\Enums\CompanyType;
use App\Enums\ContractType;
use App\Enums\DocumentHistoryEvent;
use App\Enums\InvestmentAgreementStatus;
use App\Enums\OfferStatus;
use App\Enums\OneCSyncType;
use App\Enums\OrderStatus;
use App\Enums\PaymentDirection;
use App\Enums\PaymentStatus;
use App\Enums\PriceAgreementStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\RefundStatus;
use App\Enums\RegistrationStatus;
use App\Enums\SyncTrigger;
use App\Jobs\RunOneCSync;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\CompanyAddress;
use App\Models\Delivery;
use App\Models\InvestmentAgreement;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PriceAgreement;
use App\Models\PriceType;
use App\Models\PurchaseOrder;
use App\Models\Refund;
use App\Models\ServiceTicket;
use App\Models\User;
use App\Services\Contacts\ParticipantRoles;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Payments\CreditPosition;
use App\Services\Pricing\DefaultPriceType;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Every write on a company card (S8 spec §3-§4), each authorized again here through CompanyPolicy (the Livewire
 * components check first, this is the server's word) and logged in the company's history where the spec asks:
 * money/risk fields as field_changed with old → new, status changes, archive/restore, branches.
 */
class CompanyManager
{
    public function __construct(
        private CompanyHistory $history,
        private CompanyDuplicates $duplicates,
        private CompanyContacts $contacts,
        private ParticipantRoles $roles,
    ) {}

    /**
     * New company (S8 decisions + spec §3): approved at once; a sales-manager creator becomes its manager; a duplicate
     * STIR is refused unless an admin creates it as a branch ($branchNote, logged); pushed to 1C by create-by-STIR
     * after commit (when configured and it has a STIR). A foreign supplier has no STIR (country + registration no.).
     *
     * @param  array{tax_id?: ?string, is_foreign?: bool, country?: ?string, foreign_registration_no?: ?string, legal_name: string, short_name?: ?string, vat_code?: ?string, phone?: ?string, email?: ?string, types: list<string>, price_type_id?: ?int, contract_type?: ?string, manager_id?: ?int, contact?: ?array<string, mixed>}  $data
     *
     * @throws ValidationException
     */
    public function create(User $actor, array $data, ?string $branchNote = null): Company
    {
        Gate::forUser($actor)->authorize('create', Company::class);

        $isForeign = (bool) ($data['is_foreign'] ?? false);
        $stir = CompanyDuplicates::normalizeStir($data['tax_id'] ?? null);
        $types = array_values(array_intersect(array_map(fn (CompanyType $type): string => $type->value, CompanyType::general()), $data['types'] ?? []));
        $canClient = $actor->can('customers.manage');

        if ($types === []) {
            throw ValidationException::withMessages(['types' => __('crm.company_card.types_required')]);
        }

        // Purchase managers (suppliers.manage only) create suppliers: Buyer is not theirs to give (S8 Q2).
        if (! $canClient && in_array(CompanyType::Buyer->value, $types, true)) {
            throw ValidationException::withMessages(['types' => __('companies.create.errors.buyer_not_allowed')]);
        }

        // A supplier without Buyer is a supplier-only card, which only suppliers.manage holders can open (S8 QA D2,
        // pm 2026-11-06): others may tick Supplier only together with Buyer. Foreign companies are supplier-only too.
        if (! $actor->can('suppliers.manage') && ($isForeign || (in_array(CompanyType::Supplier->value, $types, true) && ! in_array(CompanyType::Buyer->value, $types, true)))) {
            throw ValidationException::withMessages([$isForeign ? 'is_foreign' : 'types' => __('companies.create.errors.supplier_needs_suppliers_manage')]);
        }

        if (! $canClient && ! in_array(CompanyType::Supplier->value, $types, true)) {
            throw ValidationException::withMessages(['types' => __('companies.create.errors.supplier_required')]);
        }

        if ($isForeign && (! in_array(CompanyType::Supplier->value, $types, true) || in_array(CompanyType::Buyer->value, $types, true))) {
            throw ValidationException::withMessages(['is_foreign' => __('companies.create.errors.foreign_suppliers_only')]);
        }

        $isClient = in_array(CompanyType::Buyer->value, $types, true);
        $priceType = $isClient && filled($data['price_type_id'] ?? null) ? PriceType::find((int) $data['price_type_id']) : null;

        if ($priceType !== null && ! DefaultPriceType::mayAssign($actor, $priceType)) {
            throw ValidationException::withMessages(['price_type_id' => __('companies.terms.errors.price_type_admin_only')]);
        }

        $managerId = $this->managerForNew($actor, $isClient, $data['manager_id'] ?? null);
        $lockKey = $isForeign ? 'company-create:foreign:'.strtoupper((string) ($data['country'] ?? '')).':'.trim((string) ($data['foreign_registration_no'] ?? '')) : 'company-create:stir:'.$stir;

        return Cache::lock($lockKey, 10)->block(5, function () use ($actor, $data, $branchNote, $isForeign, $stir, $types, $isClient, $priceType, $managerId): Company {
            $duplicate = $isForeign
                ? $this->duplicates->forForeign((string) ($data['country'] ?? ''), (string) ($data['foreign_registration_no'] ?? ''))
                : $this->duplicates->forStir($stir);

            if ($duplicate !== null) {
                $isBranch = filled($branchNote) && $duplicate['kind'] === CompanyDuplicates::APPROVED && $actor->hasRole('admin');

                if (! $isBranch) {
                    throw ValidationException::withMessages([$isForeign ? 'foreign_registration_no' : 'tax_id' => __('companies.create.errors.duplicate_'.$duplicate['kind'])]);
                }
            }

            $company = DB::transaction(function () use ($actor, $data, $branchNote, $isForeign, $stir, $types, $isClient, $priceType, $managerId, $duplicate): Company {
                $company = new Company;
                $company->forceFill([
                    'legal_name' => trim($data['legal_name']),
                    'short_name' => self::nullable($data['short_name'] ?? null),
                    'tax_id' => $isForeign ? null : $stir,
                    'is_foreign' => $isForeign,
                    'country' => $isForeign ? strtoupper((string) $data['country']) : null,
                    'foreign_registration_no' => $isForeign ? trim((string) $data['foreign_registration_no']) : null,
                    'vat_code' => self::nullable($data['vat_code'] ?? null),
                    'phone' => filled($data['phone'] ?? null) ? CompanyContacts::normalizePhone($data['phone']) : null,
                    'email' => self::nullable($data['email'] ?? null),
                    'is_client' => $isClient,
                    'is_supplier' => in_array(CompanyType::Supplier->value, $types, true),
                    'is_transport' => in_array(CompanyType::Transport->value, $types, true),
                    'is_other' => in_array(CompanyType::Other->value, $types, true),
                    'price_type_id' => $isClient ? ($priceType?->id ?? DefaultPriceType::forNewClient()?->id) : null,
                    'contract_type' => $isClient ? ContractType::tryFrom((string) ($data['contract_type'] ?? '')) : null,
                    'manager_id' => $managerId,
                    'status' => CompanyStatus::Active,
                    'registration_status' => RegistrationStatus::Approved,
                    'registration_reviewed_by' => $actor->id,
                    'registration_reviewed_at' => now(),
                ])->save();

                $this->history->created($company, $actor);

                if ($duplicate !== null) {
                    $this->history->event($company, DocumentHistoryEvent::CreatedAsBranch, $actor, trim((string) $branchNote), ['reason' => 'branch', 'same_as' => $duplicate['company']?->displayName()]);
                }

                if (filled($data['contact']['phone'] ?? null) || filled($data['contact']['name'] ?? null)) {
                    $this->contacts->add($company, $actor, $data['contact']);
                }

                return $company;
            });

            $this->queueOneCCreate($company, $actor);

            return $company;
        });
    }

    /**
     * Company details: 1C-owned fields only before the 1C link (S8 §4.5; STIR is fixed after creation). The internal
     * note is CRM-owned and editable always.
     *
     * @param  array{legal_name?: ?string, short_name?: ?string, vat_code?: ?string, phone?: ?string, email?: ?string, notes?: ?string}  $data
     */
    public function updateDetails(Company $company, User $actor, array $data): Company
    {
        Gate::forUser($actor)->authorize('update', $company);

        $values = ['notes' => self::nullable($data['notes'] ?? null)];

        if (! $company->isLinkedToOneC()) {
            if (blank($data['legal_name'] ?? null)) {
                throw ValidationException::withMessages(['details.legal_name' => __('companies.create.errors.legal_name')]);
            }

            $values += [
                'legal_name' => trim((string) $data['legal_name']),
                'short_name' => self::nullable($data['short_name'] ?? null),
                'vat_code' => self::nullable($data['vat_code'] ?? null),
                'phone' => filled($data['phone'] ?? null) ? CompanyContacts::normalizePhone($data['phone']) : null,
                'email' => self::nullable($data['email'] ?? null),
            ];
        }

        $company->forceFill($values)->save();

        return $company;
    }

    /**
     * Price type (admin any, everyone else Client only) and contract type, each logged.
     */
    public function saveSalesTerms(Company $company, User $actor, ?int $priceTypeId, ?ContractType $contractType): Company
    {
        Gate::forUser($actor)->authorize('editSalesTerms', $company);

        return DB::transaction(function () use ($company, $actor, $priceTypeId, $contractType): Company {
            $locked = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();

            if ($priceTypeId !== $locked->price_type_id) {
                $priceType = $priceTypeId === null ? null : PriceType::find($priceTypeId);

                if (($priceTypeId !== null && $priceType === null) || ! Gate::forUser($actor)->allows('setPriceType', [$locked, $priceType])) {
                    throw ValidationException::withMessages(['terms.price_type_id' => __('companies.terms.errors.price_type_admin_only')]);
                }

                $old = $locked->priceType?->name;
                $locked->price_type_id = $priceType?->id;
                $this->history->fieldChanged($locked, 'price_type', $old, $priceType?->name, $actor);
            }

            if ($contractType !== null && $contractType !== $locked->contract_type) {
                $old = $locked->contract_type?->value;
                $locked->contract_type = $contractType;
                // Keys, translated on display (S8 QA L4): the history reads in the viewer's language.
                $this->history->fieldChanged($locked, 'contract_type', $old, $contractType->value, $actor);
            }

            $locked->save();

            return $locked;
        });
    }

    /**
     * Credit limit (whole UZS, null = no limit) and payment terms (days): admin + finance, information only (S8 Q5).
     */
    public function setCreditTerms(Company $company, User $actor, ?int $paymentTermsDays, ?int $creditLimit): Company
    {
        Gate::forUser($actor)->authorize('setCreditTerms', $company);

        return DB::transaction(function () use ($company, $actor, $paymentTermsDays, $creditLimit): Company {
            $locked = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $oldLimit = $locked->credit_limit === null ? null : (int) round((float) $locked->credit_limit);

            $this->history->fieldChanged($locked, 'payment_terms_days', $locked->payment_terms_days, $paymentTermsDays, $actor);
            $this->history->fieldChanged($locked, 'credit_limit', $oldLimit, $creditLimit, $actor);
            $locked->forceFill(['payment_terms_days' => $paymentTermsDays, 'credit_limit' => $creditLimit])->save();

            return $locked;
        });
    }

    /**
     * The types card (at least one; Buyer / Supplier stay while open documents of that kind exist; Buyer only for
     * client-side editors). Contacts' participant roles follow.
     *
     * @param  array<string, bool>  $wanted  CompanyType value => ticked
     *
     * @throws ValidationException
     */
    public function saveTypes(Company $company, User $actor, array $wanted): Company
    {
        Gate::forUser($actor)->authorize('update', $company);
        $wants = fn (CompanyType $type): bool => (bool) ($wanted[$type->value] ?? false);

        // An investor-only company (S12b G1) may have no general type.
        if (! $company->is_investor && ! collect(CompanyType::general())->contains(fn (CompanyType $type): bool => $wants($type))) {
            throw ValidationException::withMessages(['types' => __('crm.company_card.types_required')]);
        }

        if ($wants(CompanyType::Buyer) !== $company->is_client && ! Gate::forUser($actor)->allows('setBuyerType', $company)) {
            throw ValidationException::withMessages(['types' => __('companies.types.buyer_needs_customers_manage')]);
        }

        // Turning a client into a supplier-only card needs suppliers.manage (S8 QA D2): otherwise the editor loses it.
        if ($wants(CompanyType::Supplier) && ! $wants(CompanyType::Buyer) && ! ($company->is_supplier && ! $company->is_client) && ! $actor->can('suppliers.manage')) {
            throw ValidationException::withMessages(['types' => __('companies.create.errors.supplier_needs_suppliers_manage')]);
        }

        if ($company->is_client && ! $wants(CompanyType::Buyer)) {
            $open = Offer::where('company_id', $company->id)->whereIn('status', [OfferStatus::Draft, OfferStatus::Sent])->count()
                + Order::where('company_id', $company->id)->whereIn('status', [OrderStatus::New, OrderStatus::Accepted])->count();

            if ($open > 0) {
                throw ValidationException::withMessages(['types' => trans_choice('crm.company_card.types_blocked_buyer', $open, ['count' => $open])]);
            }
        }

        if ($company->is_supplier && ! $wants(CompanyType::Supplier)) {
            $open = PurchaseOrder::where('company_id', $company->id)
                ->whereNotIn('status', [PurchaseOrderStatus::Received, PurchaseOrderStatus::Closed, PurchaseOrderStatus::Cancelled])
                ->count();

            if ($open > 0) {
                throw ValidationException::withMessages(['types' => trans_choice('crm.company_card.types_blocked_supplier', $open, ['count' => $open])]);
            }
        }

        DB::transaction(function () use ($company, $actor, $wants): void {
            $old = self::typesText($company);
            $company->forceFill(collect(CompanyType::general())->mapWithKeys(fn (CompanyType $type): array => [$type->column() => $wants($type)])->all())->save();
            $this->history->fieldChanged($company, 'types', $old, self::typesText($company), $actor);
            // Every contact's participant roles follow the new types (and their other companies).
            $this->roles->syncCompany($company);
        });

        return $company;
    }

    /**
     * Take an unassigned client (sales manager): row lock; someone faster wins and the caller is told who.
     *
     * @throws TransitionNotAllowed
     */
    public function take(Company $company, User $actor): Company
    {
        return DB::transaction(function () use ($company, $actor): Company {
            $locked = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();

            if ($locked->manager_id !== null) {
                throw new TransitionNotAllowed(__('companies.manager.already_taken', ['name' => $locked->manager?->name ?? '—']));
            }

            Gate::forUser($actor)->authorize('take', $locked);
            $locked->forceFill(['manager_id' => $actor->id])->save();
            $this->history->fieldChanged($locked, 'manager', null, $actor->name, $actor);

            return $locked;
        });
    }

    /**
     * Change or clear the manager (admin). Existing documents keep theirs (CLAUDE.md own-records rule).
     *
     * @throws ValidationException
     */
    public function assignManager(Company $company, User $actor, ?int $managerId): Company
    {
        Gate::forUser($actor)->authorize('assignManager', $company);
        $manager = $managerId === null ? null : self::managers()->firstWhere('id', $managerId);

        if ($managerId !== null && $manager === null) {
            throw ValidationException::withMessages(['manager' => __('companies.manager.errors.invalid')]);
        }

        return DB::transaction(function () use ($company, $actor, $manager): Company {
            $locked = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $old = $locked->manager?->name;
            $locked->forceFill(['manager_id' => $manager?->id])->save();
            $this->history->fieldChanged($locked, 'manager', $old, $manager?->name, $actor);

            return $locked;
        });
    }

    /**
     * Block (admin, finance): no new offers/orders, drafts can't be sent, the customer link can't accept, new orders
     * can't be accepted (the existing isActiveClient() guards). Not sent to 1C. Contacts keep their participant roles and
     * Mini App access to existing documents (user, 2026-11-06).
     *
     * @throws ValidationException
     */
    public function block(Company $company, User $actor, string $reason): Company
    {
        Gate::forUser($actor)->authorize('block', $company);
        $reason = self::requiredText($reason, 'reason', 500);

        return DB::transaction(function () use ($company, $actor, $reason): Company {
            $locked = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === CompanyStatus::Blocked) {
                throw new TransitionNotAllowed(__('companies.status.already_blocked'));
            }

            $locked->forceFill(['status' => CompanyStatus::Blocked, 'blocked_at' => now(), 'blocked_by' => $actor->id, 'block_reason' => $reason])->save();
            $this->history->statusChanged($locked, CompanyStatus::Active, CompanyStatus::Blocked, $actor, $reason);

            return $locked;
        });
    }

    /**
     * @throws ValidationException
     */
    public function unblock(Company $company, User $actor, string $comment): Company
    {
        Gate::forUser($actor)->authorize('block', $company);
        $comment = self::requiredText($comment, 'reason', 500);

        return DB::transaction(function () use ($company, $actor, $comment): Company {
            $locked = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== CompanyStatus::Blocked) {
                throw new TransitionNotAllowed(__('companies.status.not_blocked'));
            }

            $locked->forceFill(['status' => CompanyStatus::Active, 'blocked_at' => null, 'blocked_by' => null, 'block_reason' => null])->save();
            $this->history->statusChanged($locked, CompanyStatus::Blocked, CompanyStatus::Active, $actor, $comment);

            return $locked;
        });
    }

    /**
     * What keeps a company from being archived (S8 §4.7): draft/sent offers, new/accepted orders, open POs, active
     * (in force or scheduled) agreements and drafts waiting for activation; from S11 (review E3b) also issued / partly
     * paid invoices and completed deliveries with accepted goods not yet on an issued invoice (a draft doesn't count
     * as invoiced); from S11 Part B also unallocated credit or negative credit (credit: 1 when ≠ 0), refunds still
     * requested, and confirmed payments with an unallocated amount.
     *
     * @return array{offers: int, orders: int, purchase_orders: int, agreements: int, invoices: int, unbilled_deliveries: int, credit: int, refunds: int, unallocated_payments: int, investments: int}
     */
    public function openDocuments(Company $company): array
    {
        return [
            'offers' => Offer::where('company_id', $company->id)->whereIn('status', [OfferStatus::Draft, OfferStatus::Sent])->count(),
            'orders' => Order::where('company_id', $company->id)->whereIn('status', [OrderStatus::New, OrderStatus::Accepted])->count(),
            'purchase_orders' => PurchaseOrder::where('company_id', $company->id)
                ->whereNotIn('status', [PurchaseOrderStatus::Received, PurchaseOrderStatus::Closed, PurchaseOrderStatus::Cancelled])->count(),
            'agreements' => PriceAgreement::where('company_id', $company->id)
                ->where(fn ($query) => $query->where('status', PriceAgreementStatus::Active)->orWhere(fn ($query) => $query->waiting()))
                ->count(),
            'invoices' => ClientInvoice::where('company_id', $company->id)->whereIn('status', ClientInvoice::OPEN_STATUSES)->count(),
            'unbilled_deliveries' => Delivery::where('company_id', $company->id)->completed()
                ->whereHas('items', fn ($query) => $query->where('qty_accepted', '>', 0))
                ->whereDoesntHave('clientInvoices', fn ($query) => $query->whereNotIn('status', [ClientInvoiceStatus::Draft, ClientInvoiceStatus::Cancelled]))
                ->count(),
            'credit' => CreditPosition::credit($company->id) != 0 ? 1 : 0,
            'refunds' => Refund::where('company_id', $company->id)->where('status', RefundStatus::Requested)->count(),
            'unallocated_payments' => Payment::where('company_id', $company->id)->where('direction', PaymentDirection::Incoming)
                ->where('status', PaymentStatus::Confirmed)->whereNull('investment_agreement_id')->where('unallocated_amount', '>', 0)->count(),
            // S12b G4: investment agreements not closed or cancelled (open carry-over and anything owed keep an
            // agreement from closing).
            'investments' => InvestmentAgreement::where('company_id', $company->id)->whereIn('status', InvestmentAgreementStatus::open())->count(),
            // S14 E5: open service tickets (a unit of theirs may be in our workshop).
            'service_tickets' => ServiceTicket::where('company_id', $company->id)->open()->count(),
        ];
    }

    /**
     * Set or clear the investor flag (S12b G1, G2): investments.manage only, logged as field_changed is_investor
     * (hidden from users without investments.view). Cleared only while no agreement is open.
     *
     * @throws TransitionNotAllowed
     */
    public function setInvestor(Company $company, User $actor, bool $isInvestor): Company
    {
        Gate::forUser($actor)->authorize('setInvestor', $company);

        return DB::transaction(function () use ($company, $actor, $isInvestor): Company {
            $locked = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();

            if ($locked->is_investor === $isInvestor) {
                return $locked;
            }

            if (! $isInvestor && InvestmentAgreement::where('company_id', $locked->id)->whereIn('status', InvestmentAgreementStatus::open())->exists()) {
                throw new TransitionNotAllowed(__('investments.errors.flag_has_agreements'));
            }

            $locked->forceFill(['is_investor' => $isInvestor])->save();
            $this->history->fieldChanged($locked, 'is_investor', ! $isInvestor, $isInvestor, $actor);

            return $locked;
        });
    }

    /**
     * Archive (admin, soft delete): only with no open documents; reason required. 1C never restores it (decision 9).
     *
     * @throws ValidationException|TransitionNotAllowed
     */
    public function archive(Company $company, User $actor, string $reason): Company
    {
        Gate::forUser($actor)->authorize('archive', $company);
        $reason = self::requiredText($reason, 'reason', 500);

        return DB::transaction(function () use ($company, $actor, $reason): Company {
            $locked = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();

            if (array_sum($this->openDocuments($locked)) > 0) {
                throw new TransitionNotAllowed(__('companies.archive.refused'));
            }

            $this->history->event($locked, DocumentHistoryEvent::Archived, $actor, $reason);
            $locked->delete();

            return $locked;
        });
    }

    public function restore(Company $company, User $actor): Company
    {
        Gate::forUser($actor)->authorize('restore', $company);

        return DB::transaction(function () use ($company, $actor): Company {
            $locked = Company::withTrashed()->whereKey($company->id)->lockForUpdate()->firstOrFail();
            $locked->restore();
            $this->history->event($locked, DocumentHistoryEvent::Restored, $actor);

            return $locked;
        });
    }

    /**
     * Add or edit an address (edit scope). Exactly one default per type when one is ticked.
     *
     * @param  array{type: string, address: string, city?: ?string, region?: ?string, contact_name?: ?string, contact_phone?: ?string, is_default?: bool}  $data
     */
    public function saveAddress(Company $company, User $actor, ?int $addressId, array $data): CompanyAddress
    {
        Gate::forUser($actor)->authorize('update', $company);

        return DB::transaction(function () use ($company, $addressId, $data): CompanyAddress {
            $address = $addressId === null ? new CompanyAddress(['company_id' => $company->id]) : $company->addresses()->findOrFail($addressId);
            $type = AddressType::tryFrom($data['type']) ?? AddressType::Delivery;
            $address->fill([
                'type' => $type,
                'address' => trim($data['address']),
                'city' => self::nullable($data['city'] ?? null),
                'region' => self::nullable($data['region'] ?? null),
                'contact_name' => self::nullable($data['contact_name'] ?? null),
                'contact_phone' => filled($data['contact_phone'] ?? null) ? CompanyContacts::normalizePhone($data['contact_phone']) : null,
                'is_default' => (bool) ($data['is_default'] ?? false),
            ])->save();

            if ($address->is_default) {
                $company->addresses()->where('type', $type)->whereKeyNot($address->id)->update(['is_default' => false]);
            }

            return $address;
        });
    }

    public function removeAddress(Company $company, User $actor, int $addressId): void
    {
        Gate::forUser($actor)->authorize('update', $company);
        $company->addresses()->findOrFail($addressId)->delete();
    }

    /**
     * Who may be a client's manager: sales managers (spec §4.7), by name.
     *
     * @return Collection<int, User>
     */
    public static function managers(): Collection
    {
        return User::role('sales-manager')->orderBy('name')->get(['id', 'name']);
    }

    /**
     * The manager of a new company: a sales manager creates it as theirs (fixed); admin/operator pick one or leave it
     * unassigned; suppliers have none.
     */
    private function managerForNew(User $actor, bool $isClient, mixed $managerId): ?int
    {
        if (! $isClient) {
            return null;
        }

        if (! $actor->hasAnyRole(config('crm.company_edit_all', []))) {
            return $actor->id;
        }

        if (blank($managerId)) {
            return null;
        }

        if (! self::managers()->contains('id', (int) $managerId)) {
            throw ValidationException::withMessages(['manager_id' => __('companies.manager.errors.invalid')]);
        }

        return (int) $managerId;
    }

    /**
     * Create-by-STIR after commit (S8 §3): only with a STIR and the endpoint configured; otherwise the company shows
     * "Waiting for 1C" until a "Sync now" of the type picks it up.
     */
    private function queueOneCCreate(Company $company, User $actor): void
    {
        if (blank($company->tax_id) || ! OneCSyncType::CompanyCreate->isConfigured()) {
            return;
        }

        dispatch(new RunOneCSync(OneCSyncType::CompanyCreate, SyncTrigger::Event, $actor->id, (string) $company->id));
    }

    public static function typesText(Company $company): string
    {
        return collect($company->types())->map(fn (CompanyType $type): string => $type->value)->implode(',');
    }

    private static function nullable(mixed $value): ?string
    {
        return filled($value) ? trim((string) $value) : null;
    }

    /**
     * @throws ValidationException
     */
    private static function requiredText(string $text, string $field, int $max): string
    {
        $text = trim($text);

        if ($text === '') {
            throw ValidationException::withMessages([$field => __('companies.errors.reason_required')]);
        }

        if (mb_strlen($text) > $max) {
            throw ValidationException::withMessages([$field => __('companies.errors.reason_too_long', ['max' => $max])]);
        }

        return $text;
    }
}
