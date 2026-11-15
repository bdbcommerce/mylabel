<?php

namespace App\Livewire\Shop;

use App\Models\Product;
use App\Services\Shop\Catalog;
use App\Services\Shop\ProductCards;
use App\Services\Shop\ProductSpecs;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Compare (/compare?ids=12,15,33; mockup screen 6): up to MAX products of ONE category side by side: estimate price
 * incl. VAT, stock flag, brand and every spec row (category attributes + typed specs), rows that differ marked and
 * "show only differences" (in the browser). The list lives in the browser (localStorage, resources/js/shop.js);
 * this page's URL carries it, so it can be shared, and opening a shared link makes it the visitor's list.
 *
 * Products that aren't visible are dropped; so are products of another category than the first one (a shared or
 * edited URL) — the page says which. Never indexed.
 */
#[Layout('layouts::shop')]
class Compare extends Component
{
    public const MAX = 4;

    #[Url(except: '')]
    public string $ids = '';

    public function mount(): void
    {
        $this->ids = implode(',', self::parseIds($this->ids));
    }

    public function remove(int $id): void
    {
        $this->ids = implode(',', array_values(array_diff(self::parseIds($this->ids), [$id])));
        $this->syncBrowserList();
    }

    public function clear(): void
    {
        $this->ids = '';
        $this->syncBrowserList();
    }

    public function render(ProductCards $cards, ProductSpecs $specs): View
    {
        [$products, $dropped] = $this->products();
        $cardData = $cards->present($products);
        $specs->prime($products);

        return view('livewire.shop.compare', [
            'products' => $products,
            'cards' => $cardData,
            'rows' => $this->rows($products, $cardData, $specs),
            'dropped' => $dropped,
            'category' => $products->first()?->category,
            'browserList' => self::browserList($products),
        ])->title(__('shop.compare_page.title'))
            ->layoutData(['seo' => [
                'description' => __('shop.meta.description'),
                'robots' => 'noindex, follow',
            ]]);
    }

    /**
     * The compare list as the browser stores it (resources/js/shop.js shopCompare store).
     *
     * @param  Collection<int, Product>  $products
     * @return list<array{id: int, name: string, category: int, categoryName: string}>
     */
    public static function browserList(Collection $products): array
    {
        return $products->map(fn (Product $product): array => self::browserItem($product))->values()->all();
    }

    /**
     * @return array{id: int, name: string, category: int, categoryName: string}
     */
    public static function browserItem(Product $product): array
    {
        return [
            'id' => $product->id,
            'name' => $product->name,
            'category' => (int) $product->category_id,
            'categoryName' => $product->category?->displayName() ?? '',
        ];
    }

    /**
     * Product ids from the URL: positive integers, no repeats, at most MAX.
     *
     * @return list<int>
     */
    public static function parseIds(string $ids): array
    {
        $parsed = array_filter(array_map('trim', explode(',', $ids)), fn (string $id): bool => preg_match('/^[1-9]\d{0,9}$/', $id) === 1);

        return array_slice(array_values(array_unique(array_map('intval', $parsed))), 0, self::MAX);
    }

    /**
     * The visible products of the URL in its order, keeping only the first product's category.
     *
     * @return array{0: Collection<int, Product>, 1: list<string>}
     */
    private function products(): array
    {
        $ids = self::parseIds($this->ids);

        if ($ids === []) {
            return [new Collection, []];
        }

        $query = Product::query()->select('products.*')->whereIn('products.id', $ids)
            ->with(['brand', 'images', 'category.parent', 'labelPrinterSpec', 'labelSpec', 'ribbonSpec', 'receiptRollSpec']);
        Catalog::whereVisible($query);
        $found = $query->get()->keyBy('id');

        /** @var Collection<int, Product> $ordered */
        $ordered = new Collection(array_values(array_filter(array_map(fn (int $id): ?Product => $found[$id] ?? null, $ids))));
        $categoryId = $ordered->first()?->category_id;
        [$kept, $other] = $ordered->partition(fn (Product $product): bool => $product->category_id === $categoryId);

        return [$kept->values(), $other->pluck('name')->values()->all()];
    }

    /**
     * Table rows: price, stock, brand, then the union of spec rows in first-seen order. `differs` when the products'
     * values aren't all the same ("—" counts as a value).
     *
     * @param  Collection<int, Product>  $products
     * @param  array<int, array{price: float|null, stock: string}>  $cards
     * @return list<array{key: string, label: string, values: array<int, string>, differs: bool}>
     */
    private function rows(Collection $products, array $cards, ProductSpecs $specs): array
    {
        if ($products->isEmpty()) {
            return [];
        }

        $labels = [];
        $values = [];

        foreach ($products as $product) {
            foreach ([...$specs->rows($product), ...$specs->extraRows($product)] as $row) {
                if (in_array($row['key'], ['brand', 'sku'], true)) {
                    continue;
                }

                $labels[$row['key']] ??= $row['label'];
                $values[$row['key']][$product->id] = $row['value'];
            }
        }

        $rows = [
            ['key' => 'price', 'label' => __('shop.compare_page.price'), 'values' => $products->mapWithKeys(fn (Product $product): array => [$product->id => (string) ($cards[$product->id]['price'] ?? '')])->all()],
            ['key' => 'stock', 'label' => __('shop.compare_page.stock'), 'values' => $products->mapWithKeys(fn (Product $product): array => [$product->id => $cards[$product->id]['stock']])->all()],
            ['key' => 'brand', 'label' => __('shop.product.rows.brand'), 'values' => $products->mapWithKeys(fn (Product $product): array => [$product->id => $product->brand?->name ?? '—'])->all()],
        ];

        foreach ($labels as $key => $label) {
            $rows[] = ['key' => (string) $key, 'label' => $label, 'values' => $products->mapWithKeys(fn (Product $product): array => [$product->id => $values[$key][$product->id] ?? '—'])->all()];
        }

        return array_map(fn (array $row): array => [...$row, 'differs' => count(array_unique($row['values'])) > 1], $rows);
    }

    /**
     * After a change on this page, the browser's list follows it.
     */
    private function syncBrowserList(): void
    {
        [$products] = $this->products();
        $this->ids = $products->pluck('id')->implode(',');
        $this->dispatch('shop-compare-replace', items: self::browserList($products));
    }
}
