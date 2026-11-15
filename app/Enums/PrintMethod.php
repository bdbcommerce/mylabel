<?php

namespace App\Enums;

/**
 * How a label printer prints. A thermal transfer printer also prints on direct thermal labels; a direct thermal
 * printer takes no ribbon.
 */
enum PrintMethod: string
{
    case DirectThermal = 'direct_thermal';
    case ThermalTransfer = 'thermal_transfer';

    public function label(): string
    {
        return __("shop.specs.print_method.{$this->value}");
    }
}
