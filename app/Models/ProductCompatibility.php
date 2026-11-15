<?php

namespace App\Models;

use Database\Factories\ProductCompatibilityFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * Explicit compatibility (CRM-owned): a part or accessory fits either a product we sell (compatible_product_id)
 * or a model we don't sell, by name (model_name, e.g. "Zebra ZD420t"). Exactly one of the two is set; model_key
 * (the normalised name) is filled on save for finder lookups.
 */
#[Fillable([
    'product_id', 'compatible_product_id', 'model_name',
])]
#[Table('product_compatibility')]
class ProductCompatibility extends Model
{
    /** @use HasFactory<ProductCompatibilityFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::saving(function (ProductCompatibility $compatibility): void {
            $hasProduct = $compatibility->compatible_product_id !== null;
            $hasName = filled($compatibility->model_name);

            if ($hasProduct === $hasName) {
                throw new InvalidArgumentException('A compatibility row needs exactly one of compatible_product_id or model_name.');
            }

            $compatibility->model_name = $hasName ? trim((string) $compatibility->model_name) : null;
            $compatibility->model_key = $hasName ? self::modelKey((string) $compatibility->model_name) : null;
        });
    }

    /**
     * A model name reduced for matching: lower-case letters and digits only ("Zebra ZD-420t" and "zebra zd420t" match).
     */
    public static function modelKey(string $name): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($name));
    }

    /**
     * The fitted device's display name: the product's name, or the free-text model.
     */
    public function modelLabel(): string
    {
        return $this->compatibleProduct?->name ?? (string) $this->model_name;
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function compatibleProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'compatible_product_id');
    }
}
