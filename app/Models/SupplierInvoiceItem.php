<?php

namespace App\Models;

use App\Enums\MatchState;
use App\Enums\SupplierInvoiceLineType;
use Database\Factories\SupplierInvoiceItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Supplier invoice line with its match result: a goods line against its PO line (received-not-invoiced, PO price,
 * VAT), or an expense line against an approved receipt expense (S13 review §4).
 */
#[Fillable([
    'supplier_invoice_id', 'line_no', 'line_type', 'product_id', 'sku', 'name', 'unit', 'qty', 'unit_price',
    'discount_pct', 'vat_rate', 'line_total', 'vat_amount', 'vat_amount_read', 'raw_description',
    'purchase_order_item_id', 'goods_receipt_expense_id', 'match_state', 'match_issues',
])]
class SupplierInvoiceItem extends Model
{
    /** @use HasFactory<SupplierInvoiceItemFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'line_type' => SupplierInvoiceLineType::class,
            'qty' => 'decimal:3',
            'unit_price' => 'decimal:2',
            'discount_pct' => 'decimal:2',
            'vat_rate' => 'decimal:2',
            'line_total' => 'decimal:2',
            'vat_amount' => 'decimal:2',
            'vat_amount_read' => 'decimal:2',
            'match_state' => MatchState::class,
            'match_issues' => 'array',
        ];
    }

    public function isExpense(): bool
    {
        return $this->line_type === SupplierInvoiceLineType::Expense;
    }

    /**
     * @return BelongsTo<SupplierInvoice, $this>
     */
    public function supplierInvoice(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoice::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<PurchaseOrderItem, $this>
     */
    public function purchaseOrderItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderItem::class);
    }

    /**
     * @return BelongsTo<GoodsReceiptExpense, $this>
     */
    public function goodsReceiptExpense(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptExpense::class);
    }
}
