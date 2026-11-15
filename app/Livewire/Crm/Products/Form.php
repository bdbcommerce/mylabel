<?php

namespace App\Livewire\Crm\Products;

use App\Enums\AttributeType;
use App\Enums\CoreNotch;
use App\Enums\DrawingStatus;
use App\Enums\LabelMaterial;
use App\Enums\LinerColour;
use App\Enums\PaperType;
use App\Enums\PrintMethod;
use App\Enums\ProductBadge;
use App\Enums\ProductKind;
use App\Enums\ProductStatus;
use App\Enums\RibbonColour;
use App\Enums\RibbonType;
use App\Enums\RibbonWinding;
use App\Models\Brand;
use App\Models\Category;
use App\Models\LabelSpec;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductCompatibility;
use App\Services\Pricing\SaasCalculator;
use App\Services\Products\Drawings\DrawingInputs;
use App\Services\Products\Drawings\DrawingSettings;
use App\Services\Products\Drawings\ProductDrawings;
use App\Services\Products\Drawings\RollSize;
use App\Services\Products\ProductEditor;
use App\Services\Search\SearchTerm;
use App\Services\Shop\Catalog;
use App\Services\Shop\ProductSpecs;
use App\Services\Website\RichText;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * A product in the CRM (S7, user 2026-11-04): products.view opens it read-only, products.manage edits it. Only the
 * CRM-owned columns are editable (Product::CRM_OWNED_COLUMNS); the 1C-owned ones are shown read-only "from 1C".
 * Sections: catalog fields; description and SEO per language (uz/ru/en tabs, description in the Tiptap editor;
 * ru/en fall back to uz); advanced SEO (canonical, OG image, robots, schema.org JSON); specs (the category's attribute
 * values plus the typed label printer / label / ribbon specs); compatibility (products we sell through a search
 * combobox, free-text models by normalised key). One Save (Ctrl/⌘+S) writes everything through ProductEditor.
 *
 * S11b: the receipt-roll spec section, the drawing fields (liner / ribbon colour, core notch, ribbon diameter), the
 * "Don't draw images" tick and the "Drawn images" card: status, an unsaved preview drawn by the same server renderer
 * from the current values (nothing written until Save), and Redraw after a failure.
 */
#[Layout('layouts::crm')]
class Form extends Component
{
    /** Robots values offered ('' = the shop default "index, follow"). */
    public const ROBOTS = ['', 'noindex, follow', 'index, nofollow', 'noindex, nofollow'];

    /**
     * Typed spec fields: name => kind (number, integer, cores, windings, or an enum class for a select), required.
     *
     * @var array<string, array<string, array{0: string, 1: bool}>>
     */
    public const TYPED_FIELDS = [
        'printer' => [
            'print_method' => [PrintMethod::class, true],
            'dpi' => ['integer', true],
            'max_print_width_mm' => ['number', true],
            'max_media_width_mm' => ['number', true],
            'accepted_core_mm' => ['cores', true],
            'max_roll_diameter_mm' => ['number', true],
            'ribbon_max_width_mm' => ['number', false],
            'ribbon_max_length_m' => ['number', false],
            'ribbon_core_mm' => ['number', false],
            'ribbon_windings' => ['windings', false],
        ],
        'label' => [
            'roll_width_mm' => ['number', true],
            'columns' => ['integer', true],
            'height_mm' => ['number', true],
            'material' => [LabelMaterial::class, true],
            'core_mm' => ['number', true],
            'labels_per_roll' => ['integer', true],
            'roll_diameter_mm' => ['number', false],
            'liner_colour' => [LinerColour::class, true],
        ],
        'ribbon' => [
            'type' => [RibbonType::class, true],
            'width_mm' => ['number', true],
            'length_m' => ['number', true],
            'core_mm' => ['number', true],
            'winding' => [RibbonWinding::class, true],
            'colour' => [RibbonColour::class, true],
            'core_notch' => [CoreNotch::class, true],
            'roll_diameter_mm' => ['number', false],
        ],
        'receipt' => [
            'paper_width_mm' => ['number', true],
            'core_mm' => ['number', false],
            'length_m' => ['number', false],
            'outer_diameter_mm' => ['number', false],
            'paper_type' => [PaperType::class, true],
        ],
    ];

    /**
     * Typed spec fields filled in when a section is new (S11b drawing fields). They alone never make a section "filled".
     *
     * @var array<string, array<string, string>>
     */
    public const TYPED_DEFAULTS = [
        'label' => ['columns' => '1', 'liner_colour' => 'light_yellow'],
        'ribbon' => ['colour' => 'black', 'core_notch' => 'none'],
        'receipt' => ['paper_type' => 'thermal'],
    ];

    /**
     * Sanity limits of the receipt-roll spec (S11b Q14): field => [min, max].
     *
     * @var array<string, array{0: int, 1: int}>
     */
    public const RECEIPT_LIMITS = [
        'paper_width_mm' => [30, 120],
        'core_mm' => [5, 80],
        'length_m' => [1, 2000],
        'outer_diameter_mm' => [20, 300],
    ];

    #[Locked]
    public int $productId;

    public string $categoryId = '';

    public string $brandId = '';

    public string $kind = '';

    public bool $isSerialized = false;

    public string $warrantyMonths = '';

    public string $minOrderQty = '1';

    public string $packQty = '1';

    public string $countryOfOrigin = '';

    public string $status = 'draft';

    public string $badge = '';

    /**
     * locale => field => value (Product::TRANSLATABLE_TEXTS).
     *
     * @var array<string, array<string, string>>
     */
    public array $texts = [];

    public string $canonicalUrl = '';

    public string $ogImage = '';

    public string $robotsMeta = '';

    public string $structuredData = '';

    /**
     * Category spec values by attribute id: a string (text, number, select; boolean '' / '1' / '0') or a list (multiselect).
     *
     * @var array<int, string|list<string>>
     */
    public array $specs = [];

    /** @var array<string, string|list<string>> */
    public array $printer = [];

    /** @var array<string, string> */
    public array $label = [];

    /** @var array<string, string> */
    public array $ribbon = [];

    /** @var array<string, string> */
    public array $receipt = [];

    /** S11b: "Don't draw images" for this product. */
    public bool $drawImagesOff = false;

    /**
     * The compatibility list: a product we sell (product_id + its name) or a free-text model (model_name).
     *
     * @var list<array{product_id: int|null, model_name: string|null, label: string}>
     */
    public array $compat = [];

    public string $compatSearch = '';

    public string $compatModel = '';

    #[Locked]
    public string $savedHash = '';

    public ?string $saved = null;

    public function mount(Product $product): void
    {
        $this->authorize('products.view');

        $this->productId = $product->id;
        $this->fillFromProduct($product);
    }

    private function fillFromProduct(Product $product): void
    {
        $product->loadMissing(['specValues', 'labelPrinterSpec', 'labelSpec', 'ribbonSpec', 'receiptRollSpec', 'compatibilities.compatibleProduct']);

        $this->categoryId = (string) $product->category_id;
        $this->brandId = (string) $product->brand_id;
        $this->kind = (string) $product->kind?->value;
        $this->isSerialized = (bool) $product->is_serialized;
        $this->warrantyMonths = (string) $product->warranty_months;
        $this->minOrderQty = self::plainNumber($product->min_order_qty);
        $this->packQty = self::plainNumber($product->pack_qty);
        $this->countryOfOrigin = (string) $product->country_of_origin;
        $this->status = $product->status->value;
        $this->badge = (string) $product->badge?->value;
        $this->drawImagesOff = (bool) $product->draw_images_off;

        foreach (config('crm.locales') as $locale) {
            foreach (Product::TRANSLATABLE_TEXTS as $field) {
                $this->texts[$locale][$field] = (string) $product->text($field, $locale, false);
            }
        }

        $this->canonicalUrl = (string) $product->canonical_url;
        $this->ogImage = (string) $product->og_image;
        $this->robotsMeta = (string) $product->robots_meta;
        $this->structuredData = $product->structured_data ? (string) json_encode($product->structured_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';

        $this->specs = [];
        foreach ($product->specValues->groupBy('product_attribute_id') as $attributeId => $values) {
            $attribute = ProductAttribute::find($attributeId);

            $this->specs[(int) $attributeId] = match ($attribute?->type) {
                AttributeType::Multiselect => $values->pluck('value_text')->map(fn ($value): string => (string) $value)->values()->all(),
                AttributeType::Boolean => (string) (int) $values->first()->value_number,
                AttributeType::Number => self::plainNumber($values->first()->value_number),
                default => (string) $values->first()->value_text,
            };
        }

        $this->printer = $this->typedValues('printer', $product->labelPrinterSpec);
        $this->label = $this->typedValues('label', $product->labelSpec);
        $this->ribbon = $this->typedValues('ribbon', $product->ribbonSpec);
        $this->receipt = $this->typedValues('receipt', $product->receiptRollSpec);

        $this->compat = $product->compatibilities->sortBy('id')->map(fn (ProductCompatibility $row): array => [
            'product_id' => $row->compatible_product_id,
            'model_name' => $row->compatible_product_id === null ? $row->model_name : null,
            'label' => $row->modelLabel(),
        ])->values()->all();

        $this->savedHash = $this->stateHash();
    }

    /**
     * @return array<string, string|list<string>>
     */
    private function typedValues(string $type, mixed $spec): array
    {
        $values = [];

        foreach (self::TYPED_FIELDS[$type] as $field => [$kind]) {
            $value = $spec?->{$field};

            $values[$field] = match (true) {
                $kind === 'windings' => array_values((array) ($value ?? [])),
                $kind === 'cores' => implode(', ', array_map(fn ($core): string => self::plainNumber($core), (array) ($value ?? []))),
                $value instanceof \BackedEnum => (string) $value->value,
                in_array($kind, ['number', 'integer'], true) => $value === null ? '' : self::plainNumber($value),
                default => (string) $value,
            };
        }

        foreach (self::TYPED_DEFAULTS[$type] ?? [] as $field => $default) {
            if (($values[$field] ?? '') === '') {
                $values[$field] = $default;
            }
        }

        return $values;
    }

    #[Computed]
    public function product(): Product
    {
        return Product::with(['category.parent', 'brand', 'images'])->findOrFail($this->productId);
    }

    public function canManage(): bool
    {
        return (bool) auth()->user()?->can('products.manage');
    }

    private function stateHash(): string
    {
        return md5(serialize([
            $this->categoryId, $this->brandId, $this->kind, $this->isSerialized, $this->warrantyMonths, $this->minOrderQty, $this->packQty,
            $this->countryOfOrigin, $this->status, $this->badge, $this->texts, $this->canonicalUrl, $this->ogImage, $this->robotsMeta,
            $this->structuredData, $this->specs, $this->printer, $this->label, $this->ribbon, $this->receipt, $this->drawImagesOff,
            array_map(fn (array $row): array => [$row['product_id'], $row['model_name']], $this->compat),
        ]));
    }

    public function isDirty(): bool
    {
        return $this->stateHash() !== $this->savedHash;
    }

    /**
     * The chosen category's spec attributes kept in product_attribute_values (typed ones are edited in their section).
     *
     * @return Collection<int, ProductAttribute>
     */
    #[Computed]
    public function specAttributes(): Collection
    {
        $category = ctype_digit($this->categoryId) ? Category::find((int) $this->categoryId) : null;

        return ($category?->effectiveSpecAttributes() ?? new Collection)->reject->isSpecField()->values();
    }

    /**
     * Typed spec sections shown: the ones the product has, plus the ones its category's attributes point at.
     *
     * @return list<string>
     */
    #[Computed]
    public function typedSections(): array
    {
        $product = $this->product->loadMissing(['labelPrinterSpec', 'labelSpec', 'ribbonSpec', 'receiptRollSpec']);
        $category = ctype_digit($this->categoryId) ? Category::find((int) $this->categoryId) : null;
        $prefixes = ($category?->effectiveSpecAttributes() ?? new Collection)
            ->filter->isSpecField()->map(fn (ProductAttribute $attribute): string => strtok((string) $attribute->spec_field, '.'))->unique()->all();

        return array_values(array_filter(['printer', 'label', 'ribbon', 'receipt'], fn (string $type): bool => in_array($type, $prefixes, true) || match ($type) {
            'printer' => $product->labelPrinterSpec !== null,
            'label' => $product->labelSpec !== null,
            'ribbon' => $product->ribbonSpec !== null,
            'receipt' => $product->receiptRollSpec !== null,
        }));
    }

    public function updatedCategoryId(): void
    {
        unset($this->specAttributes, $this->typedSections, $this->drawing);
    }

    /**
     * The label width the roll gives with the current roll width and columns (null while they don't make sense).
     */
    public function labelWidth(): ?float
    {
        $roll = $this->decimal($this->label['roll_width_mm'] ?? '');
        $columns = (int) ($this->label['columns'] ?? 1);
        $geometry = config('shop.label_geometry');

        if ($roll === null || $columns < $geometry['min_columns'] || $columns > $geometry['max_columns']) {
            return null;
        }

        return LabelSpec::labelWidthFor($roll, $columns);
    }

    /**
     * Products for the compatibility combobox: from 3 characters, at most 20, by name or SKU (SearchTerm rules),
     * not deleted, not this product and not already listed.
     *
     * @return Collection<int, Product>
     */
    #[Computed]
    public function compatResults(): Collection
    {
        if (! SearchTerm::isLongEnough($this->compatSearch)) {
            return new Collection;
        }

        $listed = array_filter(array_column($this->compat, 'product_id'));

        $query = Product::query()->with('brand:id,name')->whereKeyNot($this->productId)->whereKeyNot($listed);
        SearchTerm::apply($query, $this->compatSearch, function (Builder $query, string $term): void {
            SearchTerm::like($query, 'sku', $term);
            SearchTerm::like($query, 'name', $term, or: true);
        });

        return $query->orderBy('name')->limit(SearchTerm::LIMIT)->get(['id', 'sku', 'name', 'brand_id', 'status']);
    }

    public function addCompatProduct(int $productId): void
    {
        $this->authorize('products.manage');

        $product = Product::query()->whereKey($productId)->first(['id', 'name']);

        if ($product === null || $product->id === $this->productId || in_array($product->id, array_column($this->compat, 'product_id'), true)) {
            return;
        }

        $this->compat[] = ['product_id' => $product->id, 'model_name' => null, 'label' => $product->name];
        $this->compatSearch = '';
        unset($this->compatResults);
    }

    public function addCompatModel(): void
    {
        $this->authorize('products.manage');
        $this->resetErrorBag('compatModel');

        $name = trim(preg_replace('/\s+/u', ' ', $this->compatModel) ?? '');
        $key = ProductCompatibility::modelKey($name);

        if ($key === '' || mb_strlen($name) > 128) {
            $this->addError('compatModel', __('products.compat.model_invalid'));

            return;
        }

        foreach ($this->compat as $row) {
            if ($row['model_name'] !== null && ProductCompatibility::modelKey($row['model_name']) === $key) {
                $this->addError('compatModel', __('products.compat.model_duplicate', ['name' => $row['model_name']]));

                return;
            }
        }

        $this->compat[] = ['product_id' => null, 'model_name' => $name, 'label' => $name];
        $this->compatModel = '';
    }

    public function removeCompat(int $index): void
    {
        $this->authorize('products.manage');

        unset($this->compat[$index]);
        $this->compat = array_values($this->compat);
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $rules = [
            'categoryId' => ['nullable', 'integer', Rule::exists('categories', 'id')],
            'brandId' => ['nullable', 'integer', Rule::exists('brands', 'id')],
            'kind' => ['required', Rule::enum(ProductKind::class)],
            'isSerialized' => ['boolean'],
            'warrantyMonths' => ['nullable', 'integer', 'min:0', 'max:240'],
            'minOrderQty' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'packQty' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'countryOfOrigin' => ['nullable', 'string', 'size:2', 'regex:/^[A-Z]{2}$/', function (string $attribute, mixed $value, Closure $fail): void {
                if (ProductSpecs::countryName((string) $value) === strtoupper((string) $value)) {
                    $fail(__('products.errors.country'));
                }
            }],
            'status' => ['required', Rule::enum(ProductStatus::class)],
            'badge' => ['nullable', Rule::enum(ProductBadge::class)],
            'canonicalUrl' => ['nullable', 'string', 'max:255', 'url:http,https'],
            'ogImage' => ['nullable', 'string', 'max:255', function (string $attribute, mixed $value, Closure $fail): void {
                $value = (string) $value;
                $isPath = preg_match('~^/[^/\s]~', $value) === 1;
                $isUrl = preg_match('~^https?://~i', $value) === 1 && filter_var($value, FILTER_VALIDATE_URL) !== false;

                if (! $isPath && ! $isUrl) {
                    $fail(__('products.errors.og_image'));
                }
            }],
            'robotsMeta' => ['nullable', Rule::in(self::ROBOTS)],
            'structuredData' => ['nullable', 'string', 'max:20000', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_array(json_decode((string) $value, true))) {
                    $fail(__('products.errors.structured_data'));
                }
            }],
        ];

        foreach (config('crm.locales') as $locale) {
            $rules["texts.{$locale}.description"] = ['nullable', 'string', 'max:'.RichText::MAX_INPUT_LENGTH];
            $rules["texts.{$locale}.seo_title"] = ['nullable', 'string', 'max:255'];
            $rules["texts.{$locale}.seo_description"] = ['nullable', 'string', 'max:500'];
            $rules["texts.{$locale}.seo_keywords"] = ['nullable', 'string', 'max:500'];
        }

        foreach (Product::PUBLISH_REQUIRED_TEXTS as $field) {
            $rules['texts.'.config('crm.default_locale').".{$field}"][] = Rule::requiredIf($this->status === ProductStatus::Active->value);
        }

        foreach ($this->specAttributes as $attribute) {
            $rules["specs.{$attribute->id}"] = match ($attribute->type) {
                AttributeType::Text => ['nullable', 'string', 'max:255'],
                AttributeType::Number => ['nullable', 'numeric', 'min:-1000000', 'max:1000000'],
                AttributeType::Boolean => ['nullable', Rule::in(['', '0', '1'])],
                AttributeType::Select => ['nullable', Rule::in($attribute->optionValues())],
                AttributeType::Multiselect => ['nullable', 'array'],
            };

            if ($attribute->type === AttributeType::Multiselect) {
                $rules["specs.{$attribute->id}.*"] = [Rule::in($attribute->optionValues())];
            }
        }

        foreach ($this->typedSections as $type) {
            if ($this->typedBlank($type)) {
                continue;
            }

            foreach (self::TYPED_FIELDS[$type] as $field => [$kind, $required]) {
                $required = $required || ($type === 'printer' && str_starts_with($field, 'ribbon_') && ($this->printer['print_method'] ?? '') === PrintMethod::ThermalTransfer->value);
                $base = [$required ? 'required' : 'nullable'];

                $rules["{$type}.{$field}"] = match ($kind) {
                    'number' => [...$base, 'numeric', 'gt:0', 'max:99999'],
                    'integer' => [...$base, 'integer', 'min:1', 'max:'.($field === 'columns' ? config('shop.label_geometry.max_columns') : 10000000)],
                    'cores' => [...$base, 'string', 'max:100', 'regex:/^\s*\d+(\.\d+)?(\s*,\s*\d+(\.\d+)?)*\s*$/'],
                    'windings' => [...$base, 'array'],
                    default => [...$base, Rule::enum($kind)],
                };

                if ($kind === 'windings') {
                    $rules["{$type}.{$field}.*"] = [Rule::enum(RibbonWinding::class)];
                }
            }

            if ($type === 'label') {
                $rules['label.columns'][] = 'min:'.config('shop.label_geometry.min_columns');
                $rules['label.roll_width_mm'][] = function (string $attribute, mixed $value, Closure $fail): void {
                    $columns = (int) ($this->label['columns'] ?? 1);

                    if (is_numeric($value) && ! LabelSpec::isValidSplit((float) $value, $columns)) {
                        $fail(__('products.typed.errors.split', ['min' => config('shop.label_geometry.min_label_width_mm')]));
                    }
                };
            }

            if ($type === 'receipt') {
                foreach (self::RECEIPT_LIMITS as $field => [$min, $max]) {
                    $rules["receipt.{$field}"][] = 'min:'.$min;
                    $rules["receipt.{$field}"][] = 'max:'.$max;
                }

                // At least one of length / outer diameter; the diameter must be larger than the core + 2 walls.
                $rules['receipt.length_m'][] = Rule::requiredIf(fn (): bool => trim((string) ($this->receipt['outer_diameter_mm'] ?? '')) === '');
                $rules['receipt.outer_diameter_mm'][] = function (string $attribute, mixed $value, Closure $fail): void {
                    $minimum = $this->receiptMinimumDiameter();

                    if (is_numeric($value) && $minimum !== null && (float) $value <= $minimum) {
                        $fail(__('products.typed.errors.receipt_diameter', ['min' => rtrim(rtrim(number_format($minimum, 1, ',', ''), '0'), ',')]));
                    }
                };
            }
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'receipt.length_m.required' => __('products.typed.errors.receipt_size'),
        ];
    }

    /**
     * The outer diameter a receipt roll must exceed: core + 2 walls (core alone while the wall isn't set), null coreless.
     */
    private function receiptMinimumDiameter(): ?float
    {
        $core = $this->decimal((string) ($this->receipt['core_mm'] ?? ''));

        if ($core === null) {
            return null;
        }

        return RollSize::coreOuter($core, app(DrawingSettings::class)->coreWallMm('receipt')) ?? $core;
    }

    /**
     * Drawing state for the "Drawn images" card (S11b): the saved status, the effective category setting and why
     * nothing is drawn, plus the unsaved preview drawn from the form's current values (same server renderer).
     *
     * @return array{type: ?string, off: ?string, inputs: ?DrawingInputs, previews: array<string, string>, unsaved: bool, categoryDraws: bool, categorySource: string, category: ?Category}
     */
    #[Computed]
    public function drawing(): array
    {
        $drawings = app(ProductDrawings::class);
        $category = ctype_digit($this->categoryId) ? Category::with('parent')->find((int) $this->categoryId) : null;
        $type = collect([DrawingInputs::LABEL, DrawingInputs::RIBBON, DrawingInputs::RECEIPT])
            ->first(fn (string $type): bool => in_array($type, $this->typedSections, true) && ! $this->typedBlank($type));
        $inputs = $type !== null ? $drawings->inputsFromForm($type, $this->drawingValues($type)) : null;

        $off = match (true) {
            $category === null || ! $category->drawsImages() => ProductDrawings::OFF_CATEGORY,
            $this->drawImagesOff => ProductDrawings::OFF_PRODUCT,
            $inputs === null => ProductDrawings::OFF_NO_SPEC,
            default => null,
        };

        return [
            'type' => $type,
            'off' => $off,
            'inputs' => $inputs,
            'previews' => $off === null && $inputs?->canDrawFront() ? $drawings->preview($inputs) : [],
            // The form's drawing differs from the saved spec / category / tick (not "not drawn yet").
            'unsaved' => $off === null && $inputs !== null && (
                $inputs->hash() !== $drawings->inputsFor($this->product)?->hash()
                || $drawings->offReason($this->product) !== null
            ),
            'categoryDraws' => (bool) $category?->drawsImages(),
            'categorySource' => $category?->drawImagesSource() ?? 'default',
            'category' => $category,
        ];
    }

    /**
     * The form's current values of a typed section as the drawing inputs read them (decimal commas accepted).
     *
     * @return array<string, mixed>
     */
    private function drawingValues(string $type): array
    {
        $values = [];

        foreach ($this->{$type} as $field => $value) {
            $values[$field] = is_string($value) ? str_replace([',', ' '], ['.', ''], trim($value)) : $value;
        }

        return $values;
    }

    /**
     * The hint under an empty roll diameter (label, ribbon, receipt): the calculated "≈ N mm", or why it can't be.
     * Null while a diameter is entered.
     */
    public function diameterHint(string $type): ?string
    {
        $field = $type === DrawingInputs::RECEIPT ? 'outer_diameter_mm' : 'roll_diameter_mm';

        if (trim((string) ($this->{$type}[$field] ?? '')) !== '' || $this->typedBlank($type)) {
            return null;
        }

        $inputs = app(ProductDrawings::class)->inputsFromForm($type, $this->drawingValues($type));

        if ($inputs->diameter() !== null) {
            return __('products.drawings.diameter_hint', ['value' => (int) $inputs->diameter()]);
        }

        return __('products.drawings.diameter_cannot', ['reasons' => $this->missingReasons($inputs)]);
    }

    /**
     * The hint under an empty receipt length when the diameter is entered: the calculated "≈ N m".
     */
    public function receiptLengthHint(): ?string
    {
        if (trim((string) ($this->receipt['length_m'] ?? '')) !== '' || $this->typedBlank('receipt')) {
            return null;
        }

        $length = app(ProductDrawings::class)->inputsFromForm(DrawingInputs::RECEIPT, $this->drawingValues('receipt'))->extra['calculated_length_m'] ?? null;

        return $length !== null ? __('products.drawings.length_hint', ['value' => $length]) : null;
    }

    /**
     * What blocks the drawing or the diameter, in words: empty spec fields first, then the diameter inputs.
     */
    public function missingReasons(DrawingInputs $inputs): string
    {
        if ($inputs->missing !== []) {
            return __('products.drawings.missing.fields', ['fields' => collect($inputs->missing)->map(fn (string $field): string => mb_strtolower(__("products.typed.{$inputs->type}.{$field}")))->implode(', ')]);
        }

        $material = match ($inputs->type) {
            DrawingInputs::LABEL => LabelMaterial::tryFrom((string) ($inputs->extra['material'] ?? ''))?->label(),
            DrawingInputs::RIBBON => RibbonType::tryFrom((string) ($inputs->extra['ribbon_type'] ?? ''))?->label(),
            default => PaperType::tryFrom((string) $inputs->params['paper_type'])?->label(),
        };

        return collect($inputs->missingForDiameter)
            ->map(fn (string $code): string => __("products.drawings.missing.{$code}", ['material' => $material ?? '—']))
            ->implode('; ');
    }

    /**
     * Retry a failed drawing (S11b Q6): products.manage, only in the failed state.
     */
    public function redraw(ProductDrawings $drawings): void
    {
        $this->authorize('products.manage');

        $product = Product::query()->findOrFail($this->productId);

        if ($product->drawing_status !== DrawingStatus::Failed) {
            return;
        }

        $drawings->queue($product, force: true);
        unset($this->product, $this->drawing);
        $this->saved = __('products.drawings.regenerate_queued');
    }

    /**
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        $attributes = [
            'categoryId' => __('products.fields.category'),
            'brandId' => __('products.fields.brand'),
            'kind' => __('products.fields.kind'),
            'warrantyMonths' => __('products.fields.warranty_months'),
            'minOrderQty' => __('products.fields.min_order_qty'),
            'packQty' => __('products.fields.pack_qty'),
            'countryOfOrigin' => __('products.fields.country_of_origin'),
            'status' => __('products.fields.status'),
            'badge' => __('products.fields.badge'),
            'canonicalUrl' => __('products.fields.canonical_url'),
            'ogImage' => __('products.fields.og_image'),
            'robotsMeta' => __('products.fields.robots_meta'),
            'structuredData' => __('products.fields.structured_data'),
        ];

        foreach (config('crm.locale_names') as $locale => $name) {
            foreach (Product::TRANSLATABLE_TEXTS as $field) {
                $attributes["texts.{$locale}.{$field}"] = __("products.fields.{$field}").' ('.$name.')';
            }
        }

        foreach ($this->specAttributes as $attribute) {
            $attributes["specs.{$attribute->id}"] = $attribute->label();
            $attributes["specs.{$attribute->id}.*"] = $attribute->label();
        }

        foreach (self::TYPED_FIELDS as $type => $fields) {
            foreach (array_keys($fields) as $field) {
                $attributes["{$type}.{$field}"] = __("products.typed.{$type}.{$field}");
            }
        }

        return $attributes;
    }

    public function save(ProductEditor $editor): void
    {
        $this->authorize('products.manage');
        $this->saved = null;

        $this->normaliseInput();

        try {
            $this->validate();
        } catch (ValidationException $exception) {
            // The view moves focus to the error summary.
            $this->dispatch('product-save-failed');

            throw $exception;
        }

        $product = $this->product;
        $editor->save(
            $product,
            [
                'category_id' => $this->categoryId !== '' ? (int) $this->categoryId : null,
                'brand_id' => $this->brandId !== '' ? (int) $this->brandId : null,
                'kind' => $this->kind,
                'is_serialized' => $this->isSerialized,
                'warranty_months' => $this->warrantyMonths !== '' ? (int) $this->warrantyMonths : null,
                'min_order_qty' => $this->minOrderQty,
                'pack_qty' => $this->packQty,
                'country_of_origin' => $this->countryOfOrigin !== '' ? $this->countryOfOrigin : null,
                'status' => $this->status,
                'badge' => $this->badge !== '' ? $this->badge : null,
                'draw_images_off' => $this->drawImagesOff,
                'canonical_url' => $this->canonicalUrl !== '' ? $this->canonicalUrl : null,
                'og_image' => $this->ogImage !== '' ? $this->ogImage : null,
                'robots_meta' => $this->robotsMeta !== '' ? $this->robotsMeta : null,
                'structured_data' => $this->structuredData !== '' ? json_decode($this->structuredData, true) : null,
            ],
            $this->texts,
            $this->specValuesToSave(),
            $this->typedSpecsToSave(),
            array_map(fn (array $row): array => $row['product_id'] !== null ? ['product_id' => (int) $row['product_id']] : ['model_name' => (string) $row['model_name']], $this->compat),
        );

        unset($this->product, $this->typedSections, $this->drawing);
        $this->fillFromProduct($this->product);

        // The editors show the sanitized text as saved, so the form isn't dirty again on their next update.
        foreach (config('crm.locales') as $locale) {
            $this->dispatch('crm-rich-text-replace', model: "texts.{$locale}.description", html: $this->texts[$locale]['description']);
        }

        $this->dispatch('crm-guard-clean');
        $this->saved = __('products.form.saved');
    }

    /**
     * Trim the inputs and accept decimal commas ("1,5" → "1.5") and a lower-case country code.
     */
    private function normaliseInput(): void
    {
        $decimal = fn (string $value): string => str_replace([',', ' ', "\u{00A0}"], ['.', '', ''], trim($value));

        $this->warrantyMonths = trim($this->warrantyMonths);
        $this->minOrderQty = $decimal($this->minOrderQty);
        $this->packQty = $decimal($this->packQty);
        $this->countryOfOrigin = strtoupper(trim($this->countryOfOrigin));
        $this->canonicalUrl = trim($this->canonicalUrl);
        $this->ogImage = trim($this->ogImage);
        $this->structuredData = trim($this->structuredData);

        foreach ($this->specAttributes as $attribute) {
            if ($attribute->type === AttributeType::Number && is_string($this->specs[$attribute->id] ?? null)) {
                $this->specs[$attribute->id] = $decimal($this->specs[$attribute->id]);
            }
        }

        foreach (self::TYPED_FIELDS as $type => $fields) {
            foreach ($fields as $field => [$kind]) {
                if (in_array($kind, ['number', 'integer'], true) && is_string($this->{$type}[$field] ?? null)) {
                    $this->{$type}[$field] = $decimal($this->{$type}[$field]);
                } elseif ($kind === 'cores' && is_string($this->{$type}[$field] ?? null)) {
                    $this->{$type}[$field] = (string) preg_replace('/(\d),(\d)/', '$1.$2', trim($this->{$type}[$field]));
                }
            }
        }
    }

    /**
     * Whether staff left every field of a typed section empty (= the product has no such spec).
     */
    private function typedBlank(string $type): bool
    {
        foreach ($this->{$type} as $field => $value) {
            if (isset(self::TYPED_DEFAULTS[$type][$field])) {
                continue;
            }

            if (is_array($value) ? $value !== [] : trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, string|float|bool|list<string>|null>
     */
    private function specValuesToSave(): array
    {
        $values = [];

        foreach ($this->specAttributes as $attribute) {
            $value = $this->specs[$attribute->id] ?? null;

            $values[$attribute->key] = match ($attribute->type) {
                AttributeType::Multiselect => is_array($value) && $value !== [] ? array_values($value) : null,
                AttributeType::Boolean => $value === '1' ? true : ($value === '0' ? false : null),
                AttributeType::Number => is_string($value) && $value !== '' ? (float) $value : null,
                default => is_string($value) && trim($value) !== '' ? trim($value) : null,
            };
        }

        return $values;
    }

    /**
     * @return array<string, array<string, mixed>|null>
     */
    private function typedSpecsToSave(): array
    {
        $specs = [];

        foreach ($this->typedSections as $type) {
            if ($this->typedBlank($type)) {
                $specs[$type] = null;

                continue;
            }

            $values = [];
            foreach (self::TYPED_FIELDS[$type] as $field => [$kind]) {
                $value = $this->{$type}[$field] ?? null;

                $values[$field] = match ($kind) {
                    'number' => $value === '' || $value === null ? null : (float) $value,
                    'integer' => $value === '' || $value === null ? null : (int) $value,
                    'cores' => array_map('floatval', array_map('trim', explode(',', (string) $value))),
                    'windings' => is_array($value) && $value !== [] ? array_values($value) : null,
                    default => $value === '' ? null : $value,
                };
            }

            // label: width_mm is never sent; LabelSpec recomputes it from the roll width and columns when they change.

            $specs[$type] = $values;
        }

        return $specs;
    }

    /**
     * A stored number as typed: "1.000" → "1", "40.50" → "40.5".
     */
    private static function plainNumber(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $text = (string) $value;

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    private function decimal(string $value): ?float
    {
        $value = str_replace(',', '.', trim($value));

        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * The tab holding each error, so the summary link can switch to it.
     *
     * @return array<string, string> error key => locale
     */
    public function errorTabs(): array
    {
        $tabs = [];

        foreach ($this->getErrorBag()->keys() as $key) {
            if (preg_match('/^texts\.(\w+)\./', $key, $match) === 1) {
                $tabs[$key] = $match[1];
            }
        }

        return $tabs;
    }

    /**
     * complete / partial / empty for the language tabs, from the form's current values (uz: every text; ru/en: a
     * version of every text the uz side has).
     */
    public function languageState(string $locale): string
    {
        $default = config('crm.default_locale');
        $filled = fn (string $loc, string $field): bool => $field === 'description'
            ? RichText::hasContent($this->texts[$loc][$field] ?? '')
            : trim($this->texts[$loc][$field] ?? '') !== '';
        $expected = $locale === $default
            ? Product::TRANSLATABLE_TEXTS
            : array_values(array_filter(Product::TRANSLATABLE_TEXTS, fn (string $field): bool => $filled($default, $field)));
        $own = array_filter($expected, fn (string $field): bool => $filled($locale, $field));

        return match (true) {
            $expected === [] && $locale !== $default => 'complete',
            $own === [] => 'empty',
            count($own) === count($expected) => 'complete',
            default => 'partial',
        };
    }

    public function render(): View
    {
        $product = $this->product;

        return view('livewire.crm.products.form', [
            'product' => $product,
            'canManage' => $this->canManage(),
            'dirty' => $this->isDirty(),
            'categories' => Category::query()->with('parent')->orderBy('sort')->orderBy('name')->get()
                ->sortBy(fn (Category $category): string => ($category->parent?->displayName() ?? $category->displayName()).' '.($category->parent_id === null ? '' : $category->displayName()))
                ->values(),
            'brands' => Brand::query()->orderBy('name')->get(['id', 'name']),
            'isSaas' => SaasCalculator::isSaasCategory($product->category),
            'inShop' => Catalog::isVisible($product),
            'labelWidth' => $this->labelWidth(),
        ])->title($product->name);
    }
}
