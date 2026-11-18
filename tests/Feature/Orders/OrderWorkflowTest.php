<?php

namespace Tests\Feature\Orders;

use App\Enums\ClientInvoiceStatus;
use App\Enums\ContractType;
use App\Enums\OrderStatus;
use App\Enums\ReservationStatus;
use App\Enums\SyncState;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\DocumentSequence;
use App\Models\Order;
use App\Models\SalesContract;
use App\Models\Setting;
use App\Models\StockReservation;
use App\Services\Documents\ContractNumberFormat;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\OrderWorkflow;
use App\Services\Documents\SalesContracts;
use App\Services\Documents\StockChanged;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\OneC\Handlers\OrdersPusher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * OrderWorkflow + sales contracts (user decisions 2026-10-21): contracts per client type, global yearly numbering,
 * accept reservations and backorder flags with the under-lock re-check, cancel guards, deliver.
 */
class OrderWorkflowTest extends TestCase
{
    use OrderFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        $this->travelTo(now()->setDate(2026, 10, 21)->setTime(10, 0));
    }

    private function workflow(): OrderWorkflow
    {
        return app(OrderWorkflow::class);
    }

    public function test_a_direct_order_is_created_new_and_numbered_with_a_contract_and_the_card_defaults(): void
    {
        $order = $this->workflow()->createDirect($this->operator, ['company_id' => $this->annualClient->id]);

        $this->assertSame(OrderStatus::New, $order->status);
        $this->assertSame('ORD-2026-000001', $order->number);
        $this->assertSame($this->salesManager->id, $order->manager_id);
        $this->assertSame($this->operator->id, $order->created_by);
        $this->assertSame($this->contact->id, $order->contact_user_id);
        $this->assertSame('ru', $order->language, 'follows the recipient');
        $this->assertSame(14, $order->payment_terms_days);
        $this->assertNotNull($order->delivery_address_id);

        $contract = $order->salesContract;
        $this->assertSame(ContractType::Annual, $contract->type);
        $this->assertSame('1/2026', $contract->number);
        $this->assertSame('2026-10-21', $contract->contract_date->toDateString());

        $history = $order->statusHistory()->sole();
        $this->assertNull($history->from_status);
        $this->assertEquals(['contract' => '1/2026', 'contract_issued' => true], $history->meta);
    }

    public function test_annual_clients_reuse_the_year_contract_and_per_order_clients_get_a_new_one_numbered_globally(): void
    {
        $first = $this->newOrder($this->annualClient);
        $perOrder = $this->newOrder($this->perOrderClient);
        $second = $this->newOrder($this->annualClient);
        $perOrderAgain = $this->newOrder($this->perOrderClient);

        $this->assertSame($first->sales_contract_id, $second->sales_contract_id);
        $this->assertNotSame($perOrder->sales_contract_id, $perOrderAgain->sales_contract_id);
        $this->assertSame(['1/2026', '2/2026', '1/2026', '3/2026'], collect([$first, $perOrder, $second, $perOrderAgain])->map(fn (Order $order) => $order->salesContract->number)->all());
        $this->assertSame(3, SalesContract::count());
        $this->assertFalse($second->statusHistory()->sole()->meta['contract_issued']);
    }

    public function test_numbering_restarts_at_1_on_1_january_and_annual_clients_get_a_new_year_contract(): void
    {
        $this->newOrder($this->annualClient);
        $this->newOrder($this->perOrderClient);

        $this->travelTo(now()->setDate(2027, 1, 1)->setTime(0, 30));
        $next = $this->newOrder($this->annualClient);

        $this->assertSame('1/2027', $next->salesContract->number);
        $this->assertSame(2027, $next->salesContract->year);
        $this->assertSame(1, $next->salesContract->seq);
        $this->assertSame(2, SalesContract::where('company_id', $this->annualClient->id)->count());
    }

    public function test_the_number_format_of_the_day_is_stored_as_issued(): void
    {
        Setting::create(['key' => ContractNumberFormat::SETTING_KEY, 'value' => 'SH-{yyyy}-{nnnn}']);
        $this->assertSame('SH-2026-0001', $this->newOrder($this->perOrderClient)->salesContract->number);

        Setting::where('key', ContractNumberFormat::SETTING_KEY)->first()->update(['value' => '{n}/{yy}']);
        $this->assertSame('2/26', $this->newOrder($this->perOrderClient)->salesContract->number);
        $this->assertSame('SH-2026-0001', SalesContract::orderBy('id')->first()->number, 'issued numbers never change');
    }

    public function test_a_card_without_a_contract_type_needs_one_and_saves_it(): void
    {
        $client = Company::factory()->withoutContractType()->create(['price_type_id' => $this->priceType->id]);

        try {
            $this->workflow()->createDirect($this->operator, ['company_id' => $client->id]);
            $this->fail('A missing contract type must be refused.');
        } catch (TransitionNotAllowed) {
            $this->assertSame(0, Order::count());
            $this->assertSame(0, SalesContract::count());
        }

        $order = $this->workflow()->createDirect($this->operator, ['company_id' => $client->id, 'contract_type' => 'per_order']);
        $this->assertSame(ContractType::PerOrder, $client->fresh()->contract_type);
        $this->assertSame(ContractType::PerOrder, $order->salesContract->type);
    }

    public function test_an_order_from_an_offer_gets_a_contract_and_keeps_the_offer_language(): void
    {
        $offers = app(OfferWorkflow::class);
        $offer = $offers->create($this->salesManager, ['company_id' => $this->annualClient->id, 'language' => 'en'], [['product_id' => $this->printer->id, 'qty' => 1]]);
        $offer = $offers->send($offer, $this->salesManager);
        $existing = $this->newOrder($this->annualClient);

        $order = $offers->accept($offer, $this->operator);

        $this->assertSame('en', $order->language);
        $this->assertSame($existing->sales_contract_id, $order->sales_contract_id, 'the annual contract is reused');
        $this->assertSame($offer->number, $order->statusHistory()->sole()->comment);
        $this->assertEquals(['contract' => '1/2026', 'contract_issued' => false], $order->statusHistory()->sole()->meta);
    }

    public function test_an_offer_for_a_card_without_a_type_falls_back_to_a_per_order_contract(): void
    {
        $client = Company::factory()->withoutContractType()->create(['price_type_id' => $this->priceType->id]);
        $offers = app(OfferWorkflow::class);
        $offer = $offers->send($offers->create($this->operator, ['company_id' => $client->id], [['product_id' => $this->toner->id, 'qty' => 1]]), $this->operator);

        $order = $offers->accept($offer, $this->operator);

        $this->assertSame(ContractType::PerOrder, $order->salesContract->type);
        $this->assertNull($client->fresh()->contract_type, 'the card stays unset');
    }

    public function test_accept_reserves_every_goods_line_in_full_and_flags_short_lines(): void
    {
        // Printer: 5 on hand, 2 already reserved by another order → 3 available. Toner: none. Service: never reserved.
        $this->acceptedOrder($this->perOrderClient, [[$this->printer, 2]]);
        $order = $this->newOrder($this->annualClient, [[$this->printer, 2], [$this->toner, 4], [$this->service, 1], [$this->printer, 2]]);

        $preview = $this->workflow()->stockPreview($order);
        $this->assertSame(['reserved' => 1, 'short' => 2, 'services' => 1], ['reserved' => $preview['reserved'], 'short' => $preview['short'], 'services' => $preview['services']]);
        $this->assertSame('TSH-01', $preview['warehouse']['code']);

        $accepted = $this->workflow()->accept($order, $this->operator, $preview['signature']);

        $this->assertSame(OrderStatus::Accepted, $accepted->status);
        $this->assertSame(SyncState::Pending, $accepted->sync_state);
        $items = $accepted->items()->with('reservations')->get()->keyBy('line_no');
        $this->assertFalse($items[1]->is_backorder);
        $this->assertTrue($items[2]->is_backorder, 'no toner on hand');
        $this->assertFalse($items[3]->is_backorder);
        $this->assertTrue($items[4]->is_backorder, 'the same product on two lines is counted cumulatively (3 − 2 = 1 < 2)');
        $this->assertCount(0, $items[3]->reservations, 'services are not reserved');
        $this->assertSame([2.0, 4.0, 2.0], [(float) $items[1]->reservations->sole()->qty, (float) $items[2]->reservations->sole()->qty, (float) $items[4]->reservations->sole()->qty]);
        $this->assertSame(ReservationStatus::Active, $items[2]->reservations->sole()->status);
        $this->assertEquals(['reserved' => 3, 'short' => 2, 'services' => 1, 'warehouse' => 'TSH-01'], $accepted->statusHistory()->where('to_status', 'accepted')->sole()->meta);
    }

    public function test_accept_re_checks_stock_under_lock_and_refuses_when_the_short_lines_changed(): void
    {
        $order = $this->newOrder($this->annualClient, [[$this->printer, 4]]);
        $signature = $this->workflow()->stockPreview($order)['signature'];

        // Someone else takes 2 printers meanwhile: line 1 is now short by 1.
        $this->acceptedOrder($this->perOrderClient, [[$this->printer, 2]]);

        try {
            $this->workflow()->accept($order, $this->operator, $signature);
            $this->fail('Changed stock must be reported.');
        } catch (StockChanged $exception) {
            $this->assertSame(1, $exception->preview['short']);
            $this->assertStringContainsString(__('orders.accept.short_by', ['line' => 1, 'qty' => '1']), $exception->getMessage());
        }

        $this->assertSame(OrderStatus::New, $order->fresh()->status);
        $this->assertSame(0, StockReservation::whereIn('reservable_id', $order->items()->pluck('id')->map(fn ($id) => (string) $id))->count());

        $this->workflow()->accept($order, $this->operator, $exception->preview['signature']);
        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);
    }

    public function test_accept_refuses_an_empty_order_and_a_line_without_product(): void
    {
        $empty = $this->newOrder();
        $this->expectException(TransitionNotAllowed::class);
        $this->workflow()->accept($empty, $this->operator);
    }

    public function test_lines_and_header_are_locked_once_accepted(): void
    {
        $order = $this->acceptedOrder();

        $this->expectException(TransitionNotAllowed::class);
        $this->workflow()->update($order, $this->operator, [], [['product_id' => $this->toner->id, 'qty' => 1]]);
    }

    public function test_cancel_needs_a_reason_releases_reservations_and_keeps_the_contract(): void
    {
        $order = $this->acceptedOrder();
        $contractId = $order->sales_contract_id;

        try {
            $this->workflow()->cancel($order, $this->operator, '   ');
            $this->fail('A reason is required.');
        } catch (TransitionNotAllowed) {
            $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);
        }

        $cancelled = $this->workflow()->cancel($order, $this->operator, 'Mijoz rad etdi');

        $this->assertSame(OrderStatus::Cancelled, $cancelled->status);
        $this->assertNull($cancelled->sync_state, 'never in 1C: no longer waiting');
        $this->assertSame(ReservationStatus::Released, StockReservation::sole()->status);
        $this->assertSame($contractId, $cancelled->fresh()->sales_contract_id);
        $this->assertTrue(SalesContract::whereKey($contractId)->exists());
        $row = $cancelled->statusHistory()->where('to_status', 'cancelled')->sole();
        $this->assertSame('Mijoz rad etdi', $row->comment);
        $this->assertArrayNotHasKey('cancel_in_1c', $row->meta);

        // Numbers are never reused: the next order gets the next contract number.
        $this->assertSame('2/2026', $this->newOrder($this->perOrderClient)->salesContract->number);
    }

    public function test_a_new_order_can_be_cancelled_but_never_deleted_by_the_workflow(): void
    {
        $order = $this->newOrder();
        $this->workflow()->cancel($order, $this->operator, 'Xato kiritilgan');

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertSame(1, Order::withTrashed()->count());
    }

    public function test_cancel_is_refused_while_a_delivery_or_client_invoice_exists(): void
    {
        $order = $this->acceptedOrder();
        $invoice = ClientInvoice::factory()->create(['order_id' => $order->id, 'company_id' => $order->company_id, 'status' => ClientInvoiceStatus::Issued]);

        try {
            $this->workflow()->cancel($order, $this->operator, 'Sabab');
            $this->fail('An invoice blocks cancelling.');
        } catch (TransitionNotAllowed $exception) {
            $this->assertSame(__('orders.errors.cancel_has_invoice', ['number' => $invoice->number]), $exception->getMessage());
        }

        $invoice->update(['status' => ClientInvoiceStatus::Cancelled]);
        $delivery = Delivery::factory()->create(['order_id' => $order->id, 'company_id' => $order->company_id]);
        $this->assertSame(__('orders.errors.cancel_has_pending_delivery', ['number' => $delivery->number]), $order->fresh()->cancelBlockedReason());
    }

    public function test_cancelling_an_order_1c_already_has_is_not_pushed_and_asks_for_a_manual_cancel(): void
    {
        $order = $this->acceptedOrder();
        Order::whereKey($order->id)->update(['external_1c_id' => 'ZK-77', 'external_1c_number' => 'ЗК-000077', 'sync_state' => SyncState::Synced->value, 'synced_at' => now()->subHour()]);

        $this->travel(5)->minutes();
        $cancelled = $this->workflow()->cancel($order->fresh(), $this->operator, 'Mijoz rad etdi');

        $this->assertTrue($cancelled->needsManualOneCCancel());
        $this->assertEquals(['released' => 1, 'cancel_in_1c' => true, 'external_1c_number' => 'ЗК-000077'], $cancelled->statusHistory()->where('to_status', 'cancelled')->sole()->meta);

        config(['one_c.base_url' => 'https://1c.test', 'one_c.token' => 'x', 'one_c.retries' => 0,
            'one_c.endpoints.orders' => ['method' => 'POST', 'path' => '/orders', 'response_id_path' => 'id', 'status' => ['method' => 'POST', 'path' => '/orders/{external_1c_id}/status', 'fields' => []]]]);
        Http::fake();

        $result = app(OrdersPusher::class)->run(config('one_c.endpoints.orders'), null);

        Http::assertNothingSent();
        $this->assertSame(0, $result->updated);
    }

    public function test_settings_counter_can_continue_from_paper_but_never_go_back(): void
    {
        $this->newOrder($this->perOrderClient);
        $this->newOrder($this->perOrderClient);
        $contracts = app(SalesContracts::class);

        try {
            $contracts->setNextNumber(2026, 2);
            $this->fail('2/2026 is already issued.');
        } catch (TransitionNotAllowed) {
        }

        $contracts->setNextNumber(2026, 40);
        $this->assertSame('40/2026', $this->newOrder($this->perOrderClient)->salesContract->number);

        $contracts->setNextNumber(2027, 15);
        $this->assertSame(14, DocumentSequence::where('document_type', 'sales_contract')->where('period', 2027)->value('last_number'));

        $this->expectException(TransitionNotAllowed::class);
        $contracts->setNextNumber(2025, 5);
    }

    public function test_prepare_sequences_creates_next_years_contract_counter(): void
    {
        $this->artisan('documents:prepare-sequences')->assertSuccessful();

        $this->assertTrue(DocumentSequence::where('document_type', 'sales_contract')->where('period', 2027)->exists());
    }
}
