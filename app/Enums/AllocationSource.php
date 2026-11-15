<?php

namespace App\Enums;

/**
 * How a payment allocation was made: matched automatically on the 1C import, or applied by finance / admin.
 */
enum AllocationSource: string
{
    case Auto = 'auto';
    case Manual = 'manual';

    public function label(): string
    {
        return __("crm.allocation_sources.{$this->value}");
    }
}
