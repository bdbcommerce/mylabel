<?php

namespace App\Jobs;

use App\Jobs\Concerns\RunsOnLongQueue;
use App\Services\OneC\OneCException;
use App\Services\OneC\SupplierInvoiceSync;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Send one approved supplier invoice to 1C (SupplierInvoiceSync::push). A failure is recorded with its back-off on
 * the invoice; the every-minute "Supplier invoices → 1C" run retries it when due, so this job itself never retries.
 */
class PushSupplierInvoiceToOneC implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable, RunsOnLongQueue;

    public int $tries = 1;

    public int $uniqueFor = 3600;

    public function __construct(public string $invoiceId)
    {
        $this->onLongQueue();
    }

    public function uniqueId(): string
    {
        return $this->invoiceId;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("1c-supplier-invoice:{$this->invoiceId}"))->dontRelease()->expireAfter(300)];
    }

    public function handle(SupplierInvoiceSync $supplierInvoiceSync): void
    {
        try {
            $supplierInvoiceSync->push($this->invoiceId);
        } catch (OneCException) {
            // Recorded on the invoice and in integration_logs; retried by the scheduled Supplier invoices → 1C run.
        }
    }
}
