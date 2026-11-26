<?php

namespace App\Models;

use Database\Factories\DeliveryItemSerialFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A serial number handed over on a completed delivery line (S10). Unique per product (normalised: trimmed,
 * lower-case), enforced by the database. Stored only; equipment records come later.
 */
#[Fillable(['delivery_item_id', 'product_id', 'serial', 'serial_normalized', 'cycle'])]
class DeliveryItemSerial extends Model
{
    /** @use HasFactory<DeliveryItemSerialFactory> */
    use HasFactory;

    public static function normalize(string $serial): string
    {
        return mb_strtolower(trim($serial));
    }

    /**
     * @return BelongsTo<DeliveryItem, $this>
     */
    public function deliveryItem(): BelongsTo
    {
        return $this->belongsTo(DeliveryItem::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
