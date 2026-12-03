<?php

namespace App\Services\Documents;

use App\Enums\PriceSource;
use App\Models\Company;
use App\Models\Product;
use App\Services\Pricing\PriceResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Turns line-editor input into stored sales lines (offers now, orders later):
 * catalog snapshots, the price (manual as typed, else resolved by precedence) with
 * its source, and whole-sum VAT-inclusive amounts from DocumentTotals.
 */
class SalesLineBuilder
{
    public function __construct(private PriceResolver $prices) {}

    /**
     * @param  list<array{item_id?: ?int, product_id: ?int, qty: float|int|string, discount_pct?: float|int|string|null, unit_price?: float|int|string|null}>  $inputs  unit_price set = manual price
     * @param  Collection<int, Model>  $existingItems  the document's current lines, keyed by id
     * @param  ?int  $priceTypeId  the document's price type (see PriceResolver::resolve())
     * @return list<array<string, mixed>>
     */
    public function build(Company $company, array $inputs, Collection $existingItems, ?int $priceTypeId = null): array
    {
        $products = Product::withTrashed()
            ->whereIn('id', collect($inputs)->pluck('product_id')->filter()->unique()->all())
            ->get()
            ->keyBy('id');

        // Automatic prices for every quotable line in one batch (one price-type query), resolved before the loop. A
        // manual line is resolved too: its list price (what PriceResolver gives without the manual price) is
        // snapshotted as list_unit_price (S15a-2, addendum §7).
        $requests = [];

        foreach (array_values($inputs) as $index => $input) {
            $product = isset($input['product_id']) ? $products->get($input['product_id']) : null;

            if ($product !== null && $product->isQuotable()) {
                $requests[$index] = [$product, $input['qty']];
            }
        }

        $resolvedPrices = $requests === [] ? [] : $this->prices->resolveMany($company, $requests, priceTypeId: $priceTypeId);

        $lines = [];

        foreach (array_values($inputs) as $index => $input) {
            $existing = isset($input['item_id']) ? $existingItems->get($input['item_id']) : null;
            $product = isset($input['product_id']) ? $products->get($input['product_id']) : null;
            $qty = (float) $input['qty'];

            if ($qty <= 0) {
                throw new InvalidArgumentException('Line quantity must be greater than zero.');
            }

            if ($product === null && $existing === null) {
                throw new InvalidArgumentException('A new line needs an existing product.');
            }

            $keepsSnapshot = $existing !== null && (int) $existing->product_id === (int) $product?->id;

            if ($product !== null && ! $keepsSnapshot && ! $product->isQuotable()) {
                throw new TransitionNotAllowed(__('crm.offers.errors.product_unavailable', ['name' => $product->name]));
            }
            $snapshot = $keepsSnapshot || $product === null
                ? ['sku' => $existing->sku, 'name' => $existing->name, 'unit' => $existing->unit, 'vat_rate' => (float) $existing->vat_rate]
                : ['sku' => $product->sku, 'name' => $product->name, 'unit' => $product->unit, 'vat_rate' => (float) $product->vat_rate];

            $isManual = isset($input['unit_price']) && $input['unit_price'] !== '';

            if ($isManual) {
                $unitPrice = DocumentTotals::wholeSum($input['unit_price']);
                $source = PriceSource::Manual;
            } elseif ($product === null || ! $product->isQuotable()) {
                // The product was archived or deleted after it was quoted (spec E4, user 2026-10-17):
                // keep the quoted price, its 1C price may be gone. Only a line already on the document gets here.
                $unitPrice = (float) $existing->unit_price;
                $source = $existing->price_source;
            } else {
                $resolved = $resolvedPrices[$index];
                $unitPrice = $resolved->unitPrice;
                $source = $resolved->source;
            }

            $discountPct = (float) ($input['discount_pct'] ?? 0);
            // The list price at this pricing; a line that can't be re-priced (archived product) keeps its snapshot.
            $listUnitPrice = isset($resolvedPrices[$index])
                ? $resolvedPrices[$index]->unitPrice
                : ($existing !== null && $existing->list_unit_price !== null ? (float) $existing->list_unit_price : null);

            $lines[] = [
                'line_no' => $index + 1,
                'product_id' => $product?->id,
                ...$snapshot,
                'qty' => $qty,
                'unit_price' => $unitPrice,
                'list_unit_price' => $listUnitPrice,
                'discount_pct' => $discountPct,
                'price_source' => $source,
                ...DocumentTotals::line($qty, $unitPrice, $discountPct, $snapshot['vat_rate']),
            ];
        }

        return $lines;
    }
}
