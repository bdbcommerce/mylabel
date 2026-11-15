<?php

namespace Tests\Feature\Deliveries;

use App\Enums\DeliveryStatus;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\User;
use App\Services\Documents\DeliveryWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Orders\OrderFixtures;
use Tests\TestCase;

class DeliveryAccessTest extends TestCase
{
    use OrderFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
    }

    private function pendingFor(?User $courier, ?Order $order = null): Delivery
    {
        $order ??= $this->acceptedOrder($this->annualClient, [[$this->printer, 5]]);

        return app(DeliveryWorkflow::class)->create($order, $this->operator, [
            'lines' => [['order_item_id' => $order->items()->value('id'), 'qty' => 1]],
            'assigned_user_id' => $courier?->id,
        ])['delivery'];
    }

    public function test_courier_scope_is_pending_plus_completed_or_cancelled_in_the_last_30_days(): void
    {
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 5]]);
        $pending = $this->pendingFor($this->courier, $order);
        $recent = Delivery::factory()->for($order)->delivered()->create(['assigned_user_id' => $this->courier->id, 'delivered_at' => now()->subDays(29)]);
        $old = Delivery::factory()->for($order)->delivered()->create(['assigned_user_id' => $this->courier->id, 'delivered_at' => now()->subDays(31)]);
        $cancelled = Delivery::factory()->for($order)->cancelled()->create(['assigned_user_id' => $this->courier->id, 'cancelled_at' => now()->subDays(3)]);
        $oldCancelled = Delivery::factory()->for($order)->cancelled()->create(['assigned_user_id' => $this->courier->id, 'cancelled_at' => now()->subDays(40)]);
        $someoneElse = $this->pendingFor(User::factory()->create()->assignRole('delivery'), $order);

        $visible = Delivery::visibleTo($this->courier)->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$pending->id, $recent->id, $cancelled->id], $visible);

        foreach ([$pending, $recent, $cancelled] as $delivery) {
            $this->assertTrue($delivery->fresh()->isVisibleTo($this->courier));
        }

        foreach ([$old, $oldCancelled, $someoneElse] as $delivery) {
            $this->assertFalse($delivery->fresh()->isVisibleTo($this->courier));
            $this->assertTrue($this->courier->cannot('view', $delivery->fresh()));
        }

        $this->assertSame(6, Delivery::visibleTo($this->operator)->count());
        $this->assertSame(0, Delivery::visibleTo($this->salesManager)->count());
        $this->assertSame(0, Delivery::visibleTo($this->finance)->count());
    }

    public function test_policy_abilities_per_role(): void
    {
        $delivery = $this->pendingFor($this->courier);

        $this->assertTrue($this->operator->can('update', $delivery));
        $this->assertTrue($this->admin->can('assign', $delivery));
        $this->assertTrue($this->operator->can('cancel', $delivery));
        $this->assertTrue($this->courier->can('complete', $delivery));
        $this->assertTrue($this->courier->can('print', $delivery));
        $this->assertTrue($this->operator->can('print', $delivery));
        $this->assertFalse($this->courier->can('update', $delivery));
        $this->assertFalse($this->courier->can('cancel', $delivery));
        $this->assertFalse($this->courier->can('addPhotos', $delivery));

        foreach ([$this->salesManager, $this->finance] as $user) {
            foreach (['view', 'update', 'complete', 'print'] as $ability) {
                $this->assertFalse($user->can($ability, $delivery), "{$ability} for {$user->name}");
            }
        }

        $this->assertFalse($this->salesManager->can('create', [Delivery::class, $delivery->order]));
        $this->assertTrue($this->operator->can('create', [Delivery::class, $delivery->order]));
    }

    public function test_sales_managers_read_deliveries_only_through_their_order(): void
    {
        $delivery = $this->pendingFor($this->courier);
        $summary = $delivery->order->deliverySummary();

        $this->assertSame($delivery->number, $summary[0]['number']);
        $this->assertSame(DeliveryStatus::Pending, $summary[0]['status']);
        $this->assertSame($this->courier->name, $summary[0]['courier']);
        $this->assertArrayNotHasKey('notes', $summary[0]);
        $this->actingAs($this->salesManager)->get(route('crm.deliveries'))->assertForbidden();
    }

    public function test_photo_route_serves_only_the_uploading_courier_and_delivery_managers(): void
    {
        Storage::fake('local');
        $delivery = $this->pendingFor($this->courier);
        app(DeliveryWorkflow::class)->complete($delivery, $this->courier, ['recipient_name' => 'D', 'photos' => [UploadedFile::fake()->image('a.jpg')]]);
        $photo = $delivery->attachments()->sole();
        $url = route('crm.deliveries.photos.show', [$delivery, $photo->id]);

        $this->actingAs($this->courier)->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->actingAs($this->operator)->get($url)->assertOk();
        $this->actingAs($this->salesManager)->get($url)->assertForbidden();
        $this->actingAs(User::factory()->create()->assignRole('delivery'))->get($url)->assertNotFound();

        // Another courier assigned later sees the delivery but not a photo they didn't upload.
        $other = Delivery::factory()->for($delivery->order)->delivered()->create(['assigned_user_id' => $this->courier->id]);
        $this->actingAs($this->courier)->get(route('crm.deliveries.photos.show', [$other, $photo->id]))->assertNotFound();
        $foreignPhoto = $delivery->attachments()->create(['disk' => 'local', 'path' => 'x.jpg', 'original_name' => 'x.jpg', 'kind' => 'signed_delivery_note', 'uploaded_by' => $this->operator->id]);
        Storage::disk('local')->put('x.jpg', 'x');
        $this->actingAs($this->courier)->get(route('crm.deliveries.photos.show', [$delivery, $foreignPhoto->id]))->assertForbidden();
    }
}
