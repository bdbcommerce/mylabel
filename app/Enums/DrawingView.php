<?php

namespace App\Enums;

/**
 * One auto-drawn image of a roll, in gallery order: front, side, "3D" roll.
 */
enum DrawingView: string
{
    case Front = 'front';
    case Side = 'side';
    case Roll = 'roll';

    public function position(): int
    {
        return match ($this) {
            self::Front => 1,
            self::Side => 2,
            self::Roll => 3,
        };
    }

    public function label(?string $locale = null): string
    {
        return __("products.drawings.views.{$this->value}", locale: $locale);
    }
}
