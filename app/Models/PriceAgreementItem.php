<?php

namespace App\Models;

use Database\Factories\PriceAgreementItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One agreed product price inside a price agreement: one line per product, the price whole UZS incl. VAT. No
 * quantity breaks (S8 decision 5: min_qty removed).
 */
#[Fillable([
    'price_agreement_id', 'line_no', 'product_id', 'price',
])]
class PriceAgreementItem extends Model
{
    /** @use HasFactory<PriceAgreementItemFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<PriceAgreement, $this>
     */
    public function priceAgreement(): BelongsTo
    {
        return $this->belongsTo(PriceAgreement::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
