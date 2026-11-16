<?php

namespace App\Services\OneC\Handlers;

use App\Models\SupplierInvoice;

/**
 * Supplier invoices to 1C once finance approves them, then their status changes. CRM → 1C (`.claude/integrations/1c-api.md` §8).
 */
class SupplierInvoicesPusher extends DocumentPusher
{
    protected function modelClass(): string
    {
        return SupplierInvoice::class;
    }

    protected function pushableStatuses(): array
    {
        return ['approved', 'partially_paid', 'paid'];
    }

    protected function keyPrefix(): string
    {
        return 'supplier_invoice';
    }
}
