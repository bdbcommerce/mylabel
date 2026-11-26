<?php

namespace App\Enums;

/**
 * Outcome recorded when the work on a service ticket is done. Pre-sale tests use repaired = "Test passed" and
 * not_repairable = "Test failed" (review §1.3, no new values).
 */
enum ServiceResolution: string
{
    case Repaired = 'repaired';
    case NotRepairable = 'not_repairable';
    case DeclinedByClient = 'declined_by_client';
    case Replaced = 'replaced';

    public function label(?ServiceTicketType $type = null): string
    {
        if ($type === ServiceTicketType::PreSale && in_array($this, [self::Repaired, self::NotRepairable], true)) {
            return __('service.resolutions.'.($this === self::Repaired ? 'test_passed' : 'test_failed'));
        }

        return __("service.resolutions.{$this->value}");
    }
}
