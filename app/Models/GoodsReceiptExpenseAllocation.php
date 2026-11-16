<?php

namespace App\Models;

use Database\Factories\GoodsReceiptExpenseAllocationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One expense's share of one accepted receipt line, stored at approval (S12 addendum §3): basis, incl.-VAT share and
 * the net share that goes into the landed cost. Never recomputed (products.weight is 1C-owned and may change).
 */
#[Fillable([
    'goods_receipt_expense_id', 'goods_receipt_item_id', 'basis', 'amount', 'net_amount',
])]
class GoodsReceiptExpenseAllocation extends Model
{
    /** @use HasFactory<GoodsReceiptExpenseAllocationFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'basis' => 'decimal:3',
            'amount' => 'decimal:2',
            'net_amount' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<GoodsReceiptExpense, $this>
     */
    public function expense(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptExpense::class, 'goods_receipt_expense_id');
    }

    /**
     * @return BelongsTo<GoodsReceiptItem, $this>
     */
    public function goodsReceiptItem(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptItem::class);
    }
}
