<?php

namespace App\Livewire\Crm\Products;

use App\Models\Product;
use App\Services\Pricing\SaasCalculator;
use App\Services\Pricing\SaasPricing as Rates;
use App\Services\Pricing\SaasPricingValidator;
use App\Services\Pricing\SaasQuote;
use App\Services\Shop\Storefront;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * SaaS calculator rates of one product (S3, user 2026-10-31): /crm/products/{product}/saas-pricing, admin only (the
 * existing `admin-only` gate, re-checked in every action). Only products in the SaaS category tree (SaasCalculator::
 * isSaasCategory()); others are a 404. Edits resources (range / toggle / select, add, remove, move, change type),
 * select options, periods and presets; the rules are SaasPricingValidator's. Saving writes products.saas_pricing and
 * the cached shop "from" price (saas_from_price); presets that no longer fit are flagged (badge + a line per value)
 * and kept as they are (the shop drops them). "Turn off calculator" (confirm modal) clears both.
 *
 * Form state keeps every value as typed text; each resource has a uid so presets keep their values when a resource
 * key is renamed or rows move. Adding a resource or changing its type gives every preset the resource's default;
 * changed limits never rewrite preset values (flag, don't silently change). Resource cards collapse to a summary
 * line; the "Result" card prices the current form state with SaasCalculator while it is valid. After add / remove /
 * move a `saas-focus` browser event names the element to focus (S3 design review, 2026-10-31).
 */
#[Layout('layouts::crm')]
class SaasPricing extends Component
{
    #[Locked]
    public int $productId;

    /** @var list<array<string, mixed>> */
    public array $resources = [];

    /** @var list<array{months: string, discount: string}> */
    public array $periods = [];

    /** @var list<array{key: string, label: array<string, string>, values: array<string, string>}> */
    public array $presets = [];

    /** @var array<string, bool> resource uid => card expanded */
    public array $open = [];

    /** @var array<string, bool> resource uid => customer notes shown */
    public array $notesOpen = [];

    public bool $unsaved = false;

    public ?string $saved = null;

    /** Short result of the last Save / Turn off, shown next to Save. */
    public ?string $status = null;

    /** ok | warn | bad */
    public string $statusTone = 'ok';

    /** Failed saves so far; keys the error summary so it re-focuses on every failed save. */
    public int $attempt = 0;

    /** Screen-reader note after a move ("Moved to position 2"). */
    public ?string $announcement = null;

    /** @var array<string, string> saved presets hidden in the shop: preset key => name */
    public array $stalePresets = [];

    public function mount(Product $product): void
    {
        $this->authorize('admin-only');
        abort_unless(SaasCalculator::isSaasCategory($product->category), 404);

        $this->productId = $product->id;
        $this->fillFrom($product->saas_pricing);

        $rates = Rates::tryFrom($product->saas_pricing);
        $this->stalePresets = $rates === null ? [] : self::staleNames($rates);

        if ($rates === null) {
            // A new or broken configuration: every card open.
            $this->open = array_fill_keys(array_column($this->resources, 'uid'), true);
        }
    }

    #[Computed]
    public function product(): Product
    {
        return Product::with('category.parent')->findOrFail($this->productId);
    }

    public function updated(string $property): void
    {
        if (in_array(explode('.', $property)[0], ['resources', 'periods', 'presets'], true)) {
            $this->touch();
        }
    }

    /**
     * A resource switched type gets what the new type needs (a select at least two options, a toggle "off", a range
     * its minimum as the default) and every preset gets the new default for it.
     */
    public function updatedResources(mixed $value, string $key): void
    {
        $this->authorize('admin-only');

        if (preg_match('/^(\d+)\.type$/', $key, $match) !== 1 || ! isset($this->resources[(int) $match[1]])) {
            return;
        }

        $index = (int) $match[1];
        $type = in_array($value, Rates::TYPES, true) ? $value : Rates::TYPE_RANGE;
        $this->resources[$index]['type'] = $type;

        if ($type === Rates::TYPE_SELECT) {
            while (count($this->resources[$index]['options'] ?? []) < SaasPricingValidator::MIN_OPTIONS) {
                $this->resources[$index]['options'][] = self::blankOption();
            }
        }

        $this->resources[$index]['default'] = match ($type) {
            Rates::TYPE_TOGGLE => '0',
            Rates::TYPE_RANGE => (string) $this->resources[$index]['min'],
            default => trim((string) ($this->resources[$index]['options'][0]['code'] ?? '')),
        };

        $this->setPresetValues($this->resources[$index]['uid'], $this->resources[$index]['default']);
    }

    public function toggleResource(string $uid): void
    {
        $this->open[$uid] = ! ($this->open[$uid] ?? false);
    }

    public function toggleNotes(string $uid): void
    {
        $this->notesOpen[$uid] = ! ($this->notesOpen[$uid] ?? false);
    }

    public function addResource(string $type = Rates::TYPE_RANGE): void
    {
        $this->authorize('admin-only');

        if (count($this->resources) >= SaasPricingValidator::MAX_RESOURCES) {
            return;
        }

        $resource = self::blankResource(in_array($type, Rates::TYPES, true) ? $type : Rates::TYPE_RANGE);
        $this->resources[] = $resource;
        $this->open[$resource['uid']] = true;
        $this->setPresetValues($resource['uid'], $resource['default']);
        $this->touch();
        $this->focus('sp-resources-'.(count($this->resources) - 1).'-key');
    }

    public function removeResource(int $index): void
    {
        $this->authorize('admin-only');

        if (! isset($this->resources[$index])) {
            return;
        }

        $uid = $this->resources[$index]['uid'];
        array_splice($this->resources, $index, 1);
        foreach ($this->presets as $q => $preset) {
            unset($this->presets[$q]['values'][$uid]);
        }
        unset($this->open[$uid], $this->notesOpen[$uid]);
        $this->touch();

        $next = $this->resources[$index] ?? null;
        $this->focus($next !== null ? "sp-res-{$next['uid']}-toggle" : 'sp-add-range');
    }

    public function moveResource(int $index, int $direction): void
    {
        $this->authorize('admin-only');
        $up = $direction < 0;
        $target = $index + ($up ? -1 : 1);

        if (! isset($this->resources[$index], $this->resources[$target])) {
            return;
        }

        [$this->resources[$index], $this->resources[$target]] = [$this->resources[$target], $this->resources[$index]];
        $this->touch();

        $uid = $this->resources[$target]['uid'];
        $atEdge = $up ? $target === 0 : $target === count($this->resources) - 1;
        $this->focus("sp-res-{$uid}-".(($up xor $atEdge) ? 'up' : 'down'));
        $this->announcement = __('saas.form.moved', ['n' => $target + 1]);
    }

    public function addOption(int $index): void
    {
        $this->authorize('admin-only');

        if (! isset($this->resources[$index]) || count($this->resources[$index]['options'] ?? []) >= SaasPricingValidator::MAX_OPTIONS) {
            return;
        }

        $this->resources[$index]['options'][] = self::blankOption();
        $this->touch();
        $this->focus("sp-resources-{$index}-options-".(count($this->resources[$index]['options']) - 1).'-code');
    }

    public function removeOption(int $index, int $option): void
    {
        $this->authorize('admin-only');

        if (! isset($this->resources[$index]['options'][$option])) {
            return;
        }

        array_splice($this->resources[$index]['options'], $option, 1);
        $this->touch();
        $this->focus(isset($this->resources[$index]['options'][$option])
            ? "sp-resources-{$index}-options-{$option}-code"
            : "sp-res-{$this->resources[$index]['uid']}-add-option");
    }

    public function addPeriod(): void
    {
        $this->authorize('admin-only');

        if (count($this->periods) >= SaasPricingValidator::MAX_PERIODS) {
            return;
        }

        $this->periods[] = ['months' => '', 'discount' => '0'];
        $this->touch();
        $this->focus('sp-periods-'.(count($this->periods) - 1).'-months');
    }

    public function removePeriod(int $index): void
    {
        $this->authorize('admin-only');

        if (! isset($this->periods[$index]) || $this->isRequiredPeriod($index)) {
            return;
        }

        array_splice($this->periods, $index, 1);
        $this->touch();
        $this->focus(isset($this->periods[$index]) ? "sp-periods-{$index}-months" : 'sp-add-period');
    }

    /**
     * The only 1-month row can't be removed (a 1-month period is required).
     */
    public function isRequiredPeriod(int $index): bool
    {
        $isOneMonth = fn (array $period): bool => self::number($period['months'] ?? '') === 1;

        return isset($this->periods[$index]) && $isOneMonth($this->periods[$index])
            && count(array_filter($this->periods, $isOneMonth)) === 1;
    }

    public function addPreset(): void
    {
        $this->authorize('admin-only');

        if (count($this->presets) >= SaasPricingValidator::MAX_PRESETS) {
            return;
        }

        $values = [];
        foreach ($this->resources as $resource) {
            $values[$resource['uid']] = self::text($resource['default'] ?? '');
        }
        $this->presets[] = ['key' => $this->newPresetKey(), 'label' => ['uz' => '', 'ru' => '', 'en' => ''], 'values' => $values];
        $this->touch();
        $this->focus('sp-presets-'.(count($this->presets) - 1).'-label-uz');
    }

    public function removePreset(int $index): void
    {
        $this->authorize('admin-only');

        if (! isset($this->presets[$index])) {
            return;
        }

        array_splice($this->presets, $index, 1);
        $this->touch();
        $this->focus(isset($this->presets[$index]) ? "sp-presets-{$index}-label-uz" : 'sp-add-preset');
    }

    public function save(): void
    {
        $this->authorize('admin-only');
        $this->resetErrorBag();
        $this->saved = null;
        $this->status = null;

        $data = $this->toData();
        $errors = SaasPricingValidator::errors($data);

        if ($errors !== []) {
            foreach ($errors as $path => $message) {
                $this->addError($path, $message);

                if (preg_match('/^resources\.(\d+)\./', $path, $match) === 1 && isset($this->resources[(int) $match[1]])) {
                    $uid = $this->resources[(int) $match[1]]['uid'];
                    $this->open[$uid] = true;

                    if (str_contains($path, '.hint.')) {
                        $this->notesOpen[$uid] = true;
                    }
                }
            }

            $this->attempt++;
            $this->status = trans_choice('saas.form.status_errors', count($errors), ['count' => count($errors)]);
            $this->statusTone = 'bad';

            return;
        }

        $rates = Rates::fromArray($data);
        $fromPrice = SaasCalculator::fromPriceFor($rates);
        $product = $this->product;

        DB::transaction(fn () => $product->forceFill(['saas_pricing' => $rates->toArray(), 'saas_from_price' => $fromPrice])->save());

        Storefront::forgetCatalogMenu();

        $this->stalePresets = self::staleNames($rates);
        // Same uids by position, so open cards and notes stay open.
        $this->fillFrom($rates->toArray(), array_column($this->resources, 'uid'));
        unset($this->product);
        $this->unsaved = false;

        $price = self::money($fromPrice);
        $this->saved = __('saas.form.saved', ['price' => $price]);
        $this->status = $this->stalePresets === []
            ? __('saas.form.status_saved', ['price' => $price])
            : trans_choice('saas.form.status_saved_stale', count($this->stalePresets), ['count' => count($this->stalePresets)]);
        $this->statusTone = $this->stalePresets === [] ? 'ok' : 'warn';
        $this->dispatch('crm-guard-clean');
    }

    public function turnOff(): void
    {
        $this->authorize('admin-only');

        $this->product->forceFill(['saas_pricing' => null, 'saas_from_price' => null])->save();
        Storefront::forgetCatalogMenu();

        $this->resetErrorBag();
        $this->stalePresets = [];
        $this->fillFrom(null);
        $this->open = array_fill_keys(array_column($this->resources, 'uid'), true);
        $this->notesOpen = [];
        unset($this->product);
        $this->unsaved = false;
        $this->saved = __('saas.form.turned_off');
        $this->status = __('saas.form.turned_off');
        $this->statusTone = 'ok';
        $this->dispatch('crm-guard-clean');
        $this->focus('sp-title');
    }

    /**
     * Preset values that don't fit the current form state: preset key => resource uid => remark. Computed field by
     * field (works while other parts of the form are invalid); a preset with any remark is hidden in the shop.
     *
     * @return array<string, array<string, string>>
     */
    public function presetIssues(): array
    {
        $issues = [];

        foreach ($this->presets as $preset) {
            foreach ($this->resources as $resource) {
                $remark = self::valueIssue($resource, $preset['values'][$resource['uid']] ?? '');

                if ($remark !== null) {
                    $issues[$preset['key']][$resource['uid']] = $remark;
                }
            }
        }

        return $issues;
    }

    /**
     * The shop price of the current form state (S10, light version): the "from" price and the default configuration
     * per period. Null while the form has errors.
     *
     * @return array{from: int, periods: list<array{label: string, monthly: int, total: int}>}|null
     */
    public function result(): ?array
    {
        $data = $this->toData();

        if (SaasPricingValidator::errors($data) !== []) {
            return null;
        }

        $rates = Rates::fromArray($data);
        $locale = app()->getLocale();
        $periods = [];

        foreach ($rates->sortedPeriods() as $period) {
            $quote = SaasCalculator::quoteRates($rates, [], $period['months'], (float) $this->product->vat_rate);
            $label = trans_choice('saas.period', $period['months'], ['count' => $period['months']], $locale);

            $periods[] = [
                'label' => $period['discount'] > 0 ? __('saas.period_discount', ['period' => $label, 'discount' => $period['discount']]) : $label,
                'monthly' => $quote->monthlyPrice,
                'total' => $quote->total,
            ];
        }

        return ['from' => SaasCalculator::fromPriceFor($rates), 'periods' => $periods];
    }

    /**
     * Non-blocking remarks on the current form (period discount above 30 %).
     *
     * @return array<string, string>
     */
    public function warnings(): array
    {
        return SaasPricingValidator::warnings($this->toData());
    }

    /**
     * One-line summary of a collapsed resource card, e.g. "Range · 1–64 GB · 45 000 soʻm / GB".
     *
     * @param  array<string, mixed>  $resource
     */
    public function summary(array $resource): string
    {
        $parts = [__("saas.form.types.{$resource['type']}")];

        if ($resource['type'] === Rates::TYPE_RANGE) {
            $unit = explode('|', SaasQuote::unitLabelLine($resource['unit'], app()->getLocale()))[0];
            $max = self::number($resource['max']);
            $parts[] = "{$resource['min']}–{$resource['max']} ".SaasQuote::unitLabel($resource['unit'], is_int($max) ? $max : 1, app()->getLocale());
            $parts[] = __('saas.form.summary_price_unit', ['price' => self::money(self::number($resource['price'])), 'unit' => $unit]);
        } elseif ($resource['type'] === Rates::TYPE_TOGGLE) {
            $parts[] = __('saas.form.summary_price', ['price' => self::money(self::number($resource['price']))]);
        } else {
            $parts[] = trans_choice('saas.form.summary_options', count($resource['options'] ?? []), ['count' => count($resource['options'] ?? [])]);
        }

        return implode(' · ', $parts);
    }

    public function render(): View
    {
        return view('livewire.crm.products.saas-pricing', [
            'units' => array_keys((array) config('shop.saas_units')),
            'isOn' => $this->product->saas_pricing !== null,
            'presetIssues' => $this->presetIssues(),
            'result' => $this->result(),
            'warnings' => $this->warnings(),
        ])->title(__('saas.form.page_title', ['product' => $this->product->name]));
    }

    /**
     * Give every preset this value for a resource (a new resource, or one whose type changed).
     */
    private function setPresetValues(string $uid, mixed $value): void
    {
        foreach ($this->presets as $q => $preset) {
            $this->presets[$q]['values'][$uid] = self::text($value);
        }
    }

    private function focus(string $id): void
    {
        $this->dispatch('saas-focus', id: $id);
    }

    /**
     * @return array<string, string> preset key => name (current language) of presets that don't fit
     */
    private static function staleNames(Rates $rates): array
    {
        $names = [];
        foreach ($rates->stalePresets() as $preset) {
            $names[$preset['key']] = (string) Rates::text($preset['label'], app()->getLocale());
        }

        return $names;
    }

    /**
     * Why a preset value doesn't fit the resource as currently entered, or null when it fits (or the limits are
     * themselves not valid yet).
     *
     * @param  array<string, mixed>  $resource
     */
    private static function valueIssue(array $resource, mixed $raw): ?string
    {
        $raw = trim((string) $raw);

        if ($resource['type'] === Rates::TYPE_TOGGLE) {
            return in_array($raw, ['0', '1'], true) ? null : __('saas.form.issue_missing');
        }

        if ($resource['type'] === Rates::TYPE_SELECT) {
            $codes = array_map(fn (array $option): string => trim((string) $option['code']), $resource['options'] ?? []);

            return in_array($raw, $codes, true) && $raw !== '' ? null : __('saas.form.issue_option');
        }

        [$min, $max, $step] = [self::number($resource['min']), self::number($resource['max']), self::number($resource['step'])];

        if (! is_int($min) || ! is_int($max) || ! is_int($step) || $step <= 0) {
            return null;
        }

        $value = self::number($raw);

        return is_int($value) && $value >= $min && $value <= $max && ($value - $min) % $step === 0
            ? null
            : __('saas.form.issue_range', ['min' => $min, 'max' => $max, 'step' => $step]);
    }

    private static function money(mixed $amount): string
    {
        return is_int($amount) ? number_format($amount, 0, '', "\u{00A0}") : (string) $amount;
    }

    /**
     * @return array{code: string, label: array<string, string>, price: string}
     */
    private static function blankOption(): array
    {
        return ['code' => '', 'label' => ['uz' => '', 'ru' => '', 'en' => ''], 'price' => '0'];
    }

    /**
     * The form state as the stored structure, with digits turned into integers (spaces allowed between thousands);
     * anything else is left as text so the validator refuses it.
     *
     * @return array<string, mixed>
     */
    private function toData(): array
    {
        $resources = [];
        foreach ($this->resources as $resource) {
            $row = [
                'key' => trim((string) $resource['key']),
                'type' => $resource['type'],
                'label' => self::texts($resource['label'] ?? []),
                'hint' => self::texts($resource['hint'] ?? []),
            ];

            $row += match ($resource['type']) {
                Rates::TYPE_RANGE => [
                    'unit' => $resource['unit'],
                    'price' => self::number($resource['price']),
                    'min' => self::number($resource['min']),
                    'max' => self::number($resource['max']),
                    'step' => self::number($resource['step']),
                    'default' => self::number($resource['default']),
                ],
                Rates::TYPE_TOGGLE => ['price' => self::number($resource['price']), 'default' => $resource['default'] === '1'],
                default => [
                    'options' => array_map(fn (array $option): array => [
                        'code' => trim((string) $option['code']),
                        'label' => self::texts($option['label'] ?? []),
                        'price' => self::number($option['price']),
                    ], array_values($resource['options'] ?? [])),
                    'default' => (string) $resource['default'],
                ],
            };

            $resources[] = $row;
        }

        $periods = array_map(fn (array $period): array => [
            'months' => self::number($period['months']),
            'discount' => self::number($period['discount']),
        ], $this->periods);

        $presets = [];
        foreach ($this->presets as $preset) {
            $values = [];
            foreach ($this->resources as $resource) {
                $raw = $preset['values'][$resource['uid']] ?? '';

                if ($raw === '' || $raw === null || trim((string) $resource['key']) === '') {
                    continue;
                }

                $values[trim((string) $resource['key'])] = match ($resource['type']) {
                    Rates::TYPE_RANGE => self::number($raw),
                    Rates::TYPE_TOGGLE => $raw === '1',
                    default => (string) $raw,
                };
            }

            $presets[] = ['key' => $preset['key'], 'label' => self::texts($preset['label'] ?? []), 'values' => $values];
        }

        return ['resources' => $resources, 'periods' => $periods, 'presets' => $presets];
    }

    /**
     * @param  array<string, mixed>|null  $data  stored rates, or null for a blank form
     * @param  list<string>  $keepUids  uids to reuse by position (after a save, so open cards stay open)
     */
    private function fillFrom(?array $data, array $keepUids = []): void
    {
        if ($data === null) {
            $this->resources = [self::blankResource(Rates::TYPE_RANGE)];
            $this->periods = [['months' => '1', 'discount' => '0']];
            $this->presets = [];

            return;
        }

        $uids = [];
        $resources = array_values($data['resources'] ?? []);
        $this->resources = array_map(function (array $resource, int $i) use (&$uids, $keepUids): array {
            $row = self::blankResource($resource['type'] ?? Rates::TYPE_RANGE);
            $row['uid'] = $keepUids[$i] ?? $row['uid'];
            $row['options'] = [];
            $uids[$resource['key'] ?? ''] = $row['uid'];

            return array_merge($row, [
                'key' => (string) ($resource['key'] ?? ''),
                'label' => self::texts($resource['label'] ?? []),
                'hint' => self::texts($resource['hint'] ?? []),
                'unit' => (string) ($resource['unit'] ?? $row['unit']),
                'price' => self::text($resource['price'] ?? ''),
                'min' => self::text($resource['min'] ?? ''),
                'max' => self::text($resource['max'] ?? ''),
                'step' => self::text($resource['step'] ?? ''),
                'default' => self::text($resource['default'] ?? ''),
                'options' => array_map(fn (array $option): array => [
                    'code' => (string) ($option['code'] ?? ''),
                    'label' => self::texts($option['label'] ?? []),
                    'price' => self::text($option['price'] ?? ''),
                ], $resource['options'] ?? []),
            ]);
        }, $resources, array_keys($resources));

        $this->periods = array_map(fn (array $period): array => [
            'months' => self::text($period['months'] ?? ''),
            'discount' => self::text($period['discount'] ?? ''),
        ], $data['periods'] ?? []);

        $this->presets = array_map(function (array $preset) use ($uids): array {
            $values = [];
            foreach ($preset['values'] ?? [] as $key => $value) {
                if (isset($uids[$key])) {
                    $values[$uids[$key]] = self::text($value);
                }
            }

            return ['key' => (string) $preset['key'], 'label' => self::texts($preset['label'] ?? []), 'values' => $values];
        }, $data['presets'] ?? []);
    }

    /**
     * @return array<string, mixed>
     */
    private static function blankResource(string $type): array
    {
        return [
            'uid' => Str::lower(Str::random(10)),
            'key' => '',
            'type' => $type,
            'label' => ['uz' => '', 'ru' => '', 'en' => ''],
            'hint' => ['uz' => '', 'ru' => '', 'en' => ''],
            'unit' => 'GB',
            'price' => '0',
            'min' => '1',
            'max' => '10',
            'step' => '1',
            'default' => $type === Rates::TYPE_TOGGLE ? '0' : ($type === Rates::TYPE_RANGE ? '1' : ''),
            'options' => $type === Rates::TYPE_SELECT ? array_fill(0, SaasPricingValidator::MIN_OPTIONS, self::blankOption()) : [],
        ];
    }

    private function newPresetKey(): string
    {
        $taken = array_column($this->presets, 'key');
        $n = count($this->presets) + 1;

        while (in_array("preset_{$n}", $taken, true)) {
            $n++;
        }

        return "preset_{$n}";
    }

    private function touch(): void
    {
        $this->unsaved = true;
        $this->saved = null;
        $this->status = null;
        $this->announcement = null;
    }

    /**
     * "45 000" → 45000; an empty field → null; anything else stays text (and fails validation).
     */
    private static function number(mixed $value): int|string|null
    {
        $text = str_replace([' ', "\u{00A0}"], '', trim((string) $value));

        if ($text === '') {
            return null;
        }

        return preg_match('/^\d{1,12}$/', $text) === 1 ? (int) $text : $text;
    }

    private static function text(mixed $value): string
    {
        return is_bool($value) ? ($value ? '1' : '0') : (string) $value;
    }

    /**
     * @param  array<string, mixed>  $texts
     * @return array<string, string>
     */
    private static function texts(array $texts): array
    {
        $out = [];
        foreach ((array) config('crm.locales') as $locale) {
            $out[$locale] = trim((string) ($texts[$locale] ?? ''));
        }

        return $out;
    }
}
