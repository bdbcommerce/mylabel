<?php

namespace App\Enums;

/**
 * Thermal transfer ribbon ink.
 */
enum RibbonType: string
{
    case Wax = 'wax';
    case WaxResin = 'wax_resin';
    case Resin = 'resin';

    public function label(): string
    {
        return __("shop.specs.ribbon_type.{$this->value}");
    }
}
