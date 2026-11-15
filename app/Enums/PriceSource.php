<?php

namespace App\Enums;

/**
 * Which pricing rule produced a sales line price (manual > agreement > price type > base).
 */
enum PriceSource: string
{
    case Base = 'base';
    case PriceType = 'price_type';
    case Agreement = 'agreement';
    case Manual = 'manual';
}
