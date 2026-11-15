<?php

namespace App\Enums;

/**
 * Lifecycle status of a tender.
 */
enum TenderStatus: string
{
    case Preparing = 'preparing';
    case Submitted = 'submitted';
    case Won = 'won';
    case Lost = 'lost';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return __("crm.status.tender.{$this->value}");
    }

    /**
     * Badge tone by the status's role in the lifecycle:
     * muted = not started, info = in progress, warn = needs attention,
     * ok = terminal success, bad = terminal failure.
     */
    public function tone(): string
    {
        return match ($this) {
            self::Preparing => 'muted',
            self::Submitted => 'info',
            self::Won => 'ok',
            self::Lost => 'bad',
            self::Cancelled => 'bad',
        };
    }
}
