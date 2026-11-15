<?php

namespace App\Enums;

/**
 * Receipt-roll paper (S11b): thermal (default) or plain offset.
 */
enum PaperType: string
{
    case Thermal = 'thermal';
    case Offset = 'offset';

    public function label(?string $locale = null): string
    {
        return __("products.drawings.paper.{$this->value}", locale: $locale);
    }
}
