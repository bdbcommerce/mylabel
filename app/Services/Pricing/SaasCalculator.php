<?php

namespace App\Services\Pricing;

use App\Models\Category;
use App\Models\Product;
use App\Services\Documents\DocumentTotals;
use Illuminate\Validation\ValidationException;

/**
 * The only place a SaaS configuration is priced (S3, user 2026-10-31). One set of rates for everyone.
 *
 * - monthly before discount = Σ(range price × value) + prices of the toggles that are on + the chosen options' prices;
 * - monthly price (the line's unit price) = before × (100 − period discount) / 100, whole sum, half up;
 * - total = monthly price × months; VAT contained = DocumentTotals::line() with the product's vat_rate.
 *
 * A product is calculable when it has valid rates (SaasPricing) AND sits in the SaaS category tree (its category or
 * that category's parent uses the "cloud" icon, the same icon-based detection as the label area). Physical servers
 * never qualify. Not calculable = a normal product with its 1C / price-type price. The shop "from" price is the
 * default configuration for 1 month, cached in products.saas_from_price when the rates are saved or seeded.
 * CRM offers and orders are not affected (PriceResolver keeps the 1C / price-type price).
 */
class SaasCalculator
{
    public const CATEGORY_ICON = 'cloud';

    /** @var array<string, SaasPricing|null> parsed rates by their JSON, so a card list doesn't validate twice */
    private array $parsed = [];

    public static function isSaasCategory(?Category $category): bool
    {
        return $category !== null
            && ($category->icon === self::CATEGORY_ICON || $category->parent?->icon === self::CATEGORY_ICON);
    }

    /**
     * Ids of the categories in the SaaS tree (any status), for SQL that must agree with isCalculable().
     *
     * @return list<int>
     */
    public static function saasCategoryIds(): array
    {
        $roots = Category::query()->where('icon', self::CATEGORY_ICON)->pluck('id');

        return Category::query()
            ->whereIn('id', $roots)
            ->orWhereIn('parent_id', $roots)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    public function isCalculable(Product $product): bool
    {
        return $this->pricing($product) !== null;
    }

    /**
     * The product's rates when it is calculable, else null.
     */
    public function pricing(Product $product): ?SaasPricing
    {
        if ($product->saas_pricing === null || ! self::isSaasCategory($product->category)) {
            return null;
        }

        $json = json_encode($product->saas_pricing);

        if (! array_key_exists($json, $this->parsed)) {
            $this->parsed[$json] = SaasPricing::tryFrom($product->saas_pricing);
        }

        return $this->parsed[$json];
    }

    /**
     * Price a configuration. Strict: unknown keys, a value off the range or its step, an unknown option, a value of
     * the wrong type or a period the product doesn't offer are refused; resources left out take their default.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws ValidationException
     */
    public function quote(Product $product, array $values, int $months): SaasQuote
    {
        $pricing = $this->pricing($product) ?? throw ValidationException::withMessages(['product' => __('saas.quote.not_calculable')]);

        return self::quoteRates($pricing, $values, $months, (float) $product->vat_rate);
    }

    /**
     * The default configuration for 1 month.
     */
    public function defaultQuote(Product $product): SaasQuote
    {
        return $this->quote($product, [], 1);
    }

    /**
     * The shop "from" price: the default configuration's monthly price for 1 month; null when not calculable.
     */
    public function fromPrice(Product $product): ?int
    {
        return $this->isCalculable($product) ? $this->defaultQuote($product)->monthlyPrice : null;
    }

    /**
     * The value to cache in products.saas_from_price for these rates (default configuration, 1 month).
     */
    public static function fromPriceFor(SaasPricing $pricing): int
    {
        return self::quoteRates($pricing, [], 1, 0)->monthlyPrice;
    }

    /**
     * What the shop calculator needs, in the locale (uz when a text is missing). Only presets that fit the rates.
     * See the S3 handover for the shape.
     *
     * @return array<string, mixed>|null null when the product is not calculable
     */
    public function shopPayload(Product $product, string $locale): ?array
    {
        $pricing = $this->pricing($product);

        if ($pricing === null) {
            return null;
        }

        $quote = $this->defaultQuote($product);

        return [
            'product_id' => $product->id,
            'currency' => 'UZS',
            'vat_rate' => (float) $product->vat_rate,
            'resources' => array_map(fn (array $resource): array => self::resourcePayload($resource, $locale), $pricing->resources),
            'periods' => $pricing->sortedPeriods(),
            'presets' => array_map(fn (array $preset): array => [
                'key' => $preset['key'],
                'label' => (string) SaasPricing::text($preset['label'], $locale),
                'values' => $preset['values'],
            ], $pricing->fittingPresets()),
            'defaults' => $pricing->defaults(),
            'default_months' => 1,
            'quote' => $quote->toArray() + ['configuration' => $quote->configurationText($locale)],
        ];
    }

    /**
     * Price a configuration against rates directly (quote() for a product; the CRM form's live result for rates not
     * saved yet). Same strict rules as quote().
     *
     * @param  array<string, mixed>  $values
     *
     * @throws ValidationException
     */
    public static function quoteRates(SaasPricing $pricing, array $values, int $months, float $vatRate): SaasQuote
    {
        $errors = [];

        foreach (array_keys($values) as $key) {
            if ($pricing->resource((string) $key) === null) {
                $errors["values.{$key}"] = __('saas.quote.unknown_resource', ['key' => $key]);
            }
        }

        $period = $pricing->period($months);
        if ($period === null) {
            $errors['months'] = __('saas.quote.unknown_period', ['months' => $months]);
        }

        $typed = [];
        foreach ($pricing->resources as $resource) {
            $key = $resource['key'];
            $value = array_key_exists($key, $values) ? self::castValue($resource, $values[$key]) : $resource['default'];

            if (! SaasPricing::allows($resource, $value)) {
                $errors["values.{$key}"] = __('saas.quote.invalid_value', ['key' => $key]);

                continue;
            }

            $typed[$key] = $value;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $before = 0;
        foreach ($pricing->resources as $resource) {
            $value = $typed[$resource['key']];

            $before += match ($resource['type']) {
                SaasPricing::TYPE_RANGE => $resource['price'] * $value,
                SaasPricing::TYPE_TOGGLE => $value ? $resource['price'] : 0,
                default => SaasPricing::option($resource, $value)['price'],
            };
        }

        $discount = $period['discount'];
        $monthly = intdiv($before * (100 - $discount) + 50, 100);
        $total = $monthly * $months;
        $vat = (int) DocumentTotals::line($months, $monthly, 0, $vatRate)['vat_amount'];

        return new SaasQuote($pricing, $typed, $months, $discount, $before, $monthly, $total, $vat);
    }

    /**
     * Accept what a form or JSON sends: integers or digit strings for a range, bool / 0 / 1 / "true" / "false" for a
     * toggle, a string code for a select. Anything else is returned as is and then refused by SaasPricing::allows().
     *
     * @param  array<string, mixed>  $resource
     */
    private static function castValue(array $resource, mixed $value): mixed
    {
        return match ($resource['type']) {
            SaasPricing::TYPE_RANGE => is_string($value) && preg_match('/^\d{1,9}$/', $value) === 1 ? (int) $value : $value,
            SaasPricing::TYPE_TOGGLE => match (true) {
                $value === 1, $value === '1', $value === 'true' => true,
                $value === 0, $value === '0', $value === 'false' => false,
                default => $value,
            },
            default => $value,
        };
    }

    /**
     * @param  array<string, mixed>  $resource
     * @return array<string, mixed>
     */
    private static function resourcePayload(array $resource, string $locale): array
    {
        $row = [
            'key' => $resource['key'],
            'type' => $resource['type'],
            'label' => (string) SaasPricing::text($resource['label'], $locale),
            'hint' => SaasPricing::text($resource['hint'] ?? null, $locale),
            'default' => $resource['default'],
        ];

        return $row + match ($resource['type']) {
            SaasPricing::TYPE_RANGE => [
                'unit' => [
                    'code' => $resource['unit'],
                    'forms' => explode('|', SaasQuote::unitLabelLine($resource['unit'], $locale)),
                    'summary' => (string) config("shop.saas_units.{$resource['unit']}.summary"),
                ],
                'price' => $resource['price'],
                'min' => $resource['min'],
                'max' => $resource['max'],
                'step' => $resource['step'],
            ],
            SaasPricing::TYPE_TOGGLE => ['price' => $resource['price']],
            default => ['options' => array_map(fn (array $option): array => [
                'code' => $option['code'],
                'label' => (string) SaasPricing::text($option['label'], $locale),
                'price' => $option['price'],
            ], $resource['options'])],
        };
    }
}
