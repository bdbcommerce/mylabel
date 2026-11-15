<?php

namespace App\Enums;

/**
 * State of a document's 1C sync (separate from its business status).
 */
enum SyncState: string
{
    case Pending = 'pending';
    case Synced = 'synced';
    case Failed = 'failed';

    public function label(): string
    {
        return __("crm.status.sync.{$this->value}");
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
            self::Synced => 'ok',
            self::Failed => 'bad',
        };
    }
}
