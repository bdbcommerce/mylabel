<?php

namespace App\Enums;

/**
 * Lifecycle status of an order.
 */
enum OrderStatus: string
{
    case New = 'new';
    case Accepted = 'accepted';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return __("crm.status.order.{$this->value}");
    }

    /**
     * Badge tone by the status's role in the lifecycle:
     * muted = not started, info = in progress, warn = needs attention,
     * ok = terminal success, bad = terminal failure.
     */
    public function tone(): string
    {
        return match ($this) {
            self::New => 'muted',
            self::Accepted => 'info',
            self::Delivered => 'ok',
            self::Cancelled => 'bad',
        };
    }
}
