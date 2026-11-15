<?php

namespace App\Enums;

/**
 * Lifecycle status of a delivery.
 */
enum DeliveryStatus: string
{
    case Pending = 'pending';
    case Partial = 'partial';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return __("crm.status.delivery.{$this->value}");
    }

    /**
     * Badge tone by the status's role in the lifecycle:
     * muted = not started, info = in progress, warn = needs attention,
     * ok = terminal success, bad = terminal failure.
     */
    public function tone(): string
    {
        return match ($this) {
            self::Pending => 'info',
            self::Partial => 'warn',
            self::Delivered => 'ok',
            self::Cancelled => 'bad',
        };
    }
}
