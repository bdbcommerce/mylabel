<?php

namespace App\Enums;

/**
 * Why a tender was lost (S15 Q3): a fixed list plus "other" with a required text. "Deadline missed" is offered only
 * while the tender is still preparing (review §1.4).
 */
enum TenderLostReason: string
{
    case Price = 'price';
    case Specs = 'specs';
    case Documents = 'documents';
    case DeadlineMissed = 'deadline_missed';
    case Other = 'other';

    public function label(): string
    {
        return __("tenders.lost_reasons.{$this->value}");
    }
}
