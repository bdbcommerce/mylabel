<?php

namespace App\Enums;

/**
 * What a product is; equipment is usually serialized.
 */
enum ProductKind: string
{
    case Equipment = 'equipment';
    case Consumable = 'consumable';
    case SparePart = 'spare_part';
    case Service = 'service';
}
