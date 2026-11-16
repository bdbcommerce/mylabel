<?php

namespace App\Enums;

/**
 * Why part of a receipt line arrived but was refused (S12 G17): not taken into stock, not sent to 1C.
 */
enum GoodsReceiptRejectReason: string
{
    case Damaged = 'damaged';
    case WrongItem = 'wrong_item';
    case NotOrdered = 'not_ordered';
    case Other = 'other';

    public function label(): string
    {
        return __("goods_receipts.reject_reasons.{$this->value}");
    }

    /**
     * "Other" needs the free text to say what happened.
     */
    public function needsText(): bool
    {
        return $this === self::Other;
    }
}
