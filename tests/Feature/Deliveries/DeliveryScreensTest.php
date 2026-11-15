<?php

namespace Tests\Feature\Deliveries;

use App\Enums\CompanyStatus;
use App\Enums\DeliveryStatus;
use App\Enums\OrderStatus;
use App\Livewire\Crm\Dashboard;
use App\Livewire\Crm\Deliveries\Complete;
use App\Livewire\Crm\Deliveries\Form;
use App\Livewire\Crm\Deliveries\Index;
use App\Livewire\Crm\Deliveries\Show;
use App\Livewire\Crm\Orders\Index as OrdersIndex;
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

class DeliveryScreensTest extends TestCase
{
    use OrderFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
    }

    private function order(): Order
    {
        return $this->acceptedOrder($this->annualClient, [[$this->printer, 3], [$this->toner, 4]]);
    }

    private function pending(Order $order, float $qty = 2, array $extra = []): Delivery
    {
        return app(DeliveryWorkflow::class)->create($order->fresh(), $this->operator, [
            'lines' => [['order_item_id' => $order->items()->where('product_id', $this->printer->id)->value('id'), 'qty' => $qty]],
            'assigned_user_id' => $this->courier->id,
            'notes' => 'Ichki izoh: hisobni alohida yuborish',
            'courier_instructions' => 'Darvozada qoʻngʻiroq qiling',
            'contact_phone' => '998901112233',
            ...$extra,
        ])['delivery'];
    }

    public function test_roles_reach_the_right_screens(): void
    {
        $delivery = $this->pending($this->order());

        $this->actingAs($this->operator)->get(route('crm.deliveries'))->assertOk()->assertSee($delivery->number)->assertSee(__('deliveries.ui.filters.no_courier'));
        $this->actingAs($this->courier)->get(route('crm.deliveries'))->assertOk()->assertSee(__('deliveries.ui.courier_title'))->assertSee('data-courier-card', false)->assertSee('data-courier-nav', false);
        $this->actingAs($this->salesManager)->get(route('crm.deliveries'))->assertForbidden();
        $this->actingAs($this->finance)->get(route('crm.deliveries.show', $delivery))->assertForbidden();
        $this->actingAs($this->salesManager)->get(route('crm.deliveries.create', $delivery->order))->assertForbidden();
        $this->actingAs($this->courier)->get(route('crm.deliveries.edit', $delivery))->assertForbidden();
        $this->actingAs(User::factory()->create()->assignRole('delivery'))->get(route('crm.deliveries.show', $delivery))->assertNotFound();
        $this->actingAs(User::factory()->create()->assignRole('delivery'))->get(route('crm.deliveries.complete', $delivery))->assertNotFound();
    }

    public function test_list_search_chips_filters_and_quick_view(): void
    {
        $order = $this->order();
        $mine = $this->pending($order, 1);
        $unassigned = $this->pending($order, 1, ['assigned_user_id' => null]);

        Livewire::actingAs($this->operator)->test(Index::class)
            ->assertSee([$mine->number, $unassigned->number])
            ->call('toggleFilter', 'no_courier')
            ->assertSee($unassigned->number)->assertDontSee($mine->number)
            ->call('clearFilters')
            ->set('search', $order->number)
            ->assertSee([$mine->number, $unassigned->number])
            ->call('filterByStatus', 'delivered')
            ->assertSee('data-empty="filtered"', false)
            ->call('clearFilters')
            ->call('openDelivery', $mine->id)
            ->assertSee(['data-quick-view', 'data-action="complete"', 'data-action="cancel"', 'data-action="assign"'], false);
    }

    public function test_delivery_page_for_staff_and_the_courier_view(): void
    {
        $delivery = $this->pending($this->order());

        $this->actingAs($this->operator)->get(route('crm.deliveries.show', $delivery))->assertOk()
            ->assertSee(['Ichki izoh: hisobni alohida yuborish', 'Darvozada qoʻngʻiroq qiling', 'data-complete-bar', 'data-action="edit"', 'data-action="print"', 'data-map-link', 'data-call-link'], false)
            ->assertDontSee('soʻm');

        $this->actingAs($this->courier)->get(route('crm.deliveries.show', $delivery))->assertOk()
            ->assertSee(['Darvozada qoʻngʻiroq qiling', 'data-complete-bar', 'data-action="pdf"'], false)
            ->assertDontSee(['Ichki izoh: hisobni alohida yuborish', 'data-action="print"', 'data-action="edit"', 'data-order-link', 'data-one-c-section'], false);
    }

    public function test_assign_and_cancel_from_the_panel_and_courier_never_sees_the_cancel_reason(): void
    {
        $delivery = $this->pending($this->order());
        $other = User::factory()->create()->assignRole('delivery');

        Livewire::actingAs($this->operator)->test(Show::class, ['delivery' => $delivery])
            ->call('assignCourier', (string) $other->id)->assertReturned(null);
        $this->assertSame($other->id, $delivery->fresh()->assigned_user_id);

        Livewire::actingAs($this->operator)->test(Show::class, ['delivery' => $delivery->fresh()])
            ->call('cancelDelivery', '')->assertReturned(__('crm.confirm.reason_required'))
            ->call('cancelDelivery', 'Mijoz manzilni oʻzgartirdi')->assertReturned(null)
            ->assertSee('Mijoz manzilni oʻzgartirdi');
        $this->assertSame(DeliveryStatus::Cancelled, $delivery->fresh()->status);

        $this->actingAs($other)->get(route('crm.deliveries.show', $delivery))->assertOk()
            ->assertSee('data-courier-cancelled', false)->assertDontSee('Mijoz manzilni oʻzgartirdi');

        Livewire::actingAs($this->courier)->test(Show::class, ['delivery' => $delivery->fresh()])->assertNotFound();
    }

    public function test_new_delivery_form_prefills_open_qty_creates_and_redirects(): void
    {
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 3], [$this->toner, 4], [$this->service, 1]]);

        $component = Livewire::actingAs($this->operator)->test(Form::class, ['order' => $order])
            ->assertSee(['data-services-note'], false)
            ->assertSet('method', 'courier');
        $this->assertEquals(['3', '4'], array_values($component->get('qty')));

        $component->set('qty.'.$order->items()->where('product_id', $this->toner->id)->value('id'), '0')
            ->set('contactPhone', '998901112233')
            ->set('courierId', (string) $this->courier->id)
            ->call('save')
            ->assertRedirect();

        $delivery = Delivery::sole();
        $this->assertSame('3.000', $delivery->items->sole()->qty);
        $this->assertSame($this->courier->id, $delivery->assigned_user_id);
    }

    public function test_form_refuses_over_open_shows_the_reason_and_supports_pickup_and_other_address(): void
    {
        $order = $this->order();
        $printerLine = $order->items()->where('product_id', $this->printer->id)->value('id');
        $tonerLine = $order->items()->where('product_id', $this->toner->id)->value('id');

        Livewire::actingAs($this->operator)->test(Form::class, ['order' => $order])
            ->set('qty.'.$printerLine, '9')
            ->set('contactPhone', '998901112233')
            ->call('save')
            ->assertSet('formErrors', [__('deliveries.errors.over_open', ['line' => 1, 'open' => '3', 'unit' => 'pcs'])]);

        Livewire::actingAs($this->operator)->test(Form::class, ['order' => $order])
            ->set('method', 'pickup')
            ->assertSee('data-pickup-note', false)
            ->set('qty.'.$tonerLine, '0')
            ->call('save')->assertRedirect();

        Livewire::actingAs($this->operator)->test(Form::class, ['order' => $order->fresh()])
            ->set('addressChoice', 'other')
            ->set('addressText', 'Buxoro sh., Mustaqillik 3')
            ->set('contactPhone', '998901112233')
            ->call('save')->assertRedirect();

        $this->assertSame('Buxoro sh., Mustaqillik 3', Delivery::latest('number')->first()->address_text);
        $this->assertSame(1, $this->annualClient->addresses()->count());
    }

    public function test_blocked_client_and_nothing_open_are_read_only(): void
    {
        $order = $this->order();
        $this->annualClient->update(['status' => CompanyStatus::Blocked]);

        $this->actingAs($this->operator)->get(route('crm.deliveries.create', $order))->assertOk()
            ->assertSee([__('deliveries.errors.client_inactive'), 'data-refusal'], false)->assertDontSee('data-action="save"', false);

        $this->actingAs($this->operator)->get(route('crm.orders.show', $order))->assertOk()
            ->assertSee('data-action="new-delivery" disabled', false);
    }

    public function test_edit_pending_saves_and_keeps_the_open_cap(): void
    {
        $order = $this->order();
        $delivery = $this->pending($order, 2);
        $printerLine = $order->items()->where('product_id', $this->printer->id)->value('id');

        Livewire::actingAs($this->operator)->test(Form::class, ['delivery' => $delivery])
            ->assertSet('qty.'.$printerLine, '2')
            ->set('qty.'.$printerLine, '3')
            ->set('instructions', 'Yangi koʻrsatma')
            ->call('save')->assertRedirect(route('crm.deliveries.show', $delivery));

        $this->assertSame('3.000', $delivery->fresh()->items->sole()->qty);
        $this->assertSame('Yangi koʻrsatma', $delivery->fresh()->courier_instructions);
    }

    public function test_complete_page_full_short_conflict_and_redirects(): void
    {
        $order = $this->order();
        $delivery = $this->pending($order, 3);
        $item = $delivery->items->sole();

        $component = Livewire::actingAs($this->courier)->test(Complete::class, ['delivery' => $delivery])
            ->assertSee(['data-reason-block', 'data-photos-block', 'data-serials-block'], false)
            ->set("accepted.{$item->id}", '2')
            ->set('recipientName', 'Dilshod')
            ->call('complete')
            ->assertSet('formErrors', [__('deliveries.errors.reason_code_required')])
            ->assertSet('recipientName', 'Dilshod');

        // Someone else completes it meanwhile: the conflict names them, nothing changes for this user.
        app(DeliveryWorkflow::class)->complete($delivery, $this->operator, ['recipient_name' => 'Ofis']);
        $component->set('reasonCode', 'damaged')->call('complete')
            ->assertSet('conflict', __('deliveries.ui.complete.conflict', ['name' => $this->operator->name, 'time' => $delivery->fresh()->delivered_at->format('H:i')]))
            ->assertSee('data-conflict', false);

        $second = $this->pending($order->fresh(), 1, ['lines' => [['order_item_id' => $order->items()->where('product_id', $this->toner->id)->value('id'), 'qty' => 4]]]);
        Livewire::actingAs($this->courier)->test(Complete::class, ['delivery' => $second])
            ->set('recipientName', 'Dilshod')
            ->call('complete')
            ->assertRedirect(route('crm.deliveries'));
        $this->assertSame(DeliveryStatus::Delivered, $second->fresh()->status);
        $this->assertSame(OrderStatus::Delivered, $order->fresh()->status);

        $this->actingAs($this->courier)->get(route('crm.deliveries.complete', $second))->assertRedirect(route('crm.deliveries.show', $second));
    }

    public function test_complete_with_photos_and_managers_add_photos_later(): void
    {
        Storage::fake('local');
        $delivery = $this->pending($this->order(), 1);

        Livewire::actingAs($this->operator)->test(Complete::class, ['delivery' => $delivery])
            ->set('recipientName', 'D')
            ->set('photos', [UploadedFile::fake()->image('a.jpg')])
            ->call('complete')
            ->assertRedirect(route('crm.deliveries.show', $delivery));
        $this->assertSame(1, $delivery->attachments()->count());

        Livewire::actingAs($this->operator)->test(Show::class, ['delivery' => $delivery->fresh()])
            ->assertSee(['data-photos', 'data-add-photos'], false)
            ->set('newPhotos', [UploadedFile::fake()->image('b.jpg')])
            ->call('savePhotos')
            ->assertHasNoErrors();
        $this->assertSame(2, $delivery->attachments()->count());

        $this->actingAs($this->courier)->get(route('crm.deliveries.show', $delivery))->assertDontSee('data-add-photos', false);
    }

    public function test_order_page_section_progress_commands_and_list_chip(): void
    {
        $order = $this->order();
        $delivery = $this->pending($order, 3);
        app(DeliveryWorkflow::class)->complete($delivery, $this->courier, ['recipient_name' => 'D']);

        $this->actingAs($this->operator)->get(route('crm.orders.show', $order))->assertOk()
            ->assertSee(['data-order-deliveries', 'data-delivery-progress', 'data-action="new-delivery"', 'data-action="reduce"', 'data-action="close-remaining"'], false)
            ->assertSee(__('deliveries.ui.order.progress', ['done' => 1, 'total' => 2]))
            ->assertSee(route('crm.deliveries.show', $delivery));

        // Sales manager (own order): read-only section, no delivery links, no New delivery.
        $this->actingAs($this->salesManager)->get(route('crm.orders.show', $order))->assertOk()
            ->assertSee(['data-order-deliveries', 'data-action="reduce"'], false)
            ->assertDontSee(['data-action="new-delivery"', route('crm.deliveries.show', $delivery)], false);
        $this->actingAs($this->finance)->get(route('crm.orders.show', $order))->assertOk()
            ->assertSee('data-order-deliveries', false)->assertDontSee('data-action="reduce"', false);

        $other = $this->acceptedOrder($this->annualClient, [[$this->printer, 1]]);
        Livewire::actingAs($this->operator)->test(OrdersIndex::class)
            ->call('filterByStatus', 'partly-delivered')
            ->assertSee($order->number)->assertDontSee($other->number);
    }

    public function test_reduce_page_and_close_remaining(): void
    {
        $order = $this->order();
        $tonerLine = $order->items()->where('product_id', $this->toner->id)->value('id');

        $this->actingAs($this->operator)->get(route('crm.orders.reduce', ['order' => $order, 'mode' => 'close']))->assertOk()->assertSee('data-close-refused', false);
        $this->actingAs($this->finance)->get(route('crm.orders.reduce', $order))->assertForbidden();

        Livewire::actingAs($this->salesManager)->test(Reduce::class, ['order' => $order])
            ->set("qty.{$tonerLine}", '2')
            ->call('save')->assertSet('formErrors', [__('orders.errors.reason_required')])
            ->set('reason', 'Mijoz kamroq oladi')
            ->call('save')->assertRedirect(route('crm.orders.show', $order));

        $this->assertSame('2.000', $order->items()->whereKey($tonerLine)->value('qty'));
    }

    public function test_delivery_note_print_and_pdf_rights(): void
    {
        $delivery = $this->pending($this->order());

        $this->actingAs($this->operator)->get(route('crm.deliveries.print', $delivery))->assertOk()
            ->assertSee([$delivery->number, $delivery->order->number, $this->annualClient->tax_id, 'Darvozada qoʻngʻiroq qiling', $delivery->order->salesContract->number])
            ->assertDontSee(['Ichki izoh', 'soʻm', '6 900 000']);
        $this->actingAs($this->courier)->get(route('crm.deliveries.pdf', $delivery))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs(User::factory()->create()->assignRole('delivery'))->get(route('crm.deliveries.pdf', $delivery))->assertNotFound();
        $this->actingAs($this->salesManager)->get(route('crm.deliveries.print', $delivery))->assertForbidden();

        app(DeliveryWorkflow::class)->cancel($delivery, $this->operator, 'x');
        $this->actingAs($this->operator)->get(route('crm.deliveries.print', $delivery))->assertOk()->assertSee(__('deliveries.note.watermark_cancelled', [], 'ru'));
        $this->actingAs($this->courier)->get(route('crm.deliveries.pdf', $delivery))->assertForbidden();
    }

    public function test_the_form_and_the_complete_page_arm_the_unsaved_guard_only_after_a_change(): void
    {
        $order = $this->order();

        Livewire::actingAs($this->operator)->test(Form::class, ['order' => $order])
            ->assertSee(['data-unsaved-guard', 'data-unsaved="false"', 'data-guard-scope', 'window.crmLeaving = true'], false)
            ->set('instructions', 'Tushdan keyin')
            ->assertSee('data-unsaved="true"', false);

        $delivery = $this->pending($order, 1);
        Livewire::actingAs($this->operator)->test(Form::class, ['delivery' => $delivery])
            ->assertSee('data-unsaved="false"', false)
            ->set('notes', 'Boshqa izoh')
            ->assertSee('data-unsaved="true"', false);

        Livewire::actingAs($this->courier)->test(Complete::class, ['delivery' => $delivery])
            ->assertSee(['data-unsaved-guard', 'data-unsaved="false"', 'window.crmLeaving = true'], false)
            ->set('recipientName', 'Dilshod')
            ->assertSee('data-unsaved="true"', false);
    }

    /**
     * Deferred wire:model and $wire.$set(…, false) never reach the server before a link click, so both pages use the
     * guard's sticky mode: any input/change latches dirty in the browser, and the steppers / All / Nothing buttons
     * latch it with crm-guard-dirty. (The latch itself is client-side JS; only a browser can exercise it.)
     */
    public function test_both_pages_use_the_sticky_guard_and_the_steppers_latch_it_while_other_pages_keep_the_bridge(): void
    {
        $order = $this->order();
        $delivery = $this->pending($order, 1);

        $this->actingAs($this->operator)->get(route('crm.deliveries.create', $order))->assertOk()
            ->assertSee(['data-guard-sticky', "addEventListener('change', this.onInput)", 'crm-guard-dirty.window'], false)
            ->assertDontSee('this.typedTimer = setTimeout', false);

        $this->actingAs($this->courier)->get(route('crm.deliveries.complete', $delivery))->assertOk()
            ->assertSee(['data-guard-sticky', "touched() { window.dispatchEvent(new CustomEvent('crm-guard-dirty')); }", 'step(id, delta) { this.touched();', 'all(full) { this.touched();'], false);

        // An existing guarded page is unchanged: the 2.5 s bridge, no sticky latch.
        $this->actingAs($this->operator)->get(route('crm.clients.create'))->assertOk()
            ->assertSee('this.typedTimer = setTimeout', false)
            ->assertDontSee('data-guard-sticky', false);
    }

    public function test_the_delivery_note_formats_the_contact_phone(): void
    {
        $delivery = $this->pending($this->order(), 1, ['contact_phone' => '998907833978']);

        $this->actingAs($this->operator)->get(route('crm.deliveries.print', $delivery))->assertOk()
            ->assertSee('+998 90 783 39 78')->assertDontSee('998907833978');
    }

    public function test_couriers_land_on_their_deliveries(): void
    {
        $this->assertSame(route('crm.deliveries'), $this->courier->crmHomeUrl());
        $this->assertSame(route('crm.dashboard'), $this->operator->crmHomeUrl());

        Livewire::actingAs($this->courier)->test(Dashboard::class)->assertRedirect(route('crm.deliveries'));
        $this->actingAs($this->operator)->get(route('crm.dashboard'))->assertOk();
    }
}
