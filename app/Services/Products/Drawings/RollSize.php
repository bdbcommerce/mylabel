<?php

namespace App\Services\Products\Drawings;

/**
 * Wound-roll size formula (S11b spec §7). With wound length L (mm), material thickness t (mm) and core outer diameter
 * do (core inner + 2 × core wall; 0 for a coreless roll): D = √(do² + 4·L·t / π) and L = π·(D² − do²) / (4·t).
 * D is rounded to whole mm, a receipt length to whole m (half up). Display only: printer fit and the finder keep
 * using the entered roll diameter.
 */
final class RollSize
{
    public static function coreOuter(?float $coreInnerMm, ?float $coreWallMm): ?float
    {
        if ($coreInnerMm === null) {
            return 0.0;
        }

        return $coreWallMm === null ? null : $coreInnerMm + 2 * $coreWallMm;
    }

    /**
     * The outer diameter in whole mm of $lengthMm of material $thicknessMm thick wound on a core of $coreOuterMm.
     */
    public static function diameter(float $coreOuterMm, float $lengthMm, float $thicknessMm): int
    {
        return (int) round(sqrt($coreOuterMm ** 2 + 4 * $lengthMm * $thicknessMm / M_PI));
    }

    /**
     * The wound length in whole metres of a roll $diameterMm across on a core of $coreOuterMm.
     */
    public static function lengthMetres(float $diameterMm, float $coreOuterMm, float $thicknessMm): int
    {
        return (int) round(max(0.0, M_PI * ($diameterMm ** 2 - $coreOuterMm ** 2) / (4 * $thicknessMm)) / 1000);
    }

    /**
     * The wound length of a label roll in mm: ⌈labels per roll / columns⌉ rows of (label height + row gap).
     */
    public static function labelLength(int $labelsPerRoll, int $columns, float $heightMm, float $rowGapMm): float
    {
        return (float) (int) ceil($labelsPerRoll / max(1, $columns)) * ($heightMm + $rowGapMm);
    }
}
