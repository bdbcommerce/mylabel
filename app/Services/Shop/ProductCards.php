<?php

namespace App\Services\Shop;

use App\Enums\ProductKind;
use App\Models\Product;
use App\Services\Pricing\PriceResolver;
use App\Services\Pricing\SaasCalculator;
use App\Services\Pricing\StockAvailability;
use Illuminate\Database\Eloquent\Collection;

/**
 * What a storefront product card shows, for a whole list at once (a fixed number of queries, never one per card):
 * the shop price (the Client price type through PriceResolver::resolveMany, as for a visitor with no company),
 * in stock / on order (StockAvailability; quantities are never shown), the main photo, the brand and a key-spec line.
 */
class ProductCards
{
    public function __construct(
        private readonly PriceResolver $prices,
        private readonly StockAvailability $stock,
        private readonly ProductSpecs $specs,
        private readonly Catalog $catalog,
        private readonly SaasCalculator $saas,
    ) {}

    /**
     * Card data per product id. price is null when the product has no price (shown as "price on request"); stock is
     * in | order | service. saas is true for a calculable SaaS product (SaasCalculator), whose price is the "from"
     * price: the default configuration for 1 month (products.saas_from_price) instead of the Client price.
     *
     * @param  Collection<int, Product>  $products
     * @return array<int, array{price: float|null, saas: bool, stock: string, image: string|null, image_alt: string, summary: string, icon: string}>
     */
    public function present(Collection $products): array
    {
        if ($products->isEmpty()) {
            return [];
        }

        $products->loadMissing(['brand', 'images', 'category.parent']);
        $this->specs->prime($products);

        $prices = $this->prices->resolveMany(
            null,
            $products->mapWithKeys(fn (Product $product): array => [$product->id => [$product, 1]])->all(),
            priceTypeId: $this->catalog->shopPriceTypeId(),
        );
        $available = $this->stock->forProducts($products->pluck('id')->all());

        $cards = [];
        foreach ($products as $product) {
            $image = $product->images->first();
            $saas = $this->saas->isCalculable($product);
            // A SaaS product with calculator rates shows its "from" price (default configuration, 1 month; S3).
            $price = $saas ? (float) ($product->saas_from_price ?? $this->saas->fromPrice($product)) : $prices[$product->id]->unitPrice;

            $cards[$product->id] = [
                'price' => $price > 0 ? $price : null,
                'saas' => $saas,
                'stock' => self::stockState($product, $available[$product->id] ?? 0.0),
                'image' => $image?->url(),
                'image_alt' => $image?->alt ?: $product->name,
                'summary' => $this->specs->summary($product),
                'icon' => $product->category?->icon ?? $product->category?->parent?->icon ?? 'box',
            ];
        }

        return $cards;
    }

    /**
     * in (available now), order (on order) or service (not stocked).
     */
    public static function stockState(Product $product, float $available): string
    {
        return match (true) {
            $product->kind === ProductKind::Service => 'service',
            $available > 0 => CatalogFilters::STOCK_IN,
            default => CatalogFilters::STOCK_ORDER,
        };
    }
}
