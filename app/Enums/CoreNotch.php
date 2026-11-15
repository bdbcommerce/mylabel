<?php

namespace App\Enums;

/**
 * Notch cut into a ribbon core end (S11b drawings): none, one side, both sides.
 */
enum CoreNotch: string
{
    case None = 'none';
    case One = 'one';
    case Both = 'both';

    public function label(?string $locale = null): string
    {
        return __("products.drawings.notch.{$this->value}", locale: $locale);
    }
}
