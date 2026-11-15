<?php

namespace App\Enums;

/**
 * The one optional marketing badge staff put on a product (CRM-owned, never synced from 1C).
 */
enum ProductBadge: string
{
    case Hit = 'hit';
    case New = 'new';
    case Recommended = 'recommended';

    /**
     * Shop label in the current language: shop.badges.{value}.
     */
    public function label(): string
    {
        return __("shop.badges.{$this->value}");
    }
}
