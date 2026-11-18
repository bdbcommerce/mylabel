<?php

namespace App\Models;

use App\Enums\InvestmentSettlementKind;
use App\Enums\InvestmentSettlementStatus;
use Database\Factories\InvestmentSettlementFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * What the investor is owed for a period or a run-off step, with the chain's loss ledger (S12b review §2, §8.4,
 * §8.8). Schema only in Part A; the settlement engine (Part B) writes it.
 */
#[Fillable([
    'investment_agreement_id', 'chain_root_id', 'kind', 'status', 'period_from', 'cut_off_on', 'revenue_net',
    'cost_of_sales', 'writeoff_cost', 'recovery_revenue', 'adjustments', 'gross_margin', 'pool_landed_cost',
    'contributions_total', 'funded_fraction', 'carry_in_value', 'carry_out_value', 'pending_sales_value', 'other_costs',
    'profit_tax', 'final_profit', 'finance_note', 'investor_base', 'loss_brought_forward', 'loss_used', 'adjusted_base',
    'loss_carried_forward', 'loss_lapsed', 'profit_share_pct', 'investor_share', 'principal_released', 'principal_tied',
    'created_by',
])]
class InvestmentSettlement extends Model
{
    /** @use HasFactory<InvestmentSettlementFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => InvestmentSettlementKind::class,
            'status' => InvestmentSettlementStatus::class,
            'period_from' => 'date',
            'cut_off_on' => 'date',
            'revenue_net' => 'decimal:2',
            'cost_of_sales' => 'decimal:2',
            'writeoff_cost' => 'decimal:2',
            'recovery_revenue' => 'decimal:2',
            'adjustments' => 'decimal:2',
            'gross_margin' => 'decimal:2',
            'pool_landed_cost' => 'decimal:2',
            'contributions_total' => 'decimal:2',
            'funded_fraction' => 'decimal:6',
            'carry_in_value' => 'decimal:2',
            'carry_out_value' => 'decimal:2',
            'pending_sales_value' => 'decimal:2',
            'other_costs' => 'decimal:2',
            'profit_tax' => 'decimal:2',
            'final_profit' => 'decimal:2',
            'investor_base' => 'decimal:2',
            'loss_brought_forward' => 'decimal:2',
            'loss_used' => 'decimal:2',
            'adjusted_base' => 'decimal:2',
            'loss_carried_forward' => 'decimal:2',
            'loss_lapsed' => 'decimal:2',
            'profit_share_pct' => 'decimal:2',
            'investor_share' => 'decimal:2',
            'principal_released' => 'decimal:2',
            'principal_tied' => 'decimal:2',
            'confirmed_at' => 'datetime',
            'approved_at' => 'datetime',
            'self_approved' => 'boolean',
            'reopened_at' => 'datetime',
            'snapshot' => 'array',
            'computed_at' => 'datetime',
            'is_final' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<InvestmentAgreement, $this>
     */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(InvestmentAgreement::class, 'investment_agreement_id');
    }

    /**
     * @return BelongsTo<InvestmentAgreement, $this>
     */
    public function chainRoot(): BelongsTo
    {
        return $this->belongsTo(InvestmentAgreement::class, 'chain_root_id');
    }

    /**
     * @return HasMany<InvestmentSettlementLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(InvestmentSettlementLine::class);
    }

    /**
     * Carry items this settlement created (carry-out).
     *
     * @return HasMany<InvestmentCarryItem, $this>
     */
    public function carryItems(): HasMany
    {
        return $this->hasMany(InvestmentCarryItem::class, 'created_in_settlement_id');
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
     * Finance's source document for the final figure.
     *
     * @return MorphMany<Attachment, $this>
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}
