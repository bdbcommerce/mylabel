<?php

namespace App\Services\Pricing;

use App\Enums\PriceAgreementStatus;
use App\Enums\PriceSource;
use App\Models\Company;
use App\Models\PriceAgreement;
use App\Models\PriceAgreementItem;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Services\Documents\DocumentTotals;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Sales line price precedence (user, 2026-10-17; no quantity tiers):
 * manual (typed by staff, handled by the caller) > the company's active
 * price agreement > the company's price type (else the default type) >
 * the product's 1C base price. Every price is VAT-inclusive whole sum.
 *
 * Registered as a scoped singleton (one instance per request / queued job), so the agreement, its items
 * (indexed by product) and the price-type prices are loaded once and shared by every caller.
 */
class PriceResolver
{
    /**
     * @var array<string, ?PriceAgreement>
     */
    private array $agreements = [];

    /**
     * Agreement items keyed by product id, per agreement id.
     *
     * @var array<string, Collection<int|string, PriceAgreementItem>>
     */
    private array $agreementItems = [];

    /**
     * Price-type prices per "{priceTypeId}:{productId}" (null = the product has no price of that type).
     *
     * @var array<string, ?string>
     */
    private array $typedPrices = [];

    private ?int $defaultPriceTypeId = null;

    private bool $defaultPriceTypeLoaded = false;

    /**
     * $priceTypeId is the document's own price type (an offer's, user 2026-10-18): when given it replaces the
     * company's, with no fallback to the default type. Without it the company's type, else the default type.
     */
    public function resolve(Company $company, Product $product, float|int|string $qty, ?CarbonInterface $on = null, ?int $priceTypeId = null): ResolvedPrice
    {
        return $this->resolveMany($company, [[$product, $qty]], $on, $priceTypeId)[0];
    }

    /**
     * Resolve many lines with one price-type query (instead of one per product). Keys are kept, so callers can
     * key by line index or by product id; the same product may appear under several keys with different quantities.
     * With no company (a storefront guest) there is no agreement: $priceTypeId's price, else the default type's, else
     * the base price.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, array{0: Product, 1: float|int|string}>  $lines  product and quantity per key
     * @return array<TKey, ResolvedPrice>
     */
    public function resolveMany(?Company $company, array $lines, ?CarbonInterface $on = null, ?int $priceTypeId = null): array
    {
        $agreement = $company === null ? null : $this->activeAgreement($company, $on);
        $priceTypeId ??= $company?->price_type_id ?? $this->defaultPriceTypeId();

        if ($priceTypeId !== null) {
            $this->loadTypedPrices($priceTypeId, array_map(fn (array $line): int => $line[0]->id, $lines));
        }

        $resolved = [];

        foreach ($lines as $key => [$product]) {
            $resolved[$key] = $this->resolveLine($agreement, $product, $priceTypeId);
        }

        return $resolved;
    }

    /**
     * The company's agreement in force on the date (default today): status active,
     * valid_from <= date <= valid_to. Only one may be in force per client (S8: activation ends or refuses an
     * overlap); if several still are, the latest valid_from wins and a warning is logged.
     */
    public function activeAgreement(Company $company, ?CarbonInterface $on = null): ?PriceAgreement
    {
        $day = ($on ?? today())->copy()->startOfDay();
        $cacheKey = "{$company->id}@{$day->toDateString()}";

        if (array_key_exists($cacheKey, $this->agreements)) {
            return $this->agreements[$cacheKey];
        }

        // Plain range comparisons on the date columns (sargable, unlike whereDate). valid_from < next day rather
        // than <= day: SQLite stores a date cast as "Y-m-d 00:00:00", which sorts after the bare "Y-m-d".
        $agreements = PriceAgreement::query()
            ->with('items')
            ->where('company_id', $company->id)
            ->where('status', PriceAgreementStatus::Active)
            ->where('valid_from', '<', $day->copy()->addDay()->toDateString())
            ->where(fn ($query) => $query->whereNull('valid_to')->orWhere('valid_to', '>=', $day->toDateString()))
            ->orderByDesc('valid_from')
            ->get();

        if ($agreements->count() > 1) {
            Log::warning('Company has more than one active price agreement; using the latest.', [
                'company_id' => $company->id,
                'price_agreement_ids' => $agreements->pluck('id')->all(),
            ]);
        }

        return $this->agreements[$cacheKey] = $agreements->first();
    }

    private function resolveLine(?PriceAgreement $agreement, Product $product, ?int $priceTypeId): ResolvedPrice
    {
        // One line per product per agreement, no quantity breaks (S8 decision 5).
        $item = $agreement === null ? null : $this->agreementItemsFor($agreement)->get($product->id);

        if ($item !== null) {
            return new ResolvedPrice(DocumentTotals::wholeSum($item->price), PriceSource::Agreement, $agreement->id);
        }

        $typedPrice = $priceTypeId === null ? null : ($this->typedPrices["{$priceTypeId}:{$product->id}"] ?? null);

        if ($typedPrice !== null) {
            return new ResolvedPrice(DocumentTotals::wholeSum($typedPrice), PriceSource::PriceType, $agreement?->id);
        }

        return new ResolvedPrice(DocumentTotals::wholeSum($product->base_price), PriceSource::Base, $agreement?->id);
    }

    /**
     * @return Collection<int|string, PriceAgreementItem>
     */
    private function agreementItemsFor(PriceAgreement $agreement): Collection
    {
        return $this->agreementItems[$agreement->id] ??= $agreement->items->keyBy('product_id');
    }

    /**
     * Load the price-type prices of the products not loaded yet, in one query.
     *
     * @param  list<int>  $productIds
     */
    private function loadTypedPrices(int $priceTypeId, array $productIds): void
    {
        $missing = array_values(array_unique(array_filter(
            $productIds,
            fn (int $productId): bool => ! array_key_exists("{$priceTypeId}:{$productId}", $this->typedPrices),
        )));

        if ($missing === []) {
            return;
        }

        $prices = ProductPrice::query()
            ->where('price_type_id', $priceTypeId)
            ->whereIn('product_id', $missing)
            ->pluck('price', 'product_id');

        foreach ($missing as $productId) {
            $this->typedPrices["{$priceTypeId}:{$productId}"] = isset($prices[$productId]) ? (string) $prices[$productId] : null;
        }
    }

    private function defaultPriceTypeId(): ?int
    {
        if (! $this->defaultPriceTypeLoaded) {
            $this->defaultPriceTypeId = PriceType::where('is_default', true)->value('id');
            $this->defaultPriceTypeLoaded = true;
        }

        return $this->defaultPriceTypeId;
    }
}
