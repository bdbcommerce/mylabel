<?php

namespace App\Enums;

/**
 * Lifecycle status of a service ticket.
 */
enum ServiceTicketStatus: string
{
    case New = 'new';
    case Diagnosing = 'diagnosing';
    case AwaitingApproval = 'awaiting_approval';
    case AwaitingParts = 'awaiting_parts';
    case InProgress = 'in_progress';
    case Ready = 'ready';
    case Closed = 'closed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return __("crm.status.service_ticket.{$this->value}");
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
            self::Diagnosing => 'info',
            self::AwaitingApproval => 'warn',
            self::AwaitingParts => 'warn',
            self::InProgress => 'info',
            self::Ready => 'info',
            self::Closed => 'ok',
            self::Cancelled => 'bad',
        };
    }
}
