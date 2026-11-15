<?php

namespace App\Services\Documents;

/**
 * Document quantities (decimal(12,3)) compared exactly, in integer thousandths, never as raw floats (S10 F6).
 * Piece-like units (config crm.whole_number_units) take whole numbers only; others up to 3 decimals.
 */
final class Quantity
{
    public static function milli(float|int|string|null $qty): int
    {
        return (int) round((float) $qty * 1000);
    }

    public static function fromMilli(int $milli): float
    {
        return round($milli / 1000, 3);
    }

    public static function isWholeUnit(?string $unit): bool
    {
        $unit = rtrim(mb_strtolower(trim((string) $unit)), '.');

        return in_array($unit, (array) config('crm.whole_number_units', []), true);
    }

    /**
     * Whether $qty fits the unit: whole for piece-like units, at most 3 decimals otherwise.
     */
    public static function fitsUnit(float|int|string $qty, ?string $unit): bool
    {
        $value = (float) $qty;

        if (abs($value * 1000 - round($value * 1000)) > 1e-6) {
            return false;
        }

        return ! self::isWholeUnit($unit) || self::milli($value) % 1000 === 0;
    }
}
