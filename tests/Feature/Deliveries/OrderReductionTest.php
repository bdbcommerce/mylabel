<?php

namespace Tests\Feature\Deliveries;

use App\Enums\DocumentHistoryEvent;
use App\Enums\OrderStatus;
use App\Enums\ReservationStatus;
use App\Enums\SyncState;
use App\Models\Order;
use App\Models\StockReservation;
use App\Services\Documents\DeliveryWorkflow;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\OrderWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Orders\OrderFixtures;
use Tests\TestCase;

class OrderReductionTest extends TestCase
{
    use OrderFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
    }

    private function workflow(): OrderWorkflow
    {
        return app(OrderWorkflow::class);
    }

    private function order(): Order
    {
        return $this->acceptedOrder($this->annualClient, [[$this->printer, 4], [$this->toner, 10], [$this->service, 1]]);
    }

    private function itemId(Order $order, int $lineNo): int
    {
        return $order->items()->where('line_no', $lineNo)->value('id');
    }

    private function deliverAndComplete(Order $order, int $lineNo, float $qty, ?float $accepted = null): void
    {
        $delivery = app(DeliveryWorkflow::class)->create($order->fresh(), $this->operator, ['lines' => [['order_item_id' => $this->itemId($order, $lineNo), 'qty' => $qty]]])['delivery'];
        $item = $delivery->items->sole();
        app(DeliveryWorkflow::class)->complete($delivery, $this->operator, ['recipient_name' => 'D', 'accepted' => [$item->id => $accepted ?? $qty]] + ($accepted !== null && $accepted < $qty ? ['reason_code' => 'damaged'] : []));
    }

    private function refused(callable $call, string $message): void
    {
        try {
            $call();
            $this->fail("Expected refusal: {$message}");
        } catch (TransitionNotAllowed $exception) {
            $this->assertSame($message, $exception->getMessage());
        }
    }

    public function test_reduce_before_any_delivery_recomputes_totals_releases_stock_and_queues_1c(): void
    {
        $order = $this->order();
        $printer = $order->items()->where('line_no', 1)->sole();

        $reduced = $this->workflow()->reduceLines($order, $this->salesManager, [$printer->id => 1], 'Mijoz bitta oladi');

        $printer->refresh();
        $this->assertSame('1.000', $printer->qty);
        $this->assertSame(DocumentTotals::line(1, $printer->unit_price, $printer->discount_pct, $printer->vat_rate)['line_total'], (float) $printer->line_total);
        $this->assertSame(DocumentTotals::header($reduced->items()->get())['total'], (float) $reduced->fresh()->total);
        $this->assertSame(SyncState::Pending, $reduced->fresh()->sync_state);
        $this->assertSame(['1.000' => 'active', '3.000' => 'released'], $printer->reservations()->get()->mapWithKeys(fn ($row): array => [$row->qty => $row->status->value])->all());

        $event = $order->statusHistory()->where('event', DocumentHistoryEvent::LinesChanged->value)->sole();
        $this->assertSame('Mijoz bitta oladi', $event->comment);
        $this->assertEquals([['line_no' => 1, 'old' => 4, 'new' => 1]], $event->meta['lines']);
        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);
    }

    public function test_reduce_rules_reason_lower_floor_whole_units_and_never_every_goods_line_to_zero(): void
    {
        $order = $this->order();
        $this->deliverAndComplete($order, 1, 2);

        $this->refused(fn () => $this->workflow()->reduceLines($order, $this->operator, [$this->itemId($order, 1) => 3], ' '), __('orders.errors.reason_required'));
        $this->refused(fn () => $this->workflow()->reduceLines($order, $this->operator, [$this->itemId($order, 1) => 4], 'x'), __('orders.errors.reduce_not_lower', ['line' => 1]));
        $this->refused(fn () => $this->workflow()->reduceLines($order, $this->operator, [$this->itemId($order, 1) => 1], 'x'), __('orders.errors.reduce_below_floor', ['line' => 1, 'min' => '2', 'unit' => 'pcs']));
        $this->refused(fn () => $this->workflow()->reduceLines($order, $this->operator, [$this->itemId($order, 1) => 2.5], 'x'), __('orders.errors.reduce_bad_qty', ['line' => 1]));

        $fresh = $this->order();
        $this->refused(fn () => $this->workflow()->reduceLines($fresh, $this->operator, [$this->itemId($fresh, 1) => 0, $this->itemId($fresh, 2) => 0], 'x'), __('orders.errors.reduce_cancel_instead'));
        $this->workflow()->reduceLines($fresh, $this->operator, [$this->itemId($fresh, 2) => 0], 'Toner kerak emas');
        $this->assertSame('0.000', $fresh->items()->where('line_no', 2)->value('qty'));
    }

    public function test_reducing_to_what_was_accepted_finishes_the_order_and_shipments_add_up(): void
    {
        $order = $this->order();
        $this->deliverAndComplete($order, 1, 4);
        $this->deliverAndComplete($order, 2, 7);

        $this->workflow()->reduceLines($order, $this->operator, [$this->itemId($order, 2) => 7], 'Qolgani kerak emas');

        $order->refresh();
        $this->assertSame(OrderStatus::Delivered, $order->status);
        $toner = $order->items()->where('line_no', 2)->sole();
        $this->assertSame((float) $toner->line_total, (float) $toner->deliveryItems()->sum('line_total'));
        $this->assertSame(0, StockReservation::where('status', ReservationStatus::Active)->count());
    }

    public function test_close_remaining_needs_something_accepted_keeps_pending_and_leaves_services(): void
    {
        $order = $this->order();
        $this->refused(fn () => $this->workflow()->closeRemaining($order, $this->operator, 'x'), __('orders.errors.close_nothing_accepted'));

        $this->deliverAndComplete($order, 1, 3);
        app(DeliveryWorkflow::class)->create($order->fresh(), $this->operator, ['lines' => [['order_item_id' => $this->itemId($order, 2), 'qty' => 4]]]);

        $this->workflow()->closeRemaining($order->fresh(), $this->operator, 'Mijoz qolganidan voz kechdi');

        $this->assertSame(['1' => '3.000', '2' => '4.000', '3' => '1.000'], $order->items()->pluck('qty', 'line_no')->map(fn ($qty): string => (string) $qty)->mapWithKeys(fn ($qty, $line): array => [(string) $line => $qty])->all());
        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);
    }

    public function test_who_may_reduce(): void
    {
        $order = $this->order();
        $foreign = $this->acceptedOrder($this->perOrderClient, [[$this->printer, 2]]);

        foreach ([$this->finance, $this->courier] as $user) {
            try {
                $this->workflow()->reduceLines($order, $user, [$this->itemId($order, 1) => 1], 'x');
                $this->fail('Refused for '.$user->name);
            } catch (AuthorizationException) {
                $this->assertSame('4.000', $order->items()->where('line_no', 1)->value('qty'));
            }
        }

        try {
            $this->workflow()->reduceLines($foreign, $this->salesManager, [$this->itemId($foreign, 1) => 1], 'x');
            $this->fail('Out of scope.');
        } catch (AuthorizationException $exception) {
            $this->assertSame(404, $exception->status());
        }

        $this->assertTrue($this->admin->can('reduceLines', $order));
        $this->assertTrue($this->operator->can('reduceLines', $order));
        $this->assertTrue($this->salesManager->can('reduceLines', $order));
    }

    public function test_mark_as_completed_only_for_service_only_orders(): void
    {
        $goods = $this->order();
        $this->assertFalse($this->operator->can('complete', $goods));

        try {
            $this->workflow()->complete($goods, $this->admin);
            $this->fail('An order with goods finishes through its deliveries.');
        } catch (AuthorizationException $exception) {
            $this->assertSame(__('orders.errors.has_goods'), $exception->getMessage());
        }

        $this->assertSame(OrderStatus::Accepted, $goods->fresh()->status);
    }

    public function test_mark_as_completed_sets_delivered_and_queues_the_status_push(): void
    {
        $order = $this->acceptedOrder($this->annualClient, [[$this->service, 2]]);
        $this->assertTrue($this->salesManager->can('complete', $order));
        $this->assertFalse($this->finance->can('complete', $order));

        $done = $this->workflow()->complete($order, $this->salesManager);

        $this->assertSame(OrderStatus::Delivered, $done->status);
        $this->assertSame(SyncState::Pending, $done->sync_state);
        $this->assertTrue($done->statusHistory()->where('to_status', 'delivered')->sole()->meta['service_only']);
    }

    public function test_mark_as_delivered_is_removed(): void
    {
        $this->assertFalse(method_exists(OrderWorkflow::class, 'deliver'));
    }
}
