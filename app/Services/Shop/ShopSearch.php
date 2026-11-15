<?php

namespace App\Services\Shop;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductCompatibility;
use App\Services\Search\SearchTerm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Shop search (Storefront Phase 2b): the header suggestions and the /search results page.
 *
 * - Starts at SearchTerm::MIN_LENGTH (3) characters and follows the SearchTerm rules: oʻ/gʻ apostrophe variants,
 *   Cyrillic case variants, ё = е, % and _ matched literally.
 * - Products: only visible ones (Catalog::whereVisible()). The term is split into words; every word has to match the
 *   name, SKU, barcode, brand name or category name (uz/ru/en), so "zebra printer" finds Zebra printers. Exact SKU
 *   first, then names starting with the term, then by name.
 * - Categories: visible categories whose uz/ru/en name contains the term (matched in PHP: the list is small and
 *   ru/en names live in a JSON column).
 * - Printer models: devices we sell (label printers, or products a part is listed as fitting) and free-text models
 *   from product_compatibility, both by the normalised key ("ZD-421T" and "zd 421" find "Zebra ZD421t"); a free-text
 *   model only when a visible product fits it. Each leads to the consumables finder. A device's own product also
 *   matches the products search by that key.
 *
 * A fixed number of queries whatever the catalog size.
 */
class ShopSearch
{
    private const MAX_WORDS = 6;

    /** @var Collection<int, Category>|null */
    private ?Collection $visibleCategories = null;

    /** @var Collection<int, Product>|null */
    private ?Collection $visibleDevices = null;

    public static function isSearchable(?string $term): bool
    {
        return SearchTerm::isLongEnough($term);
    }

    /**
     * Visible products matching every word of the term, best matches first.
     *
     * @return Builder<Product>
     */
    public function productQuery(string $term): Builder
    {
        $query = Product::query()->select('products.*');
        Catalog::whereVisible($query);
        // A device also matches on its normalised model key, so "ZD-421T" finds "Zebra ZD421t".
        $deviceIds = $this->devicesMatching($term)->modelKeys();
        $query->where(function (Builder $match) use ($term, $deviceIds): void {
            $match->where(fn (Builder $words) => $this->whereWordsMatch($words, $term, withCategories: true));

            if ($deviceIds !== []) {
                $match->orWhereIn('products.id', $deviceIds);
            }
        });

        $lower = mb_strtolower(SearchTerm::clean($term));
        $prefix = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $lower).'%';

        return $query
            ->orderByRaw("case when lower(products.sku) = ? then 0 when lower(products.name) like ? escape '!' then 1 else 2 end", [$lower, $prefix])
            ->orderBy('products.name')
            ->orderBy('products.id');
    }

    /**
     * Visible categories whose name in any language contains the term; display order: top-level groups first.
     *
     * @return Collection<int, Category>
     */
    public function categories(string $term, int $limit): Collection
    {
        if (! self::isSearchable($term)) {
            return new Collection;
        }

        $folded = SearchTerm::fold($term);

        return $this->visibleCategories()
            ->filter(fn (Category $category): bool => $this->categoryMatches($category, $folded))
            ->sortBy([fn (Category $a, Category $b): int => ($a->parent_id === null ? 0 : 1) <=> ($b->parent_id === null ? 0 : 1), fn (Category $a, Category $b): int => $a->sort <=> $b->sort])
            ->take($limit)
            ->values();
    }

    /**
     * Printer / device models matching the term: name, normalised key (ProductCompatibility::modelKey()) and the
     * product when we sell it. Exact key matches first, then devices we sell.
     *
     * @return list<array{name: string, key: string, product: Product|null}>
     */
    public function models(string $term, int $limit): array
    {
        $key = ProductCompatibility::modelKey($term);

        if (! self::isSearchable($term) || mb_strlen($key) < SearchTerm::MIN_LENGTH) {
            return [];
        }

        $devices = $this->devicesMatching($term)->take($limit * 2);

        $escapedKey = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $key);
        $freeText = DB::table('product_compatibility')
            ->whereNotNull('model_key')
            ->whereRaw("model_key like ? escape '!'", ['%'.$escapedKey.'%'])
            ->whereIn('product_id', $this->visibleProductIds())
            ->groupBy('model_key')
            ->selectRaw('model_key, min(model_name) as model_name')
            ->orderBy('model_key')
            ->limit($limit * 2)
            ->get();

        $models = [];
        foreach ($devices as $device) {
            $models[ProductCompatibility::modelKey($device->name)] = ['name' => $device->name, 'key' => ProductCompatibility::modelKey($device->name), 'product' => $device];
        }

        foreach ($freeText as $row) {
            $models[$row->model_key] ??= ['name' => (string) $row->model_name, 'key' => (string) $row->model_key, 'product' => null];
        }

        // Exact key first, then devices we sell, then shorter (closer) names.
        uasort($models, fn (array $a, array $b): int => [$a['key'] !== $key, $a['product'] === null, mb_strlen($a['key']), $a['name']]
            <=> [$b['key'] !== $key, $b['product'] === null, mb_strlen($b['key']), $b['name']]);

        return array_slice(array_values($models), 0, $limit);
    }

    /**
     * Visible devices: label printers and products some part or consumable is listed as fitting.
     *
     * @return Builder<Product>
     */
    public function deviceQuery(): Builder
    {
        $query = Product::query()->select('products.*');
        Catalog::whereVisible($query);

        return $query->where(fn (Builder $device) => $device
            ->whereHas('labelPrinterSpec')
            ->orWhereIn('products.id', DB::table('product_compatibility')->whereNotNull('compatible_product_id')->select('compatible_product_id')));
    }

    /**
     * Every visible device with its printer spec, by name; loaded once per request (devices are a small part of the
     * catalog: label printers and products a part is listed as fitting).
     *
     * @return Collection<int, Product>
     */
    public function visibleDevices(): Collection
    {
        return $this->visibleDevices ??= $this->deviceQuery()->with('labelPrinterSpec')->orderBy('products.name')->get();
    }

    /**
     * Visible devices whose normalised name (ProductCompatibility::modelKey()) contains the term's key — the same rule
     * as free-text models: "ZD-421T", "zd 421" and "zebra zd421t" all find "Zebra ZD421t".
     *
     * @return Collection<int, Product>
     */
    public function devicesMatching(string $term): Collection
    {
        $key = ProductCompatibility::modelKey($term);

        if (mb_strlen($key) < SearchTerm::MIN_LENGTH) {
            return new Collection;
        }

        return $this->visibleDevices()
            ->filter(fn (Product $device): bool => str_contains(ProductCompatibility::modelKey($device->name), $key))
            ->values();
    }

    /**
     * Ids of the visible products (a sub-select).
     *
     * @return Builder<Product>
     */
    public function visibleProductIds(): Builder
    {
        $query = Product::query()->select('products.id');
        Catalog::whereVisible($query);

        return $query;
    }

    /**
     * Header suggestions: up to 4 models (each with its "consumables for" link), 4 categories and 6 products; or, for
     * the finder's model box ($modelsOnly), up to 8 models.
     *
     * @return array{query: string, all_url: string, all_label: string, items: list<array{type: string, label: string, detail: string, url: string, value: string}>}
     */
    public function suggestions(string $term, bool $modelsOnly = false): array
    {
        $term = SearchTerm::clean($term);
        $items = [];

        if (self::isSearchable($term)) {
            foreach ($this->models($term, $modelsOnly ? 8 : 4) as $model) {
                $items[] = [
                    'type' => 'model',
                    'label' => $modelsOnly ? $model['name'] : __('shop.search_page.consumables_for', ['model' => $model['name']]),
                    'detail' => __('shop.search_page.model_hint'),
                    'url' => route('shop.find', ['model' => $model['name']]),
                    'value' => $model['name'],
                ];
            }

            if (! $modelsOnly) {
                foreach ($this->categories($term, 4) as $category) {
                    $items[] = [
                        'type' => 'category',
                        'label' => $category->displayName(),
                        'detail' => __('shop.search_page.category_hint'),
                        'url' => route('shop.category', $category),
                        'value' => $category->displayName(),
                    ];
                }

                foreach ($this->productQuery($term)->with('brand')->limit(6)->get() as $product) {
                    $items[] = [
                        'type' => 'product',
                        'label' => $product->name,
                        'detail' => trim(($product->brand?->name ? $product->brand->name.' · ' : '').__('shop.sku', ['sku' => $product->sku])),
                        'url' => route('shop.product', $product),
                        'value' => $product->name,
                    ];
                }
            }
        }

        return [
            'query' => $term,
            'all_url' => $modelsOnly ? route('shop.find', ['model' => $term]) : route('shop.search', ['q' => $term]),
            'all_label' => $modelsOnly ? __('shop.finder.model_title', ['model' => $term]) : __('shop.search_page.show_all', ['term' => $term]),
            'items' => $items,
        ];
    }

    /**
     * @param  Builder<Product>  $query
     */
    private function whereWordsMatch(Builder $query, string $term, bool $withCategories, bool $nameOnly = false): void
    {
        foreach (self::words($term) as $word) {
            $categoryIds = $withCategories ? $this->categoryIdsMatching($word) : [];

            // Every word has to match somewhere; a word may also be a category name (incl. its sub-categories).
            $query->where(function (Builder $either) use ($word, $categoryIds, $nameOnly): void {
                SearchTerm::apply($either, $word, function (Builder $match, string $variant) use ($nameOnly): void {
                    SearchTerm::like($match, 'name', $variant);

                    if ($nameOnly) {
                        return;
                    }

                    SearchTerm::like($match, 'sku', $variant, true);
                    SearchTerm::like($match, 'barcode', $variant, true);
                    $match->orWhereIn('products.brand_id', Brand::query()->select('id')->where(fn (Builder $brand) => SearchTerm::like($brand, 'name', $variant)));
                });

                if ($categoryIds !== []) {
                    $either->orWhereIn('products.category_id', $categoryIds);
                }
            });
        }
    }

    /**
     * @return list<string>
     */
    public static function words(string $term): array
    {
        $words = preg_split('/\s+/u', SearchTerm::clean($term), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_slice(array_values(array_unique($words)), 0, self::MAX_WORDS);
    }

    /**
     * Visible categories whose name in a language contains the word, plus their sub-categories.
     *
     * @return list<int>
     */
    private function categoryIdsMatching(string $word): array
    {
        if (mb_strlen($word) < SearchTerm::MIN_LENGTH) {
            return [];
        }

        $folded = SearchTerm::fold($word);
        $categories = $this->visibleCategories();
        $matched = $categories->filter(fn (Category $category): bool => $this->categoryMatches($category, $folded))->pluck('id')->all();

        if ($matched === []) {
            return [];
        }

        $children = $categories->whereIn('parent_id', $matched)->pluck('id')->all();

        return array_values(array_unique([...$matched, ...$children]));
    }

    private function categoryMatches(Category $category, string $folded): bool
    {
        foreach ([$category->name, ...array_values(array_filter((array) $category->name_translations, 'is_string'))] as $name) {
            if (str_contains(SearchTerm::fold($name), $folded)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Active categories whose parent (if any) is active, loaded once per request.
     *
     * @return Collection<int, Category>
     */
    private function visibleCategories(): Collection
    {
        if ($this->visibleCategories === null) {
            $active = Category::query()->active()->get(['id', 'parent_id', 'name', 'name_translations', 'slug', 'sort', 'icon']);
            $activeIds = $active->pluck('id')->flip();

            $this->visibleCategories = $active
                ->filter(fn (Category $category): bool => $category->parent_id === null || isset($activeIds[$category->parent_id]))
                ->values();
        }

        return $this->visibleCategories;
    }
}
