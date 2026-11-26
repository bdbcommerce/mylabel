<?php

namespace App\Enums;

/**
 * A service ticket line is a spare part (a goods product: reserved, written off in 1C) or labour (a 1C service
 * product: billed, never reserved). Always derived from the product's kind (review §3), never picked by hand.
 */
enum ServiceItemKind: string
{
    case Part = 'part';
    case Labour = 'labour';

    public static function forProduct(?ProductKind $kind): self
    {
        return $kind === ProductKind::Service ? self::Labour : self::Part;
    }

    public function label(): string
    {
        return __("service.item_kinds.{$this->value}");
    }
}
