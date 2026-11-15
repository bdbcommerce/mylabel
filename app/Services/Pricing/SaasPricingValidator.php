<?php

namespace App\Services\Pricing;

/**
 * The rules a SaaS calculator configuration must meet (S3), shared by SaasPricing (which refuses anything else) and
 * the CRM form. Errors are keyed by the path of the offending field ("resources.1.min", "periods", ...) with a
 * message in the current language naming the item, so the form can show them inline and in its error summary.
 *
 * - resources: 1–MAX_RESOURCES; key a-z0-9_ starting with a letter (1–32), unique; type range|toggle|select; uz label required.
 *   range/toggle price whole UZS 0–MAX_PRICE. range: unit from config shop.saas_units, integers min ≥ 0,
 *   step > 0, min ≤ default ≤ max ≤ MAX_VALUE, (max − min) and (default − min) divisible by step. toggle: bool default.
 *   select: MIN_OPTIONS–MAX_OPTIONS options, codes a-z0-9_ unique, uz label, price 0–MAX_PRICE; default an existing code.
 * - periods: 1–MAX_PERIODS, months 1–36 unique, discount 0–90 whole % (above 30 a warning, warnings()), a 1-month period required.
 * - presets: 0–MAX_PRESETS, key like a resource key, unique, uz name required and unique (case-insensitive), values an object.
 *   Whether a preset's values still fit the rates is NOT an error: SaasPricing::stalePresets() lists them.
 */
final class SaasPricingValidator
{
    public const MAX_RESOURCES = 30;

    public const MAX_OPTIONS = 20;

    public const MAX_PERIODS = 12;

    public const MAX_PRESETS = 20;

    public const MAX_PRICE = 1_000_000_000;

    public const MAX_VALUE = 1_000_000;

    public const MAX_MONTHS = 36;

    public const MAX_DISCOUNT = 90;

    /** A larger period discount is allowed but flagged (warnings()). */
    public const WARN_DISCOUNT = 30;

    public const MIN_OPTIONS = 2;

    public const MAX_LABEL = 100;

    public const MAX_HINT = 300;

    /** Resource and preset keys start with a letter (they are array keys; a digits-only key would turn into an int). */
    private const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/';

    private const CODE_PATTERN = '/^[a-z0-9_]{1,32}$/';

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string> path => message
     */
    public static function errors(array $data): array
    {
        $errors = [];
        $error = function (string $path, string $key, array $replace = []) use (&$errors): void {
            $errors[$path] ??= __('saas.validation.'.$key, $replace);
        };

        $resources = $data['resources'] ?? null;
        if (! is_array($resources) || ! array_is_list($resources) || $resources === []) {
            $error('resources', 'resources_required');
            $resources = [];
        } elseif (count($resources) > self::MAX_RESOURCES) {
            $error('resources', 'resources_max', ['max' => self::MAX_RESOURCES]);
        }

        $keys = [];
        foreach ($resources as $i => $resource) {
            $path = "resources.{$i}";
            $item = self::resourceItem($i, $resource);

            if (! is_array($resource)) {
                $error($path, 'resource_invalid', ['item' => $item]);

                continue;
            }

            $key = $resource['key'] ?? null;
            if (! is_string($key) || preg_match(self::KEY_PATTERN, $key) !== 1) {
                $error("{$path}.key", 'key_format', ['item' => $item]);
            } elseif (isset($keys[$key])) {
                $error("{$path}.key", 'key_unique', ['item' => $item, 'key' => $key]);
            } else {
                $keys[$key] = true;
            }

            self::checkTexts($resource['label'] ?? null, "{$path}.label", $item, true, self::MAX_LABEL, $error);
            self::checkTexts($resource['hint'] ?? null, "{$path}.hint", $item, false, self::MAX_HINT, $error);

            $type = $resource['type'] ?? null;
            if (! in_array($type, SaasPricing::TYPES, true)) {
                $error("{$path}.type", 'type_invalid', ['item' => $item]);

                continue;
            }

            if ($type !== SaasPricing::TYPE_SELECT && ! self::isWhole($resource['price'] ?? null, 0, self::MAX_PRICE)) {
                $error("{$path}.price", 'price', ['item' => $item]);
            }

            match ($type) {
                SaasPricing::TYPE_RANGE => self::checkRange($resource, $path, $item, $error),
                SaasPricing::TYPE_TOGGLE => is_bool($resource['default'] ?? null) ? null : $error("{$path}.default", 'toggle_default', ['item' => $item]),
                default => self::checkSelect($resource, $path, $item, $error),
            };
        }

        $periods = $data['periods'] ?? null;
        if (! is_array($periods) || ! array_is_list($periods) || $periods === []) {
            $error('periods', 'periods_required');
            $periods = [];
        } elseif (count($periods) > self::MAX_PERIODS) {
            $error('periods', 'periods_max', ['max' => self::MAX_PERIODS]);
        }

        $months = [];
        foreach ($periods as $k => $period) {
            $path = "periods.{$k}";
            $item = __('saas.validation.period_item', ['n' => $k + 1]);

            if (! is_array($period) || ! self::isWhole($period['months'] ?? null, 1, self::MAX_MONTHS)) {
                $error("{$path}.months", 'months', ['item' => $item, 'max' => self::MAX_MONTHS]);
            } elseif (isset($months[$period['months']])) {
                $error("{$path}.months", 'months_unique', ['item' => $item, 'months' => $period['months']]);
            } else {
                $months[$period['months']] = true;
            }

            if (! is_array($period) || ! self::isWhole($period['discount'] ?? null, 0, self::MAX_DISCOUNT)) {
                $error("{$path}.discount", 'discount', ['item' => $item, 'max' => self::MAX_DISCOUNT]);
            }
        }

        if ($periods !== [] && ! isset($months[1])) {
            $error('periods', 'one_month_required');
        }

        $presets = $data['presets'] ?? [];
        if (! is_array($presets) || ! array_is_list($presets)) {
            $error('presets', 'presets_invalid');
            $presets = [];
        } elseif (count($presets) > self::MAX_PRESETS) {
            $error('presets', 'presets_max', ['max' => self::MAX_PRESETS]);
        }

        $presetKeys = [];
        $presetNames = [];
        foreach ($presets as $p => $preset) {
            $path = "presets.{$p}";
            $item = __('saas.validation.preset_item', ['n' => $p + 1]);

            if (! is_array($preset)) {
                $error($path, 'preset_invalid', ['item' => $item]);

                continue;
            }

            $key = $preset['key'] ?? null;
            if (! is_string($key) || preg_match(self::KEY_PATTERN, $key) !== 1) {
                $error("{$path}.key", 'key_format', ['item' => $item]);
            } elseif (isset($presetKeys[$key])) {
                $error("{$path}.key", 'key_unique', ['item' => $item, 'key' => $key]);
            } else {
                $presetKeys[$key] = true;
            }

            self::checkTexts($preset['label'] ?? null, "{$path}.label", $item, true, self::MAX_LABEL, $error);

            $name = is_array($preset['label'] ?? null) && is_string($preset['label']['uz'] ?? null) ? mb_strtolower(trim($preset['label']['uz'])) : '';
            if ($name !== '' && isset($presetNames[$name])) {
                $error("{$path}.label.uz", 'preset_name_unique', ['item' => $item]);
            } elseif ($name !== '') {
                $presetNames[$name] = true;
            }

            if (! is_array($preset['values'] ?? null)) {
                $error("{$path}.values", 'preset_invalid', ['item' => $item]);
            }
        }

        return $errors;
    }

    /**
     * Non-blocking remarks: a period discount above WARN_DISCOUNT %. Keyed like errors().
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    public static function warnings(array $data): array
    {
        $warnings = [];

        foreach (is_array($data['periods'] ?? null) ? $data['periods'] : [] as $k => $period) {
            $discount = is_array($period) ? ($period['discount'] ?? null) : null;

            if (is_int($discount) && $discount > self::WARN_DISCOUNT && $discount <= self::MAX_DISCOUNT) {
                $warnings["periods.{$k}.discount"] = __('saas.validation.discount_high', [
                    'item' => __('saas.validation.period_item', ['n' => $k + 1]), 'discount' => $discount,
                ]);
            }
        }

        return $warnings;
    }

    /**
     * "Resource 3 (RAM)": the number plus the uz name, else the key, so a message can be found on a long form.
     *
     * @param  mixed  $resource
     */
    private static function resourceItem(int $index, $resource): string
    {
        $name = '';
        if (is_array($resource)) {
            $label = is_array($resource['label'] ?? null) ? trim((string) ($resource['label']['uz'] ?? '')) : '';
            $name = $label !== '' ? $label : (is_string($resource['key'] ?? null) ? trim($resource['key']) : '');
        }

        return $name === ''
            ? __('saas.validation.resource_item', ['n' => $index + 1])
            : __('saas.validation.resource_item_named', ['n' => $index + 1, 'name' => $name]);
    }

    /**
     * Valid data reduced to the stored shape: only known fields, texts trimmed, empty optional languages dropped.
     *
     * @param  array<string, mixed>  $data  data that passed errors()
     * @return array{resources: list<array<string, mixed>>, periods: list<array{months: int, discount: int}>, presets: list<array{key: string, label: array<string, string>, values: array<string, int|bool|string>}>}
     */
    public static function canonical(array $data): array
    {
        $resources = [];
        foreach ($data['resources'] as $resource) {
            $row = ['key' => $resource['key'], 'type' => $resource['type'], 'label' => self::texts($resource['label'])];

            if (($hint = self::texts($resource['hint'] ?? [])) !== []) {
                $row['hint'] = $hint;
            }

            $row += match ($resource['type']) {
                SaasPricing::TYPE_RANGE => [
                    'unit' => $resource['unit'], 'price' => $resource['price'], 'min' => $resource['min'],
                    'max' => $resource['max'], 'step' => $resource['step'], 'default' => $resource['default'],
                ],
                SaasPricing::TYPE_TOGGLE => ['price' => $resource['price'], 'default' => $resource['default']],
                default => [
                    'options' => array_map(fn (array $option): array => [
                        'code' => $option['code'], 'label' => self::texts($option['label']), 'price' => $option['price'],
                    ], $resource['options']),
                    'default' => $resource['default'],
                ],
            };

            $resources[] = $row;
        }

        $periods = array_map(fn (array $period): array => ['months' => $period['months'], 'discount' => $period['discount']], $data['periods']);

        $presets = array_map(fn (array $preset): array => [
            'key' => $preset['key'],
            'label' => self::texts($preset['label']),
            'values' => $preset['values'],
        ], $data['presets'] ?? []);

        return ['resources' => $resources, 'periods' => $periods, 'presets' => $presets];
    }

    /**
     * @param  array<string, mixed>  $resource
     * @param  callable(string, string, array<string, mixed>=): void  $error
     */
    private static function checkRange(array $resource, string $path, string $item, callable $error): void
    {
        if (! is_string($resource['unit'] ?? null) || ! array_key_exists($resource['unit'], (array) config('shop.saas_units'))) {
            $error("{$path}.unit", 'unit', ['item' => $item]);
        }

        $whole = true;
        foreach (['min' => 0, 'max' => 0, 'step' => 1, 'default' => 0] as $field => $floor) {
            if (! self::isWhole($resource[$field] ?? null, $floor, self::MAX_VALUE)) {
                $error("{$path}.{$field}", 'range_'.$field, ['item' => $item, 'max' => self::MAX_VALUE]);
                $whole = false;
            }
        }

        if (! $whole) {
            return;
        }

        ['min' => $min, 'max' => $max, 'step' => $step, 'default' => $default] = $resource;

        if ($max < $min) {
            $error("{$path}.max", 'range_max_below_min', ['item' => $item]);

            // With the limits crossed, default and step checks would only repeat the same problem.
            return;
        }

        if (($max - $min) % $step !== 0) {
            $error("{$path}.max", 'range_max_step', ['item' => $item, 'step' => $step, 'min' => $min]);
        }

        if ($default < $min || $default > $max) {
            $error("{$path}.default", 'range_default_between', ['item' => $item, 'min' => $min, 'max' => $max]);
        } elseif (($default - $min) % $step !== 0) {
            $error("{$path}.default", 'range_default_step', ['item' => $item, 'step' => $step, 'min' => $min]);
        }
    }

    /**
     * @param  array<string, mixed>  $resource
     * @param  callable(string, string, array<string, mixed>=): void  $error
     */
    private static function checkSelect(array $resource, string $path, string $item, callable $error): void
    {
        $options = $resource['options'] ?? null;

        if (! is_array($options) || ! array_is_list($options)) {
            $options = [];
        }

        if (count($options) < self::MIN_OPTIONS) {
            $error("{$path}.options", 'options_required', ['item' => $item, 'min' => self::MIN_OPTIONS]);
        } elseif (count($options) > self::MAX_OPTIONS) {
            $error("{$path}.options", 'options_max', ['item' => $item, 'max' => self::MAX_OPTIONS]);
        }

        $codes = [];
        foreach ($options as $j => $option) {
            $optionPath = "{$path}.options.{$j}";
            $optionItem = __('saas.validation.option_item', ['item' => $item, 'n' => $j + 1]);

            if (! is_array($option)) {
                $error($optionPath, 'resource_invalid', ['item' => $optionItem]);

                continue;
            }

            $code = $option['code'] ?? null;
            if (! is_string($code) || preg_match(self::CODE_PATTERN, $code) !== 1) {
                $error("{$optionPath}.code", 'code_format', ['item' => $optionItem]);
            } elseif (isset($codes[$code])) {
                $error("{$optionPath}.code", 'code_unique', ['item' => $optionItem, 'code' => $code]);
            } else {
                $codes[$code] = true;
            }

            self::checkTexts($option['label'] ?? null, "{$optionPath}.label", $optionItem, true, self::MAX_LABEL, $error);

            if (! self::isWhole($option['price'] ?? null, 0, self::MAX_PRICE)) {
                $error("{$optionPath}.price", 'price', ['item' => $optionItem]);
            }
        }

        $default = $resource['default'] ?? null;
        if (! is_string($default) || ! isset($codes[$default])) {
            $error("{$path}.default", 'select_default', ['item' => $item]);
        }
    }

    /**
     * {uz, ru?, en?}: strings only, known languages only, uz required when $required, each at most $max characters.
     *
     * @param  callable(string, string, array<string, mixed>=): void  $error
     */
    private static function checkTexts(mixed $texts, string $path, string $item, bool $required, int $max, callable $error): void
    {
        if ($texts === null && ! $required) {
            return;
        }

        if (! is_array($texts)) {
            $error("{$path}.uz", $required ? 'label_required' : 'text_invalid', ['item' => $item]);

            return;
        }

        foreach ($texts as $locale => $text) {
            if (! in_array($locale, (array) config('crm.locales'), true) || ($text !== null && ! is_string($text))) {
                $error("{$path}.uz", 'text_invalid', ['item' => $item]);

                return;
            }

            if (is_string($text) && mb_strlen(trim($text)) > $max) {
                $error("{$path}.{$locale}", 'text_max', ['item' => $item, 'max' => $max]);
            }
        }

        if ($required && trim((string) ($texts['uz'] ?? '')) === '') {
            $error("{$path}.uz", 'label_required', ['item' => $item]);
        }
    }

    /**
     * @param  array<string, string|null>  $texts
     * @return array<string, string>
     */
    private static function texts(array $texts): array
    {
        $out = [];
        foreach ((array) config('crm.locales') as $locale) {
            $text = trim((string) ($texts[$locale] ?? ''));

            if ($text !== '') {
                $out[$locale] = $text;
            }
        }

        return $out;
    }

    private static function isWhole(mixed $value, int $min, int $max): bool
    {
        return is_int($value) && $value >= $min && $value <= $max;
    }
}
