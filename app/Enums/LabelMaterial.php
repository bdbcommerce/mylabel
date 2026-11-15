<?php

namespace App\Enums;

/**
 * Label face material. Only direct thermal labels print without a ribbon.
 */
enum LabelMaterial: string
{
    case Thermal = 'thermal';
    case ThermalTransferPaper = 'thermal_transfer_paper';
    case Polypropylene = 'polypropylene';

    public function needsRibbon(): bool
    {
        return $this !== self::Thermal;
    }

    public function label(): string
    {
        return __("shop.specs.label_material.{$this->value}");
    }
}
