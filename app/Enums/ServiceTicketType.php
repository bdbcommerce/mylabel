<?php

namespace App\Enums;

/**
 * Kind of technical-service job.
 */
enum ServiceTicketType: string
{
    case Repair = 'repair';
    case OnSite = 'on_site';
    case PreSale = 'pre_sale';
}
