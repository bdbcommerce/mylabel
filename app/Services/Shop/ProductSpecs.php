<?php

namespace App\Services\Shop;

use App\Enums\AttributeType;
use App\Models\Category;
use App\Models\LabelPrinterSpec;
use App\Models\LabelSpec;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ReceiptRollSpec;
use App\Models\RibbonSpec;
use App\Services\Products\Drawings\DrawingInputs;
use App\Services\Products\Drawings\DrawingSettings;
use App\Services\Products\Drawings\ProductDrawings;
use BackedEnum;
use Illuminate\Database\Eloquent\Collection;
use Locale;

/**
 * Shop display of a product's spec attributes (CRM-owned): the attributes of its category and the category's
 * ancestors (Category::effectiveSpecAttributes()), read from product_attribute_values or, for a `spec_field`
 * attribute, from the typed label printer / label / ribbon spec row. Labels and option names are in the current
 * locale; numbers use the locale's decimal separator and the attribute's unit (lang shop.units).
 *
 * Call prime() with the products first so a page needs a fixed number of queries.
 */
class ProductSpecs
{
    /**
     * spec model => Product relation holding it.
     *
     * @var array<class-string, string>
     */
    private const SPEC_RELATIONS = [
        LabelPrinterSpec::class => 'labelPrinterSpec',
        LabelSpec::class => 'labelSpec',
        RibbonSpec::class => 'ribbonSpec',
        ReceiptRollSpec::class => 'receiptRollSpec',
    ];

    /**
     * Effective attributes per category id.
     *
     * @var array<int, Collection<int, ProductAttribute>>
     */
    private array $attributesByCategory = [];

    /**
     * Eager-load what rows() and summary() read: categories with their parents and attached attributes, spec
     * values and the typed spec rows.
     *
     * @param  Collection<int, Product>  $products
     */
    public function prime(Collection $products): void
    {
        $products->loadMissing(['category.parent', 'specValues', 'labelPrinterSpec', 'labelSpec', 'ribbonSpec', 'receiptRollSpec']);

        $categories = new Collection;
        foreach ($products as $product) {
            foreach ($product->category?->lineage() ?? [] as $category) {
                $categories->push($category);
            }
        }

        // One query for every category on the page and its ancestors (duplicate instances are all filled).
        $categories->loadMissing('specAttributes');
    }

    /**
     * The attributes shown for a product's category, in display order.
     *
     * @return Collection<int, ProductAttribute>
     */
    public function attributesFor(?Category $category): Collection
    {
        if ($category === null) {
            return new Collection;
        }

        return $this->attributesByCategory[$category->id] ??= $category->effectiveSpecAttributes();
    }

    /**
     * Label/value rows for the product page's spec table, in the category's attribute order; empty values skipped.
     *
     * @return list<array{key: string, label: string, value: string}>
     */
    public function rows(Product $product): array
    {
        $rows = [];

        foreach ($this->attributesFor($product->category) as $attribute) {
            $values = $this->values($product, $attribute);

            if ($values !== []) {
                $rows[] = ['key' => $attribute->key, 'label' => $attribute->label(), 'value' => $this->formatList($attribute, $values)];
            }
        }

        return $rows;
    }

    /**
     * A one-line key-spec summary for a product card: the first $limit filled attributes, " · " separated.
     */
    public function summary(Product $product, int $limit = 3): string
    {
        return collect($this->rows($product))->take($limit)->pluck('value')->implode(' · ');
    }

    /**
     * The product's raw values of an attribute: option codes / text, floats for numbers, '1'/'0' for booleans.
     *
     * @return list<string|float>
     */
    public function values(Product $product, ProductAttribute $attribute): array
    {
        if ($attribute->isSpecField()) {
            [$model, $column] = ProductAttribute::SPEC_FIELDS[$attribute->spec_field] ?? [null, null];
            $spec = $model === null ? null : $product->{self::SPEC_RELATIONS[$model]};
            $value = $spec?->{$column};

            return match (true) {
                $value === null => [],
                $value instanceof BackedEnum => [(string) $value->value],
                $attribute->type === AttributeType::Number => [(float) $value],
                default => [(string) $value],
            };
        }

        return $product->specValues
            ->where('product_attribute_id', $attribute->id)
            ->map(fn ($row): string|float => match (true) {
                $row->value_text !== null => (string) $row->value_text,
                $attribute->type === AttributeType::Boolean => (float) $row->value_number === 1.0 ? '1' : '0',
                default => (float) $row->value_number,
            })
            ->values()
            ->all();
    }

    /**
     * @param  list<string|float>  $values
     */
    public function formatList(ProductAttribute $attribute, array $values): string
    {
        if ($attribute->type->hasOptions()) {
            $order = array_flip($attribute->optionValues());
            usort($values, fn ($a, $b): int => ($order[(string) $a] ?? PHP_INT_MAX) <=> ($order[(string) $b] ?? PHP_INT_MAX));
        }

        return implode(', ', array_map(fn (string|float $value): string => $this->formatValue($attribute, $value), $values));
    }

    public function formatValue(ProductAttribute $attribute, string|float $value): string
    {
        return match (true) {
            $attribute->type->hasOptions() => $attribute->optionLabel((string) $value),
            $attribute->type === AttributeType::Boolean => (string) $value === '1' ? __('shop.yes') : __('shop.no'),
            $attribute->type === AttributeType::Number => self::withUnit(self::formatNumber((float) $value), $attribute->unit),
            default => (string) $value,
        };
    }

    /**
     * Spec rows that aren't category attributes (product page, compare): typed media limits, then brand, warranty,
     * origin, packing, SKU. Reads the product's labelPrinterSpec / labelSpec / ribbonSpec / receiptRollSpec and brand
     * (load them first). S11b adds liner / ribbon colour, core notch, "coreless" and calculated diameters / lengths.
     *
     * @return list<array{key: string, label: string, value: string}>
     */
    public function extraRows(Product $product): array
    {
        $rows = [];
        $mm = fn ($value): string => self::withUnit(self::formatNumber((float) $value), 'mm');

        if ($printer = $product->labelPrinterSpec) {
            $rows[] = ['key' => 'max_media_width', 'label' => __('shop.product.rows.max_media_width'), 'value' => $mm($printer->max_media_width_mm)];
            $rows[] = ['key' => 'cores', 'label' => __('shop.product.rows.label_cores'), 'value' => collect($printer->accepted_core_mm ?? [])->map(fn ($core): string => self::formatNumber((float) $core))->implode(' / ').' '.__('shop.product.rows.mm')];
            $rows[] = ['key' => 'max_roll', 'label' => __('shop.product.rows.max_roll_diameter'), 'value' => $mm($printer->max_roll_diameter_mm)];
            $rows[] = ['key' => 'ribbon', 'label' => __('shop.product.rows.ribbon'), 'value' => $printer->takesRibbon()
                ? __('shop.product.rows.ribbon_value', [
                    'width' => self::formatNumber((float) $printer->ribbon_max_width_mm),
                    'length' => self::formatNumber((float) $printer->ribbon_max_length_m),
                    'core' => self::formatNumber((float) $printer->ribbon_core_mm),
                    'winding' => strtoupper(implode(' / ', $printer->ribbon_windings ?? [])),
                ])
                : __('shop.product.rows.ribbon_none')];
        }

        // S11b: the drawing fields, and the roll diameter as entered or, when none is entered, calculated ("≈ … (approx.)").
        $approx = fn (string $value): string => __('shop.product.rows.approx', ['value' => $value]);
        $calculated = fn (DrawingInputs $inputs): ?float => $inputs->isDiameterExact() ? null : $inputs->diameter();
        $settings = app(DrawingSettings::class);

        if ($label = $product->labelSpec) {
            $rows[] = ['key' => 'liner_colour', 'label' => __('shop.product.rows.liner_colour'), 'value' => $label->liner_colour->label()];

            if ($label->roll_diameter_mm !== null) {
                $rows[] = ['key' => 'roll_diameter', 'label' => __('shop.product.rows.roll_diameter'), 'value' => $mm($label->roll_diameter_mm)];
            } elseif (($diameter = $calculated(DrawingInputs::label(ProductDrawings::labelValues($label), $settings))) !== null) {
                $rows[] = ['key' => 'roll_diameter', 'label' => __('shop.product.rows.roll_diameter'), 'value' => $approx($mm($diameter))];
            }
        }

        if ($ribbon = $product->ribbonSpec) {
            $rows[] = ['key' => 'ribbon_core', 'label' => __('shop.product.rows.ribbon_core'), 'value' => $mm($ribbon->core_mm)];
            $rows[] = ['key' => 'ribbon_colour', 'label' => __('shop.product.rows.ribbon_colour'), 'value' => $ribbon->colour->label()];
            $rows[] = ['key' => 'core_notch', 'label' => __('shop.product.rows.core_notch'), 'value' => $ribbon->core_notch->label()];

            if ($ribbon->roll_diameter_mm !== null) {
                $rows[] = ['key' => 'roll_diameter', 'label' => __('shop.product.rows.roll_diameter'), 'value' => $mm($ribbon->roll_diameter_mm)];
            } elseif (($diameter = $calculated(DrawingInputs::ribbon(ProductDrawings::ribbonValues($ribbon), $settings))) !== null) {
                $rows[] = ['key' => 'roll_diameter', 'label' => __('shop.product.rows.roll_diameter'), 'value' => $approx($mm($diameter))];
            }
        }

        if ($receipt = $product->receiptRollSpec) {
            $inputs = DrawingInputs::receipt(ProductDrawings::receiptValues($receipt), $settings);

            if ($receipt->core_mm === null) {
                $rows[] = ['key' => 'receipt_core', 'label' => __('shop.product.rows.core'), 'value' => __('shop.product.rows.coreless')];
            }

            if ($receipt->outer_diameter_mm === null && ($diameter = $calculated($inputs)) !== null) {
                $rows[] = ['key' => 'roll_diameter', 'label' => __('shop.product.rows.roll_diameter'), 'value' => $approx($mm($diameter))];
            }

            if ($receipt->length_m === null && ($length = $inputs->extra['calculated_length_m'] ?? null) !== null) {
                $rows[] = ['key' => 'roll_length', 'label' => __('shop.product.rows.roll_length'), 'value' => $approx(self::withUnit(self::formatNumber((float) $length), 'm'))];
            }
        }

        if ($product->brand) {
            $rows[] = ['key' => 'brand', 'label' => __('shop.product.rows.brand'), 'value' => $product->brand->name];
        }

        if ($product->warranty_months) {
            $rows[] = ['key' => 'warranty', 'label' => __('shop.product.rows.warranty'), 'value' => trans_choice('shop.product.months', $product->warranty_months)];
        }

        if ($product->country_of_origin) {
            $rows[] = ['key' => 'country', 'label' => __('shop.product.rows.country'), 'value' => self::countryName($product->country_of_origin)];
        }

        if ((float) $product->pack_qty > 1) {
            $rows[] = ['key' => 'pack', 'label' => __('shop.product.rows.pack'), 'value' => self::formatNumber((float) $product->pack_qty).' '.Product::unitLabel($product->unit)];
        }

        $rows[] = ['key' => 'sku', 'label' => __('shop.product.rows.sku'), 'value' => $product->sku];

        return $rows;
    }

    public static function countryName(string $code): string
    {
        if (class_exists(Locale::class)) {
            $name = Locale::getDisplayRegion('und-'.strtoupper($code), app()->getLocale());

            if (is_string($name) && $name !== '' && strtoupper($name) !== strtoupper($code)) {
                return $name;
            }
        }

        return strtoupper($code);
    }

    /**
     * A number for display: no trailing zeros, the locale's decimal separator, non-breaking thousands groups.
     */
    public static function formatNumber(float $number): string
    {
        $decimals = abs($number - round($number)) < 0.00001 ? 0 : (abs($number * 10 - round($number * 10)) < 0.00001 ? 1 : 2);

        return number_format($number, $decimals, app()->getLocale() === 'en' ? '.' : ',', "\u{00A0}");
    }

    /**
     * ":value mm" etc. from lang shop.units; an unknown unit is appended as is.
     */
    public static function withUnit(string $value, ?string $unit): string
    {
        if ($unit === null || $unit === '') {
            return $value;
        }

        return trans()->has("shop.units.{$unit}") ? __("shop.units.{$unit}", ['value' => $value]) : "{$value}\u{00A0}{$unit}";
    }

    /**
     * The canonical URL/filter form of a raw value: numbers without trailing zeros ("5.5", "203"), text as is.
     */
    public static function canonical(string|float|int|null $value, AttributeType $type): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($type === AttributeType::Number) {
            if (! is_numeric($value)) {
                return null;
            }

            $formatted = rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.');

            return $formatted === '-0' ? '0' : $formatted;
        }

        if ($type === AttributeType::Boolean) {
            return in_array((string) $value, ['1', '1.0', '1.0000', 'true'], true) || (is_numeric($value) && (float) $value === 1.0) ? '1' : '0';
        }

        return (string) $value;
    }
}
