<?php

namespace App\Enums;

/**
 * How the client agreed to (or refused) a paid-repair estimate (Q5): staff record it, there is no customer link.
 */
enum ServiceApprovalMethod: string
{
    case Phone = 'phone';
    case InPerson = 'in_person';
    case Written = 'written';
    case Telegram = 'telegram';

    public function label(): string
    {
        return __("service.approval_methods.{$this->value}");
    }
}
