<?php

namespace App\Enums;

/**
 * What happens to a unit that failed its pre-sale test (R12): an internal repair, a write-off, or back to the supplier.
 */
enum EquipmentTestDecision: string
{
    case Repair = 'repair';
    case WriteOff = 'write_off';
    case ReturnToSupplier = 'return_to_supplier';

    public function label(): string
    {
        return __("service.equipment.decisions.{$this->value}");
    }
}
