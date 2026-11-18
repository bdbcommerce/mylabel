<?php

namespace App\Models;

use App\Enums\InvestmentWriteoffReason;
use Database\Factories\InvestmentCarryWriteoffFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A write-off of a carry item (S12b review §8.9): finance proposes, an admin other than the proposer approves.
 * Schema only in Part A.
 */
#[Fillable([
    'investment_carry_item_id', 'reason', 'reason_text', 'proposed_by', 'proposed_at', 'investment_settlement_id',
    'recovered_in_settlement_id', 'recovered_amount',
])]
class InvestmentCarryWriteoff extends Model
{
    /** @use HasFactory<InvestmentCarryWriteoffFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reason' => InvestmentWriteoffReason::class,
            'proposed_at' => 'datetime',
            'approved_at' => 'datetime',
            'self_approved' => 'boolean',
            'rejected_at' => 'datetime',
            'recovered_amount' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<InvestmentCarryItem, $this>
     */
    public function carryItem(): BelongsTo
    {
        return $this->belongsTo(InvestmentCarryItem::class, 'investment_carry_item_id');
    }

    /**
     * @return BelongsTo<InvestmentSettlement, $this>
     */
    public function settlement(): BelongsTo
    {
        return $this->belongsTo(InvestmentSettlement::class, 'investment_settlement_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by');
    }

    /**
     * The optional supporting document.
     *
     * @return MorphMany<Attachment, $this>
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}
