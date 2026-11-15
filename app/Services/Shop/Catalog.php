<?php

namespace App\Services\Shop;

use App\Enums\AttributeType;
use App\Enums\OrderStatus;
use App\Enums\ProductKind;
use App\Enums\ProductStatus;
use App\Enums\ReservationStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Services\Pricing\DefaultPriceType;
use App\Services\Pricing\SaasCalculator;
use App\Services\Pricing\StockAvailability;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The storefront catalog query (category pages): active products of a category and its active sub-categories,
 * filtered by brand, stock (available now / on order), a price range on the shop price and the category's
 * filterable spec attributes, then sorted.
 *
 * - Shop price = a calculable SaaS product's "from" price (S3), else the Client price type's price, else the 1C base
 *   price (what PriceResolver gives a visitor with no company), so sorting and the price filter run in SQL
 *   on the same number the card shows.
 * - In stock = on hand minus active reservations in the default warehouse (StockAvailability) above 0; services are
 *   always available. Quantities are never shown.
 * - Popular = order lines in the last POPULAR_MONTHS months of orders that weren't cancelled; ties: newest first.
 * - Spec filters use the product_attribute_values covering indexes (attribute → value → product) or, for a
 *   `spec_field` attribute, the typed spec table's column. Facet counts are over the whole category (not narrowed
 *   by the other filters), as in the approved mockup.
 */
class Catalog
{
    public const PER_PAGE = 24;

    public const POPULAR_MONTHS = 12;

    /** At most this many values per filter are read from a URL. */
    private const MAX_VALUES = 30;

    private ?int $shopPriceTypeId = null;

    private bool $shopPriceTypeLoaded = false;

    private ?int $warehouseId = null;

    private bool $warehouseLoaded = false;

    /** @var list<int>|null */
    private ?array $saasCategoryIds = null;

    public function __construct(private readonly StockAvailability $stock, private readonly ProductSpecs $specs) {}

    public function shopPriceTypeId(): ?int
    {
        if (! $this->shopPriceTypeLoaded) {
            $this->shopPriceTypeId = DefaultPriceType::forStorefront()?->id;
            $this->shopPriceTypeLoaded = true;
        }

        return $this->shopPriceTypeId;
    }

    /**
     * The category and its active descendants (any depth), so a group page lists its sub-categories' products.
     *
     * @return list<int>
     */
    public function categoryIds(Category $category): array
    {
        $childrenOf = Category::query()->active()->whereNotNull('parent_id')->get(['id', 'parent_id'])->groupBy('parent_id');
        $ids = [];
        $queue = [$category->id];

        while ($queue !== []) {
            $id = array_shift($queue);

            if (isset($ids[$id])) {
                continue;
            }

            $ids[$id] = true;
            foreach ($childrenOf[$id] ?? [] as $child) {
                $queue[] = $child->id;
            }
        }

        return array_keys($ids);
    }

    /**
     * The category's filterable spec attributes (its own and its ancestors'), in display order.
     *
     * @return Collection<int, ProductAttribute>
     */
    public function filterAttributes(Category $category): Collection
    {
        return $category->effectiveSpecAttributes()->filter(fn (ProductAttribute $attribute): bool => (bool) $attribute->pivot->is_filterable)->values();
    }

    /**
     * Whether the shop shows this product (its page, links to it): active, and in no category or in an active one
     * whose parent (if any) is active too. Same rule as whereVisible().
     */
    public static function isVisible(Product $product): bool
    {
        $category = $product->category;

        return $product->status === ProductStatus::Active
            && ! $product->trashed()
            && ($category === null || ($category->is_active && ($category->parent === null || $category->parent->is_active)));
    }

    /**
     * Keep only products the shop shows (isVisible()), e.g. for compatibility lists linking to product pages.
     *
     * @param  Builder<Product>|\Illuminate\Database\Eloquent\Relations\Relation<Product, *, *>  $query
     */
    public static function whereVisible($query): void
    {
        $query->where('products.status', ProductStatus::Active)
            ->where(fn ($visible) => $visible
                ->whereNull('products.category_id')
                ->orWhereHas('category', fn ($category) => $category->active()
                    ->where(fn ($parent) => $parent->whereNull('parent_id')->orWhereHas('parent', fn ($group) => $group->active()))));
    }

    /**
     * Active products of these categories, or (null) every product the shop shows (whereVisible(): also one with no
     * category, whose page exists); of one brand only when $brandId is given (the brand page, S11c).
     *
     * @param  list<int>|null  $categoryIds
     * @return Builder<Product>
     */
    public function baseQuery(?array $categoryIds, ?int $brandId = null): Builder
    {
        $query = Product::query()->where('products.status', ProductStatus::Active);

        if ($categoryIds === null) {
            self::whereVisible($query);
        } else {
            $query->whereIn('products.category_id', $categoryIds);
        }

        return $query->when($brandId !== null, fn (Builder $query) => $query->where('products.brand_id', $brandId));
    }

    /**
     * The filtered and sorted product query, selecting `shop_price`.
     *
     * @param  list<int>|null  $categoryIds  null = every product the shop shows (baseQuery())
     * @param  Collection<int, ProductAttribute>  $attributes  the filterable attributes (others in $filters are ignored)
     * @param  int|null  $brandId  only this brand's products (the brand page)
     * @return Builder<Product>
     */
    public function search(?array $categoryIds, CatalogFilters $filters, Collection $attributes, ?int $brandId = null): Builder
    {
        $query = $this->withShopPrice($this->baseQuery($categoryIds, $brandId));

        if ($filters->brands !== []) {
            $query->whereIn('products.brand_id', Brand::query()->whereIn('slug', $filters->brands)->select('id'));
        }

        if ($filters->stock !== null) {
            $this->whereAvailable($query, $filters->stock === CatalogFilters::STOCK_IN);
        }

        if ($filters->priceFrom !== null) {
            $query->whereRaw($this->priceExpression().' >= ?', [$filters->priceFrom]);
        }

        if ($filters->priceTo !== null) {
            $query->whereRaw($this->priceExpression().' <= ?', [$filters->priceTo]);
        }

        foreach ($attributes as $attribute) {
            $values = $this->filterValues($attribute, $filters->specs[$attribute->key] ?? []);

            if ($values !== []) {
                $query->whereIn('products.id', $this->attributeProductIds($attribute, $values));
            }
        }

        return $this->sort($query, $filters->sort);
    }

    /**
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function withShopPrice(Builder $query): Builder
    {
        return $query
            ->leftJoin('product_prices as shop_price', fn ($join) => $join
                ->on('shop_price.product_id', '=', 'products.id')
                ->where('shop_price.price_type_id', '=', $this->shopPriceTypeId() ?? 0))
            ->select('products.*')
            ->selectRaw($this->priceExpression().' as shop_price');
    }

    /**
     * The shop price in SQL, the number cards show (ProductCards): a calculable SaaS product's cached "from" price
     * (products.saas_from_price, set only with valid rates, for products in the SaaS category tree; S3), else the
     * Client price, else the 1C base price.
     */
    public function priceExpression(): string
    {
        $saasIds = $this->saasCategoryIds();

        if ($saasIds === []) {
            return 'coalesce(shop_price.price, products.base_price)';
        }

        return 'coalesce(case when products.category_id in ('.implode(',', $saasIds).') then products.saas_from_price end, shop_price.price, products.base_price)';
    }

    /**
     * @return list<int>
     */
    private function saasCategoryIds(): array
    {
        return $this->saasCategoryIds ??= SaasCalculator::saasCategoryIds();
    }

    /**
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function sort(Builder $query, string $sort): Builder
    {
        match ($sort) {
            'price_asc' => $query->orderByRaw($this->priceExpression().' asc'),
            'price_desc' => $query->orderByRaw($this->priceExpression().' desc'),
            'newest' => $query->orderByDesc('products.created_at'),
            default => $query->orderByDesc($this->popularity()),
        };

        return $query->orderByDesc('products.id');
    }

    /**
     * Order lines of the product in orders of the last POPULAR_MONTHS months that weren't cancelled.
     */
    public function popularity(): QueryBuilder
    {
        return DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereColumn('order_items.product_id', 'products.id')
            ->where('orders.status', '!=', OrderStatus::Cancelled->value)
            ->whereNull('orders.deleted_at')
            ->where('orders.created_at', '>=', now()->subMonths(self::POPULAR_MONTHS))
            ->selectRaw('count(*)');
    }

    /**
     * Keep products available now ($available) or on order (! $available). Services are always available.
     *
     * @param  Builder<Product>  $query
     */
    public function whereAvailable(Builder $query, bool $available): void
    {
        $warehouseId = $this->warehouseId();
        $warehouseSql = $warehouseId === null ? '' : ' and warehouse_id = ?';
        $warehouseBindings = $warehouseId === null ? [] : [$warehouseId];

        $sql = '(products.kind = ? or (select coalesce(sum(on_hand), 0) from stock_balances where stock_balances.product_id = products.id'.$warehouseSql.')'
            .' - (select coalesce(sum(qty), 0) from stock_reservations where stock_reservations.product_id = products.id and stock_reservations.status = ?'.$warehouseSql.') > 0)';

        $bindings = [ProductKind::Service->value, ...$warehouseBindings, ReservationStatus::Active->value, ...$warehouseBindings];

        $available ? $query->whereRaw($sql, $bindings) : $query->whereRaw('not '.$sql, $bindings);
    }

    /**
     * Brands of the category's products: slug => name and count, most products first.
     *
     * @param  list<int>  $categoryIds
     * @return list<array{value: string, label: string, count: int}>
     */
    public function brandFacets(array $categoryIds): array
    {
        return $this->baseQuery($categoryIds)
            ->join('brands', 'brands.id', '=', 'products.brand_id')
            ->groupBy('brands.slug', 'brands.name')
            ->selectRaw('brands.slug, brands.name, count(*) as aggregate')
            ->toBase()
            ->get()
            ->sortBy([['aggregate', 'desc'], ['name', 'asc']])
            ->map(fn ($row): array => ['value' => (string) $row->slug, 'label' => (string) $row->name, 'count' => (int) $row->aggregate])
            ->values()
            ->all();
    }

    /**
     * The categories of a brand's products with counts (the brand page's chip row, S11c), most products first, ties by
     * name: each product counts once, in its own category. Products the shop shows without a category get no chip.
     *
     * @return list<array{category: Category, count: int}>
     */
    public function categoryFacets(int $brandId): array
    {
        $counts = $this->baseQuery(null, $brandId)
            ->whereNotNull('products.category_id')
            ->groupBy('products.category_id')
            ->selectRaw('products.category_id, count(*) as aggregate')
            ->toBase()
            ->pluck('aggregate', 'category_id');

        return Category::query()
            ->whereIn('id', $counts->keys())
            ->get()
            ->map(fn (Category $category): array => ['category' => $category, 'count' => (int) $counts[$category->id]])
            ->sort(fn (array $a, array $b): int => [$b['count'], $a['category']->displayName()] <=> [$a['count'], $b['category']->displayName()])
            ->values()
            ->all();
    }

    /**
     * How many of the category's (or a brand's) products are available now and on order.
     *
     * @param  list<int>|null  $categoryIds  null = every product the shop shows (baseQuery())
     * @return array{in: int, order: int}
     */
    public function stockCounts(?array $categoryIds, ?int $brandId = null): array
    {
        $total = $this->baseQuery($categoryIds, $brandId)->count();
        $query = $this->baseQuery($categoryIds, $brandId);
        $this->whereAvailable($query, true);
        $available = $query->count();

        return [CatalogFilters::STOCK_IN => $available, CatalogFilters::STOCK_ORDER => $total - $available];
    }

    /**
     * Options of each filterable attribute among the category's products, with counts: key => [value, label, count].
     * One query for every attribute stored in product_attribute_values, plus one per typed-spec attribute.
     * Attributes with no values are left out.
     *
     * @param  list<int>  $categoryIds
     * @param  Collection<int, ProductAttribute>  $attributes
     * @return array<string, list<array{value: string, label: string, count: int}>>
     */
    public function attributeFacets(array $categoryIds, Collection $attributes): array
    {
        $productIds = $this->baseQuery($categoryIds)->select('products.id')->toBase();
        $counts = [];

        $generic = $attributes->reject(fn (ProductAttribute $attribute): bool => $attribute->isSpecField());
        if ($generic->isNotEmpty()) {
            $rows = DB::table('product_attribute_values')
                ->whereIn('product_attribute_id', $generic->pluck('id'))
                ->whereIn('product_id', $productIds)
                ->groupBy('product_attribute_id', 'value_text', 'value_number')
                ->selectRaw('product_attribute_id, value_text, value_number, count(distinct product_id) as aggregate')
                ->get();

            $byId = $generic->keyBy('id');
            foreach ($rows as $row) {
                $attribute = $byId[$row->product_attribute_id];
                $value = ProductSpecs::canonical($row->value_text ?? $row->value_number, $attribute->type);

                if ($value !== null) {
                    $counts[$attribute->key][$value] = ($counts[$attribute->key][$value] ?? 0) + (int) $row->aggregate;
                }
            }
        }

        foreach ($attributes->filter(fn (ProductAttribute $attribute): bool => $attribute->isSpecField()) as $attribute) {
            [$table, $column] = $this->specColumn($attribute);

            $rows = DB::table($table)
                ->whereIn('product_id', $productIds)
                ->whereNotNull($column)
                ->groupBy($column)
                ->selectRaw("{$column} as value, count(*) as aggregate")
                ->get();

            foreach ($rows as $row) {
                $value = ProductSpecs::canonical($row->value, $attribute->type);

                if ($value !== null) {
                    $counts[$attribute->key][$value] = ($counts[$attribute->key][$value] ?? 0) + (int) $row->aggregate;
                }
            }
        }

        $facets = [];
        foreach ($attributes as $attribute) {
            if (empty($counts[$attribute->key])) {
                continue;
            }

            $facets[$attribute->key] = collect($counts[$attribute->key])
                ->map(fn (int $count, string|int $value): array => [
                    'value' => (string) $value,
                    'label' => $this->specs->formatValue($attribute, $attribute->type === AttributeType::Number ? (float) $value : (string) $value),
                    'count' => $count,
                ])
                ->sort($this->optionOrder($attribute))
                ->values()
                ->all();
        }

        return $facets;
    }

    /**
     * The values of a URL filter that can match this attribute: option codes of a select, numbers, 1/0 for a
     * boolean; anything else is dropped.
     *
     * @param  list<string>  $values
     * @return list<string>
     */
    public function filterValues(ProductAttribute $attribute, array $values): array
    {
        $values = array_slice(array_values(array_unique(array_filter($values, 'is_string'))), 0, self::MAX_VALUES);

        return array_values(array_filter(match (true) {
            $attribute->type->hasOptions() => array_intersect($values, $attribute->optionValues()),
            $attribute->type === AttributeType::Number => array_map(fn (string $value): ?string => ProductSpecs::canonical($value, AttributeType::Number), $values),
            $attribute->type === AttributeType::Boolean => array_intersect($values, ['1', '0']),
            default => $values,
        }, fn (?string $value): bool => $value !== null && $value !== ''));
    }

    /**
     * Product ids having one of $values for the attribute (a sub-select for whereIn).
     *
     * @param  list<string>  $values
     */
    private function attributeProductIds(ProductAttribute $attribute, array $values): QueryBuilder
    {
        if ($attribute->isSpecField()) {
            [$table, $column] = $this->specColumn($attribute);
            $query = DB::table($table)->select('product_id');

            return $attribute->type === AttributeType::Number
                ? $query->whereIn($column, array_map('floatval', $values))
                : $query->whereIn($column, $values);
        }

        $query = DB::table('product_attribute_values')->select('product_id')->where('product_attribute_id', $attribute->id);

        return $attribute->type->storesNumber()
            ? $query->whereIn('value_number', array_map('floatval', $values))
            : $query->whereIn('value_text', $values);
    }

    /**
     * @return array{0: string, 1: string} table and column of a spec_field attribute
     */
    private function specColumn(ProductAttribute $attribute): array
    {
        [$model, $column] = ProductAttribute::SPEC_FIELDS[$attribute->spec_field];

        return [(new $model)->getTable(), $column];
    }

    /**
     * Select options in their defined order, numbers ascending, "yes" before "no", text alphabetically.
     *
     * @return callable(array{value: string}, array{value: string}): int
     */
    private function optionOrder(ProductAttribute $attribute): callable
    {
        $order = array_flip($attribute->optionValues());

        return match (true) {
            $attribute->type->hasOptions() => fn (array $a, array $b): int => ($order[$a['value']] ?? PHP_INT_MAX) <=> ($order[$b['value']] ?? PHP_INT_MAX),
            $attribute->type === AttributeType::Number => fn (array $a, array $b): int => (float) $a['value'] <=> (float) $b['value'],
            $attribute->type === AttributeType::Boolean => fn (array $a, array $b): int => $b['value'] <=> $a['value'],
            default => fn (array $a, array $b): int => strnatcasecmp($a['value'], $b['value']),
        };
    }

    private function warehouseId(): ?int
    {
        if (! $this->warehouseLoaded) {
            $this->warehouseId = $this->stock->defaultWarehouseId();
            $this->warehouseLoaded = true;
        }

        return $this->warehouseId;
    }
}
