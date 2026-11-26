<?php

namespace App\Enums;

/**
 * Who pays for a service ticket. Contract stays in the enum but is never offered or set in S14 (R10: no service
 * contracts yet).
 */
enum ServiceBilling: string
{
    case Warranty = 'warranty';
    case Paid = 'paid';
    case Contract = 'contract';
    case Internal = 'internal';

    public function label(): string
    {
        return __("service.billing.{$this->value}");
    }

    /**
     * Warranty and internal work is never billed to the client: every line is non-billable (C6).
     */
    public function billsClient(): bool
    {
        return $this === self::Paid;
    }

    /**
     * The billing types staff may choose in S14.
     *
     * @return list<self>
     */
    public static function selectable(): array
    {
        return [self::Warranty, self::Paid, self::Internal];
    }
}
