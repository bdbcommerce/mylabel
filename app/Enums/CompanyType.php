<?php

namespace App\Enums;

/**
 * Company types, each backed by a companies flag. Buyer, supplier, transport and other are offered in the Mini App
 * registration form (user, 2026-10-21) and on the company card's types card: general(). Investor (S12b G1, G2) is
 * set only with investments.manage and hidden from users without investments.view, so it is never in general().
 */
enum CompanyType: string
{
    case Buyer = 'buyer';
    case Supplier = 'supplier';
    case Transport = 'transport';
    case Other = 'other';
    case Investor = 'investor';

    /**
     * The types registration forms, the types card and Company::types() deal with: every type except Investor.
     *
     * @return list<self>
     */
    public static function general(): array
    {
        return [self::Buyer, self::Supplier, self::Transport, self::Other];
    }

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
            self::Investor => 'is_investor',
        };
    }

    /**
     * The participant role a contact of such a company gets on approval (null: none; transport/other contacts have
     * no participant permissions yet, investor contacts none until the investor cabinet, S19).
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
        if ($this === self::Investor) {
            return __('investments.investor', [], $locale);
        }

        return __("telegram.company_types.{$this->value}", [], $locale);
    }
}
