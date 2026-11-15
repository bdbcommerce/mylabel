<?php

namespace App\Enums;

/**
 * Where a company registration came from: the Telegram Mini App form, or a storefront Quote List request by an
 * unknown visitor (S4, user 2026-10-31).
 */
enum RegistrationSource: string
{
    case MiniApp = 'mini_app';
    case Website = 'website';

    public function label(): string
    {
        return __("website.crm.registration_source.{$this->value}");
    }
}
