<?php

namespace App\Models;

use App\Enums\AttributeType;
use Database\Factories\ProductAttributeValueFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One spec value of a product (CRM-owned): option codes and text in value_text, numbers and booleans (0/1) in
 * value_number. A multiselect attribute has one row per selected value. Write through Product::syncSpecValues().
 */
#[Fillable([
    'product_id', 'product_attribute_id', 'value_text', 'value_number',
])]
class ProductAttributeValue extends Model
{
    /** @use HasFactory<ProductAttributeValueFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'value_number' => 'decimal:4',
        ];
    }

    /**
     * The stored value as PHP: a string, a float, or a bool for a boolean attribute.
     */
    public function value(): string|float|bool|null
    {
        return match (true) {
            $this->value_text !== null => $this->value_text,
            $this->value_number === null => null,
            $this->productAttribute?->type === AttributeType::Boolean => (float) $this->value_number === 1.0,
            default => (float) $this->value_number,
        };
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<ProductAttribute, $this>
     */
    public function productAttribute(): BelongsTo
    {
        return $this->belongsTo(ProductAttribute::class);
    }
}
