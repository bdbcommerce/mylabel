<?php

namespace App\Enums;

/**
 * How a unit got into the equipment register (S14): approved goods receipt, completed delivery, or typed by hand.
 */
enum EquipmentOrigin: string
{
    case Receipt = 'receipt';
    case Delivery = 'delivery';
    case Manual = 'manual';

    public function label(): string
    {
        return __("service.equipment.origins.{$this->value}");
    }
}
