<?php

namespace App\Services\Shop;

/**
 * A category page's filter and sort state, as read from the URL (App\Livewire\Shop\Category): brand slugs, stock
 * (in = available now, order = on order), a whole-sum price range on the shop (Client) price, spec attribute values
 * (attribute key => canonical values, OR within an attribute, AND across) and the sort.
 */
final readonly class CatalogFilters
{
    public const STOCK_IN = 'in';

    public const STOCK_ORDER = 'order';

    public const SORTS = ['popular', 'price_asc', 'price_desc', 'newest'];

    /**
     * @param  list<string>  $brands
     * @param  array<string, list<string>>  $specs
     */
    public function __construct(
        public array $brands = [],
        public ?string $stock = null,
        public ?int $priceFrom = null,
        public ?int $priceTo = null,
        public array $specs = [],
        public string $sort = 'popular',
    ) {}

    public function isFiltered(): bool
    {
        return $this->brands !== [] || $this->stock !== null || $this->priceFrom !== null || $this->priceTo !== null || $this->specs !== [];
    }
}
