<?php

namespace App\Models;

use App\Enums\PurchaseOrderStatus;
use App\Enums\SyncState;
use App\Models\Concerns\HasDocumentRelations;
use Database\Factories\PurchaseOrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An order to a supplier. May be in a foreign currency for imported goods.
 *
 * Exchange rate: the PO records its own exchange_rate to UZS on its own exchange_rate_date. Its supplier invoice and
 * payment share the currency but each record their own rate and date; the difference is an FX gain/loss.
 *
 * Approval: a PO whose UZS total (total x exchange_rate) is above the `purchase_orders.approval_threshold_uzs` setting
 * goes through `pending_approval` and needs an admin (never its creator) to approve it, recorded as approved_by +
 * approved_at. A PO under the threshold is auto-approved: approved_at is set when it moves to `approved` and
 * approved_by stays null. So approved_by = null with approved_at set means "auto-approved under the threshold",
 * not "approver unknown".
 */
#[Fillable([
    'number', 'status', 'company_id', 'manager_id', 'created_by', 'warehouse_id', 'expected_at',
    'approved_by', 'approved_at', 'supplier_ref', 'currency', 'exchange_rate', 'exchange_rate_date', 'subtotal',
    'vat_total', 'total', 'notes', 'external_1c_id', 'external_1c_number', 'sync_state', 'synced_at',
])]
class PurchaseOrder extends Model
{
    /** @use HasFactory<PurchaseOrderFactory> */
    use HasDocumentRelations, HasFactory, HasUlids, SoftDeletes;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expected_at' => 'date',
            'approved_at' => 'datetime',
            'exchange_rate' => 'decimal:6',
            'exchange_rate_date' => 'date',
            'subtotal' => 'decimal:2',
            'vat_total' => 'decimal:2',
            'total' => 'decimal:2',
            'synced_at' => 'datetime',
            'status' => PurchaseOrderStatus::class,
            'sync_state' => SyncState::class,
        ];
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
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * @return HasMany<PurchaseOrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    /**
     * @return HasMany<GoodsReceipt, $this>
     */
    public function goodsReceipts(): HasMany
    {
        return $this->hasMany(GoodsReceipt::class);
    }

    /**
     * @return HasMany<SupplierInvoice, $this>
     */
    public function supplierInvoices(): HasMany
    {
        return $this->hasMany(SupplierInvoice::class);
    }
}
