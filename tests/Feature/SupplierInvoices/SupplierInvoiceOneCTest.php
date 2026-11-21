<?php

namespace Tests\Feature\SupplierInvoices;

use App\Enums\OneCSyncType;
use App\Enums\SyncState;
use App\Jobs\PushSupplierInvoiceToOneC;
use App\Models\IntegrationLog;
use App\Models\SupplierInvoice;
use App\Services\OneC\Handlers\SupplierInvoicesPusher;
use App\Services\OneC\OneCException;
use App\Services\OneC\SupplierInvoiceSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * S13: an approved supplier invoice goes to 1C once (supplier_invoice:{id}) after its PO and posted receipts; payments,
 * reopen and reject are never sent; nothing internal is in the payload.
 */
class SupplierInvoiceOneCTest extends TestCase
{
    use RefreshDatabase, SupplierInvoiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupplierInvoices();
        Queue::fake();
    }

    private function configure(): void
    {
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm',
            'one_c.token' => 'secret',
            'one_c.retries' => 0,
            'one_c.idempotency_header' => 'Idempotency-Key',
            'one_c.endpoints.purchase_orders.method' => 'POST',
            'one_c.endpoints.purchase_orders.path' => '/purchase-orders',
            'one_c.endpoints.purchase_orders.response_id_path' => 'guid',
            'one_c.endpoints.goods_receipts.method' => 'POST',
            'one_c.endpoints.goods_receipts.path' => '/receipts',
            'one_c.endpoints.goods_receipts.response_id_path' => 'guid',
            'one_c.endpoints.supplier_invoices.method' => 'POST',
            'one_c.endpoints.supplier_invoices.path' => '/supplier-invoices',
            'one_c.endpoints.supplier_invoices.response_id_path' => 'guid',
            'one_c.endpoints.supplier_invoices.response_number_path' => 'number',
        ]);
    }

    private function approved(): SupplierInvoice
    {
        $po = $this->receivedPo();
        $invoice = $this->keyedIn($po, [[1, 100, 1_000_000]], ['notes' => 'Ichki: chegirma soʻraldi']);

        return $this->invoices()->approve($this->invoices()->confirmMatch($invoice, $this->purchaser), $this->finance);
    }

    public function test_the_line_runs_every_minute_while_due_and_waits_quietly_unconfigured(): void
    {
        $this->assertSame('* * * * *', OneCSyncType::SupplierInvoices->schedule());
        $this->assertSame('supplier_invoices.push', OneCSyncType::SupplierInvoices->displayOperation());
        $this->assertSame(SupplierInvoicesPusher::class, OneCSyncType::SupplierInvoices->handler());

        $invoice = $this->approved();

        $this->assertSame(SyncState::Pending, $invoice->sync_state);
        $this->assertTrue(SupplierInvoiceSync::hasDue());
        Queue::assertNotPushed(PushSupplierInvoiceToOneC::class);
        $this->assertSame('skipped', app(SupplierInvoiceSync::class)->push($invoice->id));
        $this->assertSame(0, IntegrationLog::count());
    }

    public function test_it_pushes_the_po_and_receipt_first_then_itself_once(): void
    {
        $this->configure();
        Http::fake([
            '1c.test/hs/crm/purchase-orders' => Http::response(['guid' => 'po-1c']),
            '1c.test/hs/crm/receipts' => Http::response(['guid' => 'gr-1c']),
            '1c.test/hs/crm/supplier-invoices' => Http::response(['guid' => 'sinv-1c', 'number' => 'ПС-77']),
        ]);

        $invoice = $this->approved();
        Queue::assertPushed(PushSupplierInvoiceToOneC::class);

        $this->assertSame('created', app(SupplierInvoiceSync::class)->push($invoice->id));
        $invoice->refresh();
        $this->assertSame(['sinv-1c', 'ПС-77', SyncState::Synced], [$invoice->external_1c_id, $invoice->external_1c_number, $invoice->sync_state]);

        $sent = collect(Http::recorded())->map(fn (array $pair): Request => $pair[0]);
        $this->assertSame(['/hs/crm/purchase-orders', '/hs/crm/receipts', '/hs/crm/supplier-invoices'], $sent->map(fn (Request $request): string => parse_url($request->url(), PHP_URL_PATH))->all());
        $payload = $sent->last()->data();
        $this->assertSame("supplier_invoice:{$invoice->id}", $sent->last()->header('Idempotency-Key')[0]);
        $this->assertSame(['po-1c'], $payload['purchase_order_external_ids']);
        $this->assertSame(['gr-1c'], $payload['goods_receipt_external_ids']);
        $this->assertSame('1452', $payload['supplier_number']);
        $this->assertSame([1000000.0, 'goods'], [$payload['lines'][0]['line_total'], $payload['lines'][0]['line_type']]);
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('chegirma', $encoded, 'Notes are never sent.');
        $this->assertStringNotContainsString('telegram', $encoded);

        $this->assertSame('skipped', app(SupplierInvoiceSync::class)->push($invoice->id), 'Sent once, never updated.');
        $this->assertFalse(SupplierInvoiceSync::hasDue());
    }

    public function test_a_failure_is_a_1c_problem_with_back_off_and_the_run_retries_it(): void
    {
        $this->configure();
        Http::fake([
            '1c.test/hs/crm/purchase-orders' => Http::response(['guid' => 'po-1c']),
            '1c.test/hs/crm/receipts' => Http::response(['guid' => 'gr-1c']),
            '1c.test/hs/crm/supplier-invoices' => Http::response(['error' => 'bad'], 422),
        ]);
        $invoice = $this->approved();

        try {
            app(SupplierInvoiceSync::class)->push($invoice->id);
            $this->fail('A 422 is thrown after recording.');
        } catch (OneCException) {
        }

        $invoice->refresh();
        $this->assertSame(SyncState::Failed, $invoice->sync_state);
        $this->assertTrue($invoice->sync_next_attempt_at->isFuture());
        $this->assertFalse(SupplierInvoiceSync::hasDue());

        SupplierInvoiceSync::retryAllNow();
        $result = app(SupplierInvoicesPusher::class)->run(OneCSyncType::SupplierInvoices->endpoint(), null);
        $this->assertSame(1, $result->failed);
    }
}
