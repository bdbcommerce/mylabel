<?php

namespace App\Enums;

/**
 * Lifecycle status of a product.
 */
enum ProductStatus: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Archived = 'archived';

    public function label(): string
    {
        return __("crm.status.product.{$this->value}");
    }

    /**
     * Badge tone by the status's role in the lifecycle:
     * muted = not started, info = in progress, warn = needs attention,
     * ok = terminal success, bad = terminal failure.
     */
    public function tone(): string
    {
        return match ($this) {
            self::Draft => 'muted',
            self::Active => 'ok',
            self::Archived => 'muted',
        };
    }
}
