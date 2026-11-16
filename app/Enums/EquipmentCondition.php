<?php

namespace App\Enums;

/**
 * Physical condition of a unit; used/refurbished units need pre-sale testing.
 */
enum EquipmentCondition: string
{
    case New = 'new';
    case Used = 'used';
    case Refurbished = 'refurbished';

    public function label(): string
    {
        return __("goods_receipts.conditions.{$this->value}");
    }
}
