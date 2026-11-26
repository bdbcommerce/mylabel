<?php

namespace Tests\Feature\ServiceTickets;

use App\Enums\AttachmentKind;
use App\Enums\DocumentHistoryEvent;
use App\Enums\ServiceBilling;
use App\Enums\ServiceTicketStatus;
use App\Livewire\Crm\Service\Equipment\Index as EquipmentIndex;
use App\Livewire\Crm\Service\Tickets\Create;
use App\Livewire\Crm\Service\Tickets\Show;
use App\Models\ClientInvoice;
use App\Models\Product;
use App\Models\ServiceTicket;
use App\Services\Documents\OfferDocument;
use App\Services\ServiceTickets\ServiceQueues;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use ReflectionMethod;
use Tests\TestCase;

/**
 * S14 Part B fix round (QA FAIL + two design reviews): the R7 guard on every save path, panel commands with unsaved
 * lines, comma quantities, the line list, the create-page comboboxes, slip photos after the handover, ticket invoices
 * naming their ticket and the smaller fixes.
 */
class ServiceScreensRoundTwoTest extends TestCase
{
    use RefreshDatabase, ServiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpService();
    }

    public function test_the_reapproval_guard_reads_the_page_root_by_id_so_the_save_button_asks_too(): void
    {
        $ticket = $this->approvedRepair();

        $html = Livewire::actingAs($this->technician)->test(Show::class, ['ticket' => $ticket])
            ->call('addProduct', $this->labour->id)
            ->assertSee('data-reapprove="1"', false)
            ->assertSee('data-reapprove-first="1"', false)
            ->html();

        // QA M1: the Save button sits inside x-crm.document-page's own x-data, where $root is .doc-page.
        $this->assertStringContainsString('id="service-ticket-page"', $html);
        $this->assertStringContainsString("document.getElementById('service-ticket-page')", $html);
        $this->assertStringNotContainsString('$root.dataset', $html);
        $this->assertMatchesRegularExpression('/<button[^>]*x-on:click="save\(\)"[^>]*data-action="save"/', $html);
    }

    public function test_a_panel_command_never_sends_a_ticket_back_for_approval_on_the_way(): void
    {
        $ticket = $this->approvedRepair();
        $items = $ticket->items()->count();

        $page = Livewire::actingAs($this->technician)->test(Show::class, ['ticket' => $ticket])
            ->call('addProduct', $this->labour->id)
            ->call('workDone', 'repaired', 'Kallak almashtirildi')
            ->assertReturned(__('service_ui.reapproval.command_blocked'))
            ->assertHasErrors('transition');

        $this->assertSame(ServiceTicketStatus::InProgress, $ticket->fresh()->status);
        $this->assertSame($items, $ticket->items()->count());
        $page->assertSee(__('service_ui.reapproval.command_blocked'));
    }

    public function test_a_panel_command_saves_unsaved_lines_first_and_says_why_when_that_fails(): void
    {
        $ticket = $this->diagnosing();

        Livewire::actingAs($this->technician)->test(Show::class, ['ticket' => $ticket])
            ->call('addProduct', $this->labour->id)
            ->set('lines.0.qty', 'abc')
            ->set('diagnosis', 'Kallak kuygan')
            ->call('sendEstimate')
            ->assertHasErrors('transition')
            ->assertDontSee('refresh');
        $this->assertSame(ServiceTicketStatus::Diagnosing, $ticket->fresh()->status);

        Livewire::actingAs($this->technician)->test(Show::class, ['ticket' => $ticket->fresh()])
            ->call('addProduct', $this->labour->id)
            ->set('diagnosis', 'Kallak kuygan')
            ->call('sendEstimate')
            ->assertSet('ticket.status', ServiceTicketStatus::AwaitingApproval);
        $this->assertSame(1, $ticket->items()->count());
    }

    public function test_a_comma_quantity_counts_in_the_totals_the_dialogs_and_the_reapproval_warning(): void
    {
        $ticket = $this->diagnosing();

        $page = Livewire::actingAs($this->technician)->test(Show::class, ['ticket' => $ticket])
            ->call('addProduct', $this->labour->id)
            ->set('lines.0.qty', '1,5')
            ->set('diagnosis', 'Ish');
        $this->assertSame(375_000.0, $page->instance()->preview['billable']);
        // The Send estimate dialog shows the amount that will be sent (the unsaved lines).
        $page->assertSee(OfferDocument::money(375_000))->assertSee(__('service_ui.estimate.unsaved_saved_first'));

        $page->call('save')->assertHasNoErrors();
        $this->assertSame(1.5, (float) $ticket->items()->value('qty'));
    }

    public function test_a_comma_quantity_raises_the_reapproval_warning(): void
    {
        $approved = $this->approvedRepair();
        $labourIndex = $approved->items->search(fn ($item) => $item->product_id === $this->labour->id);
        Livewire::actingAs($this->technician)->test(Show::class, ['ticket' => $approved])
            ->set("lines.{$labourIndex}.qty", '1,5')
            ->assertSee('data-reapprove="1"', false);
    }

    public function test_the_line_list_has_a_header_the_unit_and_labelled_cards(): void
    {
        $ticket = $this->approvedRepair();

        Livewire::actingAs($this->technician)->test(Show::class, ['ticket' => $ticket])
            ->assertSee('data-lines-head', false)
            ->assertSee('@2xl:grid-cols-', false)
            ->assertSee(__('service_ui.lines.columns.qty'))
            ->assertSee(__('service_ui.lines.client_pays_full'))
            ->assertSee(Product::unitLabel('hour'));

        // Read-only viewers get the reason, not the editor hint.
        Livewire::actingAs($this->operator)->test(Show::class, ['ticket' => $ticket])
            ->assertSee(__('service_ui.lines.locked_technician'))
            ->assertDontSee(__('service_ui.lines.hint'));
    }

    public function test_work_done_and_finish_test_start_from_the_diagnosis_typed_on_the_page(): void
    {
        $atClick = 'document.getElementById(&#039;diagnosis&#039;); return field ? { reasonValue: field.value }';
        $ticket = $this->approvedRepair();

        Livewire::actingAs($this->technician)->test(Show::class, ['ticket' => $ticket])
            ->assertSee($atClick, false)
            ->set('diagnosis', 'Kallak va val almashtirildi')
            ->call('workDone', 'repaired', 'Kallak va val almashtirildi')
            ->assertSet('ticket.status', ServiceTicketStatus::Ready);
        $this->assertSame('Kallak va val almashtirildi', $ticket->fresh()->diagnosis);

        $preSale = ServiceTicket::factory()->preSale()->diagnosing()->create(['technician_id' => $this->technician->id]);
        $html = Livewire::actingAs($this->technician)->test(Show::class, ['ticket' => $preSale])->html();
        $this->assertMatchesRegularExpression('/finishTest\(.*?'.preg_quote($atClick, '/').'/s', $html);
    }

    public function test_serial_options_are_not_a_livewire_action(): void
    {
        $this->assertFalse(method_exists(Show::class, 'serialOptions'));
        $this->assertTrue((new ReflectionMethod(Show::class, 'serialOptionsFor'))->isPrivate());
    }

    public function test_command_guards_wait_for_parts_and_the_bar_command(): void
    {
        $ticket = $this->diagnosing();

        // No diagnosis, no billable line: Send estimate is disabled with the reason (panel and bar).
        Livewire::actingAs($this->technician)->test(Show::class, ['ticket' => $ticket])
            ->assertSee(__('service_ui.guards.diagnosis'))
            ->assertSee('data-bar-command', false);
    }

    public function test_wait_for_parts_only_with_a_short_line_and_work_done_in_the_bar(): void
    {
        $approved = $this->approvedRepair();
        Livewire::actingAs($this->technician)->test(Show::class, ['ticket' => $approved])
            ->assertDontSee('data-action="wait-parts"', false)
            ->assertSee('data-action="work-done" data-bar-command', false);
    }

    public function test_assign_needs_a_real_choice(): void
    {
        $ticket = $this->diagnosing();

        Livewire::actingAs($this->admin)->test(Show::class, ['ticket' => $ticket])
            ->call('assignTechnician', '')->assertReturned(__('service_ui.assign.required'))
            ->call('assignTechnician', (string) $this->technician->id)->assertReturned(__('service_ui.assign.unchanged'))
            ->call('assignTechnician', (string) $this->otherTechnician->id)->assertReturned(null);

        $this->assertSame($this->otherTechnician->id, $ticket->fresh()->technician_id);
    }

    public function test_slip_photos_can_be_added_after_the_handover_and_are_logged(): void
    {
        Storage::fake('local');
        $ticket = $this->approvedRepair();
        $ready = $this->service()->workDone($ticket->fresh(), $this->technician, ['resolution' => 'repaired']);
        $closed = $this->service()->handOver($ready, $this->operator, ['recipient' => 'Dilshod']);

        Livewire::actingAs($this->operator)->test(Show::class, ['ticket' => $closed])
            ->assertSee('data-add-slip-photos', false)
            ->set('morePhotos', [UploadedFile::fake()->image('slip.jpg')])
            ->call('addSlipPhotos')
            ->assertHasNoErrors()
            ->assertSet('morePhotos', []);

        $this->assertSame(1, $closed->attachments()->where('kind', AttachmentKind::HandoverSlip)->count());
        $this->assertTrue($closed->statusHistory()->where('event', DocumentHistoryEvent::PhotosAdded)->exists());

        // Finance only reads.
        Livewire::actingAs($this->finance)->test(Show::class, ['ticket' => $closed->fresh()])
            ->assertDontSee('data-add-slip-photos', false);
    }

    public function test_the_create_page_pickers_are_comboboxes_and_a_refused_submit_keeps_the_guard(): void
    {
        $html = Livewire::actingAs($this->operator)->test(Create::class)
            ->set('companySearch', 'Chil')
            ->assertSee('role="combobox"', false)
            ->assertSee('aria-controls="company-results"', false)
            ->assertSee('name="ticket-type"', false)
            ->html();
        $this->assertStringContainsString('if (scanning) { close() }', $html);
        $this->assertStringContainsString('opened !== true', $html);

        Livewire::actingAs($this->operator)->test(Create::class)
            ->call('create')->assertReturned(false);
    }

    public function test_just_opened_shows_the_receipt_print_button_in_the_banner(): void
    {
        $ticket = $this->openRepair();

        $this->actingAs($this->operator)->withSession(['status' => 'SRV ochildi', 'service_ticket_opened' => $ticket->id])
            ->get(route('crm.service-tickets.show', $ticket))
            ->assertOk()
            ->assertSee('data-opened-print', false)
            ->assertSee(__('service_ui.create.print_receipt'));
    }

    public function test_a_ticket_invoice_names_and_links_its_ticket(): void
    {
        $ticket = $this->approvedRepair();
        $ready = $this->service()->workDone($ticket->fresh(), $this->technician, ['resolution' => 'repaired']);
        Livewire::actingAs($this->finance)->test(Show::class, ['ticket' => $ready])->call('createTicketInvoice', $ready->id);
        $invoice = ClientInvoice::sole();

        $this->actingAs($this->finance)->get(route('crm.invoices.show', $invoice))->assertOk()
            ->assertSee($ready->number)->assertSee(route('crm.service-tickets.show', $ready), false);
        $this->actingAs($this->finance)->get(route('crm.invoices'))->assertOk()->assertSee($ready->number);
    }

    public function test_operators_have_no_mine_chip_and_the_equipment_list_shows_the_last_ticket(): void
    {
        $this->assertNotContains('mine', ServiceQueues::chipsFor($this->operator));
        $this->assertContains('mine', ServiceQueues::chipsFor($this->technician));

        $ticket = $this->openRepair();
        Livewire::actingAs($this->admin)->test(EquipmentIndex::class)
            ->assertSee('data-last-ticket', false)
            ->assertSee($ticket->number);
    }

    public function test_the_override_flag_names_the_change(): void
    {
        $ticket = $this->diagnosing($this->warrantyUnit);
        $this->service()->changeBilling($ticket->fresh(), $this->technician, 'paid', 'Suv tekkan');

        $this->actingAs($this->admin)->get(route('crm.service-tickets', ['f' => 'overrides']))->assertOk()
            ->assertSee(__('service_ui.flags.override_billing', ['from' => mb_strtolower(ServiceBilling::Warranty->label()), 'to' => mb_strtolower(ServiceBilling::Paid->label())]));
    }
}
