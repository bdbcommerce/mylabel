<?php

namespace Tests\Feature\Invoices;

use App\Enums\ClientInvoiceStatus;
use App\Livewire\Crm\Invoices\Show;
use App\Livewire\Crm\Orders\Show as OrderShow;
use App\Models\ClientInvoice;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * QA probes for S11 Part A: DB-level guards, direct Livewire calls by every non-manager role, and a draft saved on a
 * later day.
 */
class InvoiceQaProbesTest extends TestCase
{
    use InvoiceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        Queue::fake();
    }

    public function test_the_database_refuses_a_second_active_invoice_for_one_delivery(): void
    {
        $invoice = $this->issuedInvoice($this->deliver($this->mixedOrder(), $this->printer, 1));
        $row = DB::table('client_invoices')->where('id', $invoice->id)->first();

        $copy = fn (string $status): array => [
            'id' => (string) str()->ulid(),
            'status' => $status,
            'company_id' => $row->company_id,
            'order_id' => $row->order_id,
            'delivery_id' => $row->delivery_id,
            'currency' => 'UZS',
            'language' => 'uz',
            'created_at' => now(),
            'updated_at' => now(),
        ];

        DB::table('client_invoices')->insert($copy('cancelled'));
        $this->assertSame(2, DB::table('client_invoices')->where('delivery_id', $row->delivery_id)->count(), 'A cancelled one may sit next to the active one.');

        $this->expectException(QueryException::class);
        DB::table('client_invoices')->insert($copy('draft'));
    }

    public function test_the_database_refuses_a_service_line_billed_twice(): void
    {
        $order = $this->serviceOnlyOrder();
        $invoice = $this->workflow()->createForServices($order, $this->finance);
        $line = $invoice->items()->whereNotNull('billed_service_order_item_id')->firstOrFail();

        $this->expectException(QueryException::class);
        DB::table('client_invoice_items')->insert([
            'client_invoice_id' => $invoice->id,
            'line_no' => 9,
            'name' => 'dup',
            'qty' => 1,
            'unit_price' => 1,
            'line_total' => 1,
            'vat_amount' => 0,
            'order_item_id' => $line->order_item_id,
            'billed_service_order_item_id' => $line->billed_service_order_item_id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_viewers_calling_the_draft_commands_directly_are_refused(): void
    {
        $draft = $this->workflow()->createForDelivery($this->deliver($this->mixedOrder(), $this->printer, 1), $this->finance);
        $technician = User::factory()->create()->assignRole('technical-service');

        foreach ([$this->salesManager, $this->operator, $technician] as $viewer) {
            foreach ([['save'], ['prepareIssue'], ['issueInvoice', ''], ['deleteInvoice']] as $call) {
                Livewire::actingAs($viewer)->test(Show::class, ['invoice' => $draft])
                    ->call(...$call)
                    ->assertForbidden();
            }
        }

        $this->assertSame(ClientInvoiceStatus::Draft, $draft->fresh()->status);
        $this->assertNull($draft->fresh()->number);
    }

    public function test_viewers_calling_cancel_directly_are_refused_and_out_of_scope_is_404(): void
    {
        $invoice = $this->issuedInvoice($this->deliver($this->mixedOrder(), $this->printer, 1));

        foreach ([$this->salesManager, $this->operator] as $viewer) {
            Livewire::actingAs($viewer)->test(Show::class, ['invoice' => $invoice])
                ->call('cancelInvoice', 'nope')
                ->assertForbidden();
        }

        $this->actingAs($this->otherManager)->get(route('crm.invoices.show', $invoice))->assertNotFound();
        $this->actingAs($this->otherManager)->get(route('crm.invoices.pdf', $invoice))->assertNotFound();
        $this->actingAs($this->courier)->get(route('crm.invoices.show', $invoice))->assertForbidden();
        $this->assertSame(ClientInvoiceStatus::Issued, $invoice->fresh()->status);
    }

    public function test_viewers_cannot_create_an_invoice_from_the_order_page(): void
    {
        $order = $this->mixedOrder();
        $delivery = $this->deliver($order, $this->printer, 1);

        foreach ([$this->salesManager, $this->operator] as $viewer) {
            Livewire::actingAs($viewer)->test(OrderShow::class, ['order' => $order->fresh()])
                ->call('createDeliveryInvoice', $delivery->id)
                ->assertForbidden();
        }

        $this->assertSame(0, ClientInvoice::query()->count());
    }

    public function test_an_untouched_draft_from_an_earlier_day_can_still_be_saved(): void
    {
        $this->travelTo(now()->subDays(20));
        $draft = $this->workflow()->createForDelivery($this->deliver($this->mixedOrder(), $this->printer, 1), $this->finance);
        $this->travelBack();

        // Stored due date is in the past now (computed on the creation day); the user only edits the note.
        $this->assertTrue($draft->fresh()->due_date->lt(today()));

        Livewire::actingAs($this->finance)->test(Show::class, ['invoice' => $draft->fresh()])
            ->set('notes', 'Call the accountant first')
            ->call('save')
            ->assertHasNoErrors();
    }
}
