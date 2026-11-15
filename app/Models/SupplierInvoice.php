<?php

namespace App\Models;

use App\Enums\SupplierInvoiceSource;
use App\Enums\SupplierInvoiceStatus;
use App\Enums\SyncState;
use App\Models\Concerns\HasDocumentRelations;
use Database\Factories\SupplierInvoiceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Bill a supplier sends us (OCR from Telegram, manual or 1C), matched against the PO and goods receipt before payment.
 *
 * For an import PO it carries the PO's currency but its own exchange_rate on its own exchange_rate_date.
 */
#[Fillable([
    'number', 'status', 'company_id', 'manager_id', 'created_by', 'purchase_order_id', 'supplier_number',
    'supplier_date', 'source', 'ocr_payload', 'ocr_confidence', 'submitted_by', 'approved_by', 'approved_at',
    'due_date', 'currency', 'exchange_rate', 'exchange_rate_date', 'subtotal', 'vat_total', 'total', 'notes', 'external_1c_id',
    'external_1c_number', 'sync_state', 'synced_at',
])]
class SupplierInvoice extends Model
{
    /** @use HasFactory<SupplierInvoiceFactory> */
    use HasDocumentRelations, HasFactory, HasUlids, SoftDeletes;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'supplier_date' => 'date',
            'ocr_payload' => 'array',
            'ocr_confidence' => 'decimal:2',
            'approved_at' => 'datetime',
            'due_date' => 'date',
            'exchange_rate' => 'decimal:6',
            'exchange_rate_date' => 'date',
            'subtotal' => 'decimal:2',
            'vat_total' => 'decimal:2',
            'total' => 'decimal:2',
            'synced_at' => 'datetime',
            'status' => SupplierInvoiceStatus::class,
            'source' => SupplierInvoiceSource::class,
            'sync_state' => SyncState::class,
        ];
    }

    /**
     * @return BelongsTo<PurchaseOrder, $this>
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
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
     * @return HasMany<SupplierInvoiceItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(SupplierInvoiceItem::class);
    }

    /**
     * @return MorphMany<PaymentAllocation, $this>
     */
    public function allocations(): MorphMany
    {
        return $this->morphMany(PaymentAllocation::class, 'allocatable');
    }

    /**
     * @return MorphToMany<Payment, $this>
     */
    public function payments(): MorphToMany
    {
        return $this->morphToMany(Payment::class, 'allocatable', 'payment_allocations')
            ->withPivot('amount')
            ->withTimestamps();
    }
}
