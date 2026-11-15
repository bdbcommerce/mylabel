<?php

namespace App\Services\Documents;

/**
 * The one place document amounts are computed (user decisions, 2026-10-17), used by the
 * workflow services, the CRM line editors, the factories and the sample-data seeder:
 *
 * - Every price is VAT-inclusive (gross) on every document type.
 * - Amounts are rounded to whole sum, half up, at line level: unit price, line_total, vat_amount.
 * - line_total = qty × unit_price × (1 − discount_pct / 100)
 * - vat_amount = line_total × vat_rate / (100 + vat_rate)   (the VAT contained in the gross total)
 * - header total = Σ line_total, vat_total = Σ vat_amount, subtotal (net) = total − vat_total.
 *
 * Arithmetic is exact integer math on whole sum, qty in thousandths and rates in hundredths,
 * so no float rounding drift. Values are returned as floats ending in .00 for the decimal(15,2) columns.
 */
final class DocumentTotals
{
    /**
     * Round an amount to whole sum, half up (away from zero).
     */
    public static function wholeSum(float|int|string $amount): float
    {
        return (float) self::roundHalfUp((float) $amount);
    }

    /**
     * Gross line total and the VAT it contains.
     *
     * @return array{line_total: float, vat_amount: float}
     */
    public static function line(float|int|string $qty, float|int|string $unitPrice, float|int|string|null $discountPct = 0, float|int|string $vatRate = 12): array
    {
        $priceSum = self::roundHalfUp((float) $unitPrice);
        $qtyMilli = self::roundHalfUp((float) $qty * 1000);
        $keepBasisPoints = 10_000 - self::roundHalfUp((float) ($discountPct ?? 0) * 100);

        // line = priceSum × qtyMilli × keepBasisPoints / 10^7, split so nothing overflows 64-bit.
        $base = $priceSum * $qtyMilli;
        $quotient = intdiv($base, 10_000_000);
        $remainderPart = ($base % 10_000_000) * $keepBasisPoints;
        $lineTotal = $quotient * $keepBasisPoints + self::divideHalfUp($remainderPart, 10_000_000);

        $rateHundredths = self::roundHalfUp((float) $vatRate * 100);
        $vatAmount = self::divideHalfUp($lineTotal * $rateHundredths, 10_000 + $rateHundredths);

        return ['line_total' => (float) $lineTotal, 'vat_amount' => (float) $vatAmount];
    }

    /**
     * Header totals from already-rounded lines.
     *
     * @param  iterable<array{line_total: float|int|string, vat_amount: float|int|string}|object>  $lines
     * @return array{subtotal: float, vat_total: float, total: float}
     */
    public static function header(iterable $lines): array
    {
        $total = 0;
        $vatTotal = 0;

        foreach ($lines as $line) {
            $line = (array) (is_object($line) && method_exists($line, 'only') ? $line->only(['line_total', 'vat_amount']) : $line);
            $total += self::roundHalfUp((float) $line['line_total']);
            $vatTotal += self::roundHalfUp((float) $line['vat_amount']);
        }

        return ['subtotal' => (float) ($total - $vatTotal), 'vat_total' => (float) $vatTotal, 'total' => (float) $total];
    }

    /**
     * Unit price without VAT, for display only: unit price × 100 / (100 + rate), whole sum, half up. Rate 0 = same.
     */
    public static function netUnitPrice(float|int|string $unitPrice, float|int|string|null $vatRate): float
    {
        $rateHundredths = self::roundHalfUp((float) ($vatRate ?? 0) * 100);

        return (float) self::divideHalfUp(self::roundHalfUp((float) $unitPrice) * 10_000, 10_000 + $rateHundredths);
    }

    /**
     * Line amount without VAT, for display only: line_total − vat_amount, so the column adds up to the subtotal.
     */
    public static function netLineTotal(float|int|string $lineTotal, float|int|string $vatAmount): float
    {
        return (float) (self::roundHalfUp((float) $lineTotal) - self::roundHalfUp((float) $vatAmount));
    }

    /**
     * Amount and VAT of a part of an order line (a shipment, S10 F12; S11 invoices should use the same rule): the
     * part's qty × unit price × (1 − discount), whole sum, half up, except that the part completing the line
     * (earlier parts + this one reach the line's qty) takes line_total − earlier amounts, so the parts of a line
     * always add up to it exactly.
     *
     * @param  array{line_total: float|int|string, vat_amount: float|int|string, qty: float|int|string, unit_price: float|int|string, discount_pct: float|int|string|null, vat_rate: float|int|string}  $line
     * @return array{line_total: float, vat_amount: float}
     */
    public static function part(array $line, float|int|string $qty, float|int|string $earlierQty, float|int|string $earlierTotal, float|int|string $earlierVat): array
    {
        if ((float) $qty <= 0) {
            return ['line_total' => 0.0, 'vat_amount' => 0.0];
        }

        $completes = round(((float) $earlierQty + (float) $qty) * 1000) >= round((float) $line['qty'] * 1000);

        if ($completes) {
            return [
                'line_total' => (float) (self::roundHalfUp((float) $line['line_total']) - self::roundHalfUp((float) $earlierTotal)),
                'vat_amount' => (float) (self::roundHalfUp((float) $line['vat_amount']) - self::roundHalfUp((float) $earlierVat)),
            ];
        }

        return self::line($qty, $line['unit_price'], $line['discount_pct'], $line['vat_rate']);
    }

    private static function roundHalfUp(float $value): int
    {
        return (int) round($value, 0, PHP_ROUND_HALF_UP);
    }

    private static function divideHalfUp(int $numerator, int $denominator): int
    {
        $quotient = intdiv($numerator, $denominator);
        $remainder = $numerator % $denominator;

        return 2 * abs($remainder) >= $denominator ? $quotient + ($numerator < 0 ? -1 : 1) : $quotient;
    }
}
