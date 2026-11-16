<?php

namespace App\Enums;

/**
 * Kind of additional cost on a goods receipt (S12 Q15). Import VAT paid at customs is not an expense (it is
 * recoverable; 1C books it from the customs declaration).
 */
enum GoodsReceiptExpenseType: string
{
    case Delivery = 'delivery';
    case CustomsDuty = 'customs_duty';
    case CustomsFee = 'customs_fee';
    case Insurance = 'insurance';
    case Other = 'other';

    public function label(): string
    {
        return __("goods_receipts.expense_types.{$this->value}");
    }

    /**
     * "Other" needs a text saying what the cost is.
     */
    public function needsText(): bool
    {
        return $this === self::Other;
    }
}
