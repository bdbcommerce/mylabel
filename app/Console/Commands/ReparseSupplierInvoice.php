<?php

namespace App\Console\Commands;

use App\Models\SupplierInvoice;
use App\Services\Documents\SupplierInvoiceWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Queue an open supplier invoice from the intake group to be read from its Telegram file again (S13 part B), e.g.
 * after the Claude key was set or the reader was improved. Same rules as the admin "Read again" action.
 */
#[Signature('supplier-invoices:reparse {invoice : Invoice id or number (SINV-…)}')]
#[Description('Read a supplier invoice from its Telegram file again')]
class ReparseSupplierInvoice extends Command
{
    public function handle(SupplierInvoiceWorkflow $workflow): int
    {
        $key = trim((string) $this->argument('invoice'));
        $invoice = SupplierInvoice::query()->whereKey($key)->orWhere('number', strtoupper($key))->first();

        if ($invoice === null) {
            $this->error("Supplier invoice {$key} not found.");

            return self::FAILURE;
        }

        try {
            $workflow->requestReparse($invoice, null);
        } catch (TransitionNotAllowed $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("{$invoice->number} is queued to be read again.");

        return self::SUCCESS;
    }
}
