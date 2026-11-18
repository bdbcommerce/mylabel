<?php

namespace App\Enums;

/**
 * Why a 1C payment waits in the payments queue for finance (S11 review §2.2, E7, E8, D6). Cleared by
 * "Mark reviewed" (logged); an unknown payer clears itself once the company is found.
 */
enum PaymentReviewFlag: string
{
    case UnknownCompany = 'unknown_company';
    case ForeignCurrency = 'foreign_currency';
    case AmountChanged = 'amount_changed';
    case PayerChanged = 'payer_changed';
    case CancelledInOneC = 'cancelled_1c';
    case OtherCompanyInvoice = 'other_company_invoice';
    case NegativeCredit = 'negative_credit';
    // S12b G9: the payer has a draft / active investment agreement, or the purpose names an IA- number. Not matched,
    // not credit, until finance links it as a contribution or marks it reviewed (then it is ordinary client money).
    case InvestorPayment = 'investor_payment';

    public function label(): string
    {
        return __("crm.payment_flags.{$this->value}");
    }

    /**
     * Chip tone (spec §0): bad for cancelled in 1C and negative credit, muted for foreign currency, else warn.
     */
    public function tone(): string
    {
        return match ($this) {
            self::CancelledInOneC, self::NegativeCredit => 'bad',
            self::ForeignCurrency => 'muted',
            default => 'warn',
        };
    }
}
