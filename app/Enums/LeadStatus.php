<?php

namespace App\Enums;

/**
 * Lifecycle status of a lead.
 */
enum LeadStatus: string
{
    case New = 'new';
    case InProgress = 'in_progress';
    case Converted = 'converted';
    case Lost = 'lost';

    public function label(): string
    {
        return __("crm.status.lead.{$this->value}");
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
            self::InProgress => 'info',
            self::Converted => 'ok',
            self::Lost => 'bad',
        };
    }
}
