<?php

namespace Tests\Feature\Kpi;

use App\Jobs\EvaluateKpiSource;
use App\Models\ClientInvoice;
use App\Models\KpiEntry;
use App\Models\Payment;
use App\Services\Payments\PaymentAllocations;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;

/**
 * S15a helpers on top of OrderFixtures (or ServiceFixtures): every queued job is faked except the KPI evaluation, which
 * runs for real after commit (sync queue), so the tests go through the hooks exactly as production does.
 */
trait KpiFixtures
{
    protected function fakeQueueButKpi(): void
    {
        Queue::fake()->except([EvaluateKpiSource::class]);
    }

    /**
     * A confirmed 1C payment of the invoice's company (bank date $bankAt), allocated by finance to the invoice.
     */
    protected function pay(ClientInvoice $invoice, ?float $amount = null, ?CarbonInterface $bankAt = null, ?float $paymentAmount = null): Payment
    {
        $amount ??= (float) $invoice->fresh()->total - (float) $invoice->fresh()->paid_total;
        $paymentAmount ??= $amount;
        $payment = Payment::factory()->confirmed()->create([
            'company_id' => $invoice->company_id,
            'amount' => $paymentAmount,
            'unallocated_amount' => $paymentAmount,
            'auto_matched_at' => now(),
            'paid_at' => $bankAt ?? now(),
        ]);

        app(PaymentAllocations::class)->allocate($payment, $this->finance, [$invoice->id => $amount]);

        return $payment->fresh();
    }

    protected function removeAllocations(Payment $payment, string $reason = 'Notoʻgʻri hisob'): void
    {
        foreach ($payment->allocations()->active()->get() as $allocation) {
            app(PaymentAllocations::class)->remove($allocation, $this->finance, $reason);
        }
    }

    /**
     * @return Collection<int, KpiEntry>
     */
    protected function ledger(): Collection
    {
        return KpiEntry::query()->orderBy('id')->get();
    }

    /**
     * @return list<float>
     */
    protected function amounts(): array
    {
        return $this->ledger()->map(fn (KpiEntry $entry): float => (float) $entry->amount)->all();
    }
}
