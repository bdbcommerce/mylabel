<?php

namespace App\Enums;

/**
 * Lifecycle status of a refund (S11 review §2.3): requested → paid (1C's outgoing payment imported) or
 * requested → cancelled (admin / finance, reason required). No draft.
 */
enum RefundStatus: string
{
    case Requested = 'requested';
    case Paid = 'paid';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return __("crm.status.refund.{$this->value}");
    }

    /**
     * Badge tone by the status's role in the lifecycle:
     * muted = not started, info = in progress, warn = needs attention,
     * ok = terminal success, bad = terminal failure.
     */
    public function tone(): string
    {
        return match ($this) {
            self::Requested => 'info',
            self::Paid => 'ok',
            self::Cancelled => 'bad',
        };
    }
}
