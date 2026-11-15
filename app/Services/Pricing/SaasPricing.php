<?php

namespace App\Services\Pricing;

use InvalidArgumentException;

/**
 * A SaaS product's calculator rates (products.saas_pricing, S3, user 2026-10-31), read-only. All prices are monthly,
 * whole UZS incl. VAT, one set of rates for everyone (no price types).
 *
 * - resources: list of {key, type, label{uz, ru?, en?}, hint{uz?, ru?, en?}, price, ...} in display order.
 *   range: unit (config shop.saas_units), min, max, step, default (price per unit per month);
 *   toggle: default bool (price per month when on); select: options[{code, label{}, price}], default code.
 * - periods: list of {months, discount} (discount % applied to the monthly total); a 1-month period always exists.
 * - presets: list of {key, label{uz, ru?, en?}, values{resource key => value}}.
 *
 * Built only from data that passes SaasPricingValidator (fromArray() throws otherwise), so every accessor can trust it.
 * Prices are calculated in SaasCalculator only.
 */
final readonly class SaasPricing
{
    public const TYPE_RANGE = 'range';

    public const TYPE_TOGGLE = 'toggle';

    public const TYPE_SELECT = 'select';

    public const TYPES = [self::TYPE_RANGE, self::TYPE_TOGGLE, self::TYPE_SELECT];

    /**
     * @param  list<array<string, mixed>>  $resources
     * @param  list<array{months: int, discount: int}>  $periods
     * @param  list<array{key: string, label: array<string, string>, values: array<string, int|bool|string>}>  $presets
     */
    private function __construct(
        public array $resources,
        public array $periods,
        public array $presets,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidArgumentException when the data is not a valid configuration
     */
    public static function fromArray(array $data): self
    {
        $errors = SaasPricingValidator::errors($data);

        if ($errors !== []) {
            throw new InvalidArgumentException('Invalid SaaS pricing: '.implode(', ', array_keys($errors)));
        }

        $data = SaasPricingValidator::canonical($data);

        return new self($data['resources'], $data['periods'], $data['presets']);
    }

    /**
     * The configuration, or null when there is none or it is not valid (the product is then a normal product).
     *
     * @param  array<string, mixed>|null  $data
     */
    public static function tryFrom(?array $data): ?self
    {
        if ($data === null || SaasPricingValidator::errors($data) !== []) {
            return null;
        }

        return self::fromArray($data);
    }

    /**
     * The JSON stored in products.saas_pricing.
     *
     * @return array{resources: list<array<string, mixed>>, periods: list<array{months: int, discount: int}>, presets: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return ['resources' => $this->resources, 'periods' => $this->periods, 'presets' => $this->presets];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function resource(string $key): ?array
    {
        foreach ($this->resources as $resource) {
            if ($resource['key'] === $key) {
                return $resource;
            }
        }

        return null;
    }

    /**
     * @return array{months: int, discount: int}|null
     */
    public function period(int $months): ?array
    {
        foreach ($this->periods as $period) {
            if ($period['months'] === $months) {
                return $period;
            }
        }

        return null;
    }

    /**
     * Periods, shortest first.
     *
     * @return list<array{months: int, discount: int}>
     */
    public function sortedPeriods(): array
    {
        $periods = $this->periods;
        usort($periods, fn (array $a, array $b): int => $a['months'] <=> $b['months']);

        return $periods;
    }

    /**
     * The default value of every resource: key => int (range) | bool (toggle) | string (select option code).
     *
     * @return array<string, int|bool|string>
     */
    public function defaults(): array
    {
        $values = [];
        foreach ($this->resources as $resource) {
            $values[$resource['key']] = $resource['default'];
        }

        return $values;
    }

    /**
     * Whether a value is allowed for the resource (range: an integer on a step between min and max; toggle: a bool;
     * select: an existing option code). Values must already be typed (see SaasCalculator::castValue()).
     *
     * @param  array<string, mixed>  $resource
     */
    public static function allows(array $resource, mixed $value): bool
    {
        return match ($resource['type']) {
            self::TYPE_RANGE => is_int($value) && $value >= $resource['min'] && $value <= $resource['max']
                && ($value - $resource['min']) % $resource['step'] === 0,
            self::TYPE_TOGGLE => is_bool($value),
            default => is_string($value) && self::option($resource, $value) !== null,
        };
    }

    /**
     * @param  array<string, mixed>  $resource
     * @return array{code: string, label: array<string, string>, price: int}|null
     */
    public static function option(array $resource, string $code): ?array
    {
        foreach ($resource['options'] ?? [] as $option) {
            if ($option['code'] === $code) {
                return $option;
            }
        }

        return null;
    }

    /**
     * A preset fits when it has exactly one allowed value for every resource and no other keys.
     *
     * @param  array{values: array<string, mixed>}  $preset
     */
    public function presetFits(array $preset): bool
    {
        $values = $preset['values'];

        if (count($values) !== count($this->resources)) {
            return false;
        }

        foreach ($this->resources as $resource) {
            if (! array_key_exists($resource['key'], $values) || ! self::allows($resource, $values[$resource['key']])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<array{key: string, label: array<string, string>, values: array<string, int|bool|string>}>
     */
    public function fittingPresets(): array
    {
        return array_values(array_filter($this->presets, fn (array $preset): bool => $this->presetFits($preset)));
    }

    /**
     * @return list<array{key: string, label: array<string, string>, values: array<string, int|bool|string>}>
     */
    public function stalePresets(): array
    {
        return array_values(array_filter($this->presets, fn (array $preset): bool => ! $this->presetFits($preset)));
    }

    /**
     * A {uz, ru?, en?} text in the locale, falling back to uz.
     *
     * @param  array<string, string>|null  $texts
     */
    public static function text(?array $texts, string $locale): ?string
    {
        $value = trim((string) ($texts[$locale] ?? ''));

        if ($value === '') {
            $value = trim((string) ($texts['uz'] ?? ''));
        }

        return $value === '' ? null : $value;
    }
}
