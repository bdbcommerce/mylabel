<?php

namespace App\Enums;

/**
 * Kind of technical-service job (Q2): workshop repair, on-site visit or pre-sale testing.
 */
enum ServiceTicketType: string
{
    case Repair = 'repair';
    case OnSite = 'on_site';
    case PreSale = 'pre_sale';

    public function label(): string
    {
        return __("service.types.{$this->value}");
    }
}
