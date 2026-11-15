<?php

namespace App\Enums;

/**
 * Why a Mini App registration was rejected (telegram-intake mockup, screen 3). Each reason prefills the message the
 * person gets, in their language; "Other" starts empty. Staff can edit the message; it is sent as written.
 */
enum RegistrationRejectReason: string
{
    case Verify = 'verify';
    case NotBusiness = 'not_business';
    case Duplicate = 'duplicate';
    case Other = 'other';

    /**
     * The staff-facing label.
     */
    public function label(?string $locale = null): string
    {
        return __("crm.registrations.reject_reasons.{$this->value}", [], $locale);
    }

    /**
     * The prefilled message for the person, in their language ('' for Other).
     */
    public function template(string $locale): string
    {
        return $this === self::Other ? '' : __("telegram.registration_rejection.{$this->value}", [], $locale);
    }
}
