<?php

namespace App\Models;

use App\Enums\InvestmentPayoutStatus;
use App\Enums\InvestmentPayoutType;
use App\Enums\SyncState;
use Database\Factories\InvestmentPayoutFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Money paid to the investor (S12b review §2.2): profit share, principal return or rollover. Number
 * IPY-YYYY-NNNNNN. Schema only in Part A; the payout workflow is Part B, the 1C push Part D.
 */
#[Fillable([
    'number', 'status', 'type', 'investment_agreement_id', 'company_id', 'investment_settlement_id', 'created_by',
    'amount', 'tax_withheld', 'net_amount', 'paid_amount', 'currency', 'company_bank_account_id', 'bank_account_snapshot',
    'payment_id', 'paid_at', 'notes',
])]
class InvestmentPayout extends Model
{
    /** @use HasFactory<InvestmentPayoutFactory> */
    use HasFactory, HasUlids;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => InvestmentPayoutStatus::class,
            'type' => InvestmentPayoutType::class,
            'amount' => 'decimal:2',
            'tax_withheld' => 'decimal:2',
            'net_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'bank_account_snapshot' => 'array',
            'approved_at' => 'datetime',
            'self_approved' => 'boolean',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'synced_at' => 'datetime',
            'sync_next_attempt_at' => 'datetime',
            'sync_state' => SyncState::class,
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
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class)->withTrashed();
    }

    /**
     * @return BelongsTo<InvestmentSettlement, $this>
     */
    public function settlement(): BelongsTo
    {
        return $this->belongsTo(InvestmentSettlement::class, 'investment_settlement_id');
    }

    /**
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class)->withTrashed();
    }

    /**
     * @return BelongsTo<CompanyBankAccount, $this>
     */
    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(CompanyBankAccount::class, 'company_bank_account_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return MorphMany<DocumentStatusHistory, $this>
     */
    public function statusHistory(): MorphMany
    {
        return $this->morphMany(DocumentStatusHistory::class, 'documentable');
    }
}
