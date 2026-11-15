<?php

namespace App\Enums;

/**
 * Lifecycle status of a task.
 */
enum TaskStatus: string
{
    case Open = 'open';
    case InProgress = 'in_progress';
    case Done = 'done';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return __("crm.status.task.{$this->value}");
    }

    /**
     * Badge tone by the status's role in the lifecycle:
     * muted = not started, info = in progress, warn = needs attention,
     * ok = terminal success, bad = terminal failure.
     */
    public function tone(): string
    {
        return match ($this) {
            self::Open => 'muted',
            self::InProgress => 'info',
            self::Done => 'ok',
            self::Cancelled => 'bad',
        };
    }
}
