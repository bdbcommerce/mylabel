<?php

namespace App\Enums;

/**
 * Lifecycle of an investment agreement (S12b review §2.1, §8.4). Part A moves draft → active → ended and cancels;
 * settled, run_off and closed are reached by the settlement engine (Part B). "Waiting for activation" is a draft
 * with submitted_at (a flag, not a status). Closed is derived: no open carry items, no unapproved settlement,
 * shares paid and principal returned or rolled.
 */
enum InvestmentAgreementStatus: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Ended = 'ended';
    case Settled = 'settled';
    case RunOff = 'run_off';
    case Closed = 'closed';
    case Cancelled = 'cancelled';

    /**
     * Agreements a payment may be linked to as a contribution, and whose investor's payments the 1C import holds
     * back as "Investor payment?" (G9).
     *
     * @return list<self>
     */
    public static function acceptingContributions(): array
    {
        return [self::Draft, self::Active];
    }

    /**
     * Not finished: blocks archiving the investor (G4) and removing its investor flag.
     *
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::Draft, self::Active, self::Ended, self::Settled, self::RunOff];
    }

    public function label(): string
    {
        return __("crm.status.investment_agreement.{$this->value}");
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
            self::Active, self::Settled => 'info',
            self::Ended, self::RunOff => 'warn',
            self::Closed => 'ok',
            self::Cancelled => 'bad',
        };
    }
}
