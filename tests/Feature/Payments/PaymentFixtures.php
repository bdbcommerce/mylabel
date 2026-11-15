<?php

namespace Tests\Feature\Payments;

use App\Enums\OneCSyncType;
use App\Enums\PaymentStatus;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\Payment;
use App\Services\OneC\Handlers\PaymentsImporter;
use App\Services\OneC\SyncResult;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Invoices\InvoiceFixtures;

/**
 * S11 Part B on top of the invoice fixtures: issued invoices, 1C payment records run through the real importer
 * (Http faked), and confirmed payments made directly.
 */
trait PaymentFixtures
{
    use InvoiceFixtures;

    protected function configurePayments(): void
    {
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm',
            'one_c.token' => 'secret',
            'one_c.retries' => 0,
            'one_c.endpoints.payments.method' => 'GET',
            'one_c.endpoints.payments.path' => '/payments',
        ]);
    }

    /**
     * Run the payments import with these 1C records (CRM field names).
     *
     * @param  list<array<string, mixed>>  $records
     */
    protected function import(array $records): SyncResult
    {
        $this->configurePayments();
        $this->fakeOneC($records);

        return app(PaymentsImporter::class)->run(OneCSyncType::Payments->endpoint(), null);
    }

    /** @var list<array<string, mixed>> what the faked 1C answers next */
    protected array $oneCRecords = [];

    private bool $oneCFaked = false;

    /**
     * Http::fake stubs stack (the first match wins), so one stub answers whatever was set last.
     *
     * @param  list<array<string, mixed>>  $records
     */
    protected function fakeOneC(array $records): void
    {
        $this->oneCRecords = $records;

        if (! $this->oneCFaked) {
            Http::fake(['1c.test/*' => fn () => Http::response($this->oneCRecords)]);
            $this->oneCFaked = true;
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function record(string $id, float $amount, array $overrides = []): array
    {
        return [
            'external_1c_id' => $id,
            'external_1c_number' => 'ПП-'.$id,
            'status' => 'posted',
            'company_external_id' => $this->annualClient->external_1c_id,
            'payer_tax_id' => $this->annualClient->tax_id,
            'direction' => 'incoming',
            'amount' => $amount,
            'currency' => 'UZS',
            'paid_at' => now()->toIso8601String(),
            'purpose' => 'Toʻlov',
            ...$overrides,
        ];
    }

    protected function issued(?Company $company = null, int $printers = 1): ClientInvoice
    {
        $order = $this->acceptedOrder($company ?? $this->annualClient, [[$this->printer, $printers]]);

        return $this->issuedInvoice($this->deliver($order, $this->printer, $printers));
    }

    protected function confirmedPayment(float $amount, ?Company $company = null): Payment
    {
        return Payment::factory()->confirmed()->create([
            'company_id' => ($company ?? $this->annualClient)->id,
            'amount' => $amount,
            'unallocated_amount' => $amount,
            'auto_matched_at' => now(),
        ]);
    }

    protected function paymentByOneC(string $id): Payment
    {
        return Payment::where('external_1c_id', $id)->sole();
    }

    protected function assertPaymentStatus(PaymentStatus $status, string $id): void
    {
        $this->assertSame($status, $this->paymentByOneC($id)->status);
    }
}
