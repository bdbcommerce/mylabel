<?php

namespace App\Livewire\Shop;

use App\Enums\LabelMaterial;
use App\Enums\RibbonType;
use App\Enums\RibbonWinding;
use App\Models\LabelSpec;
use App\Models\Product;
use App\Services\Shop\ConsumablesFinder;
use App\Services\Shop\ProductCards;
use App\Services\Shop\ProductSpecs;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Consumables finder (mockup screens 5a, 5b), three routes, one component:
 * - shop.find (/find?model=Zebra+ZD421t): what fits a printer model: label rolls and ribbons that fit a label printer
 *   we sell, plus parts and accessories listed for the model;
 * - shop.find.labels (/find/labels?w=58&h=40&core=40&mat=thermal&printer=slug): label rolls by ONE label's size;
 * - shop.find.ribbons (/find/ribbons?w=110&type=wax&wind=out&printer=slug): ribbons by width.
 * The forms are plain GET forms, so every result is a shareable URL. Rules and tolerances: ConsumablesFinder.
 * Result pages are not indexed (only the empty finder pages are).
 */
#[Layout('layouts::shop')]
class Finder extends Component
{
    public const MODE_MODEL = 'model';

    public const MODE_LABELS = 'labels';

    public const MODE_RIBBONS = 'ribbons';

    public string $mode = self::MODE_MODEL;

    #[Url(except: '')]
    public string $model = '';

    /** Label width (labels) or ribbon width (ribbons), mm. */
    #[Url(except: '')]
    public string $w = '';

    /** Label height, mm. */
    #[Url(except: '')]
    public string $h = '';

    #[Url(except: '')]
    public string $core = '';

    #[Url(except: '')]
    public string $mat = '';

    #[Url(except: '')]
    public string $type = '';

    #[Url(except: '')]
    public string $wind = '';

    /** Printer product slug. */
    #[Url(except: '')]
    public string $printer = '';

    public function mount(string $mode = self::MODE_MODEL): void
    {
        $this->mode = in_array($mode, [self::MODE_MODEL, self::MODE_LABELS, self::MODE_RIBBONS], true) ? $mode : self::MODE_MODEL;

        foreach (['model', 'w', 'h', 'core', 'mat', 'type', 'wind', 'printer'] as $field) {
            $this->{$field} = mb_substr(trim($this->{$field}), 0, 100);
        }
    }

    public function render(ConsumablesFinder $finder, ProductCards $cards): View
    {
        $data = match ($this->mode) {
            self::MODE_LABELS => $this->labels($finder),
            self::MODE_RIBBONS => $this->ribbons($finder),
            default => $this->modelResults($finder),
        };

        /** @var Collection<int, Product> $listed */
        $listed = new Collection;
        foreach ($data['groups'] as $group) {
            $listed = $listed->merge($group['products']);
        }

        $hasQuery = collect(['model', 'w', 'h', 'core', 'mat', 'type', 'wind', 'printer'])->contains(fn (string $field): bool => $this->{$field} !== '');

        return view('livewire.shop.finder', [
            ...$data,
            'cards' => $cards->present($listed),
            'hasQuery' => $hasQuery,
        ])->title($data['title'])
            ->layoutData(['seo' => [
                'description' => __('shop.finder.meta_description'),
                'canonical' => route(match ($this->mode) {
                    self::MODE_LABELS => 'shop.find.labels',
                    self::MODE_RIBBONS => 'shop.find.ribbons',
                    default => 'shop.find',
                }),
                'robots' => $hasQuery ? 'noindex, follow' : 'index, follow',
            ]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function modelResults(ConsumablesFinder $finder): array
    {
        $resolved = $this->model === '' ? ['model' => null, 'choices' => []] : $finder->resolveModel($this->model);
        $model = $resolved['model'];
        $groups = [];
        $printerSpec = $model === null ? null : $model['product']?->labelPrinterSpec;

        if ($model !== null) {
            $shown = [];

            if ($printerSpec !== null) {
                $labels = $finder->labelsForPrinter($printerSpec);
                $groups[] = ['key' => 'labels', 'title' => __('shop.finder.group_labels'), 'products' => $labels, 'notes' => $this->labelNotes($labels)];
                $shown = $labels->modelKeys();

                if ($printerSpec->takesRibbon()) {
                    $ribbons = $finder->ribbonsForPrinter($printerSpec);
                    $groups[] = ['key' => 'ribbons', 'title' => __('shop.finder.group_ribbons'), 'products' => $ribbons, 'notes' => $this->ribbonNotes($ribbons)];
                    $shown = [...$shown, ...$ribbons->modelKeys()];
                }
            }

            $supplies = $finder->suppliesFor($model)->reject(fn (Product $product): bool => in_array($product->id, $shown, true))->values();
            $groups[] = ['key' => 'parts', 'title' => __('shop.finder.group_parts'), 'products' => $supplies, 'notes' => []];
        }

        return [
            'title' => $model !== null ? __('shop.finder.model_title', ['model' => $model['name']]) : __('shop.finder.model_heading'),
            'resolved' => $model,
            'choices' => $resolved['choices'],
            'printerSpec' => $printerSpec,
            'groups' => $groups,
            'problems' => [],
            'popular' => $finder->printers()->take(6),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function labels(ConsumablesFinder $finder): array
    {
        $errors = [];
        $geometry = config('shop.label_geometry');
        $width = $this->number('w', (float) $geometry['min_label_width_mm'], ConsumablesFinder::LABEL_WIDTH_MAX, $errors, 'width');
        $height = $this->number('h', ConsumablesFinder::LABEL_HEIGHT_MIN, ConsumablesFinder::LABEL_HEIGHT_MAX, $errors, 'height');
        $core = $this->number('core', ConsumablesFinder::CORE_MIN, ConsumablesFinder::CORE_MAX, $errors, 'core');
        $material = $this->mat === '' ? null : LabelMaterial::tryFrom($this->mat);
        $printers = $finder->printers();
        $printer = $this->printer === '' ? null : $printers->firstWhere('slug', $this->printer);

        if ($this->mat !== '' && $material === null) {
            $this->mat = '';
        }

        if ($this->printer !== '' && $printer === null) {
            $this->printer = '';
        }

        $printerSpec = $printer?->labelPrinterSpec;

        // A single label already wider than the printer's widest roll can't fit, whatever the columns.
        if ($width !== null && $printerSpec !== null && LabelSpec::rollWidthFor($width) > (float) $printerSpec->max_media_width_mm) {
            $errors['w'] = __('shop.finder.errors.too_wide_for_printer', [
                'width' => ProductSpecs::formatNumber($width),
                'printer' => $printer->name,
                'max' => ProductSpecs::formatNumber((float) $printerSpec->max_media_width_mm),
            ]);
        }

        $groups = [];
        $searched = ($width !== null || $height !== null || $core !== null || $material !== null || $printer !== null) && $errors === [];

        if ($searched) {
            $results = $finder->labels($width, $height, $core, $material, $printerSpec);
            $isSized = $width !== null || $height !== null;
            $groups[] = ['key' => 'exact', 'title' => $isSized ? __('shop.finder.group_exact') : __('shop.finder.group_labels'), 'products' => $results['exact'], 'notes' => $this->labelNotes($results['exact'])];

            if ($isSized) {
                $groups[] = ['key' => 'near', 'title' => __('shop.finder.group_near'), 'products' => $results['near'], 'notes' => $this->labelNotes($results['near'])];
            }
        }

        return [
            'title' => __('shop.finder.labels_title'),
            'groups' => $groups,
            'problems' => $errors,
            'searched' => $searched,
            'printers' => $printers,
            'printerProduct' => $printer,
            'printerSpec' => $printerSpec,
            'cores' => $finder->coreOptions(),
            'materials' => LabelMaterial::cases(),
            'chips' => $this->labelChips($width, $height, $core, $material, $printer),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function ribbons(ConsumablesFinder $finder): array
    {
        $errors = [];
        $width = $this->number('w', ConsumablesFinder::RIBBON_WIDTH_MIN, ConsumablesFinder::RIBBON_WIDTH_MAX, $errors, 'ribbon_width');
        $type = $this->type === '' ? null : RibbonType::tryFrom($this->type);
        $winding = $this->wind === '' ? null : RibbonWinding::tryFrom($this->wind);
        $printers = $finder->printers();
        $printer = $this->printer === '' ? null : $printers->firstWhere('slug', $this->printer);

        foreach (['type' => $type, 'wind' => $winding, 'printer' => $printer] as $field => $value) {
            if ($this->{$field} !== '' && $value === null) {
                $this->{$field} = '';
            }
        }

        $printerSpec = $printer?->labelPrinterSpec;
        $groups = [];
        $searched = ($width !== null || $type !== null || $winding !== null || $printer !== null) && $errors === [];

        if ($searched) {
            $results = $finder->ribbons($width, $type, $winding, $printerSpec);
            $groups[] = ['key' => 'exact', 'title' => $width !== null ? __('shop.finder.group_exact') : __('shop.finder.group_ribbons'), 'products' => $results['exact'], 'notes' => $this->ribbonNotes($results['exact'])];

            if ($width !== null) {
                $groups[] = ['key' => 'near', 'title' => __('shop.finder.group_wider'), 'products' => $results['near'], 'notes' => $this->ribbonNotes($results['near'])];
            }
        }

        return [
            'title' => __('shop.finder.ribbons_title'),
            'groups' => $groups,
            'problems' => $errors,
            'searched' => $searched,
            'printers' => $printers,
            'printerProduct' => $printer,
            'printerSpec' => $printerSpec,
            'types' => RibbonType::cases(),
            'windings' => RibbonWinding::cases(),
            'chips' => array_values(array_filter([
                $width !== null ? __('shop.finder.chip_ribbon_width', ['width' => ProductSpecs::formatNumber($width)]) : null,
                $type?->label(),
                $winding !== null ? __('shop.finder.chip_winding', ['winding' => $winding->label()]) : null,
                $printer !== null ? __('shop.finder.chip_printer', ['printer' => $printer->name]) : null,
            ])),
        ];
    }

    /**
     * A size field as a number within [$min, $max] (comma or dot decimals), null when empty; an error (keyed by the
     * field, so the page can link it to its input) otherwise.
     *
     * @param  array<string, string>  $errors
     */
    private function number(string $field, float $min, float $max, array &$errors, string $label): ?float
    {
        $raw = str_replace(',', '.', $this->{$field});

        if ($raw === '') {
            return null;
        }

        if (! is_numeric($raw) || (float) $raw < $min || (float) $raw > $max) {
            $errors[$field] = __("shop.finder.errors.{$label}", ['min' => ProductSpecs::formatNumber($min), 'max' => ProductSpecs::formatNumber($max)]);

            return null;
        }

        return round((float) $raw, 1);
    }

    /**
     * "2 across · roll 120 mm · core 40 mm" per label roll (columns and the total roll width, user 2026-10-30).
     *
     * @param  Collection<int, Product>  $labels
     * @return array<int, string>
     */
    private function labelNotes(Collection $labels): array
    {
        $labels->loadMissing('labelSpec');

        return $labels->mapWithKeys(fn (Product $label): array => [$label->id => __('shop.finder.roll_note', [
            'width' => ProductSpecs::formatNumber((float) $label->labelSpec->width_mm),
            'height' => ProductSpecs::formatNumber((float) $label->labelSpec->height_mm),
            'columns' => $label->labelSpec->columns,
            'roll' => ProductSpecs::formatNumber((float) $label->labelSpec->roll_width_mm),
            'core' => ProductSpecs::formatNumber((float) $label->labelSpec->core_mm),
        ])])->all();
    }

    /**
     * @param  Collection<int, Product>  $ribbons
     * @return array<int, string>
     */
    private function ribbonNotes(Collection $ribbons): array
    {
        $ribbons->loadMissing('ribbonSpec');

        return $ribbons->mapWithKeys(fn (Product $ribbon): array => [$ribbon->id => __('shop.finder.ribbon_note', [
            'width' => ProductSpecs::formatNumber((float) $ribbon->ribbonSpec->width_mm),
            'length' => ProductSpecs::formatNumber((float) $ribbon->ribbonSpec->length_m),
            'type' => $ribbon->ribbonSpec->type->label(),
            'winding' => $ribbon->ribbonSpec->winding->label(),
        ])])->all();
    }

    /**
     * @return list<string>
     */
    private function labelChips(?float $width, ?float $height, ?float $core, ?LabelMaterial $material, ?Product $printer): array
    {
        return array_values(array_filter([
            $width !== null || $height !== null ? __('shop.finder.chip_size', [
                'width' => $width === null ? '…' : ProductSpecs::formatNumber($width),
                'height' => $height === null ? '…' : ProductSpecs::formatNumber($height),
            ]) : null,
            $core !== null ? __('shop.finder.chip_core', ['core' => ProductSpecs::formatNumber($core)]) : null,
            $material?->label(),
            $printer !== null ? __('shop.finder.chip_printer', ['printer' => $printer->name]) : null,
        ]));
    }
}
