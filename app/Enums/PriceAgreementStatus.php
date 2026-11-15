<?php

namespace App\Enums;

/**
 * Lifecycle status of a price agreement.
 */
enum PriceAgreementStatus: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Expired = 'expired';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return __("crm.status.price_agreement.{$this->value}");
    }

    /**
     * Badge tone by the status's role in the lifecycle:
     * muted = not started, info = in progress, warn = needs attention,
     * ok = terminal success, bad = terminal failure.
     */
    public function tone(): string
    {
        return match ($this) {
            self::Draft => 'muted',
            self::Active => 'ok',
            self::Expired => 'muted',
            self::Cancelled => 'bad',
        };
    }
}
