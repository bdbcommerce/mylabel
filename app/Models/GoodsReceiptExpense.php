<?php

namespace App\Models;

use App\Enums\ExpenseAllocationMethod;
use App\Enums\GoodsReceiptExpenseType;
use App\Enums\SyncState;
use Database\Factories\GoodsReceiptExpenseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An additional cost of a goods receipt (freight, customs, insurance, …; S12 Q15, addendum §3–§7). Entered by an admin
 * while the receipt waits for approval; locked once approved; kept with cancelled_at when the receipt is cancelled.
 * Sent to 1C as its own document after the receipt (GoodsReceiptExpenseSync). Writes: GoodsReceiptWorkflow.
 */
#[Fillable([
    'goods_receipt_id', 'type', 'type_text', 'provider_company_id', 'provider_name', 'amount', 'vat_rate', 'vat_amount',
    'allocation_method', 'manual_shares', 'document_number', 'document_date', 'cancelled_at', 'created_by', 'updated_by',
    'external_1c_id', 'external_1c_number', 'sync_state', 'sync_attempts', 'sync_next_attempt_at', 'synced_at',
])]
class GoodsReceiptExpense extends Model
{
    /** @use HasFactory<GoodsReceiptExpenseFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => GoodsReceiptExpenseType::class,
            'allocation_method' => ExpenseAllocationMethod::class,
            'amount' => 'decimal:2',
            'vat_rate' => 'decimal:2',
            'vat_amount' => 'decimal:2',
            'manual_shares' => 'array',
            'document_date' => 'date',
            'cancelled_at' => 'datetime',
            'sync_state' => SyncState::class,
            'sync_attempts' => 'integer',
            'sync_next_attempt_at' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }

    /**
     * Not cancelled (counts in the landed cost and goes to 1C).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->whereNull('cancelled_at');
    }

    /**
     * The amount without its VAT: what is spread into cost (input VAT is recoverable).
     */
    public function netAmount(): float
    {
        return (float) $this->amount - (float) $this->vat_amount;
    }

    public function providerLabel(): string
    {
        return $this->provider?->displayName() ?? (string) $this->provider_name;
    }

    /**
     * Queued for 1C but its receipt isn't in 1C yet: "Waiting for the receipt in 1C", never a problem.
     */
    public function awaitsReceiptInOneC(): bool
    {
        return $this->sync_state === SyncState::Pending && blank($this->goodsReceipt?->external_1c_id);
    }

    /**
     * Queued for 1C but its provider company has no 1C id: "Waiting for the provider in 1C", never a problem.
     */
    public function awaitsProviderInOneC(): bool
    {
        return $this->sync_state === SyncState::Pending && $this->provider_company_id !== null && blank($this->provider?->external_1c_id);
    }

    /**
     * @return BelongsTo<GoodsReceipt, $this>
     */
    public function goodsReceipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'provider_company_id')->withTrashed();
    }

    /**
     * @return HasMany<GoodsReceiptExpenseAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(GoodsReceiptExpenseAllocation::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
