<?php

namespace App\Enums;

/**
 * What started a 1C sync run.
 */
enum SyncTrigger: string
{
    case Schedule = 'schedule';
    case Manual = 'manual';
    case Event = 'event';

    public function label(): string
    {
        return __("crm.sync.trigger.{$this->value}");
    }
}
