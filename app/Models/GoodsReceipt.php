<?php

namespace App\Models;

use App\Enums\GoodsReceiptStatus;
use App\Enums\SyncState;
use App\Models\Concerns\HasDocumentRelations;
use Database\Factories\GoodsReceiptFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Goods received against a purchase order, entered in the CRM and pushed to 1C. Never edits stock_balances directly
 * (stock comes back through 1C's stock sync, G32).
 *
 * S12 (review §2.2 as replaced by the addendum §1): the purchase manager counts the goods (draft) and submits them;
 * "waiting for approval" = draft with submitted_at (a label, not a status); an admin adds expenses and approves, which
 * posts it (approved_at), creates the equipment rows and queues it for 1C. An admin may cancel a posted receipt.
 * All writes go through GoodsReceiptWorkflow; who may do what is GoodsReceiptPolicy.
 */
#[Fillable([
    'number', 'status', 'company_id', 'manager_id', 'created_by', 'purchase_order_id', 'warehouse_id',
    'received_by', 'received_at', 'submitted_by', 'submitted_at', 'approved_by', 'approved_at', 'self_approved',
    'returned_by', 'returned_at', 'return_comment', 'cancelled_by', 'cancelled_at', 'supplier_delivery_note', 'notes',
    'external_1c_id', 'external_1c_number', 'sync_state', 'synced_at', 'sync_attempts', 'sync_next_attempt_at',
])]
class GoodsReceipt extends Model
{
    /** @use HasFactory<GoodsReceiptFactory> */
    use HasDocumentRelations, HasFactory, HasUlids, SoftDeletes;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'received_at' => 'datetime',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'self_approved' => 'boolean',
            'returned_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'synced_at' => 'datetime',
            'sync_attempts' => 'integer',
            'sync_next_attempt_at' => 'datetime',
            'status' => GoodsReceiptStatus::class,
            'sync_state' => SyncState::class,
        ];
    }

    /**
     * Waiting for an admin's approval (the admin's badge), oldest first by the caller.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function waitingForApproval(Builder $query): void
    {
        $query->where('status', GoodsReceiptStatus::Draft)->whereNotNull('submitted_at');
    }

    /**
     * Not posted yet (draft, incl. waiting): its qty counts as pending against the PO's open qty.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->where('status', GoodsReceiptStatus::Draft);
    }

    public function isDraft(): bool
    {
        return $this->status === GoodsReceiptStatus::Draft;
    }

    public function isWaiting(): bool
    {
        return $this->isDraft() && $this->submitted_at !== null;
    }

    /**
     * Back to draft by an admin with a comment, not submitted again yet.
     */
    public function isReturned(): bool
    {
        return $this->isDraft() && $this->submitted_at === null && $this->returned_at !== null;
    }

    public function isPosted(): bool
    {
        return $this->status === GoodsReceiptStatus::Posted;
    }

    /**
     * "Own receipt" (addendum §1): its creator or the person who submitted it.
     */
    public function isOwnedBy(User $user): bool
    {
        return (int) $this->created_by === $user->id || (int) $this->submitted_by === $user->id;
    }

    /**
     * Queued for 1C but its PO isn't in 1C yet: "Waiting for the PO in 1C", never a problem (G30).
     */
    public function awaitsPurchaseOrderInOneC(): bool
    {
        return $this->sync_state === SyncState::Pending && blank($this->purchaseOrder?->external_1c_id);
    }

    /**
     * A cancelled receipt 1C already had (or one of its expenses): never sent, so staff cancel it in 1C by hand (C6).
     */
    public function needsManualOneCCancel(): bool
    {
        // The loaded expenses when a list eager-loaded them (no query per row, S16 QA fix 6).
        return $this->status === GoodsReceiptStatus::Cancelled
            && (filled($this->external_1c_id) || ($this->relationLoaded('expenses')
                ? $this->expenses->contains(fn (GoodsReceiptExpense $expense): bool => filled($expense->external_1c_id))
                : $this->expenses()->whereNotNull('external_1c_id')->exists()));
    }

    /**
     * @return BelongsTo<PurchaseOrder, $this>
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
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
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * @return HasMany<GoodsReceiptItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(GoodsReceiptItem::class)->orderBy('line_no');
    }

    /**
     * Every expense, cancelled ones included (struck through on a cancelled receipt).
     *
     * @return HasMany<GoodsReceiptExpense, $this>
     */
    public function expenses(): HasMany
    {
        return $this->hasMany(GoodsReceiptExpense::class)->orderBy('id');
    }
}
