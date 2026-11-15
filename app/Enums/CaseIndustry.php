<?php

namespace App\Enums;

/**
 * Fixed industry list of a client case (S6, user 2026-11-04): feeds the industry filter of the shop's Cases page.
 */
enum CaseIndustry: string
{
    case Retail = 'retail';
    case Warehouse = 'warehouse';
    case Pharmacy = 'pharmacy';
    case Manufacturing = 'manufacturing';
    case Logistics = 'logistics';
    case Other = 'other';

    public function label(): string
    {
        return __("cms.posts.industries.{$this->value}");
    }
}
