<?php

namespace App\Services\OneC\Handlers;

use App\Models\PurchaseOrder;

/**
 * Purchase orders to 1C once approved, then their status changes. Direction is TODO in the template (assumed CRM to 1C).
 */
class PurchaseOrdersPusher extends DocumentPusher
{
    protected function modelClass(): string
    {
        return PurchaseOrder::class;
    }

    protected function pushableStatuses(): array
    {
        return ['approved', 'sent', 'partially_received', 'received', 'closed'];
    }

    protected function keyPrefix(): string
    {
        return 'purchase_order';
    }
}
