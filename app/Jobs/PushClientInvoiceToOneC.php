<?php

namespace App\Jobs;

use App\Jobs\Concerns\RunsOnLongQueue;
use App\Services\OneC\InvoiceSync;
use App\Services\OneC\OneCException;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Send one issued client invoice to 1C (InvoiceSync::push). A failure is recorded with its back-off on
 * the invoice; the every-minute "Client invoices → 1C" run retries it when due, so this job itself never retries.
 */
class PushClientInvoiceToOneC implements ShouldBeUniqueUntilProcessing, ShouldQueue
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
        return [(new WithoutOverlapping("1c-client-invoice:{$this->invoiceId}"))->dontRelease()->expireAfter(300)];
    }

    public function handle(InvoiceSync $invoiceSync): void
    {
        try {
            $invoiceSync->push($this->invoiceId);
        } catch (OneCException) {
            // Recorded on the invoice and in integration_logs; retried by the scheduled Client invoices → 1C run.
        }
    }
}
