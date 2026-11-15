<?php

namespace App\Livewire\Shop;

use App\Models\Product as CatalogProduct;
use App\Models\ProductCompatibility;
use App\Services\Pricing\SaasCalculator;
use App\Services\Products\Drawings\DrawingAlt;
use App\Services\Shop\Catalog;
use App\Services\Shop\ConsumablesFinder;
use App\Services\Shop\ProductCards;
use App\Services\Shop\ProductSpecs;
use App\Services\Shop\ShopLocale;
use App\Services\Website\RichText;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Product page (/product/{slug}; mockup screens 3, 4a–4c, 12f, 13d): photo gallery (product_images, else the category
 * icon), estimate price and stock flag, specs (the category's attributes plus the typed label printer / label /
 * ribbon specs), compatibility (consumables and parts for a device, fitting printers for a label or ribbon, devices
 * for a part), description and breadcrumbs, with SEO tags and schema.org Product JSON-LD. A label roll also gets
 * "Other sizes" (ConsumablesFinder::otherSizes()) and the small custom-label strip; below 901px a sticky bar keeps
 * the price and a Call button in view (S2, user 2026-10-31).
 *
 * Only active products in an active category are shown; draft, archived and deleted products are a 404. "Add to
 * quote" is shown but inactive until the Quote List (Phase 3); the shop phone is offered instead.
 */
#[Layout('layouts::shop')]
class Product extends Component
{
    /** Compatible items shown per block. */
    private const COMPAT_LIMIT = 8;

    public CatalogProduct $product;

    public function mount(CatalogProduct $product): void
    {
        abort_unless(Catalog::isVisible($product), 404);

        $this->product = $product;
    }

    public function render(ProductCards $cards, ProductSpecs $specs, ConsumablesFinder $finder, SaasCalculator $saas): View
    {
        $product = $this->product->loadMissing(['brand', 'images', 'category.parent', 'labelPrinterSpec', 'labelSpec', 'ribbonSpec', 'receiptRollSpec']);
        $drawingAlt = app(DrawingAlt::class);
        $compat = $this->compatibility($product);
        $otherSizes = $finder->otherSizes($product);

        $listed = (new Collection([$product]))
            ->merge($compat['labels'])->merge($compat['ribbons'])->merge($compat['accessories'])->merge($otherSizes);
        $cardData = $cards->present($listed);
        $specs->prime(new Collection([$product]));

        $name = $product->name;
        // Per-language texts (S7): ru/en fall back to uz. The description is sanitized HTML from the CRM editor (older
        // plain-text descriptions keep their line breaks).
        $description = trim((string) $product->text('description'));
        $descriptionHtml = str_starts_with($description, '<') ? $description : nl2br(e($description));
        $seoTitle = $product->text('seo_title');
        $category = $product->category;

        return view('livewire.shop.product', [
            'category' => $category,
            'parent' => $category?->parent,
            'card' => $cardData[$product->id],
            'cards' => $cardData,
            'images' => $product->images,
            // S11b: alt text per image in the page language; drawn images get the "Drawing · sizes in mm" caption.
            'imageAlts' => $product->images->mapWithKeys(fn ($image): array => [$image->id => $drawingAlt->for($image, $product)])->all(),
            'drawingApprox' => $product->images->contains(fn ($image): bool => $image->isAuto()) && $drawingAlt->hasApproximateDiameter($product),
            'specRows' => [...$specs->rows($product), ...$specs->extraRows($product)],
            'compat' => $compat,
            'description' => $description,
            'descriptionHtml' => $descriptionHtml,
            'warrantyMonths' => $product->warranty_months,
            'otherSizes' => $otherSizes,
            'labelCores' => $product->labelSpec !== null ? $finder->coreOptions() : [],
            // SaaS calculator data (SaasCalculator::shopPayload()), null for a product without valid rates (S3).
            'saas' => $this->saasPayload($saas, $product),
        ])->title($seoTitle ?? $name)
            ->layoutData(['seo' => $this->seo($product, $description, $cardData[$product->id])]);
    }

    /**
     * The calculator data (SaasCalculator::shopPayload()), null when the product has no calculator. A page opened as
     * ?preset=<key>&months=<n> (the home banner's "Calculate") is rendered with that preset and period already
     * applied, so the first paint shows its price; an unknown preset or period is ignored (S3).
     *
     * @return array<string, mixed>|null
     */
    private function saasPayload(SaasCalculator $saas, CatalogProduct $product): ?array
    {
        $payload = $saas->shopPayload($product, app()->getLocale());

        if ($payload === null) {
            return null;
        }

        $presetKey = request()->query('preset');
        $preset = is_string($presetKey) ? collect($payload['presets'])->firstWhere('key', $presetKey) : null;
        $monthsQuery = request()->query('months');
        $months = is_string($monthsQuery) && in_array((int) $monthsQuery, array_column($payload['periods'], 'months'), true) && ctype_digit($monthsQuery)
            ? (int) $monthsQuery
            : $payload['quote']['months'];

        if ($preset === null && $months === $payload['quote']['months']) {
            return $payload;
        }

        try {
            $quote = $saas->quote($product, array_merge($payload['quote']['values'], $preset['values'] ?? []), $months);
        } catch (ValidationException) {
            return $payload;
        }

        $payload['quote'] = $quote->toArray() + ['configuration' => $quote->configurationText(app()->getLocale())];

        return $payload;
    }

    /**
     * Compatible products, each list active only: for a label printer the label rolls and (thermal transfer) ribbons
     * that fit it plus its parts; for a label roll or ribbon the printers it fits; for another device its parts and
     * accessories; for a part the devices it fits (products we sell and free-text models).
     *
     * @return array{labels: Collection<int, CatalogProduct>, ribbons: Collection<int, CatalogProduct>, accessories: Collection<int, CatalogProduct>, printers: Collection<int, CatalogProduct>, fits: list<array{name: string, product: CatalogProduct|null}>, labels_total: int, ribbons_total: int}
     */
    private function compatibility(CatalogProduct $product): array
    {
        $empty = new Collection;
        $result = ['labels' => $empty, 'ribbons' => $empty, 'accessories' => $empty, 'printers' => $empty, 'fits' => [], 'labels_total' => 0, 'ribbons_total' => 0];
        // Every list links to product pages, so it holds only products the shop shows (Catalog::isVisible()).
        $active = fn ($query) => Catalog::whereVisible($query);

        if ($printer = $product->labelPrinterSpec) {
            $labels = CatalogProduct::query()->tap($active)->with('labelSpec')
                ->whereHas('labelSpec', fn ($query) => $query->where('roll_width_mm', '<=', $printer->max_media_width_mm))
                ->orderBy('name')->get()
                ->filter(fn (CatalogProduct $label): bool => $label->labelSpec->fitsPrinter($printer))->values();
            $result['labels_total'] = $labels->count();
            $result['labels'] = $labels->take(self::COMPAT_LIMIT);

            if ($printer->takesRibbon()) {
                $ribbons = CatalogProduct::query()->tap($active)->with('ribbonSpec')
                    ->whereHas('ribbonSpec', fn ($query) => $query->where('width_mm', '<=', $printer->ribbon_max_width_mm))
                    ->orderBy('name')->get()
                    ->filter(fn (CatalogProduct $ribbon): bool => $ribbon->ribbonSpec->fitsPrinter($printer))->values();
                $result['ribbons_total'] = $ribbons->count();
                $result['ribbons'] = $ribbons->take(self::COMPAT_LIMIT);
            }
        }

        if ($product->labelSpec !== null || $product->ribbonSpec !== null) {
            $result['printers'] = CatalogProduct::query()->tap($active)->with('labelPrinterSpec')->has('labelPrinterSpec')->orderBy('name')->get()
                ->filter(fn (CatalogProduct $printer): bool => $product->labelSpec !== null
                    ? $product->labelSpec->fitsPrinter($printer->labelPrinterSpec)
                    : $product->ribbonSpec->fitsPrinter($printer->labelPrinterSpec))
                ->values();
        }

        $result['accessories'] = $product->compatibleSupplies()->tap($active)->orderBy('products.name')->limit(self::COMPAT_LIMIT * 2)->get();

        $result['fits'] = $product->compatibilities()->with('compatibleProduct.category.parent')->orderBy('id')->get()
            ->map(fn (ProductCompatibility $row): array => [
                'name' => $row->modelLabel(),
                'product' => $row->compatibleProduct !== null && Catalog::isVisible($row->compatibleProduct) ? $row->compatibleProduct : null,
            ])
            ->filter(fn (array $fit): bool => $fit['name'] !== '')
            ->values()
            ->all();

        return $result;
    }

    /**
     * Head tags (partials.shop-seo): the CRM's SEO fields, falling back to the name, description and main photo.
     * The JSON-LD Offer carries the Client price shown on the page (user, 2026-10-30); see jsonLdOffer().
     *
     * @param  array{price: float|null, stock: string, image: string|null}  $card
     * @return array<string, mixed>
     */
    private function seo(CatalogProduct $product, string $description, array $card): array
    {
        // A custom canonical applies to the uz page only (pm, 2026-11-05); ru/en keep their own, matching hreflang.
        $canonical = filled($product->canonical_url) && app()->getLocale() === ShopLocale::defaultLocale()
            ? $product->canonical_url
            : route('shop.product', $product);
        $plainDescription = RichText::plainText($description);
        $metaDescription = $product->text('seo_description')
            ?? ($plainDescription !== '' ? Str::limit($plainDescription, 160) : __('shop.product.meta_description', ['name' => $product->name]));
        // Off-page uses get rasters (S11b): uploads as they are, drawings as their PNG (never SVG); main image first.
        $images = $product->images->map->rasterUrl()->values()->all();
        $ogImage = filled($product->og_image)
            ? (Str::startsWith($product->og_image, ['http://', 'https://']) ? $product->og_image : url($product->og_image))
            : ($images[0] ?? null);

        $jsonLd = array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $product->name,
            'sku' => $product->sku,
            'description' => $plainDescription !== '' ? Str::limit($plainDescription, 5000) : $metaDescription,
            'image' => $images !== [] ? $images : ($ogImage !== null ? [$ogImage] : null),
            'brand' => $product->brand ? ['@type' => 'Brand', 'name' => $product->brand->name] : null,
            'category' => $product->category?->displayName(),
            'gtin13' => preg_match('/^\d{13}$/', (string) $product->barcode) === 1 ? $product->barcode : null,
            'url' => $canonical,
            'offers' => $this->jsonLdOffer($product, $card, $canonical),
        ], fn ($value): bool => $value !== null && $value !== []);

        return [
            'description' => $metaDescription,
            'keywords' => $product->text('seo_keywords'),
            'canonical' => $canonical,
            'robots' => filled($product->robots_meta) ? $product->robots_meta : 'index, follow',
            'og_type' => 'product',
            'og_image' => $ogImage,
            'json_ld' => $product->structured_data ?: $jsonLd,
        ];
    }

    /**
     * schema.org Offer (user, 2026-10-30): the Client price incl. VAT in whole UZS (the value the page shows),
     * valid for config('shop.json_ld_price_valid_days') days from today, plus availability. The VAT inclusion and,
     * for products sold per month, the billing unit (UN/CEFACT "MON") sit in a UnitPriceSpecification. A product
     * with no price ("price on request") gets no Offer at all.
     *
     * @param  array{price: float|null, saas?: bool, stock: string}  $card
     * @return array<string, mixed>|null
     */
    private function jsonLdOffer(CatalogProduct $product, array $card, string $canonical): ?array
    {
        if ($card['price'] === null) {
            return null;
        }

        $price = (int) round($card['price']);

        return [
            '@type' => 'Offer',
            'url' => $canonical,
            'price' => $price,
            'priceCurrency' => 'UZS',
            'priceValidUntil' => today()->addDays((int) config('shop.json_ld_price_valid_days'))->toDateString(),
            'priceSpecification' => array_filter([
                '@type' => 'UnitPriceSpecification',
                'price' => $price,
                'priceCurrency' => 'UZS',
                'valueAddedTaxIncluded' => true,
                'referenceQuantity' => $product->unit === 'month' || ($card['saas'] ?? false)
                    ? ['@type' => 'QuantitativeValue', 'value' => 1, 'unitCode' => 'MON', 'unitText' => CatalogProduct::unitLabel('month')]
                    : null,
            ], fn ($value): bool => $value !== null),
            'availability' => match ($card['stock']) {
                'in', 'service' => 'https://schema.org/InStock',
                default => 'https://schema.org/BackOrder',
            },
            'itemCondition' => 'https://schema.org/NewCondition',
            'seller' => ['@type' => 'Organization', 'name' => 'MyLabel'],
        ];
    }
}
