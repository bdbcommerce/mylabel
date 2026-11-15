<?php

namespace App\Enums;

/**
 * Lifecycle status of a goods receipt.
 */
enum GoodsReceiptStatus: string
{
    case Draft = 'draft';
    case Posted = 'posted';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return __("crm.status.goods_receipt.{$this->value}");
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
            self::Posted => 'ok',
            self::Cancelled => 'bad',
        };
    }
}
