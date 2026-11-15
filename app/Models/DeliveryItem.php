<?php

namespace App\Models;

use Database\Factories\DeliveryItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Quantity of one order line shipped in a delivery, and (once completed) what the client accepted, its amount
 * (S10 F12) and the consumed reservation row it was split into.
 */
#[Fillable([
    'delivery_id', 'line_no', 'order_item_id', 'qty', 'qty_accepted', 'line_total', 'vat_amount', 'reservation_id',
])]
class DeliveryItem extends Model
{
    /** @use HasFactory<DeliveryItemFactory> */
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
            'qty_accepted' => 'decimal:3',
            'line_total' => 'decimal:2',
            'vat_amount' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Delivery, $this>
     */
    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    /**
     * @return BelongsTo<OrderItem, $this>
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    /**
     * @return BelongsTo<StockReservation, $this>
     */
    public function reservation(): BelongsTo
    {
        return $this->belongsTo(StockReservation::class, 'reservation_id');
    }

    /**
     * Serials handed over on this line (recorded on completion).
     *
     * @return HasMany<DeliveryItemSerial, $this>
     */
    public function serials(): HasMany
    {
        return $this->hasMany(DeliveryItemSerial::class)->orderBy('id');
    }

    /**
     * @return HasMany<Equipment, $this>
     */
    public function equipment(): HasMany
    {
        return $this->hasMany(Equipment::class);
    }
}
