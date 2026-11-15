<?php

namespace Tests\Feature\Invoices;

use App\Enums\OneCSyncType;
use App\Enums\SyncState;
use App\Jobs\PushClientInvoiceToOneC;
use App\Livewire\Crm\Integrations\OneCSync;
use App\Models\ClientInvoice;
use App\Models\Delivery;
use App\Models\IntegrationLog;
use App\Models\Order;
use App\Services\Documents\InvoiceDocument;
use App\Services\OneC\Handlers\ClientInvoicesPusher;
use App\Services\OneC\InvoiceSync;
use App\Services\OneC\OneCException;
use App\Services\Settings\CompanyDetails;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S11 spec §3.4 (invoice print / PDF) and review §6 / 1c-api.md §7e (client invoices → 1C).
 */
class InvoiceDocumentAndOneCTest extends TestCase
{
    use InvoiceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        Queue::fake();
        CompanyDetails::save(['legal_name' => '"MYLABEL TRADE" MChJ', 'tax_id' => '305123456', 'bank_name' => 'Kapitalbank', 'bank_mfo' => '01088', 'bank_account' => '20208000123456789012', 'director_name' => 'Rustam Aliyev']);
    }

    private function configure(): void
    {
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm',
            'one_c.token' => 'secret',
            'one_c.retries' => 0,
            'one_c.idempotency_header' => 'Idempotency-Key',
            'one_c.endpoints.client_invoices.method' => 'POST',
            'one_c.endpoints.client_invoices.path' => '/invoices',
            'one_c.endpoints.client_invoices.response_id_path' => 'guid',
            'one_c.endpoints.client_invoices.response_number_path' => 'number',
            'one_c.endpoints.deliveries.method' => 'POST',
            'one_c.endpoints.deliveries.path' => '/shipments',
            'one_c.endpoints.deliveries.response_id_path' => 'guid',
            'one_c.endpoints.orders.method' => 'POST',
            'one_c.endpoints.orders.path' => '/orders',
            'one_c.endpoints.orders.response_id_path' => 'guid',
        ]);
    }

    public function test_the_print_view_is_in_the_order_language_with_contract_delivery_due_date_bank_and_vat_per_line(): void
    {
        // The annual client's order follows its contact's language (ru).
        $order = $this->mixedOrder();
        $delivery = $this->deliver($order, $this->printer, 1);
        $invoice = $this->issuedInvoice($delivery);
        $this->assertSame('ru', $invoice->language);

        $this->actingAs($this->finance)->get(route('crm.invoices.print', $invoice))->assertOk()
            ->assertSee([
                __('invoice_document.title', ['number' => $invoice->number, 'date' => $invoice->issued_at->format('d.m.Y')], 'ru'),
                __('invoice_document.due', ['date' => $invoice->due_date->format('d.m.Y')], 'ru'),
                $order->salesContract->number,
                __('invoice_document.delivery_line', ['number' => $delivery->number, 'date' => $delivery->delivered_at->format('d.m.Y')], 'ru'),
                '20208000123456789012', '307654321', 'data-line-columns="n,sku,name,unit,qty,price,vat_rate,vat,sum"', '12%',
            ], false)
            ->assertDontSee([$invoice->id, 'data-watermark', __('invoices.fields.remaining', [], 'ru')], false);

        $this->workflow()->cancel($invoice, $this->finance, 'Wrong');
        $this->actingAs($this->finance)->get(route('crm.invoices.print', $invoice))->assertOk()
            ->assertSee(__('invoice_document.watermark_cancelled', [], 'ru'));
    }

    public function test_the_service_invoice_basis_and_the_pdf_file(): void
    {
        $order = $this->serviceOnlyOrder();
        $invoice = $this->workflow()->issue($this->workflow()->createForServices($order, $this->finance), $this->finance);

        $html = InvoiceDocument::inLanguage($invoice, fn (): string => view('invoice-document.print', InvoiceDocument::data($invoice))->render());
        $this->assertStringContainsString(__('invoice_document.services_line', ['number' => $order->number], 'ru'), $html);

        $this->actingAs($this->finance)->get(route('crm.invoices.pdf', $invoice))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename="'.$invoice->number.'.pdf"');
    }

    public function test_the_pdf_titles_per_language(): void
    {
        $this->assertSame('TOʻLOV UCHUN HISOB № 1, 2', __('invoice_document.title', ['number' => 1, 'date' => 2], 'uz'));
        $this->assertStringStartsWith('СЧЁТ НА ОПЛАТУ', __('invoice_document.title', [], 'ru'));
        $this->assertStringStartsWith('INVOICE', __('invoice_document.title', [], 'en'));
    }

    public function test_the_line_is_outbound_scheduled_and_quiet_when_not_configured(): void
    {
        $this->assertSame('* * * * *', OneCSyncType::ClientInvoices->schedule());
        $this->assertFalse(OneCSyncType::ClientInvoices->isConfigured());

        $invoice = $this->issuedInvoice($this->deliver($this->mixedOrder(), $this->printer, 1));

        $this->assertSame(SyncState::Pending, $invoice->sync_state);
        $this->assertTrue(OneCSyncType::ClientInvoices->hasWork());
        Queue::assertNotPushed(PushClientInvoiceToOneC::class);
        $this->assertSame('skipped', app(InvoiceSync::class)->push($invoice->id));
        $this->assertSame(0, IntegrationLog::where('operation', 'client_invoices.push')->count());

        Livewire::actingAs($this->admin)->test(OneCSync::class)->assertSee('data-sync-line="client_invoices"', false);
    }

    public function test_an_invoice_waits_for_its_delivery_and_the_run_pushes_order_and_delivery_first(): void
    {
        $order = $this->mixedOrder();
        $delivery = $this->deliver($order, $this->printer, 1);
        $invoice = $this->issuedInvoice($delivery);
        $this->assertTrue($invoice->fresh()->load('delivery')->awaitsDeliveryInOneC());

        $this->configure();
        Http::fake([
            '1c.test/hs/crm/orders' => Http::response(['guid' => 'ORD-1C']),
            '1c.test/hs/crm/shipments' => Http::response(['guid' => 'SHP-1C']),
            '1c.test/hs/crm/invoices' => Http::response(['guid' => 'INV-1C', 'number' => 'СЧ-000001']),
        ]);

        $result = app(ClientInvoicesPusher::class)->run(OneCSyncType::ClientInvoices->endpoint(), null);

        $this->assertSame(1, $result->created);
        $this->assertSame('ORD-1C', $order->fresh()->external_1c_id);
        $this->assertSame('SHP-1C', $delivery->fresh()->external_1c_id);
        $fresh = $invoice->fresh();
        $this->assertSame('INV-1C', $fresh->external_1c_id);
        $this->assertSame('СЧ-000001', $fresh->external_1c_number);
        $this->assertSame(SyncState::Synced, $fresh->sync_state);
    }

    public function test_payload_idempotency_and_sent_once(): void
    {
        $this->configure();
        $order = $this->mixedOrder();
        Order::whereKey($order->id)->update(['external_1c_id' => 'ORD-1C']);
        $delivery = $this->deliver($order, $this->printer, 2);
        Delivery::whereKey($delivery->id)->update(['external_1c_id' => 'SHP-1C', 'sync_state' => SyncState::Synced->value]);
        $invoice = $this->issuedInvoice($delivery);
        Http::fake(['1c.test/*' => Http::response(['guid' => 'INV-1', 'number' => 'СЧ-1'])]);

        $this->assertSame('created', app(InvoiceSync::class)->push($invoice->id));
        $this->assertSame('skipped', app(InvoiceSync::class)->push($invoice->id));

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($invoice, $order, $delivery): bool {
            $lines = collect($request['lines']);

            return $request->header('Idempotency-Key')[0] === "client_invoice:{$invoice->id}"
                && $request['number'] === $invoice->number
                && $request['order_external_id'] === 'ORD-1C'
                && $request['delivery_external_id'] === 'SHP-1C'
                && $request['delivery_number'] === $delivery->number
                && $request['company_tax_id'] === '307654321'
                && $request['sales_contract_number'] === $order->salesContract->number
                && $request['due_date'] === $invoice->due_date->format('Y-m-d')
                && (float) $request['total'] === (float) $invoice->total
                && $request['bank_account'] === '20208000123456789012'
                && $lines->count() === 2
                && (float) $lines->first()['qty'] === 2.0
                && ! array_key_exists('notes', $request->data());
        });
    }

    public function test_the_first_failure_is_a_1c_problem_and_cancelled_invoices_are_never_sent(): void
    {
        $this->configure();
        $order = $this->mixedOrder();
        Order::whereKey($order->id)->update(['external_1c_id' => 'ORD-1C']);
        $delivery = $this->deliver($order, $this->printer, 1);
        Delivery::whereKey($delivery->id)->update(['external_1c_id' => 'SHP-1C', 'sync_state' => SyncState::Synced->value]);
        $invoice = $this->issuedInvoice($delivery);
        Http::fake(['1c.test/*' => Http::response(['error' => 'no'], 422)]);

        try {
            app(InvoiceSync::class)->push($invoice->id);
            $this->fail('Expected a 1C error');
        } catch (OneCException) {
            $this->assertSame(SyncState::Failed, $invoice->fresh()->sync_state);
        }

        $this->assertSame(1, ClientInvoice::query()->oneCProblem()->count());

        $this->workflow()->cancel($invoice, $this->finance, 'x');
        $this->assertNull($invoice->fresh()->sync_state);
        $this->assertFalse(InvoiceSync::hasDue());
    }

    public function test_issue_dispatches_the_push_when_configured_and_a_service_invoice_waits_for_its_order(): void
    {
        $this->configure();
        $order = $this->serviceOnlyOrder();
        $invoice = $this->workflow()->issue($this->workflow()->createForServices($order, $this->finance), $this->finance);
        Queue::assertPushed(PushClientInvoiceToOneC::class, fn (PushClientInvoiceToOneC $job): bool => $job->invoiceId === $invoice->id);

        $this->assertTrue($invoice->fresh()->load('order')->awaitsOrderInOneC());
    }
}
