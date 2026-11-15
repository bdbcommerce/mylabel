<?php

namespace App\Enums;

/**
 * Lifecycle status of an offer.
 */
enum OfferStatus: string
{
    case Draft = 'draft';
    case Sent = 'sent';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case Expired = 'expired';

    public function label(): string
    {
        return __("crm.status.offer.{$this->value}");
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
            self::Sent => 'info',
            self::Accepted => 'ok',
            self::Rejected => 'bad',
            self::Expired => 'bad',
        };
    }
}
