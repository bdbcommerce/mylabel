<?php

namespace App\Models;

use App\Enums\PriceSource;
use App\Services\OneC\OfferSync;
use Database\Factories\OfferItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Offer line with price snapshot and the pricing rule that produced it.
 */
#[Fillable([
    'offer_id', 'line_no', 'product_id', 'sku', 'name', 'unit', 'qty', 'unit_price', 'list_unit_price', 'discount_pct',
    'vat_rate', 'line_total', 'vat_amount', 'price_source',
])]
class OfferItem extends Model
{
    /** @use HasFactory<OfferItemFactory> */
    use HasFactory;

    /**
     * A line added, changed or removed one by one is a change of its offer for 1C (OfferSync). Bulk deletes
     * (OfferWorkflow::replaceLines) are always followed by creates, which mark it.
     */
    protected static function booted(): void
    {
        $mark = fn (OfferItem $item) => app(OfferSync::class)->markChanged($item->offer_id);

        static::created($mark);
        static::updated($mark);
        static::deleted($mark);
    }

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
            'price_source' => PriceSource::class,
        ];
    }

    /**
     * @return BelongsTo<Offer, $this>
     */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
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
     * @return HasMany<OrderItem, $this>
     */
    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }
}
