<?php

namespace App\Enums;

/**
 * Lifecycle status of an integration call.
 */
enum IntegrationLogStatus: string
{
    case Pending = 'pending';
    case Success = 'success';
    case Failed = 'failed';
    case Retrying = 'retrying';

    public function label(): string
    {
        return __("crm.status.integration.{$this->value}");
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
            self::Success => 'ok',
            self::Failed => 'bad',
            self::Retrying => 'warn',
        };
    }
}
