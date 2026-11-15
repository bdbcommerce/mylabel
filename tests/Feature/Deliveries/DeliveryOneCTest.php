<?php

namespace Tests\Feature\Deliveries;

use App\Enums\IntegrationSystem;
use App\Enums\OneCSyncType;
use App\Enums\SyncState;
use App\Jobs\PushDeliveryToOneC;
use App\Livewire\Crm\Integrations\OneCSync;
use App\Models\Delivery;
use App\Models\DocumentSequence;
use App\Models\IntegrationLog;
use App\Models\Order;
use App\Models\StockBalance;
use App\Models\SyncCursor;
use App\Services\Documents\DeliveryWorkflow;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\OrderWorkflow;
use App\Services\OneC\DeliverySync;
use App\Services\OneC\Handlers\DeliveriesPusher;
use App\Services\OneC\Handlers\OrdersPusher;
use App\Services\OneC\OneCException;
use App\Services\Pricing\StockAvailability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Orders\OrderFixtures;
use Tests\TestCase;

class DeliveryOneCTest extends TestCase
{
    use OrderFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
    }

    private function configure(bool $orders = true): void
    {
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm',
            'one_c.token' => 'secret',
            'one_c.retries' => 0,
            'one_c.idempotency_header' => 'Idempotency-Key',
            'one_c.endpoints.deliveries.method' => 'POST',
            'one_c.endpoints.deliveries.path' => '/shipments',
            'one_c.endpoints.deliveries.response_id_path' => 'guid',
            'one_c.endpoints.deliveries.response_number_path' => 'number',
        ]);

        if ($orders) {
            config([
                'one_c.endpoints.orders.method' => 'POST',
                'one_c.endpoints.orders.path' => '/orders',
                'one_c.endpoints.orders.response_id_path' => 'guid',
            ]);
        }
    }

    private function completed(Order $order, float $qty, ?float $accepted = null): Delivery
    {
        $workflow = app(DeliveryWorkflow::class);
        $delivery = $workflow->create($order->fresh(), $this->operator, ['lines' => [['order_item_id' => $order->items()->value('id'), 'qty' => $qty]], 'tracking_no' => 'T-1'])['delivery'];
        $item = $delivery->items->sole();

        return $workflow->complete($delivery, $this->operator, ['recipient_name' => 'Dilshod', 'accepted' => [$item->id => $accepted ?? $qty]]
            + ($accepted !== null && $accepted < $qty ? ['reason_code' => 'damaged'] : []));
    }

    public function test_the_shipments_line_is_outbound_scheduled_while_due_and_quiet_when_not_configured(): void
    {
        Queue::fake();
        $this->assertSame('* * * * *', OneCSyncType::Deliveries->schedule());
        $this->assertFalse(OneCSyncType::Deliveries->isConfigured());

        $delivery = $this->completed($this->acceptedOrder(null, [[$this->printer, 2]]), 2);

        $this->assertSame(SyncState::Pending, $delivery->sync_state);
        $this->assertTrue(OneCSyncType::Deliveries->hasWork());
        Queue::assertNotPushed(PushDeliveryToOneC::class);
        $this->assertSame('skipped', app(DeliverySync::class)->push($delivery->id));
        $this->assertSame(0, IntegrationLog::count());

        Livewire::actingAs($this->admin)->test(OneCSync::class)->assertSee('data-sync-line="deliveries"', false);
    }

    public function test_a_shipment_waits_for_its_order_and_the_run_pushes_the_order_first(): void
    {
        $this->configure(orders: false);
        Queue::fake();
        $order = $this->acceptedOrder(null, [[$this->printer, 2]]);
        $delivery = $this->completed($order, 2);
        Queue::assertPushed(PushDeliveryToOneC::class);
        Http::fake([
            '1c.test/hs/crm/orders' => Http::response(['guid' => 'ORD-1C']),
            '1c.test/hs/crm/shipments' => Http::response(['guid' => 'SHP-1C', 'number' => 'РТ-000001']),
        ]);

        $this->assertSame('skipped', app(DeliverySync::class)->push($delivery->id));
        Http::assertNothingSent();
        $fresh = $delivery->fresh()->load('order');
        $this->assertSame(SyncState::Pending, $fresh->sync_state);
        $this->assertTrue($fresh->awaitsOrderInOneC());
        $this->assertEqualsWithDelta(now()->addMinute()->timestamp, $fresh->sync_next_attempt_at->timestamp, 2);

        $this->configure();
        $this->travel(2)->minutes();
        $result = app(DeliveriesPusher::class)->run(OneCSyncType::Deliveries->endpoint(), null);

        $this->assertSame(1, $result->created);
        $this->assertSame('ORD-1C', $order->fresh()->external_1c_id);
        $this->assertSame('SHP-1C', $delivery->fresh()->external_1c_id);
        $this->assertSame(SyncState::Synced, $delivery->fresh()->sync_state);
    }

    public function test_payload_idempotency_and_sent_once(): void
    {
        $this->configure();
        Queue::fake();
        $order = $this->acceptedOrder(null, [[$this->printer, 3]]);
        Order::whereKey($order->id)->update(['external_1c_id' => 'ORD-1C']);
        $delivery = $this->completed($order, 3, 2);
        Http::fake(['1c.test/*' => Http::response(['guid' => 'SHP-1', 'number' => 'РТ-1'])]);

        $this->assertSame('created', app(DeliverySync::class)->push($delivery->id));
        $this->assertSame('skipped', app(DeliverySync::class)->push($delivery->id));

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($delivery, $order): bool {
            $line = $request['lines'][0];

            return $request->header('Idempotency-Key')[0] === "delivery:{$delivery->id}"
                && $request['number'] === $delivery->number
                && $request['order_external_id'] === 'ORD-1C'
                && $request['order_number'] === $order->number
                && $request['company_tax_id'] === '307654321'
                && $request['sales_contract_number'] === $order->salesContract->number
                && $request['warehouse_code'] === 'TSH-01'
                && $request['recipient_name'] === 'Dilshod'
                && $request['tracking_no'] === 'T-1'
                && (float) $line['qty'] === 2.0 && $line['sku'] === 'HP-W1A53A'
                && (float) $line['line_total'] === DocumentTotals::line(2, 6_900_000, 0, 12)['line_total']
                && ! array_key_exists('notes', $request->data()) && ! array_key_exists('partial_reason_text', $request->data());
        });
        $this->assertSame('delivery:'.$delivery->id, IntegrationLog::where('operation', 'deliveries.push')->sole()->idempotency_key);
    }

    public function test_the_first_failure_is_a_1c_problem_and_retries_back_off(): void
    {
        $this->configure();
        Queue::fake();
        $order = $this->acceptedOrder(null, [[$this->printer, 1]]);
        Order::whereKey($order->id)->update(['external_1c_id' => 'ORD-1C']);
        $delivery = $this->completed($order, 1);
        Http::fake(['1c.test/*' => Http::response(['error' => 'Qoldiq yetarli emas'], 422)]);

        foreach ([1, 5, 15, 60, 60] as $minutes) {
            try {
                app(DeliverySync::class)->push($delivery->id);
                $this->fail('1C refused.');
            } catch (OneCException) {
            }

            $this->assertSame(SyncState::Failed, $delivery->fresh()->sync_state);
            $this->assertEqualsWithDelta(now()->addMinutes($minutes)->timestamp, $delivery->fresh()->sync_next_attempt_at->timestamp, 2);
        }

        $this->assertTrue(Delivery::oneCProblem()->whereKey($delivery->id)->exists());
        $this->assertSame(1, DeliverySync::retryAllNow());
    }

    public function test_nothing_accepted_is_never_queued(): void
    {
        $delivery = $this->completed($this->acceptedOrder(null, [[$this->printer, 2]]), 2, 0);

        $this->assertNull($delivery->sync_state);
        $this->assertFalse(DeliverySync::hasDue());
    }

    public function test_f12_the_shipment_completing_a_line_takes_the_remainder(): void
    {
        $line = DocumentTotals::line(3, 1_000_001, 33.33, 12) + ['qty' => 3, 'unit_price' => 1_000_001, 'discount_pct' => 33.33, 'vat_rate' => 12];
        $first = DocumentTotals::part($line, 1, 0, 0, 0);
        $second = DocumentTotals::part($line, 1, 1, $first['line_total'], $first['vat_amount']);
        $third = DocumentTotals::part($line, 1, 2, $first['line_total'] + $second['line_total'], $first['vat_amount'] + $second['vat_amount']);

        $this->assertSame(DocumentTotals::line(1, 1_000_001, 33.33, 12), $first);
        $this->assertSame($line['line_total'], $first['line_total'] + $second['line_total'] + $third['line_total']);
        $this->assertSame($line['vat_amount'], $first['vat_amount'] + $second['vat_amount'] + $third['vat_amount']);

        // Through the workflow: three shipments of one printer add up to the order line.
        $order = $this->acceptedOrder(null, [[$this->printer, 3]]);
        foreach ([1, 1, 1] as $qty) {
            $this->completed($order, $qty);
        }
        $item = $order->items()->sole();
        $this->assertSame((float) $item->line_total, (float) $item->deliveryItems()->sum('line_total'));
        $this->assertSame((float) $item->vat_amount, (float) $item->deliveryItems()->sum('vat_amount'));
    }

    public function test_stock_availability_keeps_shipped_goods_out_until_1c_stock_reflects_them(): void
    {
        $stock = app(StockAvailability::class);
        $order = $this->acceptedOrder(null, [[$this->printer, 3]]);
        $this->assertSame(2.0, $stock->forProducts([$this->printer->id])[$this->printer->id]);

        $delivery = $this->completed($order, 2);
        // Reservation 3 → 1 active, but 2 shipped are not in 1C yet: still 5 − 1 − 2.
        $this->assertSame(2.0, $stock->forProducts([$this->printer->id])[$this->printer->id]);

        Delivery::whereKey($delivery->id)->update(['synced_at' => now(), 'sync_state' => 'synced']);
        SyncCursor::create(['system' => IntegrationSystem::OneC, 'entity' => 'stock', 'last_synced_at' => now()->subMinute()]);
        $this->assertSame(2.0, $stock->forProducts([$this->printer->id])[$this->printer->id], 'confirmed after the last stock sync: still out');

        SyncCursor::query()->update(['last_synced_at' => now()->addMinute()]);
        StockBalance::query()->update(['on_hand' => 3]);
        $this->assertSame(2.0, $stock->forProducts([$this->printer->id])[$this->printer->id], 'the next stock sync reflects it');
    }

    public function test_a_reduced_order_1c_has_goes_whole_through_the_update_endpoint_when_configured(): void
    {
        $this->configure();
        config(['one_c.endpoints.orders.update' => ['method' => 'PUT', 'path' => '/orders/{external_1c_id}']]);
        $order = $this->acceptedOrder(null, [[$this->printer, 3]]);
        Order::whereKey($order->id)->update(['external_1c_id' => 'ORD-1C', 'sync_state' => 'synced', 'synced_at' => now()->subMinute()]);

        app(OrderWorkflow::class)->reduceLines($order->fresh(), $this->operator, [$order->items()->value('id') => 2], 'Kamaytirildi');
        Http::fake(['1c.test/*' => Http::response([])]);

        $result = app(OrdersPusher::class)->run(OneCSyncType::Orders->endpoint(), null);

        $this->assertSame(1, $result->updated);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && str_ends_with($request->url(), '/orders/ORD-1C')
            && (float) $request['lines'][0]['qty'] === 2.0 && ! array_key_exists('notes', $request->data()));
        $this->assertSame(SyncState::Synced, $order->fresh()->sync_state);
    }

    public function test_delivery_numbers_use_their_own_counter_prepared_each_year(): void
    {
        $next = now()->addYear()->year;
        DocumentSequence::preparePeriod($next);

        $this->assertTrue(DocumentSequence::where('document_type', 'delivery')->where('period', $next)->exists());
        $this->assertMatchesRegularExpression('/^DLV-'.now()->year.'-\d{6}$/', DocumentSequence::next('delivery'));
    }
}
