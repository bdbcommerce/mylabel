<?php

namespace App\Services\Shop;

use App\Models\Category;
use App\Models\Product;
use App\Services\Pricing\SaasCalculator;
use App\Services\Pricing\SaasQuote;

/**
 * Where the shop shows the SaaS calculator outside the product page (S3, user 2026-10-31), plus the strings and
 * settings the browser calculator (Alpine shopSaasCalc in resources/js/shop.js) needs next to
 * SaasCalculator::shopPayload():
 *
 * - home banner: the featured product (config shop.saas_banner_sku) when it is visible, calculable and has at least
 *   one preset that fits its rates;
 * - category strip: on the SaaS category tree (SaasCalculator::isSaasCategory()). The top-level category links to the
 *   featured product, a sub-category to its first visible calculable product (by name). No target, no strip.
 */
class SaasShowcase
{
    public function __construct(private readonly SaasCalculator $saas) {}

    /**
     * The featured product for the home banner and the top-level SaaS strip, when the shop may show its calculator.
     */
    public function featured(): ?Product
    {
        $sku = (string) config('shop.saas_banner_sku');

        if ($sku === '') {
            return null;
        }

        $product = Product::query()->where('sku', $sku)->with('category.parent')->first();

        return $product !== null && Catalog::isVisible($product) && $this->saas->isCalculable($product) ? $product : null;
    }

    /**
     * The home banner: the featured product and its calculator data, or null when it has no fitting preset.
     *
     * @return array{product: Product, payload: array<string, mixed>}|null
     */
    public function banner(string $locale): ?array
    {
        $product = $this->featured();
        $payload = $product !== null ? $this->saas->shopPayload($product, $locale) : null;

        return $payload !== null && $payload['presets'] !== [] ? ['product' => $product, 'payload' => $payload] : null;
    }

    /**
     * The product the SaaS category strip links to, or null (no strip): outside the SaaS tree; top-level → the
     * featured product when it sits in this tree, else the tree's first visible calculable product; sub-category →
     * its own first visible calculable product.
     *
     * @param  list<int>  $categoryIds  the category and its children (Catalog::categoryIds())
     */
    public function stripTarget(Category $category, array $categoryIds): ?Product
    {
        if (! SaasCalculator::isSaasCategory($category)) {
            return null;
        }

        if ($category->parent_id === null) {
            $featured = $this->featured();

            if ($featured !== null && in_array((int) $featured->category_id, array_map('intval', $categoryIds), true)) {
                return $featured;
            }
        }

        $ids = $category->parent_id === null ? $categoryIds : [$category->id];

        return Product::query()
            ->tap(fn ($query) => Catalog::whereVisible($query))
            ->whereIn('category_id', $ids)
            ->whereNotNull('saas_pricing')
            ->with('category.parent')
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->first(fn (Product $product): bool => $this->saas->isCalculable($product));
    }

    /**
     * The "from" price shown for a calculable product (the cached default configuration, as ProductCards uses).
     */
    public function fromPrice(Product $product): ?int
    {
        return $product->saas_from_price !== null ? (int) $product->saas_from_price : $this->saas->fromPrice($product);
    }

    /**
     * Strings for the browser calculator in the locale. Plural lines are split into their forms ("|"); the browser
     * picks a form with the same rules as Laravel's MessageSelector (uz one form, ru one|few|many, en one|other).
     *
     * @return array<string, mixed>
     */
    public static function strings(): array
    {
        return [
            'money' => __('shop.money'),
            'perMonth' => __('shop.price.per_month'),
            'period' => explode('|', __('saas.period')),
            'periodDiscount' => __('saas.period_discount'),
            'live' => __('shop.saas.live'),
            'rounded' => __('shop.saas.rounded'),
            'notNumber' => __('shop.saas.not_number'),
            'lineRange' => __('shop.saas.line_range'),
            'lineOption' => __('shop.saas.line_option'),
            'barPeriod' => __('shop.saas.bar_period'),
            'discount' => __('shop.saas.discount'),
            'total' => __('shop.saas.total'),
            'estimate' => __('shop.product.bar_estimate'),
        ];
    }

    /**
     * A whole number with a no-break space between thousands (as the server writes amounts and values).
     */
    public static function number(int|float $value): string
    {
        return number_format((float) $value, 0, '', "\u{00A0}");
    }

    public static function money(int|float $amount): string
    {
        return __('shop.money', ['amount' => self::number($amount)]);
    }

    /**
     * The period as the configuration text names it: "12 oy (−10%)", "1 oy".
     */
    public static function periodText(int $months, int $discount): string
    {
        $period = trans_choice('saas.period', $months, ['count' => $months]);

        return $discount > 0 ? __('saas.period_discount', ['period' => $period, 'discount' => $discount]) : $period;
    }

    /**
     * A range resource's unit for this number in the current locale ("yadro", "ядра", "cores").
     */
    public static function unit(?string $unit, int|float $number): string
    {
        return SaasQuote::unitLabel($unit, $number, app()->getLocale());
    }
}
