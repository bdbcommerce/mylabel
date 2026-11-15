<?php

namespace App\Services\Products\Drawings;

use App\Enums\LabelMaterial;
use App\Enums\PaperType;
use App\Enums\RibbonType;
use App\Models\Setting;

/**
 * Settings → Drawings (S11b, admin): material thickness in µm per label material, ribbon type and paper type, and the
 * core wall in mm for label, ribbon and receipt cores. All optional; nothing is invented (an empty figure means the
 * roll diameter can't be calculated). Stored as Setting keys drawings.thickness.{group}.{key} and
 * drawings.core_wall.{kind}.
 */
class DrawingSettings
{
    /** Thickness limits in µm (> 0, ≤ 1000) and core wall limits in mm. */
    public const THICKNESS_MAX = 1000;

    public const WALL_MIN = 0.1;

    public const WALL_MAX = 20;

    /**
     * Thickness groups => their keys.
     *
     * @return array<string, list<string>>
     */
    public static function thicknessKeys(): array
    {
        return [
            'label' => array_map(fn (LabelMaterial $case): string => $case->value, LabelMaterial::cases()),
            'ribbon' => array_map(fn (RibbonType $case): string => $case->value, RibbonType::cases()),
            'paper' => array_map(fn (PaperType $case): string => $case->value, PaperType::cases()),
        ];
    }

    /** @var list<string> */
    public const WALL_KINDS = ['label', 'ribbon', 'receipt'];

    public static function thicknessKey(string $group, string $key): string
    {
        return "drawings.thickness.{$group}.{$key}";
    }

    public static function wallKey(string $kind): string
    {
        return "drawings.core_wall.{$kind}";
    }

    /**
     * The thickness in µm as stored, or null when not set.
     */
    public function thicknessMicrons(string $group, string $key): ?float
    {
        return self::number(Setting::lookup(self::thicknessKey($group, $key)));
    }

    /**
     * The thickness in mm, or null when not set.
     */
    public function thicknessMm(string $group, string $key): ?float
    {
        $microns = $this->thicknessMicrons($group, $key);

        return $microns === null ? null : $microns / 1000;
    }

    public function coreWallMm(string $kind): ?float
    {
        return self::number(Setting::lookup(self::wallKey($kind)));
    }

    private static function number(mixed $value): ?float
    {
        return is_numeric($value) && (float) $value > 0 ? (float) $value : null;
    }
}
