<?php

namespace App\Models;

use App\Enums\InvestmentContributionSource;
use Database\Factories\InvestmentContributionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money received from the investor (S12b review §2, G9): a linked incoming 1C payment (one payment = one
 * contribution), or rolled-over principal (Part B). Written only by App\Services\Investments\InvestmentContributions
 * and the 1C payments import.
 */
#[Fillable([
    'investment_agreement_id', 'payment_id', 'source', 'rollover_payout_id', 'amount', 'received_on', 'earmarked_carry',
    'created_by', 'cancelled_at', 'cancel_reason',
])]
class InvestmentContribution extends Model
{
    /** @use HasFactory<InvestmentContributionFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => InvestmentContributionSource::class,
            'amount' => 'decimal:2',
            'earmarked_carry' => 'decimal:2',
            'received_on' => 'date',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * Not cancelled by 1C.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('cancelled_at'));
    }

    /**
     * @return BelongsTo<InvestmentAgreement, $this>
     */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(InvestmentAgreement::class, 'investment_agreement_id');
    }

    /**
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class)->withTrashed();
    }

    /**
     * @return BelongsTo<InvestmentPayout, $this>
     */
    public function rolloverPayout(): BelongsTo
    {
        return $this->belongsTo(InvestmentPayout::class, 'rollover_payout_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
