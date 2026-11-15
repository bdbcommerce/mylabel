<?php

namespace App\Livewire\Shop;

use App\Models\Product;
use App\Services\Search\SearchTerm;
use App\Services\Shop\Catalog;
use App\Services\Shop\ProductCards;
use App\Services\Shop\ShopSearch;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Search results (/search?q=…; mockup "#/search"): printer models (each leading to the consumables finder), matching
 * categories and product cards, 24 at a time with "Show more" (?page=). The rules are ShopSearch's. Never indexed.
 */
#[Layout('layouts::shop')]
class Search extends Component
{
    private const MAX_PAGES = 20;

    #[Url(except: '')]
    public string $q = '';

    #[Url(except: 1)]
    public int $page = 1;

    public function mount(): void
    {
        $this->normalise();
    }

    public function loadMore(): void
    {
        $this->page = min($this->page + 1, self::MAX_PAGES);
    }

    public function updated(): void
    {
        $this->normalise();
    }

    public function pageUrl(int $page): string
    {
        return route('shop.search', array_filter(['q' => $this->q, 'page' => $page > 1 ? $page : null]));
    }

    public function render(ShopSearch $search, ProductCards $cards): View
    {
        $term = SearchTerm::clean($this->q);
        $searchable = ShopSearch::isSearchable($term);

        /** @var Collection<int, Product> $products */
        $products = new Collection;
        $total = 0;
        $models = [];
        $categories = new Collection;

        if ($searchable) {
            $query = $search->productQuery($term);
            $total = (clone $query)->toBase()->getCountForPagination();
            $products = $query->with('brand')->limit($this->page * Catalog::PER_PAGE)->get();
            $models = $search->models($term, 8);
            $categories = $search->categories($term, 12);
        }

        return view('livewire.shop.search', [
            'term' => $term,
            'searchable' => $searchable,
            'products' => $products,
            'cards' => $cards->present($products),
            'total' => $total,
            'remaining' => max(0, $total - $products->count()),
            'models' => $models,
            'categories' => $categories,
        ])->title($term === '' ? __('shop.search_page.title') : __('shop.search_page.results_for', ['term' => $term]))
            ->layoutData(['seo' => [
                'description' => __('shop.meta.description'),
                'robots' => 'noindex, follow',
            ]]);
    }

    private function normalise(): void
    {
        $this->q = mb_substr(SearchTerm::clean($this->q), 0, 100);
        $this->page = max(1, min($this->page, self::MAX_PAGES));
    }
}
