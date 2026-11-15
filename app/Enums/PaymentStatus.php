<?php

namespace App\Enums;

/**
 * Lifecycle status of a payment.
 */
enum PaymentStatus: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return __("crm.status.payment.{$this->value}");
    }

    /**
     * Badge tone by the status's role in the lifecycle:
     * muted = not started, info = in progress, warn = needs attention,
     * ok = terminal success, bad = terminal failure.
     */
    public function tone(): string
    {
        return match ($this) {
            self::Pending => 'muted',
            self::Confirmed => 'ok',
            self::Cancelled => 'bad',
        };
    }
}
