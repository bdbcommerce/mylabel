<?php

namespace App\Models;

use App\Enums\PaymentDirection;
use App\Enums\PaymentMethod;
use App\Enums\PaymentReviewFlag;
use App\Enums\PaymentStatus;
use App\Enums\SyncState;
use App\Models\Concerns\HasDocumentRelations;
use App\Services\Payments\CreditPosition;
use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Money received from a client or paid to a supplier, allocated to one or more invoices.
 *
 * An outgoing import payment carries the PO's currency but its own exchange_rate on its own exchange_rate_date;
 * the gap to the supplier invoice's rate is an FX gain/loss for accounting, not an error.
 *
 * From 1C only (S11): company_id is null while the payer is unknown to the CRM (D6, payer_tax_id kept and resolved
 * again on every run). unallocated_amount = amount − Σ active allocations (kept under lock by the allocation service).
 */
#[Fillable([
    'number', 'status', 'company_id', 'payer_tax_id', 'payer_name', 'payer_checked_at', 'manager_id', 'created_by',
    'direction', 'method', 'amount', 'currency', 'exchange_rate', 'exchange_rate_date', 'paid_at', 'reference', 'document_date',
    'purpose', 'basis_external_id', 'auto_matched_at', 'review_flag', 'unallocated_amount', 'notes', 'external_1c_id',
    'external_1c_number', 'sync_state', 'synced_at',
])]
class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasDocumentRelations, HasFactory, HasUlids, SoftDeletes;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'exchange_rate' => 'decimal:6',
            'exchange_rate_date' => 'date',
            'paid_at' => 'datetime',
            'payer_checked_at' => 'datetime',
            'document_date' => 'date',
            'auto_matched_at' => 'datetime',
            'unallocated_amount' => 'decimal:2',
            'review_flag' => PaymentReviewFlag::class,
            'synced_at' => 'datetime',
            'status' => PaymentStatus::class,
            'direction' => PaymentDirection::class,
            'method' => PaymentMethod::class,
            'sync_state' => SyncState::class,
        ];
    }

    /**
     * Confirmed incoming UZS payments: the only ones that can be allocated or count as company credit (E8). Never
     * investment money (S12b G9): a payment linked as a contribution, or one the 1C import holds back as
     * "Investor payment?" until finance links it or marks it reviewed.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function creditable(Builder $query): void
    {
        $query->where($query->qualifyColumn('direction'), PaymentDirection::Incoming)
            ->where($query->qualifyColumn('status'), PaymentStatus::Confirmed)
            ->where($query->qualifyColumn('currency'), 'UZS')
            ->whereNull($query->qualifyColumn('investment_agreement_id'))
            ->where(fn (Builder $query) => $query->whereNull($query->qualifyColumn('review_flag'))
                ->orWhere($query->qualifyColumn('review_flag'), '!=', PaymentReviewFlag::InvestorPayment->value));
    }

    /**
     * Investment money (S12b G9): linked to an agreement, or held back as "Investor payment?".
     */
    public function isInvestmentMoney(): bool
    {
        return $this->investment_agreement_id !== null || $this->review_flag === PaymentReviewFlag::InvestorPayment;
    }

    /**
     * The agreement this payment is investment money of (S12b G9).
     *
     * @return BelongsTo<InvestmentAgreement, $this>
     */
    public function investmentAgreement(): BelongsTo
    {
        return $this->belongsTo(InvestmentAgreement::class);
    }

    /**
     * The contribution this incoming payment is (one payment = one contribution).
     *
     * @return HasOne<InvestmentContribution, $this>
     */
    public function investmentContribution(): HasOne
    {
        return $this->hasOne(InvestmentContribution::class);
    }

    /**
     * "Taqsimlanmagan" (spec §5, Q12): creditable, with money not applied, and only while the company's credit is above
     * 0 (refunds are company-level, so a payment's leftover may already be refunded).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function unallocated(Builder $query): void
    {
        $query->creditable()->where($query->qualifyColumn('unallocated_amount'), '>', 0)
            ->whereIn($query->qualifyColumn('company_id'), self::companiesWithCredit());
    }

    /**
     * D6: no company yet (incoming).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function unknownPayer(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('company_id'))->where($query->qualifyColumn('direction'), PaymentDirection::Incoming);
    }

    /**
     * An open review flag other than "unknown payer" (that one has its own chip).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function needsReview(Builder $query): void
    {
        $query->whereNotNull($query->qualifyColumn('review_flag'))->where($query->qualifyColumn('review_flag'), '!=', PaymentReviewFlag::UnknownCompany->value);
    }

    /**
     * Finance's work queue ("Navbat", the sidebar badge): unallocated, unknown payer or needing review; each once.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function queue(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query->unallocated())
            ->orWhere(fn (Builder $query) => $query->unknownPayer())
            ->orWhere(fn (Builder $query) => $query->needsReview()));
    }

    /**
     * Outgoing client payments that close no refund: shown, never touching credit.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function unlinkedOutgoing(Builder $query): void
    {
        $query->where($query->qualifyColumn('direction'), PaymentDirection::Outgoing)
            ->whereNull($query->qualifyColumn('investment_agreement_id'))
            ->whereDoesntHave('refund')
            ->whereDoesntHave('allocations');
    }

    /**
     * Company ids whose credit is above 0 (Q12).
     *
     * @return list<int>
     */
    public static function companiesWithCredit(): array
    {
        return self::query()->creditable()->where('unallocated_amount', '>', 0)->whereNotNull('company_id')->distinct()->pluck('company_id')
            ->filter(fn (int $companyId): bool => CreditPosition::credit($companyId) > 0)->values()->all();
    }

    public function isUnknownPayer(): bool
    {
        return $this->company_id === null && $this->direction === PaymentDirection::Incoming;
    }

    /**
     * The refund an outgoing payment paid (S11 review §2.3).
     *
     * @return HasOne<Refund, $this>
     */
    public function refund(): HasOne
    {
        return $this->hasOne(Refund::class);
    }

    /**
     * @return HasMany<PaymentAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    /**
     * @return MorphToMany<ClientInvoice, $this>
     */
    public function clientInvoices(): MorphToMany
    {
        return $this->morphedByMany(ClientInvoice::class, 'allocatable', 'payment_allocations')
            ->withPivot('amount')
            ->withTimestamps();
    }

    /**
     * @return MorphToMany<SupplierInvoice, $this>
     */
    public function supplierInvoices(): MorphToMany
    {
        return $this->morphedByMany(SupplierInvoice::class, 'allocatable', 'payment_allocations')
            ->withPivot('amount')
            ->withTimestamps();
    }
}
