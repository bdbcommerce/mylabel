<?php

namespace App\Models;

use App\Enums\RefundReason;
use App\Enums\RefundStatus;
use App\Enums\SyncState;
use App\Models\Concerns\HasDocumentRelations;
use Database\Factories\RefundFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money back to a client from its unallocated credit (S11 review §2.3, money only, no goods). requested (held off the
 * company's credit, sent to 1C as a refund request) → paid (1C's matching outgoing payment imported, payment_id) or
 * → cancelled (reason required; the amount returns to credit). The client bank account is snapshotted (D5).
 * Screens and the 1C push come in S11 Part B.
 */
#[Fillable([
    'number', 'status', 'company_id', 'manager_id', 'created_by', 'amount', 'paid_amount', 'currency', 'reason_code',
    'reason_text', 'company_bank_account_id', 'bank_account_snapshot', 'payment_id', 'paid_at', 'cancelled_at',
    'cancelled_by', 'external_1c_id', 'external_1c_number', 'sync_state', 'synced_at', 'sync_attempts',
    'sync_next_attempt_at',
])]
class Refund extends Model
{
    /** @use HasFactory<RefundFactory> */
    use HasDocumentRelations, HasFactory, HasUlids;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'bank_account_snapshot' => 'array',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'synced_at' => 'datetime',
            'sync_next_attempt_at' => 'datetime',
            'sync_attempts' => 'integer',
            'status' => RefundStatus::class,
            'reason_code' => RefundReason::class,
            'sync_state' => SyncState::class,
        ];
    }

    /**
     * @return BelongsTo<CompanyBankAccount, $this>
     */
    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(CompanyBankAccount::class, 'company_bank_account_id');
    }

    /**
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
