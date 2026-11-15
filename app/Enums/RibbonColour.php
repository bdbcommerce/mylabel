<?php

namespace App\Enums;

/**
 * Ribbon ink colour, drawn on the auto images (S11b). CRM-owned, never synced.
 */
enum RibbonColour: string
{
    case Black = 'black';
    case White = 'white';
    case Red = 'red';
    case Blue = 'blue';
    case Gold = 'gold';
    case Silver = 'silver';

    public function label(?string $locale = null): string
    {
        return __("products.drawings.ribbon_colour.{$this->value}", locale: $locale);
    }
}
