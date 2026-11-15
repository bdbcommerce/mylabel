<?php

namespace App\Services\Shop;

use App\Enums\LabelMaterial;
use App\Enums\RibbonType;
use App\Enums\RibbonWinding;
use App\Models\LabelPrinterSpec;
use App\Models\Product;
use App\Models\ProductCompatibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Consumables finder (Storefront Phase 2b; mockup screens 5a, 5b): what fits a printer model, and label rolls /
 * ribbons by size. Only visible products (Catalog::whereVisible()).
 *
 * Labels by size: the buyer types ONE label's width × height (and optionally the core). A roll matches on its label
 * size (label_specs.width_mm / height_mm), whatever its columns, so a 2-across 58 mm roll is found for a 58 mm label.
 * - exact: width and height each within EXACT_TOLERANCE_MM (1 mm: nominal sizes are rounded, 57 vs 58);
 * - near: each within NEAR_TOLERANCE_MM (5 mm), closest first;
 * - core (when given) must match (±0.05 mm, as LabelPrinterSpec::acceptsCore()); material likewise;
 * - with a printer chosen, only rolls that fit it (LabelSpec::fitsPrinter(): roll width, core, roll diameter, ribbon).
 * Ribbons by size: width exact ±1 mm, near = up to RIBBON_NEAR_EXTRA_MM wider (a ribbon must cover the label, not be
 * narrower); type and winding must match when given; with a printer, RibbonSpec::fitsPrinter().
 */
class ConsumablesFinder
{
    public const EXACT_TOLERANCE_MM = 1.0;

    public const NEAR_TOLERANCE_MM = 5.0;

    public const RIBBON_NEAR_EXTRA_MM = 40.0;

    /** At most this many products per result group. */
    public const LIMIT = 60;

    /** "Other sizes" chips on a label roll's page. */
    public const OTHER_SIZES_LIMIT = 12;

    /** Accepted input ranges (mm). */
    public const LABEL_WIDTH_MAX = 250;

    public const LABEL_HEIGHT_MIN = 5;

    public const LABEL_HEIGHT_MAX = 500;

    public const CORE_MIN = 10;

    public const CORE_MAX = 100;

    public const RIBBON_WIDTH_MIN = 20;

    public const RIBBON_WIDTH_MAX = 250;

    public function __construct(private readonly ShopSearch $search) {}

    /**
     * Visible label printers (with their media limits), by name: the finder's printer choice.
     *
     * @return Collection<int, Product>
     */
    public function printers(): Collection
    {
        $query = Product::query()->select('products.*')->with('labelPrinterSpec')->has('labelPrinterSpec');
        Catalog::whereVisible($query);

        return $query->orderBy('products.name')->get();
    }

    /**
     * Label cores among visible label rolls, ascending (the core select's options).
     *
     * @return list<float>
     */
    public function coreOptions(): array
    {
        return DB::table('label_specs')
            ->whereIn('product_id', $this->search->visibleProductIds())
            ->distinct()
            ->orderBy('core_mm')
            ->pluck('core_mm')
            ->map(fn ($core): float => (float) $core)
            ->values()
            ->all();
    }

    /**
     * "Other sizes" on a label roll's page (user, 2026-10-31): visible label rolls of the same material and core
     * (±0.05 mm), any size, columns or brand, the current product left out, nearest label size first (|Δwidth| +
     * |Δheight|, then width, height, name), at most $limit. Two queries (rolls + their specs), whatever the catalog
     * size.
     *
     * @return Collection<int, Product>
     */
    public function otherSizes(Product $product, int $limit = self::OTHER_SIZES_LIMIT): Collection
    {
        $spec = $product->labelSpec;

        if ($spec === null) {
            return new Collection;
        }

        $core = (float) $spec->core_mm;
        $query = Product::query()->select('products.*')->with('labelSpec')
            ->join('label_specs', 'label_specs.product_id', '=', 'products.id')
            ->where('label_specs.material', $spec->material->value)
            ->whereBetween('label_specs.core_mm', [$core - 0.05, $core + 0.05])
            ->where('products.id', '!=', $product->id);
        Catalog::whereVisible($query);

        return $query
            ->orderByRaw('ABS(label_specs.width_mm - ?) + ABS(label_specs.height_mm - ?)', [(float) $spec->width_mm, (float) $spec->height_mm])
            ->orderBy('label_specs.width_mm')
            ->orderBy('label_specs.height_mm')
            ->orderBy('products.name')
            ->limit($limit)
            ->get();
    }

    /**
     * Label rolls by one label's size.
     *
     * @return array{exact: Collection<int, Product>, near: Collection<int, Product>}
     */
    public function labels(?float $width, ?float $height, ?float $core = null, ?LabelMaterial $material = null, ?LabelPrinterSpec $printer = null): array
    {
        $tolerance = self::NEAR_TOLERANCE_MM;

        $query = Product::query()->select('products.*')->with('labelSpec')
            ->whereHas('labelSpec', function (Builder $spec) use ($width, $height, $core, $material, $printer, $tolerance): void {
                if ($width !== null) {
                    $spec->whereBetween('width_mm', [$width - $tolerance, $width + $tolerance]);
                }

                if ($height !== null) {
                    $spec->whereBetween('height_mm', [$height - $tolerance, $height + $tolerance]);
                }

                if ($core !== null) {
                    $spec->whereBetween('core_mm', [$core - 0.05, $core + 0.05]);
                }

                if ($material !== null) {
                    $spec->where('material', $material->value);
                }

                if ($printer !== null) {
                    $spec->where('roll_width_mm', '<=', $printer->max_media_width_mm);
                }
            });
        Catalog::whereVisible($query);

        $distance = fn (Product $label): float => ($width === null ? 0 : abs((float) $label->labelSpec->width_mm - $width))
            + ($height === null ? 0 : abs((float) $label->labelSpec->height_mm - $height));
        $isExact = fn (Product $label): bool => ($width === null || abs((float) $label->labelSpec->width_mm - $width) <= self::EXACT_TOLERANCE_MM + 0.001)
            && ($height === null || abs((float) $label->labelSpec->height_mm - $height) <= self::EXACT_TOLERANCE_MM + 0.001);

        $labels = $query->orderBy('products.name')->get()
            ->filter(fn (Product $label): bool => $printer === null || $label->labelSpec->fitsPrinter($printer))
            ->sortBy([fn (Product $a, Product $b): int => $distance($a) <=> $distance($b), fn (Product $a, Product $b): int => strnatcasecmp($a->name, $b->name)])
            ->values();

        [$exact, $near] = $labels->partition($isExact);

        return ['exact' => $exact->take(self::LIMIT)->values(), 'near' => $near->take(self::LIMIT)->values()];
    }

    /**
     * Ribbons by width (and type / winding).
     *
     * @return array{exact: Collection<int, Product>, near: Collection<int, Product>}
     */
    public function ribbons(?float $width, ?RibbonType $type = null, ?RibbonWinding $winding = null, ?LabelPrinterSpec $printer = null): array
    {
        if ($printer !== null && ! $printer->takesRibbon()) {
            return ['exact' => new Collection, 'near' => new Collection];
        }

        $query = Product::query()->select('products.*')->with('ribbonSpec')
            ->whereHas('ribbonSpec', function (Builder $spec) use ($width, $type, $winding, $printer): void {
                if ($width !== null) {
                    $spec->whereBetween('width_mm', [$width - self::EXACT_TOLERANCE_MM, $width + self::RIBBON_NEAR_EXTRA_MM]);
                }

                if ($type !== null) {
                    $spec->where('type', $type->value);
                }

                if ($winding !== null) {
                    $spec->where('winding', $winding->value);
                }

                if ($printer !== null) {
                    $spec->where('width_mm', '<=', $printer->ribbon_max_width_mm);
                }
            });
        Catalog::whereVisible($query);

        $ribbons = $query->orderBy('products.name')->get()
            ->filter(fn (Product $ribbon): bool => $printer === null || $ribbon->ribbonSpec->fitsPrinter($printer))
            ->sortBy([fn (Product $a, Product $b): int => (float) $a->ribbonSpec->width_mm <=> (float) $b->ribbonSpec->width_mm, fn (Product $a, Product $b): int => strnatcasecmp($a->name, $b->name)])
            ->values();

        [$exact, $near] = $ribbons->partition(fn (Product $ribbon): bool => $width === null
            || abs((float) $ribbon->ribbonSpec->width_mm - $width) <= self::EXACT_TOLERANCE_MM + 0.001);

        return ['exact' => $exact->take(self::LIMIT)->values(), 'near' => $near->take(self::LIMIT)->values()];
    }

    /**
     * Every visible label roll that fits the printer, by name.
     *
     * @return Collection<int, Product>
     */
    public function labelsForPrinter(LabelPrinterSpec $printer): Collection
    {
        return $this->labels(null, null, printer: $printer)['exact']->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    /**
     * Every visible ribbon that fits the printer (none for a direct thermal one), by name.
     *
     * @return Collection<int, Product>
     */
    public function ribbonsForPrinter(LabelPrinterSpec $printer): Collection
    {
        return $this->ribbons(null, printer: $printer)['exact']->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    /**
     * Which model the buyer means: a device we sell whose name normalises to the same key, else a free-text model
     * with that exact key, else the single model the search finds. Several candidates → choices.
     *
     * @return array{model: array{name: string, key: string, product: Product|null}|null, choices: list<array{name: string, key: string, product: Product|null}>}
     */
    public function resolveModel(string $query): array
    {
        $key = ProductCompatibility::modelKey($query);

        if (mb_strlen($key) < 2) {
            return ['model' => null, 'choices' => []];
        }

        $device = $this->search->visibleDevices()
            ->first(fn (Product $product): bool => ProductCompatibility::modelKey($product->name) === $key);

        if ($device !== null) {
            return ['model' => ['name' => $device->name, 'key' => $key, 'product' => $device], 'choices' => []];
        }

        $freeText = DB::table('product_compatibility')
            ->where('model_key', $key)
            ->whereIn('product_id', $this->search->visibleProductIds())
            ->value('model_name');

        if ($freeText !== null) {
            return ['model' => ['name' => (string) $freeText, 'key' => $key, 'product' => null], 'choices' => []];
        }

        $choices = $this->search->models($query, 12);

        if (count($choices) === 1) {
            $choice = $choices[0];
            $choice['product']?->loadMissing('labelPrinterSpec');

            return ['model' => $choice, 'choices' => []];
        }

        return ['model' => null, 'choices' => $choices];
    }

    /**
     * Parts, accessories and consumables listed as fitting the model: rows pointing at the product we sell and rows
     * naming the model as free text (same normalised key).
     *
     * @param  array{name: string, key: string, product: Product|null}  $model
     * @return Collection<int, Product>
     */
    public function suppliesFor(array $model): Collection
    {
        $ids = DB::table('product_compatibility')
            ->where(fn ($row) => $row
                ->where('model_key', $model['key'])
                ->when($model['product'] !== null, fn ($either) => $either->orWhere('compatible_product_id', $model['product']->id)))
            ->select('product_id');

        $query = Product::query()->select('products.*')->whereIn('products.id', $ids);
        Catalog::whereVisible($query);

        return $query->orderBy('products.name')->limit(self::LIMIT)->get();
    }
}
