<?php

namespace App\Models;

use App\Services\Search\SearchTerm;
use Database\Factories\SupplierProductAliasFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A matching dictionary entry (S13 "line linking"): this supplier's text for one of our products. Written by
 * App\Services\Documents\SupplierProductAliases; editing or deleting an entry never changes an invoice already linked.
 */
#[Fillable(['company_id', 'key', 'text', 'product_id', 'created_by', 'updated_by'])]
class SupplierProductAlias extends Model
{
    /** @use HasFactory<SupplierProductAliasFactory> */
    use HasFactory;

    /**
     * The dictionary key of a supplier's line text (SearchTerm::fold rules), at most 255 characters.
     */
    public static function keyFor(?string $text): string
    {
        return mb_substr(SearchTerm::fold((string) $text), 0, 255);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
