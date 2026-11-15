<?php

namespace App\Livewire\Shop;

use App\Livewire\Shop\Concerns\BrowsesCatalog;
use App\Models\Brand;
use App\Models\Category as CatalogCategory;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Services\Shop\Catalog;
use App\Services\Shop\CatalogFilters;
use App\Services\Shop\ConsumablesFinder;
use App\Services\Shop\ProductCards;
use App\Services\Shop\SaasShowcase;
use App\Services\Shop\Storefront;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Catalog category page (/catalog/{slug}; mockup screens 2a–2c, 12a–12e, 13a). Active products of the category and
 * its active sub-categories, 24 at a time with "Show more". Filters: brand, stock (available now / on order), price
 * range on the shop price, and the category's filterable spec attributes; sort: popular, price up/down, newest.
 * Every filter and the sort live in the URL, so a filtered list can be shared:
 * ?brand=zebra,honeywell&stock=in&price_from=1000000&price_to=5000000&f[dpi]=203,300&sort=price_asc&page=2.
 * Prices are the Client price, an estimate incl. VAT; stock is "in stock" / "on order", never a quantity.
 * An inactive category (or one under an inactive parent) is a 404.
 */
#[Layout('layouts::shop')]
class Category extends Component
{
    use BrowsesCatalog;

    /** "Show more" stops growing the list past this many pages. */
    private const MAX_PAGES = 50;

    /** Category icons of the label and ribbon area (isLabelArea()). */
    private const LABEL_AREA_ICONS = ['label', 'ribbon'];

    public CatalogCategory $category;

    /** Brand slugs, comma separated. */
    #[Url(except: '')]
    public string $brand = '';

    /**
     * Spec filters: attribute key => values, comma separated.
     *
     * @var array<string, string>
     */
    #[Url(as: 'f', except: [])]
    public array $specs = [];

    public function mount(CatalogCategory $category): void
    {
        abort_unless($category->is_active && ($category->parent === null || $category->parent->is_active), 404);

        $this->category = $category;
        $this->normalise();
    }

    /**
     * Tick or untick one filter value. $group: "brand" or "f.{attribute key}".
     */
    public function toggle(string $group, string $value): void
    {
        if ($group === 'brand') {
            $this->brand = self::joinValues(self::toggled(self::splitValues($this->brand), $value));
        } elseif (str_starts_with($group, 'f.')) {
            $key = substr($group, 2);
            $values = self::toggled(self::splitValues($this->specs[$key] ?? ''), $value);

            if ($values === []) {
                unset($this->specs[$key]);
            } else {
                $this->specs[$key] = self::joinValues($values);
            }
        }

        $this->page = 1;
    }

    public function clearFilters(): void
    {
        $this->reset('brand', 'stock', 'priceFrom', 'priceTo', 'specs');
        $this->page = 1;
    }

    /**
     * This page's URL with the current filters and sort at another "show more" page (the crawlable href behind the
     * "Show more" button).
     */
    public function pageUrl(int $page): string
    {
        $query = array_filter([
            'brand' => $this->brand,
            'stock' => $this->stock,
            'price_from' => $this->priceFrom,
            'price_to' => $this->priceTo,
            'f' => $this->specs,
            'sort' => $this->sort === 'popular' ? '' : $this->sort,
            'page' => $page > 1 ? $page : '',
        ], fn ($value): bool => $value !== '' && $value !== []);

        return route('shop.category', $this->category).($query === [] ? '' : '?'.http_build_query($query));
    }

    public function render(Catalog $catalog, ProductCards $cards, Storefront $storefront, ConsumablesFinder $finder, SaasShowcase $saas): View
    {
        $hasLabelWidget = $this->isLabelArea();
        $categoryIds = $catalog->categoryIds($this->category);
        // SaaS category strip (S3): links to a calculator in this tree; null = no strip.
        $saasTarget = $saas->stripTarget($this->category, $categoryIds);
        $attributes = $catalog->filterAttributes($this->category);
        $filters = $this->filters();

        $query = $catalog->search($categoryIds, $filters, $attributes);
        $total = (clone $query)->toBase()->getCountForPagination();

        /** @var Collection<int, Product> $products */
        $products = $query->limit($this->page * Catalog::PER_PAGE)->get();

        $facets = $catalog->attributeFacets($categoryIds, $attributes);
        $name = $this->category->displayName();
        $isSeoLocale = app()->getLocale() === config('shop.seo_content_locale');

        return view('livewire.shop.category', [
            'name' => $name,
            'parent' => $this->category->parent,
            'navCategories' => $this->navCategories(),
            'productCounts' => $storefront->productCounts(),
            'products' => $products,
            'cards' => $cards->present($products),
            'total' => $total,
            'remaining' => max(0, $total - $products->count()),
            'baseTotal' => $catalog->baseQuery($categoryIds)->count(),
            'brands' => $catalog->brandFacets($categoryIds),
            'stockCounts' => $catalog->stockCounts($categoryIds),
            // A filter with a single option in this category can't narrow the list, so it is hidden (unless a shared
            // link already selected a value, which stays visible so it can be unticked).
            'specFilters' => $attributes->filter(fn ($attribute): bool => count($facets[$attribute->key] ?? []) >= 2
                || ($filters->specs[$attribute->key] ?? []) !== [])->values(),
            'facets' => $facets,
            'filters' => $filters,
            'applied' => $this->appliedChips($filters, $facets, $attributes),
            'hasLabelWidget' => $hasLabelWidget,
            'labelCores' => $hasLabelWidget ? $finder->coreOptions() : [],
            'saasTarget' => $saasTarget,
            'saasTargetPrice' => $saasTarget !== null ? $saas->fromPrice($saasTarget) : null,
        ])->title($isSeoLocale && filled($this->category->seo_title) ? $this->category->seo_title : $name)
            ->layoutData(['seo' => [
                'description' => $isSeoLocale && filled($this->category->seo_description)
                    ? $this->category->seo_description
                    : __('shop.category.meta_description', ['name' => $name]),
                'keywords' => $isSeoLocale ? $this->category->seo_keywords : null,
                'canonical' => route('shop.category', $this->category),
                // Filtered, sorted or "show more" states are crawlable but not indexed; the plain page is canonical.
                'robots' => $this->isListingChanged($filters) ? 'noindex, follow' : 'index, follow',
                'og_type' => 'website',
            ]]);
    }

    /**
     * Label and ribbon pages (and their sub-categories) carry the custom-label strip (S2, user 2026-10-31). A category
     * belongs there when it or its parent uses the "label" or "ribbon" icon (picked on the CRM Categories screen), so
     * no slug is hard-coded.
     */
    private function isLabelArea(): bool
    {
        $icons = [$this->category->icon, $this->category->parent?->icon];

        return array_intersect($icons, self::LABEL_AREA_ICONS) !== [];
    }

    /**
     * Filter state from the (normalised) URL properties.
     */
    private function filters(): CatalogFilters
    {
        $specs = [];
        foreach ($this->specs as $key => $values) {
            $specs[(string) $key] = self::splitValues((string) $values);
        }

        return new CatalogFilters(
            brands: self::splitValues($this->brand),
            stock: $this->stock === '' ? null : $this->stock,
            priceFrom: $this->priceFrom === '' ? null : (int) $this->priceFrom,
            priceTo: $this->priceTo === '' ? null : (int) $this->priceTo,
            specs: array_filter($specs),
            sort: $this->sort,
        );
    }

    /**
     * Drop what the URL may carry but the page can't use: unknown sort or stock values, non-digits in prices, a
     * page out of range, non-string spec values.
     */
    protected function normalise(): void
    {
        $this->normaliseListing();
        $this->specs = array_filter(
            array_map(fn ($values): string => is_string($values) ? self::joinValues(self::splitValues($values)) : '', $this->specs),
            fn (string $values, $key): bool => $values !== '' && is_string($key) && preg_match('/^[a-z0-9_]{1,64}$/', $key) === 1,
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * Chips for the applied filters, each with what toggling it off needs.
     *
     * @param  array<string, list<array{value: string, label: string, count: int}>>  $facets
     * @param  Collection<int, ProductAttribute>  $attributes
     * @return list<array{label: string, action: string, group?: string, value?: string}>
     */
    private function appliedChips(CatalogFilters $filters, array $facets, Collection $attributes): array
    {
        $chips = [];

        if ($filters->brands !== []) {
            $names = Brand::query()->whereIn('slug', $filters->brands)->pluck('name', 'slug');
            foreach ($filters->brands as $slug) {
                if (isset($names[$slug])) {
                    $chips[] = ['label' => $names[$slug], 'action' => 'toggle', 'group' => 'brand', 'value' => $slug];
                }
            }
        }

        $chips = [...$chips, ...$this->listingChips($filters)];

        foreach ($attributes as $attribute) {
            foreach ($filters->specs[$attribute->key] ?? [] as $value) {
                $option = collect($facets[$attribute->key] ?? [])->firstWhere('value', $value);

                if ($option !== null) {
                    $chips[] = ['label' => $attribute->label().': '.$option['label'], 'action' => 'toggle', 'group' => 'f.'.$attribute->key, 'value' => $value];
                }
            }
        }

        return $chips;
    }

    /**
     * Sub-category chips: a group's own sub-categories, or a sub-category's siblings.
     *
     * @return Collection<int, CatalogCategory>
     */
    private function navCategories(): Collection
    {
        $parent = $this->category->parent ?? $this->category;

        return $parent->children()->active()->ordered()->get();
    }
}
