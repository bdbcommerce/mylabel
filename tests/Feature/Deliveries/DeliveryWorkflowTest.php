<?php

namespace Tests\Feature\Deliveries;

use App\Enums\AttachmentKind;
use App\Enums\CompanyStatus;
use App\Enums\DeliveryMethod;
use App\Enums\DeliveryShortReason;
use App\Enums\DeliveryStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\OrderStatus;
use App\Enums\ReservationStatus;
use App\Enums\SyncState;
use App\Jobs\NotifyCourierOfDelivery;
use App\Models\Delivery;
use App\Models\DeliveryItemSerial;
use App\Models\Equipment;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\Documents\DeliveryWorkflow;
use App\Services\Documents\OrderWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Orders\OrderFixtures;
use Tests\TestCase;

class DeliveryWorkflowTest extends TestCase
{
    use OrderFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
    }

    private function workflow(): DeliveryWorkflow
    {
        return app(DeliveryWorkflow::class);
    }

    /**
     * Accepted order: printer ×3 (pcs, 5 in stock) and toner ×10 (none in stock, backorder).
     */
    private function order(): Order
    {
        return $this->acceptedOrder($this->annualClient, [[$this->printer, 3], [$this->toner, 10]]);
    }

    private function line(Order $order, Product $product): int
    {
        return $order->items()->where('product_id', $product->id)->value('id');
    }

    /**
     * @param  list<array{0: Product, 1: float|int}>  $lines
     * @param  array<string, mixed>  $extra
     */
    private function ship(Order $order, array $lines, array $extra = [], ?User $actor = null): Delivery
    {
        return $this->workflow()->create($order, $actor ?? $this->operator, [
            'lines' => array_map(fn (array $line): array => ['order_item_id' => $this->line($order, $line[0]), 'qty' => $line[1]], $lines),
            'assigned_user_id' => $this->courier->id,
            ...$extra,
        ])['delivery'];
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

    public function test_create_snapshots_the_address_numbers_records_history_and_warns_beyond_stock(): void
    {
        $order = $this->order();
        $result = $this->workflow()->create($order, $this->operator, [
            'lines' => [['order_item_id' => $this->line($order, $this->printer), 'qty' => 2], ['order_item_id' => $this->line($order, $this->toner), 'qty' => 4]],
            'assigned_user_id' => $this->courier->id,
            'courier_instructions' => 'Qoʻngʻiroq qiling',
            'planned_at' => now()->addDay()->format('Y-m-d H:i'),
        ]);
        $delivery = $result['delivery'];

        $this->assertSame(DeliveryStatus::Pending, $delivery->status);
        $this->assertMatchesRegularExpression('/^DLV-\d{4}-000001$/', $delivery->number);
        $this->assertSame($this->warehouse->id, $delivery->warehouse_id);
        $this->assertSame('Samarqand sh., Registon koʻchasi, 15-uy', $delivery->address_text);
        $this->assertSame($this->contact->name, $delivery->contact_name);
        $this->assertSame($order->delivery_address_id, $delivery->address_id);
        $this->assertCount(2, $delivery->items);
        $this->assertCount(1, $result['warnings']);
        $this->assertStringContainsString($this->toner->name, $result['warnings'][0]);

        $history = $delivery->statusHistory()->sole();
        $this->assertNull($history->from_status);
        $this->assertEquals(['order' => $order->number, 'method' => 'courier', 'courier_id' => $this->courier->id, 'lines' => 2, 'over_stock' => [2]], $history->meta);

        // Deleting the address leaves the snapshot.
        $order->deliveryAddress->delete();
        $this->assertSame('Samarqand sh., Registon koʻchasi, 15-uy', $delivery->fresh()->address_text);
    }

    public function test_a_typed_other_address_is_a_snapshot_only_and_pickup_has_no_address_or_courier(): void
    {
        $order = $this->order();
        $other = $this->ship($order, [[$this->printer, 1]], ['address_id' => null, 'address_text' => 'Buxoro sh., Mustaqillik 3', 'contact_name' => 'Anvar', 'contact_phone' => '998901112233']);

        $this->assertNull($other->address_id);
        $this->assertSame('Buxoro sh., Mustaqillik 3', $other->address_text);
        $this->assertSame(1, $this->annualClient->addresses()->count());

        $pickup = $this->ship($order, [[$this->printer, 1]], ['method' => 'pickup']);
        $this->assertSame(DeliveryMethod::Pickup, $pickup->method);
        $this->assertNull($pickup->assigned_user_id);
        $this->assertNull($pickup->address_text);

        $this->refused(fn () => $this->ship($order, [[$this->printer, 1]], ['address_id' => null, 'address_text' => '']), __('deliveries.errors.address_required'));
    }

    public function test_open_quantity_caps_new_lines_including_other_pending_deliveries_and_cancel_returns_it(): void
    {
        $order = $this->order();
        $first = $this->ship($order, [[$this->printer, 2]]);

        $this->refused(fn () => $this->ship($order, [[$this->printer, 2]]), __('deliveries.errors.over_open', ['line' => 1, 'open' => '1', 'unit' => 'pcs']));
        $this->ship($order, [[$this->printer, 1]]);
        $this->refused(fn () => $this->ship($order, [[$this->printer, 1]]), __('deliveries.errors.over_open', ['line' => 1, 'open' => '0', 'unit' => 'pcs']));

        $this->workflow()->cancel($first, $this->operator, 'Mijoz kechiktirdi');
        $this->assertSame(2.0, $order->fresh()->lineQuantities()[$this->line($order, $this->printer)]['open']);
        $this->assertSame(DeliveryStatus::Cancelled, $first->fresh()->status);
        $this->assertNotNull($first->fresh()->cancelled_at);
        $this->assertSame('Mijoz kechiktirdi', $first->statusHistory()->where('to_status', 'cancelled')->sole()->comment);

        $this->expectsAuthorization(fn () => $this->workflow()->cancel($first->fresh(), $this->operator, 'x'), __('crm.documents.errors.wrong_status', ['status' => DeliveryStatus::Cancelled->label()]));
    }

    public function test_line_rules_services_duplicates_zero_and_piece_vs_decimal_units(): void
    {
        $cable = Product::factory()->consumable()->create(['unit' => 'm', 'base_price' => 10_000]);
        ProductPrice::factory()->create(['product_id' => $cable->id, 'price_type_id' => $this->priceType->id, 'price' => 10_000]);
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 3], [$cable, 12.5], [$this->service, 1]]);

        $this->refused(fn () => $this->ship($order, [[$this->service, 1]]), __('deliveries.errors.line_not_goods', ['line' => 3]));
        $this->refused(fn () => $this->ship($order, [[$this->printer, 1], [$this->printer, 1]]), __('deliveries.errors.line_twice', ['line' => 1]));
        $this->refused(fn () => $this->ship($order, [[$this->printer, 0]]), __('deliveries.errors.bad_qty', ['line' => 1]));
        $this->refused(fn () => $this->ship($order, [[$this->printer, 1.5]]), __('deliveries.errors.whole_qty', ['line' => 1, 'unit' => 'pcs']));
        $this->refused(fn () => $this->workflow()->create($order, $this->operator, ['lines' => []]), __('deliveries.errors.no_lines'));

        $delivery = $this->ship($order, [[$cable, 2.375]]);
        $this->assertSame('2.375', $delivery->items->sole()->qty);
    }

    public function test_blocked_client_cannot_get_a_new_delivery_but_a_pending_one_still_completes(): void
    {
        $order = $this->order();
        $delivery = $this->ship($order, [[$this->printer, 1]]);
        $this->annualClient->update(['status' => CompanyStatus::Blocked]);

        $this->expectsAuthorization(fn () => $this->ship($order->fresh(), [[$this->printer, 1]]), __('deliveries.errors.client_inactive'));

        $done = $this->workflow()->complete($delivery, $this->courier, ['recipient_name' => 'Dilshod']);
        $this->assertSame(DeliveryStatus::Delivered, $done->status);
    }

    public function test_complete_in_full_consumes_only_that_quantity_splits_the_reservation_and_queues_1c(): void
    {
        $order = $this->order();
        $delivery = $this->ship($order, [[$this->printer, 2]]);

        $done = $this->workflow()->complete($delivery, $this->courier, ['recipient_name' => 'Dilshod Rahimov']);

        $this->assertSame(DeliveryStatus::Delivered, $done->status);
        $this->assertSame($this->courier->id, $done->completed_by);
        $this->assertSame(SyncState::Pending, $done->sync_state);
        $printerLine = $order->items()->where('product_id', $this->printer->id)->sole();
        $rows = $printerLine->reservations()->orderBy('id')->get();
        $this->assertSame([['1.000', ReservationStatus::Active], ['2.000', ReservationStatus::Consumed]], $rows->map(fn ($row): array => [$row->qty, $row->status])->all());
        $this->assertSame($rows->last()->id, $done->items->sole()->reservation_id);
        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);
        $this->assertSame(['done' => 0, 'total' => 2], $order->fresh()->deliveryProgress());
        $this->assertTrue(Order::partlyDelivered()->whereKey($order->id)->exists());

        $history = $done->statusHistory()->where('to_status', 'delivered')->sole();
        $this->assertSame('Dilshod Rahimov', $history->meta['recipient']);
        $this->assertTrue($history->meta['by_courier']);
    }

    public function test_short_acceptance_is_partial_needs_a_reason_and_refused_qty_stays_reserved_and_open(): void
    {
        $order = $this->order();
        $delivery = $this->ship($order, [[$this->printer, 3], [$this->toner, 10]]);
        [$printerItem, $tonerItem] = $delivery->items->all();

        $this->refused(fn () => $this->workflow()->complete($delivery, $this->courier, ['recipient_name' => 'D', 'accepted' => [$tonerItem->id => 8]]), __('deliveries.errors.reason_code_required'));
        $this->refused(fn () => $this->workflow()->complete($delivery, $this->courier, ['recipient_name' => 'D', 'accepted' => [$tonerItem->id => 8], 'reason_code' => 'other']), __('deliveries.errors.reason_text_required'));
        $this->refused(fn () => $this->workflow()->complete($delivery, $this->courier, ['recipient_name' => 'D', 'accepted' => [$tonerItem->id => 11]]), __('deliveries.errors.bad_accepted', ['line' => 2, 'qty' => '10']));
        $this->refused(fn () => $this->workflow()->complete($delivery, $this->courier, ['accepted' => []]), __('deliveries.errors.recipient_required'));

        $done = $this->workflow()->complete($delivery, $this->courier, ['recipient_name' => 'D', 'accepted' => [$tonerItem->id => 8], 'reason_code' => 'damaged']);

        $this->assertSame(DeliveryStatus::Partial, $done->status);
        $this->assertSame(DeliveryShortReason::Damaged, $done->partial_reason_code);
        $this->assertNull($done->partial_reason_text);
        $lines = $order->fresh()->lineQuantities();
        $this->assertSame(['accepted' => 8.0, 'refused' => 2.0, 'open' => 2.0], array_intersect_key($lines[$tonerItem->order_item_id], array_flip(['accepted', 'refused', 'open'])));
        $this->assertSame('2.000', StockReservation::where('reservable_id', (string) $tonerItem->order_item_id)->where('status', ReservationStatus::Active)->sole()->qty);
        $this->assertSame(['done' => 1, 'total' => 2], $order->fresh()->deliveryProgress());

        // The refused 2 go out again; that completes the order automatically.
        $second = $this->ship($order->fresh(), [[$this->toner, 2]]);
        $this->workflow()->complete($second, $this->operator, ['recipient_name' => 'D']);

        $order->refresh();
        $this->assertSame(OrderStatus::Delivered, $order->status);
        $auto = $order->statusHistory()->where('to_status', 'delivered')->sole();
        $this->assertNull($auto->user_id);
        $this->assertSame($second->number, $auto->comment);
        $this->assertSame(0, StockReservation::where('status', ReservationStatus::Active)->count());
    }

    public function test_everything_refused_is_partial_with_zero_not_sent_to_1c_and_does_not_block_cancel(): void
    {
        $order = $this->order();
        $delivery = $this->ship($order, [[$this->printer, 3]]);
        $item = $delivery->items->sole();

        $done = $this->workflow()->complete($delivery, $this->courier, ['recipient_name' => 'D', 'accepted' => [$item->id => 0], 'reason_code' => 'client_changed_mind']);

        $this->assertSame(DeliveryStatus::Partial, $done->status);
        $this->assertNull($done->sync_state);
        $this->assertSame(3.0, $order->fresh()->lineQuantities()[$item->order_item_id]['open']);
        $this->assertSame(0, StockReservation::where('status', ReservationStatus::Consumed)->count());
        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);

        $this->assertNull($order->fresh()->cancelBlockedReason());
        app(OrderWorkflow::class)->cancel($order->fresh(), $this->operator, 'Mijoz voz kechdi');
        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
    }

    public function test_cancel_names_the_pending_delivery_and_a_shipped_one_blocks_it(): void
    {
        $order = $this->order();
        $delivery = $this->ship($order, [[$this->printer, 1]]);
        $this->assertSame(__('orders.errors.cancel_has_pending_delivery', ['number' => $delivery->number]), $order->fresh()->cancelBlockedReason());

        $this->workflow()->complete($delivery, $this->courier, ['recipient_name' => 'D']);
        $this->assertSame(__('orders.errors.cancel_has_delivery', ['number' => $delivery->number]), $order->fresh()->cancelBlockedReason());
    }

    public function test_transport_company_needs_a_tracking_number_at_completion_and_keeps_the_carrier(): void
    {
        $order = $this->order();
        $delivery = $this->ship($order, [[$this->printer, 1]], ['method' => 'transport_company', 'carrier_name' => 'Fargo Express']);

        $this->assertSame('Fargo Express', $delivery->carrier_name);
        $this->refused(fn () => $this->workflow()->complete($delivery, $this->operator, ['recipient_name' => 'Fargo ofisi']), __('deliveries.errors.tracking_required'));

        $done = $this->workflow()->complete($delivery, $this->operator, ['recipient_name' => 'Fargo ofisi', 'tracking_no' => 'FG123']);
        $this->assertSame('FG123', $done->tracking_no);
        $this->assertSame('Fargo Express', $done->carrier_name);
    }

    public function test_a_second_completer_is_told_who_finished_it_and_nothing_changes(): void
    {
        $order = $this->order();
        $delivery = $this->ship($order, [[$this->printer, 1]]);
        $this->travelTo(now()->setTime(14, 5));
        $this->workflow()->complete($delivery, $this->courier, ['recipient_name' => 'D']);

        $this->refused(fn () => $this->workflow()->complete($delivery, $this->operator, ['recipient_name' => 'Other']), __('deliveries.errors.already_completed', ['name' => $this->courier->name, 'time' => '14:05']));
        $this->assertSame('D', $delivery->fresh()->recipient_name);
        $this->assertSame(1, StockReservation::where('status', ReservationStatus::Consumed)->count());
    }

    public function test_the_creator_may_complete_their_own_delivery_and_it_is_logged(): void
    {
        $order = $this->order();
        $delivery = $this->ship($order, [[$this->printer, 1]], ['method' => 'pickup']);

        $done = $this->workflow()->complete($delivery, $this->operator, ['recipient_name' => 'Sardor', 'power_of_attorney_no' => '12/2026']);

        $this->assertSame('12/2026', $done->power_of_attorney_no);
        $this->assertTrue($done->statusHistory()->where('to_status', 'delivered')->sole()->meta['completed_by_creator']);
    }

    public function test_update_pending_logs_fields_lines_and_courier_and_notifies_a_new_courier_with_telegram(): void
    {
        Queue::fake();
        $order = $this->order();
        $delivery = $this->ship($order, [[$this->printer, 1]]);
        $newCourier = User::factory()->create(['telegram_chat_id' => 555])->assignRole('delivery');

        $result = $this->workflow()->update($delivery, $this->operator, [
            'lines' => [['order_item_id' => $this->line($order, $this->printer), 'qty' => 2]],
            'courier_instructions' => 'Darvozadan kiring',
            'assigned_user_id' => $newCourier->id,
        ]);

        $this->assertSame('2.000', $result['delivery']->items->sole()->qty);
        $events = $delivery->statusHistory()->whereNotNull('event')->pluck('event')->all();
        $this->assertEqualsCanonicalizing([DocumentHistoryEvent::FieldChanged, DocumentHistoryEvent::LinesChanged, DocumentHistoryEvent::Assigned], $events);
        Queue::assertPushed(NotifyCourierOfDelivery::class, fn (NotifyCourierOfDelivery $job): bool => $job->courierId === $newCourier->id);

        // The old courier loses it at once.
        $this->assertFalse($delivery->fresh()->isVisibleTo($this->courier));
        $this->refused(fn () => $this->workflow()->update($delivery, $this->operator, ['assigned_user_id' => $this->finance->id]), __('deliveries.errors.not_a_courier'));
    }

    public function test_serials_are_stored_on_the_line_unique_per_product_and_mark_their_units_sold(): void
    {
        $order = $this->order();
        $delivery = $this->ship($order, [[$this->printer, 2]]);
        $item = $delivery->items->sole();

        $this->refused(fn () => $this->workflow()->complete($delivery, $this->courier, ['recipient_name' => 'D', 'serials' => [$item->id => ['A1', 'A2', 'A3']]]), __('deliveries.errors.serials_too_many', ['line' => 1]));
        $this->refused(fn () => $this->workflow()->complete($delivery, $this->courier, ['recipient_name' => 'D', 'serials' => [$item->id => ['A1', ' a1 ']]]), __('deliveries.errors.serial_invalid', ['serial' => 'a1']));
        $this->workflow()->complete($delivery, $this->courier, ['recipient_name' => 'D', 'serials' => [$item->id => ['A1', 'A2']]]);

        $this->assertSame(['A1', 'A2'], $item->serials()->pluck('serial')->all());
        $this->assertSame(['a1', 'a2'], $item->serials()->pluck('serial_normalized')->all());
        // S14 Q1: each serial is a sold unit of the client in the equipment register.
        $this->assertSame(2, Equipment::where('company_id', $order->company_id)->where('delivery_item_id', $item->id)->count());

        // The same product's serial again (trimmed, any case) is refused and names the earlier delivery.
        $next = $this->ship($order->fresh(), [[$this->printer, 1]]);
        $this->refused(fn () => $this->workflow()->complete($next, $this->courier, ['recipient_name' => 'D', 'serials' => [$next->items->sole()->id => [' a1 ']]]),
            __('deliveries.errors.serial_taken', ['serial' => 'a1', 'number' => $delivery->number]));
        $this->assertSame(DeliveryStatus::Pending, $next->fresh()->status);

        // Another product may carry the same serial string.
        $scanner = Product::factory()->equipment()->create(['base_price' => 1_000_000]);
        ProductPrice::factory()->create(['product_id' => $scanner->id, 'price_type_id' => $this->priceType->id, 'price' => 1_000_000]);
        $other = $this->acceptedOrder($this->annualClient, [[$scanner, 1]]);
        $scannerDelivery = $this->ship($other, [[$scanner, 1]]);
        $this->workflow()->complete($scannerDelivery, $this->courier, ['recipient_name' => 'D', 'serials' => [$scannerDelivery->items->sole()->id => ['A1']]]);
        $this->assertSame(3, DeliveryItemSerial::count());

        // The database enforces it too.
        $this->expectException(UniqueConstraintViolationException::class);
        DeliveryItemSerial::create(['delivery_item_id' => $item->id, 'product_id' => $this->printer->id, 'serial' => 'A2', 'serial_normalized' => 'a2']);
    }

    public function test_photos_up_to_three_on_the_private_disk_also_added_later_by_managers(): void
    {
        Storage::fake('local');
        $order = $this->order();
        $delivery = $this->ship($order, [[$this->printer, 1]]);

        $this->refused(fn () => $this->workflow()->complete($delivery, $this->courier, ['recipient_name' => 'D', 'photos' => [UploadedFile::fake()->create('note.pdf', 10, 'application/pdf')]]), __('deliveries.errors.photo_type', ['name' => 'note.pdf']));
        $this->refused(fn () => $this->workflow()->complete($delivery, $this->courier, ['recipient_name' => 'D', 'photos' => [UploadedFile::fake()->image('big.jpg')->size(6000)]]), __('deliveries.errors.photo_size', ['name' => 'big.jpg', 'mb' => 5]));

        $done = $this->workflow()->complete($delivery, $this->courier, ['recipient_name' => 'D', 'photos' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.png')]]);
        $photos = $done->attachments()->get();
        $this->assertCount(2, $photos);
        $this->assertTrue($photos->every(fn ($photo): bool => $photo->kind === AttachmentKind::SignedDeliveryNote && $photo->uploaded_by === $this->courier->id));
        Storage::disk('local')->assertExists($photos->first()->path);

        $this->refused(fn () => $this->workflow()->addPhotos($done, $this->admin, [UploadedFile::fake()->image('c.jpg'), UploadedFile::fake()->image('d.jpg')]), __('deliveries.errors.photos_max', ['max' => 3]));
        $this->workflow()->addPhotos($done, $this->operator, [UploadedFile::fake()->image('c.jpg')]);
        $this->assertSame(3, $done->attachments()->count());
        $this->assertSame(DocumentHistoryEvent::PhotosAdded, $done->statusHistory()->whereNotNull('event')->sole()->event);

        $this->expectException(AuthorizationException::class);
        $this->workflow()->addPhotos($done, $this->courier, [UploadedFile::fake()->image('e.jpg')]);
    }

    public function test_couriers_only_complete_their_own_and_cannot_create_edit_or_cancel(): void
    {
        $order = $this->order();
        $delivery = $this->ship($order, [[$this->printer, 1]]);
        $otherCourier = User::factory()->create()->assignRole('delivery');

        $this->assertHttpStatus(404, fn () => $this->workflow()->complete($delivery, $otherCourier, ['recipient_name' => 'D']));
        $this->assertHttpStatus(403, fn () => $this->workflow()->cancel($delivery, $this->courier, 'x'));
        $this->assertHttpStatus(403, fn () => $this->workflow()->update($delivery, $this->courier, ['notes' => 'x']));
        $this->assertHttpStatus(403, fn () => $this->ship($order, [[$this->printer, 1]], [], $this->courier));
        $this->assertHttpStatus(404, fn () => $this->workflow()->complete($delivery, $this->salesManager, ['recipient_name' => 'D']));
    }

    private function assertHttpStatus(int $status, callable $call): void
    {
        try {
            $call();
            $this->fail("Expected {$status}.");
        } catch (AuthorizationException $exception) {
            $this->assertSame($status, $exception->status() ?? 403);
        }
    }

    private function expectsAuthorization(callable $call, string $message): void
    {
        try {
            $call();
            $this->fail('Expected an authorization refusal.');
        } catch (AuthorizationException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }
    }
}
