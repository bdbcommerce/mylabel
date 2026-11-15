<?php

namespace App\Enums;

/**
 * Label liner (backing paper) colour, drawn on the auto images (S11b). CRM-owned, never synced.
 */
enum LinerColour: string
{
    case LightYellow = 'light_yellow';
    case White = 'white';
    case Blue = 'blue';
    case Transparent = 'transparent';

    public function label(?string $locale = null): string
    {
        return __("products.drawings.liner.{$this->value}", locale: $locale);
    }
}
