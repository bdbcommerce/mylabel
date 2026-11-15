<?php

namespace App\Enums;

/**
 * Review state of a Mini App registration (company_registrations.status) and of the company it created
 * (companies.registration_status; companies made in the CRM or imported from 1C are approved).
 */
enum RegistrationStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function label(): string
    {
        return __("crm.status.registration.{$this->value}");
    }

    /**
     * Badge tone by the status's role in the lifecycle:
     * muted = not started, info = in progress, warn = needs attention,
     * ok = terminal success, bad = terminal failure.
     */
    public function tone(): string
    {
        return match ($this) {
            self::Pending => 'warn',
            self::Approved => 'ok',
            self::Rejected => 'bad',
        };
    }
}
