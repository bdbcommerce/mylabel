<?php

namespace App\Services\OneC\Handlers;

use App\Models\GoodsReceipt;

/**
 * Goods receipts to 1C once posted. 1C posts them and the stock comes back through the stock sync (stock write path, user 2026-10-15).
 */
class GoodsReceiptsPusher extends DocumentPusher
{
    protected function modelClass(): string
    {
        return GoodsReceipt::class;
    }

    protected function pushableStatuses(): array
    {
        return ['posted'];
    }

    protected function keyPrefix(): string
    {
        return 'goods_receipt';
    }
}
