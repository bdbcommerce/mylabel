<?php

namespace App\Enums;

/**
 * Lifecycle status of a stock reservation.
 */
enum ReservationStatus: string
{
    case Active = 'active';
    case Released = 'released';
    case Consumed = 'consumed';

    public function label(): string
    {
        return __("crm.status.reservation.{$this->value}");
    }

    /**
     * Badge tone by the status's role in the lifecycle:
     * muted = not started, info = in progress, warn = needs attention,
     * ok = terminal success, bad = terminal failure.
     */
    public function tone(): string
    {
        return match ($this) {
            self::Active => 'info',
            self::Released => 'muted',
            self::Consumed => 'ok',
        };
    }
}
