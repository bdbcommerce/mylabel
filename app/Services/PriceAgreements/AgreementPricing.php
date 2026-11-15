<?php

namespace App\Services\PriceAgreements;

use App\Models\Company;
use App\Models\PriceAgreement;
use App\Models\PriceAgreementItem;
use App\Models\PriceType;
use App\Models\ProductPrice;
use App\Services\Documents\DocumentTotals;
use Illuminate\Support\Collection;

/**
 * The reference the agreement lines are compared with (S8 spec §9.1): the client's price-type price today (its price
 * type, else the default type), whole UZS incl. VAT. A product without a price of that type has no reference: no
 * difference, no warning. A line more than 20% below its reference is flagged (decision 13); never blocked.
 */
class AgreementPricing
{
    /**
     * The client's price type (else the default type).
     */
    public function priceTypeFor(?Company $company): ?PriceType
    {
        return $company?->priceType ?? PriceType::where('is_default', true)->orderBy('id')->first();
    }

    /**
     * Reference prices per product id (absent = none).
     *
     * @param  list<int>  $productIds
     * @return array<int, float>
     */
    public function referencePrices(?Company $company, array $productIds): array
    {
        $priceType = $this->priceTypeFor($company);

        if ($priceType === null || $productIds === []) {
            return [];
        }

        return ProductPrice::query()
            ->where('price_type_id', $priceType->id)
            ->whereIn('product_id', array_values(array_unique($productIds)))
            ->pluck('price', 'product_id')
            ->map(fn (mixed $price): float => DocumentTotals::wholeSum($price))
            ->all();
    }

    /**
     * The difference in percent (negative = below), one decimal; null without a reference.
     */
    public static function differencePct(float|int|string|null $agreed, ?float $reference): ?float
    {
        if ($reference === null || $reference <= 0 || $agreed === null || $agreed === '' || ! is_numeric($agreed)) {
            return null;
        }

        return round(((float) $agreed - $reference) / $reference * 100, 1);
    }

    public static function isFlagged(?float $differencePct): bool
    {
        return $differencePct !== null && $differencePct < -PriceAgreement::WARN_BELOW_PCT;
    }

    /**
     * ">20% below" counts for a page of agreements: one items query and one price query per price type.
     *
     * @param  Collection<int, PriceAgreement>  $agreements  with company.priceType loaded
     * @return array<string, int>
     */
    public function flaggedCounts(Collection $agreements): array
    {
        if ($agreements->isEmpty()) {
            return [];
        }

        $items = PriceAgreementItem::query()->whereIn('price_agreement_id', $agreements->pluck('id'))->get(['price_agreement_id', 'product_id', 'price'])->groupBy('price_agreement_id');
        $default = PriceType::where('is_default', true)->orderBy('id')->value('id');
        $byType = $agreements->groupBy(fn (PriceAgreement $agreement): int => (int) ($agreement->company?->price_type_id ?? $default));
        $counts = [];

        foreach ($byType as $priceTypeId => $group) {
            $productIds = $group->flatMap(fn (PriceAgreement $agreement) => $items->get($agreement->id, collect())->pluck('product_id'))->unique()->values()->all();
            $references = $priceTypeId === 0 || $productIds === [] ? collect() : ProductPrice::query()->where('price_type_id', $priceTypeId)->whereIn('product_id', $productIds)->pluck('price', 'product_id');

            foreach ($group as $agreement) {
                $counts[$agreement->id] = $items->get($agreement->id, collect())->filter(function ($item) use ($references): bool {
                    $reference = isset($references[$item->product_id]) ? DocumentTotals::wholeSum($references[$item->product_id]) : null;

                    return self::isFlagged(self::differencePct($item->price, $reference));
                })->count();
            }
        }

        return $counts;
    }

    /**
     * Lines more than 20% below for a stored agreement (list column, activation confirm).
     *
     * @return list<array{name: string, sku: ?string, agreed: float, reference: float, pct: float}>
     */
    public function flaggedLines(PriceAgreement $agreement): array
    {
        $agreement->loadMissing(['items.product' => fn ($query) => $query->withTrashed(), 'company.priceType']);
        $references = $this->referencePrices($agreement->company, $agreement->items->pluck('product_id')->all());
        $flagged = [];

        foreach ($agreement->items as $item) {
            $reference = $references[$item->product_id] ?? null;
            $pct = self::differencePct($item->price, $reference);

            if (self::isFlagged($pct)) {
                $flagged[] = ['name' => (string) $item->product?->name, 'sku' => $item->product?->sku, 'agreed' => (float) $item->price, 'reference' => (float) $reference, 'pct' => (float) $pct];
            }
        }

        return $flagged;
    }
}
