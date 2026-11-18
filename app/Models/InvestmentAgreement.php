<?php

namespace App\Models;

use App\Enums\DocumentHistoryEvent;
use App\Enums\InvestmentAgreementStatus;
use App\Enums\InvestmentPrincipalTerms;
use Database\Factories\InvestmentAgreementFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * An investment agreement (S12b review §2): one investor (a company with is_investor) and one period. Its pool is
 * the POs tagged to it; contributions are linked incoming 1C payments. Renewals form a chain (renewed_from_id,
 * chain_root_id). "Waiting for activation" = a draft with submitted_at. Workflow: InvestmentAgreementWorkflow.
 */
#[Fillable([
    'number', 'status', 'company_id', 'contact_user_id', 'created_by', 'language', 'committed_amount', 'currency',
    'profit_share_pct', 'profit_basis', 'starts_on', 'ends_on', 'principal_terms', 'paper_number', 'signed_on',
    'investor_note', 'internal_note', 'renewed_from_id', 'chain_root_id',
])]
class InvestmentAgreement extends Model
{
    /** @use HasFactory<InvestmentAgreementFactory> */
    use HasFactory, HasUlids;

    public const DEFAULT_PROFIT_SHARE_PCT = 50;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => InvestmentAgreementStatus::class,
            'principal_terms' => InvestmentPrincipalTerms::class,
            'committed_amount' => 'decimal:2',
            'profit_share_pct' => 'decimal:2',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'signed_on' => 'date',
            'submitted_at' => 'datetime',
            'activated_at' => 'datetime',
            'self_activated' => 'boolean',
            'ended_at' => 'datetime',
            'run_off_next_settlement_on' => 'date',
            'run_off_ended_at' => 'datetime',
            'closed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function isDraft(): bool
    {
        return $this->status === InvestmentAgreementStatus::Draft;
    }

    public function isWaiting(): bool
    {
        return $this->isDraft() && $this->submitted_at !== null;
    }

    /**
     * The badge (spec §0): "waiting" is a draft with submitted_at (a label, not a status).
     *
     * @return array{state: string, label: string, tone: string}
     */
    public function badge(): array
    {
        return $this->isWaiting()
            ? ['state' => 'waiting', 'label' => __('investments_ui.states.waiting'), 'tone' => 'warn']
            : ['state' => $this->status->value, 'label' => $this->status->label(), 'tone' => $this->status->tone()];
    }

    public function isActive(): bool
    {
        return $this->status === InvestmentAgreementStatus::Active;
    }

    /**
     * The chain's first agreement id (this one when it is not a renewal).
     */
    public function chainRootId(): string
    {
        return (string) ($this->chain_root_id ?? $this->id);
    }

    /**
     * Was it ever sent for activation or activated? Then it can only be cancelled, never deleted.
     */
    public function wasSubmitted(): bool
    {
        return $this->submitted_at !== null || $this->activated_at !== null
            || $this->statusHistory()->where('event', DocumentHistoryEvent::Submitted)->exists();
    }

    /**
     * Active agreements whose period has ended (the daily end job).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function endDue(Builder $query): void
    {
        $query->where('status', InvestmentAgreementStatus::Active)
            ->whereNotNull('ends_on')
            ->where('ends_on', '<', today()->toDateString());
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(User::class, 'contact_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function activator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activated_by');
    }

    /**
     * The agreement this one renews.
     *
     * @return BelongsTo<self, $this>
     */
    public function renewedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'renewed_from_id');
    }

    /**
     * The renewal made from this agreement (at most one).
     *
     * @return HasOne<self, $this>
     */
    public function renewal(): HasOne
    {
        return $this->hasOne(self::class, 'renewed_from_id');
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function chainRoot(): BelongsTo
    {
        return $this->belongsTo(self::class, 'chain_root_id');
    }

    /**
     * The POs of the pool (G10).
     *
     * @return HasMany<PurchaseOrder, $this>
     */
    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    /**
     * @return HasMany<InvestmentContribution, $this>
     */
    public function contributions(): HasMany
    {
        return $this->hasMany(InvestmentContribution::class);
    }

    /**
     * Payments marked as this agreement's investment money.
     *
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * @return HasMany<InvestmentSettlement, $this>
     */
    public function settlements(): HasMany
    {
        return $this->hasMany(InvestmentSettlement::class);
    }

    /**
     * Carry items this agreement handed on (or still holds in run-off).
     *
     * @return HasMany<InvestmentCarryItem, $this>
     */
    public function carryOut(): HasMany
    {
        return $this->hasMany(InvestmentCarryItem::class, 'from_agreement_id');
    }

    /**
     * Carry items this agreement took in from its predecessor.
     *
     * @return HasMany<InvestmentCarryItem, $this>
     */
    public function carryIn(): HasMany
    {
        return $this->hasMany(InvestmentCarryItem::class, 'to_agreement_id');
    }

    /**
     * @return HasMany<InvestmentPayout, $this>
     */
    public function payouts(): HasMany
    {
        return $this->hasMany(InvestmentPayout::class);
    }

    /**
     * @return MorphMany<DocumentStatusHistory, $this>
     */
    public function statusHistory(): MorphMany
    {
        return $this->morphMany(DocumentStatusHistory::class, 'documentable');
    }

    /**
     * The optional scan of the signed paper (kind signed_agreement) lives here.
     *
     * @return MorphMany<Attachment, $this>
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}
