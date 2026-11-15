<?php

namespace App\Services\Pricing;

use App\Services\Shop\ProductSpecs;
use Illuminate\Translation\MessageSelector;

/**
 * One priced SaaS configuration (SaasCalculator::quote()). This is the future Quote List line (S4): qty = months,
 * unit price = monthlyPrice (after the period discount), line total = total, VAT contained = vatAmount, and
 * configurationText() describes it. All amounts whole UZS incl. VAT.
 */
final readonly class SaasQuote
{
    /**
     * @param  array<string, int|bool|string>  $values  one typed value per resource, in resource order
     */
    public function __construct(
        public SaasPricing $pricing,
        public array $values,
        public int $months,
        public int $discountPercent,
        public int $monthlyBeforeDiscount,
        public int $monthlyPrice,
        public int $total,
        public int $vatAmount,
    ) {}

    /**
     * "2 vCPU · 4 GB RAM · 80 GB SSD · Backup · Linux · 12 oy (−10%)": range values with their unit (config
     * shop.saas_units `summary`), toggles that are on, the chosen options, then the period.
     */
    public function configurationText(string $locale): string
    {
        $parts = [];

        foreach ($this->pricing->resources as $resource) {
            $value = $this->values[$resource['key']];
            $label = (string) SaasPricing::text($resource['label'], $locale);

            if ($resource['type'] === SaasPricing::TYPE_RANGE) {
                $parts[] = self::rangeText($resource, (int) $value, $label, $locale);
            } elseif ($resource['type'] === SaasPricing::TYPE_SELECT) {
                $parts[] = (string) SaasPricing::text(SaasPricing::option($resource, (string) $value)['label'], $locale);
            } elseif ($value === true) {
                $parts[] = $label;
            }
        }

        $period = trans_choice('saas.period', $this->months, ['count' => $this->months], $locale);
        $parts[] = $this->discountPercent > 0
            ? __('saas.period_discount', ['period' => $period, 'discount' => $this->discountPercent], $locale)
            : $period;

        return implode(' · ', $parts);
    }

    /**
     * @return array{values: array<string, int|bool|string>, months: int, discount: int, monthly_before_discount: int, monthly_price: int, total: int, vat_amount: int}
     */
    public function toArray(): array
    {
        return [
            'values' => $this->values,
            'months' => $this->months,
            'discount' => $this->discountPercent,
            'monthly_before_discount' => $this->monthlyBeforeDiscount,
            'monthly_price' => $this->monthlyPrice,
            'total' => $this->total,
            'vat_amount' => $this->vatAmount,
        ];
    }

    /**
     * A unit's label in the locale for this number (plural forms split by "|"), falling back to uz, else the code.
     */
    public static function unitLabel(?string $unit, int|float $number, string $locale): string
    {
        $line = self::unitLabelLine($unit, $locale);

        return str_contains($line, '|') ? (new MessageSelector)->choose($line, $number, $locale) : $line;
    }

    /**
     * The unit's label line in the locale as configured (plural forms split by "|"), uz fallback, else the code.
     */
    public static function unitLabelLine(?string $unit, string $locale): string
    {
        $labels = config("shop.saas_units.{$unit}.label");

        return is_array($labels) ? (string) ($labels[$locale] ?? $labels['uz'] ?? $unit) : (string) $unit;
    }

    /**
     * @param  array<string, mixed>  $resource
     */
    private static function rangeText(array $resource, int $value, string $label, string $locale): string
    {
        $number = self::formatNumber($value);
        $unit = self::unitLabel($resource['unit'], $value, $locale);

        return match (config("shop.saas_units.{$resource['unit']}.summary")) {
            'label' => "{$number} {$label}",
            'unit' => "{$number} {$unit}",
            default => "{$number} {$unit} {$label}",
        };
    }

    /**
     * Whole number with a no-break space between thousands, as ProductSpecs::formatNumber() writes it.
     */
    private static function formatNumber(int $value): string
    {
        return number_format($value, 0, '', "\u{00A0}");
    }
}
