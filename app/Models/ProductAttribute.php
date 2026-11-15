<?php

namespace App\Models;

use App\Enums\AttributeType;
use Database\Factories\ProductAttributeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A catalog spec attribute definition (CRM-owned, never written by 1C): key, type, unit, options and uz/ru/en
 * labels. Categories attach it (with filterable + sort) through category_product_attribute; sub-categories
 * inherit it. Its values are ProductAttributeValue rows, unless `spec_field` points at a typed spec column
 * (SPEC_FIELDS), where the finder's compatibility data already lives.
 */
#[Fillable([
    'key', 'type', 'unit', 'options', 'labels', 'spec_field',
])]
class ProductAttribute extends Model
{
    /** @use HasFactory<ProductAttributeFactory> */
    use HasFactory;

    /**
     * spec_field => [typed spec model, column]. A definition with a spec_field reads its value from that column of
     * the product's spec row instead of product_attribute_values.
     *
     * @var array<string, array{0: class-string<Model>, 1: string}>
     */
    public const SPEC_FIELDS = [
        'printer.print_method' => [LabelPrinterSpec::class, 'print_method'],
        'printer.dpi' => [LabelPrinterSpec::class, 'dpi'],
        'printer.max_print_width_mm' => [LabelPrinterSpec::class, 'max_print_width_mm'],
        'printer.max_media_width_mm' => [LabelPrinterSpec::class, 'max_media_width_mm'],
        'label.roll_width_mm' => [LabelSpec::class, 'roll_width_mm'],
        'label.columns' => [LabelSpec::class, 'columns'],
        'label.width_mm' => [LabelSpec::class, 'width_mm'],
        'label.height_mm' => [LabelSpec::class, 'height_mm'],
        'label.material' => [LabelSpec::class, 'material'],
        'label.core_mm' => [LabelSpec::class, 'core_mm'],
        'label.labels_per_roll' => [LabelSpec::class, 'labels_per_roll'],
        'ribbon.type' => [RibbonSpec::class, 'type'],
        'ribbon.width_mm' => [RibbonSpec::class, 'width_mm'],
        'ribbon.length_m' => [RibbonSpec::class, 'length_m'],
        'ribbon.winding' => [RibbonSpec::class, 'winding'],
        'receipt.paper_width_mm' => [ReceiptRollSpec::class, 'paper_width_mm'],
        'receipt.core_mm' => [ReceiptRollSpec::class, 'core_mm'],
        'receipt.length_m' => [ReceiptRollSpec::class, 'length_m'],
        'receipt.outer_diameter_mm' => [ReceiptRollSpec::class, 'outer_diameter_mm'],
        'receipt.paper_type' => [ReceiptRollSpec::class, 'paper_type'],
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => AttributeType::class,
            'options' => 'array',
            'labels' => 'array',
        ];
    }

    /**
     * The name in $locale (default: the current one), falling back to uz, then the key.
     */
    public function label(?string $locale = null): string
    {
        $labels = $this->labels ?? [];

        return $labels[$locale ?? app()->getLocale()] ?? $labels['uz'] ?? $this->key;
    }

    /**
     * The display name of a select/multiselect option code in $locale; an unknown code is shown as is.
     */
    public function optionLabel(string $value, ?string $locale = null): string
    {
        $option = collect($this->options ?? [])->firstWhere('value', $value);
        $labels = $option['labels'] ?? [];

        return $labels[$locale ?? app()->getLocale()] ?? $labels['uz'] ?? $value;
    }

    /**
     * @return list<string>
     */
    public function optionValues(): array
    {
        return collect($this->options ?? [])->pluck('value')->map(fn ($value): string => (string) $value)->all();
    }

    public function isSpecField(): bool
    {
        return $this->spec_field !== null;
    }

    /**
     * @return BelongsToMany<Category, $this, CategoryProductAttribute>
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'category_product_attribute')
            ->using(CategoryProductAttribute::class)
            ->withPivot(['id', 'is_filterable', 'sort'])
            ->withTimestamps();
    }

    /**
     * @return HasMany<ProductAttributeValue, $this>
     */
    public function values(): HasMany
    {
        return $this->hasMany(ProductAttributeValue::class);
    }
}
