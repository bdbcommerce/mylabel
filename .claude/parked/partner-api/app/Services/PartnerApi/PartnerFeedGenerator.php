<?php

namespace App\Services\PartnerApi;

use App\Enums\AttributeType;
use App\Models\PartnerFeed;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductAttributeValue;
use App\Models\ProductImage;
use App\Services\Pricing\PriceResolver;
use App\Services\Pricing\StockAvailability;
use BackedEnum;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Builds a partner's JSON file (user, 2026-10-29) and stores it on the PartnerFeed row, so the API serves it in one
 * read without rebuilding. Only active, not deleted products are written; picked products that are archived or
 * deleted are left out silently, and those with no resolvable price (≤ 0) are left out and remembered in
 * skipped_product_ids for the CRM card. Prices come from PriceResolver::resolveMany() for the partner company at
 * qty 1 (active agreement > company price type > base 1C price; VAT-inclusive whole UZS). Stock is a flag only.
 */
class PartnerFeedGenerator
{
    public const API_VERSION = 'v1';

    /**
     * Typed spec model => the Product relation that loads it.
     *
     * @var array<class-string<Model>, string>
     */
    private const SPEC_RELATIONS = [
        \App\Models\LabelPrinterSpec::class => 'labelPrinterSpec',
        \App\Models\LabelSpec::class => 'labelSpec',
        \App\Models\RibbonSpec::class => 'ribbonSpec',
    ];

    /**
     * @var Collection<int, ProductAttribute>|null
     */
    private ?Collection $typedAttributes = null;

    public function __construct(
        private readonly PriceResolver $prices,
        private readonly StockAvailability $stock,
    ) {}

    public function generate(PartnerFeed $feed): PartnerFeed
    {
        $feed->loadMissing('company');
        $generatedAt = now();

        $products = $feed->products()
            ->with(['brand:id,name', 'category:id,name', 'specValues.productAttribute', 'labelPrinterSpec', 'labelSpec', 'ribbonSpec', 'images'])
            ->orderBy('products.name')
            ->get()
            ->filter(fn (Product $product): bool => $product->isQuotable())
            ->values();

        $resolved = $products->isEmpty() ? [] : $this->prices->resolveMany(
            $feed->company,
            $products->mapWithKeys(fn (Product $product): array => [$product->id => [$product, 1]])->all(),
        );
        $available = $this->stock->forProducts($products->pluck('id')->all());

        $rows = [];
        $skipped = [];

        foreach ($products as $product) {
            $price = $resolved[$product->id] ?? null;

            if ($price === null || $price->unitPrice <= 0) {
                $skipped[] = $product->id;

                continue;
            }

            $rows[] = [
                'sku' => $product->sku,
                'name' => $product->name,
                'brand' => $product->brand?->name,
                'category' => $product->category?->name,
                'unit' => $product->unit,
                'unit_name' => $this->unitNames($product->unit),
                'barcode' => $product->barcode,
                'vat_rate' => $this->number($product->vat_rate),
                'price' => (int) round($price->unitPrice),
                'price_source' => $price->source->value,
                'stock' => ($available[$product->id] ?? 0) > 0 ? 'in_stock' : 'on_order',
                'description' => $product->description,
                'specs' => $this->specs($product),
                'images' => $product->images->map(fn (ProductImage $image): string => $image->url())->values()->all(),
            ];
        }

        $payload = json_encode([
            'api_version' => self::API_VERSION,
            'company' => [
                'name' => $feed->company->displayName(),
                'tax_id' => $feed->company->tax_id,
            ],
            'currency' => 'UZS',
            'prices_include_vat' => true,
            'generated_at' => $generatedAt->toIso8601String(),
            'product_count' => count($rows),
            'products' => $rows,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $feed->forceFill([
            'payload' => $payload,
            'payload_etag' => sha1($payload),
            'generated_at' => $generatedAt,
            'product_count' => count($rows),
            'skipped_product_ids' => $skipped,
        ])->save();

        return $feed;
    }

    /**
     * @return array<string, string>
     */
    private function unitNames(?string $unit): array
    {
        return collect(config('crm.locales'))->mapWithKeys(fn (string $locale): array => [
            $locale => $unit !== null && $unit !== '' && trans()->has("crm.units.{$unit}", $locale) ? __("crm.units.{$unit}", [], $locale) : (string) $unit,
        ])->all();
    }

    /**
     * Generic spec values (one entry per attribute; a list for multiselect) followed by the typed label printer /
     * label / ribbon values that have an attribute definition (ProductAttribute::SPEC_FIELDS).
     *
     * @return list<array{key: string, label: array<string, string>, value: mixed, value_label?: mixed, unit: ?string}>
     */
    private function specs(Product $product): array
    {
        $specs = [];

        foreach ($product->specValues->groupBy('product_attribute_id') as $values) {
            $attribute = $values->first()->productAttribute;

            if ($attribute === null) {
                continue;
            }

            $plain = $values->map(fn (ProductAttributeValue $value): mixed => $this->plain($value->value()))->values()->all();
            $specs[] = $this->spec($attribute, $attribute->type === AttributeType::Multiselect ? $plain : $plain[0]);
        }

        foreach ($this->typedAttributes() as $attribute) {
            [$class, $column] = ProductAttribute::SPEC_FIELDS[$attribute->spec_field] ?? [null, null];
            $relation = self::SPEC_RELATIONS[$class] ?? null;
            $row = $relation !== null ? $product->getRelation($relation) : null;
            $value = $row?->getAttribute($column);

            if ($value === null) {
                continue;
            }

            $specs[] = $this->spec($attribute, $this->plain($value, typed: true));
        }

        return $specs;
    }

    /**
     * @return array{key: string, label: array<string, string>, value: mixed, value_label?: mixed, unit: ?string}
     */
    private function spec(ProductAttribute $attribute, mixed $value): array
    {
        $locales = config('crm.locales');
        $spec = [
            'key' => $attribute->key,
            'label' => collect($locales)->mapWithKeys(fn (string $locale): array => [$locale => $attribute->label($locale)])->all(),
            'value' => $value,
        ];

        if ($attribute->optionValues() !== []) {
            $labelOf = fn (mixed $single): array => collect($locales)->mapWithKeys(fn (string $locale): array => [$locale => $attribute->optionLabel((string) $single, $locale)])->all();
            $spec['value_label'] = is_array($value) ? array_map($labelOf, $value) : $labelOf($value);
        }

        $spec['unit'] = $attribute->unit;

        return $spec;
    }

    private function plain(mixed $value, bool $typed = false): mixed
    {
        return match (true) {
            $value instanceof BackedEnum => $value->value,
            is_bool($value) => $value,
            is_numeric($value) && ! is_string($value) => $this->number($value),
            $typed && is_string($value) && is_numeric($value) => $this->number($value),
            default => $value,
        };
    }

    private function number(mixed $value): int|float|null
    {
        if ($value === null || $value === '') {
            return null;
        }

        $float = (float) $value;

        return floor($float) === $float ? (int) $float : $float;
    }

    /**
     * @return Collection<int, ProductAttribute>
     */
    private function typedAttributes(): Collection
    {
        return $this->typedAttributes ??= ProductAttribute::query()->whereNotNull('spec_field')->orderBy('id')->get();
    }
}
