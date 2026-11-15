<?php

namespace App\Livewire\Shop;

use App\Livewire\Shop\Concerns\BrowsesCatalog;
use App\Models\Brand as BrandModel;
use App\Models\Product;
use App\Services\Shop\Catalog;
use App\Services\Shop\CatalogFilters;
use App\Services\Shop\ProductCards;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Brand page (/brand/{slug}, S11c, user 2026-11-14): a shareable list of every product of one brand that the shop
 * shows (Catalog::whereVisible()), across all categories. A chip row narrows it to one
 * category (?category=slug); otherwise the category page's listing: stock and price filters, the same sort, 24 at a
 * time with "Show more", all in the URL. The plain page is indexable; any narrowed, re-sorted or paged state is
 * `noindex, follow`. A brand with no such product is a 404 (brands have no on/off switch).
 */
#[Layout('layouts::shop')]
class Brand extends Component
{
    use BrowsesCatalog;

    /** "Show more" stops growing the list past this many pages. */
    private const MAX_PAGES = 50;

    public BrandModel $brand;

    /** Slug of the one category chip picked, '' = all. */
    #[Url(except: '')]
    public string $category = '';

    public function mount(BrandModel $brand, Catalog $catalog): void
    {
        abort_unless($catalog->baseQuery(null, $brand->id)->exists(), 404);

        $this->brand = $brand;
        $this->normalise();
    }

    public function clearFilters(): void
    {
        $this->reset('stock', 'priceFrom', 'priceTo');
        $this->page = 1;
    }

    /**
     * This page's URL with the current state at another "show more" page (the crawlable href behind "Show more").
     */
    public function pageUrl(int $page): string
    {
        $query = $this->listingQuery(['category' => $this->category], $page);

        return route('shop.brand', $this->brand).($query === [] ? '' : '?'.http_build_query($query));
    }

    public function render(Catalog $catalog, ProductCards $cards): View
    {
        $categoryChips = $catalog->categoryFacets($this->brand->id);
        $selected = collect($categoryChips)->first(fn (array $chip): bool => $chip['category']->slug === $this->category);
        // Each chip counts the products in its own category, so picking one lists exactly those; null = all shown.
        $categoryIds = $selected !== null ? [$selected['category']->id] : null;
        $filters = $this->filters();

        $query = $catalog->search($categoryIds, $filters, new Collection, $this->brand->id);
        $total = (clone $query)->toBase()->getCountForPagination();

        /** @var Collection<int, Product> $products */
        $products = $query->limit($this->page * Catalog::PER_PAGE)->get();
        $baseTotal = $catalog->baseQuery(null, $this->brand->id)->count();
        $name = $this->brand->name;

        return view('livewire.shop.brand', [
            'name' => $name,
            'categoryChips' => $categoryChips,
            'selectedCategory' => $selected['category'] ?? null,
            'products' => $products,
            'cards' => $cards->present($products),
            'total' => $total,
            'remaining' => max(0, $total - $products->count()),
            'baseTotal' => $baseTotal,
            // The brand is fixed and there are no spec filters across categories: both groups stay hidden.
            'brands' => [],
            'specFilters' => new Collection,
            'facets' => [],
            'stockCounts' => $catalog->stockCounts($categoryIds, $this->brand->id),
            'filters' => $filters,
            'applied' => $this->listingChips($filters),
        ])->title($name)
            ->layoutData(['seo' => [
                'description' => __('shop.brand.meta_description', ['name' => $name]),
                'canonical' => route('shop.brand', $this->brand),
                // A picked category, a filter, another sort or a "show more" page is crawlable but not indexed.
                'robots' => $selected !== null || $this->isListingChanged($filters) ? 'noindex, follow' : 'index, follow',
                'og_type' => 'website',
            ]]);
    }

    /**
     * Filter state from the (normalised) URL properties.
     */
    private function filters(): CatalogFilters
    {
        return new CatalogFilters(
            stock: $this->stock === '' ? null : $this->stock,
            priceFrom: $this->priceFrom === '' ? null : (int) $this->priceFrom,
            priceTo: $this->priceTo === '' ? null : (int) $this->priceTo,
            sort: $this->sort,
        );
    }

    /**
     * Drop what the URL may carry but the page can't use; a category slug that isn't a slug is dropped here, one
     * the brand has no products in is ignored when listing.
     */
    protected function normalise(): void
    {
        $this->normaliseListing();
        $this->category = preg_match('/^[a-z0-9-]{1,190}$/', $this->category) === 1 ? $this->category : '';
    }
}
