<?php

namespace App\Models;

use App\Enums\InvestmentSettlementLineKind;
use Database\Factories\InvestmentSettlementLineFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One audit line of a settlement (S12b review §2): a recognised sale, a write-off, a recovery or an adjustment.
 */
#[Fillable([
    'investment_settlement_id', 'kind', 'product_id', 'goods_receipt_item_id', 'investment_carry_item_id',
    'delivery_item_id', 'order_item_id', 'client_invoice_id', 'qty', 'landed_unit_cost', 'cost_total', 'revenue_net',
    'funded_fraction', 'paid_on',
])]
class InvestmentSettlementLine extends Model
{
    /** @use HasFactory<InvestmentSettlementLineFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => InvestmentSettlementLineKind::class,
            'qty' => 'decimal:3',
            'landed_unit_cost' => 'decimal:2',
            'cost_total' => 'decimal:2',
            'revenue_net' => 'decimal:2',
            'funded_fraction' => 'decimal:6',
            'paid_on' => 'date',
        ];
    }

    /**
     * @return BelongsTo<InvestmentSettlement, $this>
     */
    public function settlement(): BelongsTo
    {
        return $this->belongsTo(InvestmentSettlement::class, 'investment_settlement_id');
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /**
     * @return BelongsTo<GoodsReceiptItem, $this>
     */
    public function goodsReceiptItem(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptItem::class);
    }

    /**
     * @return BelongsTo<InvestmentCarryItem, $this>
     */
    public function carryItem(): BelongsTo
    {
        return $this->belongsTo(InvestmentCarryItem::class, 'investment_carry_item_id');
    }

    /**
     * @return BelongsTo<DeliveryItem, $this>
     */
    public function deliveryItem(): BelongsTo
    {
        return $this->belongsTo(DeliveryItem::class);
    }

    /**
     * @return BelongsTo<OrderItem, $this>
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    /**
     * @return BelongsTo<ClientInvoice, $this>
     */
    public function clientInvoice(): BelongsTo
    {
        return $this->belongsTo(ClientInvoice::class);
    }
}
