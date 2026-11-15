<?php

namespace Tests\Feature\Invoices;

use App\Livewire\Crm\Invoices\Index;
use App\Livewire\Crm\Invoices\Show;
use App\Models\ClientInvoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S11 review §7 / spec §1: who sees and does what with client invoices.
 */
class InvoiceAccessTest extends TestCase
{
    use InvoiceFixtures, RefreshDatabase;

    private User $technician;

    private User $purchaser;

    private ClientInvoice $own;

    private ClientInvoice $others;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        Queue::fake();
        $this->technician = User::factory()->create()->assignRole('technical-service');
        $this->purchaser = User::factory()->create()->assignRole('purchase-manager');

        // annualClient is managed by salesManager, perOrderClient by otherManager.
        $this->own = $this->issuedInvoice($this->deliver($this->mixedOrder(), $this->printer, 1));
        $this->others = $this->issuedInvoice($this->deliver($this->acceptedOrder($this->perOrderClient, [[$this->printer, 1]]), $this->printer, 1));
    }

    public function test_the_list_opens_for_viewers_and_is_403_for_delivery_and_purchasing(): void
    {
        foreach ([$this->admin, $this->finance, $this->operator, $this->technician, $this->salesManager] as $user) {
            $this->actingAs($user)->get(route('crm.invoices'))->assertOk();
        }

        foreach ([$this->courier, $this->purchaser] as $user) {
            $this->actingAs($user)->get(route('crm.invoices'))->assertForbidden();
            $this->actingAs($user)->get(route('crm.invoices.show', $this->own))->assertForbidden();
            $this->actingAs($user)->get(route('crm.invoices.pdf', $this->own))->assertForbidden();
        }
    }

    public function test_sales_managers_see_only_invoices_of_their_orders(): void
    {
        $this->actingAs($this->salesManager)->get(route('crm.invoices.show', $this->own))->assertOk();
        $this->actingAs($this->salesManager)->get(route('crm.invoices.show', $this->others))->assertNotFound();
        $this->actingAs($this->salesManager)->get(route('crm.invoices.pdf', $this->others))->assertNotFound();

        Livewire::actingAs($this->salesManager)->test(Index::class)
            ->assertSee($this->own->number)
            ->assertDontSee($this->others->number)
            ->assertDontSee('data-chip="to_bill"', false);

        $this->assertSame([$this->own->id], ClientInvoice::query()->visibleTo($this->salesManager)->pluck('id')->all());
        $this->assertSame([$this->others->id], ClientInvoice::query()->visibleTo($this->otherManager)->pluck('id')->all());
    }

    public function test_finance_operator_and_technical_service_see_every_invoice(): void
    {
        foreach ([$this->admin, $this->finance, $this->operator, $this->technician] as $user) {
            $this->assertEqualsCanonicalizing([$this->own->id, $this->others->id], ClientInvoice::query()->visibleTo($user)->pluck('id')->all(), $user->getRoleNames()->first());
            $this->actingAs($user)->get(route('crm.invoices.show', $this->others))->assertOk();
        }
    }

    public function test_only_admin_and_finance_get_the_commands(): void
    {
        foreach ([$this->admin, $this->finance] as $user) {
            Livewire::actingAs($user)->test(Show::class, ['invoice' => $this->own])
                ->assertSee('data-action="cancel"', false)
                ->assertSee('data-action="pdf"', false);
        }

        foreach ([$this->operator, $this->technician, $this->salesManager] as $user) {
            Livewire::actingAs($user)->test(Show::class, ['invoice' => $this->own])
                ->assertDontSee('data-action="cancel"', false)
                ->assertDontSee('data-action="issue"', false)
                ->assertSee('data-action="pdf"', false);
        }

        Livewire::actingAs($this->operator)->test(Show::class, ['invoice' => $this->own])
            ->call('cancelInvoice', 'x')
            ->assertForbidden();
    }

    public function test_technical_service_sees_the_order_number_as_text(): void
    {
        Livewire::actingAs($this->technician)->test(Show::class, ['invoice' => $this->own])
            ->assertSee($this->own->order->number)
            ->assertDontSee('data-order-link', false);

        Livewire::actingAs($this->finance)->test(Show::class, ['invoice' => $this->own])
            ->assertSee('data-order-link', false);
    }

    public function test_drafts_have_no_pdf_and_viewers_print_issued_ones(): void
    {
        $draft = $this->workflow()->createForDelivery($this->deliver($this->mixedOrder(), $this->printer, 1), $this->finance);

        $this->actingAs($this->finance)->get(route('crm.invoices.pdf', $draft))->assertForbidden();
        $this->actingAs($this->finance)->get(route('crm.invoices.print', $draft))->assertForbidden();
        $this->actingAs($this->operator)->get(route('crm.invoices.print', $this->own))->assertOk();
        $this->actingAs($this->salesManager)->get(route('crm.invoices.pdf', $this->own))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_creating_from_another_component_needs_manage_and_scope(): void
    {
        $delivery = $this->deliver($this->mixedOrder(), $this->printer, 1);

        Livewire::actingAs($this->operator)->test(\App\Livewire\Crm\Orders\Show::class, ['order' => $delivery->order])
            ->call('createDeliveryInvoice', $delivery->id)
            ->assertForbidden();
    }
}
