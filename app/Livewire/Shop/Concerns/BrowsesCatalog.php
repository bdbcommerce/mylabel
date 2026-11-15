<?php

namespace App\Livewire\Shop\Concerns;

use App\Services\Shop\CatalogFilters;
use App\Services\Shop\ProductSpecs;
use Livewire\Attributes\Url;

/**
 * The listing state the shop's product lists share (category page, brand page S11c): stock (available now / on
 * order), a price range on the shop price, the sort and the "Show more" page, all kept in the URL, plus the helpers
 * for comma-separated URL values. The component adds its own filters, normalise() and clearFilters().
 */
trait BrowsesCatalog
{
    /** in | order | '' (all). */
    #[Url(except: '')]
    public string $stock = '';

    #[Url(as: 'price_from', except: '')]
    public string $priceFrom = '';

    #[Url(as: 'price_to', except: '')]
    public string $priceTo = '';

    #[Url(except: 'popular')]
    public string $sort = 'popular';

    #[Url(except: 1)]
    public int $page = 1;

    /**
     * Drop what the URL may carry but the page can't use.
     */
    abstract protected function normalise(): void;

    public function clearPrice(): void
    {
        $this->priceFrom = '';
        $this->priceTo = '';
        $this->page = 1;
    }

    public function loadMore(): void
    {
        $this->page = min($this->page + 1, self::MAX_PAGES);
    }

    public function updated(string $property): void
    {
        $this->normalise();

        if ($property !== 'page') {
            $this->page = 1;
        }
    }

    /**
     * Unknown sort or stock values, non-digits in prices and a page out of range are dropped.
     */
    protected function normaliseListing(): void
    {
        $this->sort = in_array($this->sort, CatalogFilters::SORTS, true) ? $this->sort : 'popular';
        $this->stock = in_array($this->stock, [CatalogFilters::STOCK_IN, CatalogFilters::STOCK_ORDER], true) ? $this->stock : '';
        $this->priceFrom = self::digits($this->priceFrom);
        $this->priceTo = self::digits($this->priceTo);
        $this->page = max(1, min($this->page, self::MAX_PAGES));
    }

    /**
     * Whether the list is narrowed, re-sorted or past its first page: such states are `noindex, follow`.
     */
    protected function isListingChanged(CatalogFilters $filters): bool
    {
        return $filters->isFiltered() || $this->sort !== 'popular' || $this->page > 1;
    }

    /**
     * The shared part of a list URL's query (stock, price, sort, page), empty values left out.
     *
     * @param  array<string, mixed>  $own  the component's own params, first in the URL
     * @return array<string, mixed>
     */
    protected function listingQuery(array $own, int $page): array
    {
        return array_filter([
            ...$own,
            'stock' => $this->stock,
            'price_from' => $this->priceFrom,
            'price_to' => $this->priceTo,
            'sort' => $this->sort === 'popular' ? '' : $this->sort,
            'page' => $page > 1 ? $page : '',
        ], fn ($value): bool => $value !== '' && $value !== []);
    }

    /**
     * Chips for the applied stock and price filters.
     *
     * @return list<array{label: string, action: string}>
     */
    protected function listingChips(CatalogFilters $filters): array
    {
        $chips = [];

        if ($filters->stock !== null) {
            $chips[] = ['label' => __("shop.stock.{$filters->stock}"), 'action' => 'stock'];
        }

        if ($filters->priceFrom !== null || $filters->priceTo !== null) {
            $chips[] = ['label' => __('shop.filters.price_chip', [
                'from' => $filters->priceFrom === null ? '…' : ProductSpecs::formatNumber($filters->priceFrom),
                'to' => $filters->priceTo === null ? '…' : ProductSpecs::formatNumber($filters->priceTo),
            ]), 'action' => 'price'];
        }

        return $chips;
    }

    /**
     * @return list<string>
     */
    private static function splitValues(string $values): array
    {
        return array_slice(array_values(array_unique(array_filter(array_map('trim', explode(',', $values)), fn (string $value): bool => $value !== ''))), 0, 30);
    }

    /**
     * @param  list<string>  $values
     */
    private static function joinValues(array $values): string
    {
        return implode(',', $values);
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private static function toggled(array $values, string $value): array
    {
        return in_array($value, $values, true)
            ? array_values(array_diff($values, [$value]))
            : [...$values, $value];
    }

    private static function digits(string $value): string
    {
        $digits = preg_replace('/\D+/', '', $value) ?? '';

        return $digits === '' ? '' : (string) min((int) substr($digits, 0, 15), 999_999_999_999);
    }
}
