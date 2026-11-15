<?php

namespace Tests\Feature\Deliveries;

use App\Enums\DeliveryStatus;
use App\Livewire\Crm\Deliveries\Complete;
use App\Livewire\Crm\Deliveries\Form;
use App\Livewire\Crm\Deliveries\Index;
use App\Livewire\Crm\Deliveries\Show;
use App\Livewire\Crm\Orders\Reduce;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\User;
use App\Services\Documents\DeliveryWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Orders\OrderFixtures;
use Tests\TestCase;

/**
 * QA (S10): direct Livewire action calls by roles that must be refused, and stale pages after a reassignment.
 */
class DeliveryQaTest extends TestCase
{
    use OrderFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
    }

    private function pendingDelivery(?Order $order = null): Delivery
    {
        $order ??= $this->acceptedOrder($this->annualClient, [[$this->printer, 3]]);

        return app(DeliveryWorkflow::class)->create($order->fresh(), $this->operator, [
            'lines' => [['order_item_id' => $order->items()->value('id'), 'qty' => 2]],
            'assigned_user_id' => $this->courier->id,
        ])['delivery'];
    }

    public function test_a_courier_reassigned_away_cannot_complete_from_the_page_left_open(): void
    {
        $delivery = $this->pendingDelivery();
        $page = Livewire::actingAs($this->courier)->test(Complete::class, ['delivery' => $delivery])->assertOk();

        app(DeliveryWorkflow::class)->assign($delivery->fresh(), $this->operator, User::factory()->create()->assignRole('delivery')->id);

        $page->set('recipientName', 'Aziz Karimov')->call('complete')->assertNotFound();

        $this->assertSame(DeliveryStatus::Pending, $delivery->fresh()->status);
        $this->assertNull($delivery->fresh()->completed_by);
    }

    public function test_a_courier_calling_manager_panel_actions_changes_nothing(): void
    {
        $delivery = $this->pendingDelivery();

        Livewire::actingAs($this->courier)->test(Index::class)
            ->set('selected', $delivery->id)
            ->call('cancelDelivery', 'Kuryer bekor qilmoqchi')
            ->call('assignCourier', '');

        Livewire::actingAs($this->courier)->test(Show::class, ['delivery' => $delivery])
            ->call('cancelDelivery', 'Kuryer bekor qilmoqchi')->assertForbidden();

        Livewire::actingAs($this->courier)->test(Show::class, ['delivery' => $delivery])
            ->call('assignCourier', '')->assertForbidden();

        $fresh = $delivery->fresh();
        $this->assertSame(DeliveryStatus::Pending, $fresh->status);
        $this->assertSame($this->courier->id, $fresh->assigned_user_id);
    }

    public function test_a_courier_cannot_add_photos_to_a_completed_delivery(): void
    {
        Storage::fake('local');
        $delivery = $this->pendingDelivery();
        app(DeliveryWorkflow::class)->complete($delivery->fresh(), $this->courier, ['recipient_name' => 'Aziz Karimov']);

        Livewire::actingAs($this->courier)->test(Show::class, ['delivery' => $delivery->fresh()])
            ->set('newPhotos', [UploadedFile::fake()->image('yuk-xati.jpg')])
            ->call('savePhotos')->assertForbidden();

        $this->assertSame(0, $delivery->fresh()->attachments()->count());
    }

    public function test_sales_managers_finance_and_couriers_cannot_open_delivery_or_reduce_components(): void
    {
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 3]]);
        $delivery = $this->pendingDelivery($order);

        Livewire::actingAs($this->otherManager)->test(Reduce::class, ['order' => $order->fresh()])->assertNotFound();
        Livewire::actingAs($this->finance)->test(Reduce::class, ['order' => $order->fresh()])->assertForbidden();
        Livewire::actingAs($this->courier)->test(Reduce::class, ['order' => $order->fresh()])->assertNotFound();
        Livewire::actingAs($this->salesManager)->test(Show::class, ['delivery' => $delivery])->assertNotFound();
        Livewire::actingAs($this->finance)->test(Complete::class, ['delivery' => $delivery])->assertNotFound();
        Livewire::actingAs($this->salesManager)->test(Form::class, ['order' => $order->fresh()])->assertForbidden();
    }

    public function test_the_edit_form_of_a_delivery_completed_meanwhile_saves_nothing(): void
    {
        $delivery = $this->pendingDelivery();
        $page = Livewire::actingAs($this->operator)->test(Form::class, ['delivery' => $delivery]);

        app(DeliveryWorkflow::class)->complete($delivery->fresh(), $this->courier, ['recipient_name' => 'Aziz Karimov']);

        $page->set('notes', 'Kech qoʻshilgan izoh')->call('save');

        $fresh = $delivery->fresh();
        $this->assertSame(DeliveryStatus::Delivered, $fresh->status);
        $this->assertNull($fresh->notes);
    }
}
