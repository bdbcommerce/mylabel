<?php

namespace App\Enums;

/**
 * What staff must do in 1C by hand for a unit (C18): the CRM never sends these; the flag stays until an admin marks
 * it done.
 */
enum EquipmentManualTask: string
{
    case WriteOff = 'write_off';
    case ReturnToStock = 'return_to_stock';
    case ReturnToSupplier = 'return_to_supplier';
    case Replaced = 'replaced';

    public function label(): string
    {
        return __("service.equipment.manual_tasks.{$this->value}");
    }
}
