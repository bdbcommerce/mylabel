<?php

namespace App\Services\Shop;

use App\Enums\PriceSource;
use App\Models\Product;
use App\Services\Documents\DocumentTotals;
use App\Services\Pricing\DefaultPriceType;
use App\Services\Pricing\PriceResolver;
use App\Services\Pricing\SaasCalculator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The storefront Quote List (S4, user 2026-10-31), kept in the visitor's server session (SESSION_KEY). Everyone is a
 * guest in S4, signed-in staff included.
 *
 * - Product lines: qty 1–9,999 (min order / pack qty ignored); adding a product already listed raises its qty.
 * - SaaS lines (a calculable product, SaasCalculator): one line per configuration (values + months); qty = months,
 *   unit price = the monthly price after the period discount (SaasQuote). Adding the same configuration again
 *   changes nothing; a calculable product added without a configuration gets the default one for 1 month.
 * - At most MAX_LINES lines.
 * - summary() prices every line at the Client price (DefaultPriceType::forStorefront(), no company, no agreement)
 *   with one PriceResolver::resolveMany() call; a product with no price is a "price needed" line (unitPrice null).
 *   Products the shop no longer shows (archived, deleted, hidden category) and SaaS configurations the current rates
 *   refuse are dropped from the session and reported by name.
 *
 * Errors are ValidationExceptions keyed 'product', 'qty', 'line' or 'quote_list', in the current language.
 */
class QuoteList
{
    public const SESSION_KEY = 'shop.quote_list';

    public const MAX_LINES = 50;

    public const MIN_QTY = 1;

    public const MAX_QTY = 9999;

    public function __construct(
        private readonly Session $session,
        private readonly PriceResolver $prices,
        private readonly SaasCalculator $saas,
    ) {}

    /**
     * Add a product (qty added to an existing product line). Returns the line key.
     *
     * @throws ValidationException
     */
    public function add(int $productId, int $qty = 1): string
    {
        $product = $this->visibleProduct($productId);

        if ($this->saas->isCalculable($product)) {
            return $this->addSaas($productId, [], 1);
        }

        $this->assertQty($qty);
        $lines = $this->stored();

        foreach ($lines as $index => $line) {
            if ($line['product_id'] === $product->id && $line['saas'] === null) {
                $lines[$index]['qty'] = min(self::MAX_QTY, $line['qty'] + $qty);
                $this->store($lines);

                return $line['key'];
            }
        }

        $this->assertRoom($lines);
        $key = (string) Str::ulid();
        $lines[] = ['key' => $key, 'product_id' => $product->id, 'qty' => $qty, 'saas' => null];
        $this->store($lines);

        return $key;
    }

    /**
     * Add a SaaS configuration (SaasCalculator::quote() rules: unknown keys, off-range values, unknown options or
     * periods are refused). The same configuration twice is one line. Returns the line key.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws ValidationException
     */
    public function addSaas(int $productId, array $values, int $months): string
    {
        $product = $this->visibleProduct($productId);
        $quote = $this->saas->quote($product, $values, $months);
        $configuration = ['values' => $quote->values, 'months' => $quote->months];
        $lines = $this->stored();

        foreach ($lines as $line) {
            if ($line['product_id'] === $product->id && $line['saas'] == $configuration) {
                return $line['key'];
            }
        }

        $this->assertRoom($lines);
        $key = (string) Str::ulid();
        $lines[] = ['key' => $key, 'product_id' => $product->id, 'qty' => $quote->months, 'saas' => $configuration];
        $this->store($lines);

        return $key;
    }

    /**
     * Change a product line's qty (1–9,999). A SaaS line's qty is its period: add the new configuration instead.
     *
     * @throws ValidationException
     */
    public function setQty(string $key, int $qty): void
    {
        $this->assertQty($qty);
        $lines = $this->stored();

        foreach ($lines as $index => $line) {
            if ($line['key'] === $key) {
                if ($line['saas'] !== null) {
                    throw ValidationException::withMessages(['qty' => __('website.quote_list.errors.saas_qty')]);
                }

                $lines[$index]['qty'] = $qty;
                $this->store($lines);

                return;
            }
        }

        throw ValidationException::withMessages(['line' => __('website.quote_list.errors.line_gone')]);
    }

    public function remove(string $key): void
    {
        $this->store(array_values(array_filter($this->stored(), fn (array $line): bool => $line['key'] !== $key)));
    }

    public function clear(): void
    {
        $this->session->forget(self::SESSION_KEY);
    }

    /**
     * Number of lines, for the header badge (no queries).
     */
    public function count(): int
    {
        return count($this->stored());
    }

    public function isEmpty(): bool
    {
        return $this->stored() === [];
    }

    /**
     * Whether the product is on the list (any line), for "In your list" states on product pages and cards.
     */
    public function contains(int $productId): bool
    {
        return collect($this->stored())->contains('product_id', $productId);
    }

    /**
     * Ids of the products on the list (no queries), for the storefront's "In your list" states.
     *
     * @return list<int>
     */
    public function productIds(): array
    {
        return array_values(array_unique(array_map('intval', array_column($this->stored(), 'product_id'))));
    }

    /**
     * The priced list. Drops (and reports) lines the shop can no longer quote. $locale: language of the SaaS
     * configuration texts (default: the current one).
     */
    public function summary(?string $locale = null): QuoteListSummary
    {
        $locale ??= app()->getLocale();
        $stored = $this->stored();

        if ($stored === []) {
            return new QuoteListSummary([], 0, 0, []);
        }

        $products = Product::withTrashed()
            ->with('category.parent')
            ->whereIn('id', array_unique(array_column($stored, 'product_id')))
            ->get()
            ->keyBy('id');

        $kept = [];
        $dropped = [];
        $requests = [];
        $quotes = [];

        foreach ($stored as $line) {
            $product = $products->get($line['product_id']);

            if ($product === null || ! Catalog::isVisible($product)) {
                $dropped[] = $product?->name ?? __('website.quote_list.unknown_product');

                continue;
            }

            if ($line['saas'] !== null) {
                try {
                    $quotes[$line['key']] = $this->saas->quote($product, $line['saas']['values'], (int) $line['saas']['months']);
                } catch (ValidationException) {
                    $dropped[] = $product->name;

                    continue;
                }
            } else {
                $requests[$line['key']] = [$product, $line['qty']];
            }

            $kept[] = $line;
        }

        if (count($kept) !== count($stored)) {
            $this->store($kept);
        }

        $resolved = $requests === [] ? [] : $this->prices->resolveMany(null, $requests, priceTypeId: DefaultPriceType::forStorefront()?->id);
        $lines = [];

        foreach ($kept as $line) {
            $product = $products->get($line['product_id']);
            $quote = $quotes[$line['key']] ?? null;

            if ($quote !== null) {
                $lines[] = new QuoteListLine(
                    key: $line['key'],
                    product: $product,
                    qty: $quote->months,
                    unitPrice: $quote->monthlyPrice,
                    lineTotal: $quote->total,
                    vatAmount: $quote->vatAmount,
                    priceSource: PriceSource::Manual,
                    saasValues: $quote->values,
                    months: $quote->months,
                    configuration: $quote->configurationText($locale),
                );

                continue;
            }

            $price = $resolved[$line['key']];
            $unitPrice = (int) $price->unitPrice;
            $amounts = DocumentTotals::line($line['qty'], max(0, $unitPrice), 0, (float) $product->vat_rate);

            $lines[] = new QuoteListLine(
                key: $line['key'],
                product: $product,
                qty: $line['qty'],
                unitPrice: $unitPrice > 0 ? $unitPrice : null,
                lineTotal: $unitPrice > 0 ? (int) $amounts['line_total'] : 0,
                vatAmount: $unitPrice > 0 ? (int) $amounts['vat_amount'] : 0,
                priceSource: $price->source,
            );
        }

        return new QuoteListSummary(
            $lines,
            array_sum(array_map(fn (QuoteListLine $line): int => $line->lineTotal, $lines)),
            array_sum(array_map(fn (QuoteListLine $line): int => $line->vatAmount, $lines)),
            $dropped,
        );
    }

    /**
     * @return list<array{key: string, product_id: int, qty: int, saas: array{values: array<string, int|bool|string>, months: int}|null}>
     */
    private function stored(): array
    {
        $lines = $this->session->get(self::SESSION_KEY, []);

        return is_array($lines) ? array_values($lines) : [];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function store(array $lines): void
    {
        $this->session->put(self::SESSION_KEY, array_values($lines));
    }

    private function visibleProduct(int $productId): Product
    {
        $product = Product::with('category.parent')->find($productId);

        if ($product === null || ! Catalog::isVisible($product)) {
            throw ValidationException::withMessages(['product' => __('website.quote_list.errors.product_unavailable')]);
        }

        return $product;
    }

    private function assertQty(int $qty): void
    {
        if ($qty < self::MIN_QTY || $qty > self::MAX_QTY) {
            throw ValidationException::withMessages(['qty' => __('website.quote_list.errors.qty', ['min' => self::MIN_QTY, 'max' => number_format(self::MAX_QTY, 0, '', ' ')])]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function assertRoom(array $lines): void
    {
        if (count($lines) >= self::MAX_LINES) {
            throw ValidationException::withMessages(['quote_list' => __('website.quote_list.errors.full', ['max' => self::MAX_LINES])]);
        }
    }
}
