<?php

namespace App\Models;

use App\Enums\PriceSource;
use App\Enums\ProductKind;
use Database\Factories\OrderItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Order line. Delivered qty is derived from delivery_items; is_backorder marks a line accepted beyond available stock.
 */
#[Fillable([
    'order_id', 'line_no', 'product_id', 'sku', 'name', 'unit', 'qty', 'unit_price', 'list_unit_price', 'discount_pct',
    'vat_rate', 'line_total', 'vat_amount', 'price_source', 'offer_item_id', 'offer_unit_price', 'is_backorder',
])]
class OrderItem extends Model
{
    /** @use HasFactory<OrderItemFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'qty' => 'decimal:3',
            'unit_price' => 'decimal:2',
            'list_unit_price' => 'decimal:2',
            'discount_pct' => 'decimal:2',
            'vat_rate' => 'decimal:2',
            'line_total' => 'decimal:2',
            'vat_amount' => 'decimal:2',
            'offer_unit_price' => 'decimal:2',
            'is_backorder' => 'boolean',
            'price_source' => PriceSource::class,
        ];
    }

    /**
     * A line copied from the accepted offer (user 2026-11-27): it keeps the offer's unit price on save (marker "T").
     */
    public function isCopiedFromOffer(): bool
    {
        return $this->offer_unit_price !== null;
    }

    /**
     * A goods line: reserved on acceptance and shipped on deliveries. Services, SaaS and the delivery-price service
     * line are not (S10 decision 8); a line without a product is neither.
     */
    public function isGoods(): bool
    {
        return $this->product_id !== null && $this->product !== null && $this->product->kind !== ProductKind::Service;
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * The line's product, soft-deleted ones included (the line keeps its snapshot either way).
     *
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /**
     * @return BelongsTo<OfferItem, $this>
     */
    public function offerItem(): BelongsTo
    {
        return $this->belongsTo(OfferItem::class);
    }

    /**
     * @return HasMany<DeliveryItem, $this>
     */
    public function deliveryItems(): HasMany
    {
        return $this->hasMany(DeliveryItem::class);
    }

    /**
     * @return HasMany<PurchaseOrderItem, $this>
     */
    public function purchaseOrderItems(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    /**
     * @return HasMany<ClientInvoiceItem, $this>
     */
    public function clientInvoiceItems(): HasMany
    {
        return $this->hasMany(ClientInvoiceItem::class);
    }

    /**
     * @return MorphMany<StockReservation, $this>
     */
    public function reservations(): MorphMany
    {
        return $this->morphMany(StockReservation::class, 'reservable');
    }
}
