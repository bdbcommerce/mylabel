<?php

namespace App\Enums;

/**
 * Fixed role of a client contact (user, 2026-10-18), shown next to the free-text position.
 */
enum ContactRole: string
{
    case Owner = 'owner';
    case Supply = 'supply';
    case Accountant = 'accountant';
    case It = 'it';
    case Other = 'other';

    public function label(): string
    {
        return __("crm.contact_roles.{$this->value}");
    }
}
