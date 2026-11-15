<?php

namespace App\Enums;

/**
 * Outcome recorded when a service ticket closes.
 */
enum ServiceResolution: string
{
    case Repaired = 'repaired';
    case NotRepairable = 'not_repairable';
    case DeclinedByClient = 'declined_by_client';
    case Replaced = 'replaced';
}
