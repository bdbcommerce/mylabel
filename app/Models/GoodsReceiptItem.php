<?php

namespace App\Models;

use App\Enums\EquipmentCondition;
use App\Enums\GoodsReceiptRejectReason;
use Database\Factories\GoodsReceiptItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Received (accepted) and rejected quantity of one PO line in a goods receipt (S12 G15–G23): reject reason, condition
 * and supplier warranty of the units, and the serials typed while it is a draft (equipment rows come at approval).
 */
#[Fillable([
    'goods_receipt_id', 'line_no', 'purchase_order_item_id', 'product_id', 'is_substitution', 'qty_received',
    'qty_rejected', 'reject_reason_code', 'reject_reason_text', 'condition', 'supplier_warranty_months', 'serials',
])]
class GoodsReceiptItem extends Model
{
    /** @use HasFactory<GoodsReceiptItemFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_substitution' => 'boolean',
            'qty_received' => 'decimal:3',
            'qty_rejected' => 'decimal:3',
            'reject_reason_code' => GoodsReceiptRejectReason::class,
            'condition' => EquipmentCondition::class,
            'supplier_warranty_months' => 'integer',
            'serials' => 'array',
        ];
    }

    /**
     * @return list<string>
     */
    public function serialList(): array
    {
        return array_values(array_map('strval', (array) ($this->serials ?? [])));
    }

    /**
     * @return BelongsTo<GoodsReceipt, $this>
     */
    public function goodsReceipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class);
    }

    /**
     * @return BelongsTo<PurchaseOrderItem, $this>
     */
    public function purchaseOrderItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderItem::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return HasMany<Equipment, $this>
     */
    public function equipment(): HasMany
    {
        return $this->hasMany(Equipment::class);
    }

    /**
     * @return HasMany<GoodsReceiptExpenseAllocation, $this>
     */
    public function expenseAllocations(): HasMany
    {
        return $this->hasMany(GoodsReceiptExpenseAllocation::class);
    }

    /**
     * @return HasMany<SupplierInvoiceItem, $this>
     */
    public function supplierInvoiceItems(): HasMany
    {
        return $this->hasMany(SupplierInvoiceItem::class);
    }
}
