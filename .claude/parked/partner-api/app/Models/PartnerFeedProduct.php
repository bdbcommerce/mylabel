<?php

namespace App\Models;

use Database\Factories\PartnerFeedProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One product picked for a partner's feed.
 */
#[Fillable([
    'partner_feed_id', 'product_id', 'added_by',
])]
class PartnerFeedProduct extends Model
{
    /** @use HasFactory<PartnerFeedProductFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<PartnerFeed, $this>
     */
    public function partnerFeed(): BelongsTo
    {
        return $this->belongsTo(PartnerFeed::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
