<?php

namespace App\Enums;

/**
 * Lifecycle status of an equipment unit.
 */
enum EquipmentStatus: string
{
    case InStock = 'in_stock';
    case Reserved = 'reserved';
    case Sold = 'sold';
    case ClientOwned = 'client_owned';
    case WrittenOff = 'written_off';

    public function label(): string
    {
        return __("crm.status.equipment.{$this->value}");
    }

    /**
     * Badge tone by the status's role in the lifecycle:
     * muted = not started, info = in progress, warn = needs attention,
     * ok = terminal success, bad = terminal failure.
     */
    public function tone(): string
    {
        return match ($this) {
            self::InStock => 'muted',
            self::Reserved => 'info',
            self::Sold => 'ok',
            self::ClientOwned => 'muted',
            self::WrittenOff => 'bad',
        };
    }
}
