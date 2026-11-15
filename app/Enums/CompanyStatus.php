<?php

namespace App\Enums;

/**
 * Lifecycle status of a company.
 */
enum CompanyStatus: string
{
    case Active = 'active';
    case Blocked = 'blocked';

    public function label(): string
    {
        return __("crm.status.company.{$this->value}");
    }

    /**
     * Badge tone by the status's role in the lifecycle:
     * muted = not started, info = in progress, warn = needs attention,
     * ok = terminal success, bad = terminal failure.
     */
    public function tone(): string
    {
        return match ($this) {
            self::Active => 'ok',
            self::Blocked => 'bad',
        };
    }
}
