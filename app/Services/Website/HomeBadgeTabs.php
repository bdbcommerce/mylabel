<?php

namespace App\Services\Website;

use App\Enums\ProductBadge;
use App\Models\Product;
use App\Services\Shop\Catalog;
use Illuminate\Database\Eloquent\Collection;

/**
 * The home page "Xit savdo / Yangi / Tavsiya etamiz" product tabs (S6, user 2026-11-04): purely badge-driven, no CRM
 * settings. A tab = visible products (Catalog::whereVisible()) with that badge, in the category "popular" order
 * (order lines in the last 12 months, ties newest), at most MAX_PRODUCTS. A tab with no products is left out; with
 * none left the whole block is hidden. Products come with the shop price selected (`shop_price`) for the cards.
 */
class HomeBadgeTabs
{
    public const MAX_PRODUCTS = 12;

    public function __construct(private readonly Catalog $catalog) {}

    /**
     * The non-empty tabs, in badge order.
     *
     * @return array<string, Collection<int, Product>> badge value => products
     */
    public function tabs(): array
    {
        // One query for all tabs (badges are curated by hand, so the badged set stays small); split and cut in PHP.
        $query = $this->catalog->withShopPrice(Product::query()->whereNotNull('products.badge'));
        Catalog::whereVisible($query);
        $badged = $this->catalog->sort($query, 'popular')->get();

        $tabs = [];

        foreach (ProductBadge::cases() as $badge) {
            $products = $badged->filter(fn (Product $product): bool => $product->badge === $badge)->take(self::MAX_PRODUCTS)->values();

            if ($products->isNotEmpty()) {
                $tabs[$badge->value] = new Collection($products->all());
            }
        }

        return $tabs;
    }

    /**
     * For CRM → Appearance: per badge, how many visible products carry it and how many the home page shows.
     *
     * @return list<array{badge: ProductBadge, count: int, shown: int}>
     */
    public function summary(): array
    {
        return array_map(function (ProductBadge $badge): array {
            $query = Product::query()->where('products.badge', $badge);
            Catalog::whereVisible($query);
            $count = $query->count();

            return ['badge' => $badge, 'count' => $count, 'shown' => min($count, self::MAX_PRODUCTS)];
        }, ProductBadge::cases());
    }
}
