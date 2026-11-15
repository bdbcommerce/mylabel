<?php

namespace App\Enums;

/**
 * Company types offered in the Mini App registration form (user, 2026-10-21), each backed by a companies flag.
 */
enum CompanyType: string
{
    case Buyer = 'buyer';
    case Supplier = 'supplier';
    case Transport = 'transport';
    case Other = 'other';

    /**
     * The companies column that stores this type.
     */
    public function column(): string
    {
        return match ($this) {
            self::Buyer => 'is_client',
            self::Supplier => 'is_supplier',
            self::Transport => 'is_transport',
            self::Other => 'is_other',
        };
    }

    /**
     * The participant role a contact of such a company gets on approval (null: none; transport/other contacts have
     * no participant permissions yet).
     */
    public function participantRole(): ?string
    {
        return match ($this) {
            self::Buyer => 'customer',
            self::Supplier => 'supplier',
            default => null,
        };
    }

    public function label(?string $locale = null): string
    {
        return __("telegram.company_types.{$this->value}", [], $locale);
    }
}
