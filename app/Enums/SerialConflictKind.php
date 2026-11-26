<?php

namespace App\Enums;

/**
 * Why a delivery serial could not simply mark its register unit sold (review §2): it is never overwritten and never
 * blocks the courier; technical service resolves it on the unit page.
 */
enum SerialConflictKind: string
{
    // The unit is sold to / owned by another company, or already linked to an earlier sale.
    case OtherOwner = 'other_owner';
    // The unit is held for (or failed) a pre-sale test.
    case UnderTest = 'under_test';
    // The unit is on an open service ticket.
    case OpenTicket = 'open_ticket';
    case WrittenOff = 'written_off';
    case Deleted = 'deleted';

    public function label(): string
    {
        return __("service.equipment.conflicts.{$this->value}");
    }
}
