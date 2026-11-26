<?php

namespace Tests\Feature\ServiceTickets;

use App\Enums\EquipmentStatus;
use App\Enums\LeadKind;
use App\Enums\ServiceTicketStatus;
use App\Livewire\Crm\Service\Equipment\Index as EquipmentIndex;
use App\Livewire\Crm\Service\Equipment\Show as EquipmentShow;
use App\Livewire\Crm\Service\PartsWanted;
use App\Livewire\Crm\Service\Tickets\Create;
use App\Livewire\Crm\Service\Tickets\Index;
use App\Livewire\Crm\Service\Tickets\Show;
use App\Livewire\Crm\Settings\Service as SettingsService;
use App\Models\ClientInvoice;
use App\Models\Equipment;
use App\Models\Lead;
use App\Models\ServiceTicket;
use App\Services\ServiceTickets\ServiceSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S14 Part B: routes and the role matrix, the main commands through Livewire, prints, the equipment register, the
 * parts list and Settings → Xizmat.
 */
class ServiceScreensTest extends TestCase
{
    use RefreshDatabase, ServiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpService();
    }

    public function test_the_role_matrix_on_every_route(): void
    {
        $ticket = $this->openRepair();

        foreach (['admin', 'operator', 'technician', 'salesManager', 'finance'] as $who) {
            $this->actingAs($this->{$who})->get(route('crm.service-tickets'))->assertOk();
            $this->actingAs($this->{$who})->get(route('crm.service-tickets.show', $ticket))->assertOk()->assertSee($ticket->number);
        }

        $this->actingAs($this->otherManager)->get(route('crm.service-tickets.show', $ticket))->assertNotFound();
        // Spec §1: no service-tickets.view → 404 (not 403).
        $this->actingAs($this->purchaser)->get(route('crm.service-tickets'))->assertNotFound();
        $this->actingAs($this->purchaser)->get(route('crm.service-tickets.show', $ticket))->assertNotFound();
        $this->actingAs($this->courier)->get(route('crm.service-tickets'))->assertNotFound();

        $this->actingAs($this->operator)->get(route('crm.service-tickets.create'))->assertOk();
        $this->actingAs($this->salesManager)->get(route('crm.service-tickets.create'))->assertForbidden();
        $this->actingAs($this->finance)->get(route('crm.service-tickets.create'))->assertForbidden();

        foreach (['admin', 'technician', 'operator', 'salesManager', 'purchaser'] as $who) {
            $this->actingAs($this->{$who})->get(route('crm.equipment'))->assertOk();
            $this->actingAs($this->{$who})->get(route('crm.equipment.show', $this->oldUnit))->assertOk()->assertSee($this->oldUnit->serial_number);
        }
        $this->actingAs($this->finance)->get(route('crm.equipment'))->assertForbidden();

        $this->actingAs($this->purchaser)->get(route('crm.service-parts'))->assertOk();
        $this->actingAs($this->courier)->get(route('crm.service-parts'))->assertForbidden();

        $this->actingAs($this->admin)->get(route('crm.settings.service'))->assertOk();
        $this->actingAs($this->operator)->get(route('crm.settings.service'))->assertForbidden();
    }

    public function test_the_sidebar_shows_the_service_group_with_role_badges(): void
    {
        $this->openRepair();

        $this->actingAs($this->technician)->get(route('crm.service-tickets'))
            ->assertSee(__('crm.nav.groups.service'))->assertSee('data-nav-badge="service-tickets"', false);
        $this->actingAs($this->purchaser)->get(route('crm.equipment'))
            ->assertSee(__('crm.nav.service-parts'))->assertDontSee(__('crm.nav.service-tickets'));
        $this->actingAs($this->finance)->get(route('crm.service-tickets'))->assertDontSee(__('crm.nav.equipment'));
    }

    public function test_the_list_chips_default_per_role_search_and_quick_view(): void
    {
        $ticket = $this->diagnosing();

        Livewire::actingAs($this->technician)->test(Index::class)->assertSet('filter', 'mine')->assertSee($ticket->number);
        Livewire::actingAs($this->operator)->test(Index::class)->assertSet('filter', 'open')->assertDontSee('data-chip="overrides"', false)
            ->set('search', 'D4J2138')->assertSee($ticket->number)
            ->set('search', 'NOPE-999')->assertDontSee($ticket->number)
            ->set('search', '')
            ->call('openTicket', $ticket->id)->assertSee('data-quick-view', false)->assertSee(__('service_ui.print.receipt'));
        Livewire::actingAs($this->admin)->test(Index::class)->assertSee('data-chip="overrides"', false);
    }

    public function test_creating_a_repair_ticket_from_the_form_with_the_serial_filling_the_client(): void
    {
        Livewire::actingAs($this->operator)->test(Create::class)
            ->set('serialSearch', 'd4j213800721')
            ->assertSet('equipmentId', $this->oldUnit->id)
            ->assertSet('companyId', $this->annualClient->id)
            ->assertSee(__('service_ui.create.from_serial'))
            ->call('create')->assertHasErrors('reported_fault')
            ->set('contactId', $this->contact->id)
            ->set('fault', 'Chiziq qoldiradi')
            ->call('create')->assertHasNoErrors()->assertRedirect();

        $ticket = ServiceTicket::sole();
        $this->assertSame($this->oldUnit->id, $ticket->equipment_id);
        $this->assertSame('Chiziq qoldiradi', $ticket->reported_fault);
    }

    public function test_a_manual_unit_and_a_pre_sale_test_from_the_form(): void
    {
        Livewire::actingAs($this->operator)->test(Create::class)
            ->call('pickCompany', $this->annualClient->id)
            ->set('contactId', $this->contact->id)
            ->set('serialSearch', 'XYZ-NOT-THERE')
            ->call('useManualUnit')
            ->set('unit.model_text', 'Canon LBP')
            ->set('unit.warranty_until', today()->addMonth()->format('Y-m-d'))
            ->set('fault', 'Yoqilmayapti')
            ->call('create')->assertHasErrors('unit.warranty_source_note')
            ->set('unit.warranty_source_note', 'Kafolat taloni')
            ->call('create')->assertHasNoErrors()->assertRedirect();

        $this->assertSame('XYZ-NOT-THERE', ServiceTicket::sole()->equipment->serial_number);

        $stock = Equipment::factory()->used()->create(['product_id' => $this->printer->id, 'serial_number' => 'PS-STOCK-1']);
        Livewire::actingAs($this->technician)->test(Create::class, ['equipmentParam' => (string) $stock->id])
            ->assertSet('type', 'pre_sale')->assertSet('equipmentId', $stock->id)
            ->call('create')->assertRedirect();

        $this->assertSame(EquipmentStatus::Reserved, $stock->fresh()->status);
    }

    public function test_a_sales_manager_opens_a_ticket_from_their_repair_lead(): void
    {
        $lead = Lead::factory()->fromWebsiteForm(LeadKind::Repair)->create(['manager_id' => $this->salesManager->id, 'matched_company_id' => $this->annualClient->id, 'matched_user_id' => $this->contact->id]);

        $this->actingAs($this->salesManager)->get(route('crm.leads.show', $lead))->assertSee(__('service_ui.lead.open_ticket'));
        $this->actingAs($this->salesManager)->get(route('crm.service-tickets.create', ['lead' => $lead->id]))->assertOk()->assertSee(__('service_ui.create.open_lead'));

        Livewire::actingAs($this->salesManager)->test(Create::class, ['leadId' => (string) $lead->id])
            ->assertSet('companyId', $this->annualClient->id)->assertSet('fault', 'Etiketka xira chiqadi')
            ->call('useManualUnit')->set('unit.model_text', 'Zebra ZD421t')->set('unit.serial', 'D4J21234')
            ->call('create')->assertHasNoErrors()->assertRedirect();

        $this->assertSame($lead->id, ServiceTicket::sole()->source_lead_id);
    }

    public function test_the_technician_works_the_ticket_page_from_lines_to_handover_and_finance_invoices_it(): void
    {
        Storage::fake('local');
        $ticket = $this->diagnosing();

        $page = Livewire::actingAs($this->technician)->test(Show::class, ['ticket' => $ticket])
            ->assertSee(__('service_ui.diagnosis.title'))
            ->set('productSearch', 'PH-ZD')->call('addProduct', $this->printhead->id)
            ->set('productSearch', 'SRV-LAB')->call('addProduct', $this->labour->id)
            ->set('diagnosis', 'Kallak kuygan')
            ->call('save')->assertHasNoErrors();

        $this->assertSame(2, $ticket->items()->count());
        $this->assertSame(1_750_000.0, (float) $ticket->fresh()->total);

        $page->call('sendEstimate')->assertSet('ticket.status', ServiceTicketStatus::AwaitingApproval);

        // Front desk (service-tickets.manage, which technical service also holds) records the client's answer; here the operator.
        Livewire::actingAs($this->operator)->test(Show::class, ['ticket' => $ticket->fresh()])
            ->call('recordApproval', (string) $this->contact->id, [], 'phone', '')
            ->assertSet('ticket.status', ServiceTicketStatus::InProgress);

        Livewire::actingAs($this->technician)->test(Show::class, ['ticket' => $ticket->fresh()])
            ->call('workDone', 'repaired', 'Kallak almashtirildi')->assertSet('ticket.status', ServiceTicketStatus::Ready);

        Livewire::actingAs($this->operator)->test(Show::class, ['ticket' => $ticket->fresh()])
            ->set('slipPhotos', [UploadedFile::fake()->image('slip.jpg')])
            ->call('handOver', ['recipient' => 'Dilshod'])
            ->assertSet('ticket.status', ServiceTicketStatus::Closed);

        $this->assertSame(1, $ticket->fresh()->attachments()->count());

        Livewire::actingAs($this->finance)->test(Show::class, ['ticket' => $ticket->fresh()])
            ->assertSee(__('invoices.actions.create'))
            ->call('createTicketInvoice', $ticket->id)->assertRedirect();
        $this->assertSame($ticket->id, ClientInvoice::sole()->service_ticket_id);

        $this->actingAs($this->operator)->get(route('crm.service-tickets.handover', $ticket))->assertOk()->assertSee(__('service_ui.print.handover_title', [], 'ru'));
    }

    public function test_a_save_that_raises_the_total_after_approval_asks_and_goes_back_to_approval(): void
    {
        $ticket = $this->approvedRepair();

        Livewire::actingAs($this->technician)->test(Show::class, ['ticket' => $ticket])
            ->call('addProduct', $this->labour->id)
            ->assertSee('data-reapprove="1"', false)
            ->assertSee(__('service_ui.reapproval.save'))
            ->call('save')
            ->assertSet('ticket.status', ServiceTicketStatus::AwaitingApproval);
    }

    public function test_a_non_billable_line_needs_a_reason_and_other_roles_cannot_edit_lines(): void
    {
        $ticket = $this->diagnosing();

        Livewire::actingAs($this->technician)->test(Show::class, ['ticket' => $ticket])
            ->call('addProduct', $this->labour->id)
            ->call('setBillable', 0, false)->assertReturned(__('crm.confirm.reason_required'))
            ->call('setBillable', 0, false, 'Ustaxona sarfi')
            ->call('save');

        $this->assertNotNull($ticket->fresh()->overridden_at);

        Livewire::actingAs($this->operator)->test(Show::class, ['ticket' => $ticket->fresh()])
            ->assertDontSee(__('service_ui.lines.add'))
            ->call('addProduct', $this->labour->id)->assertForbidden();
    }

    public function test_the_intake_receipt_prints_in_the_tickets_language_with_the_settings_texts(): void
    {
        $ticket = $this->openRepair();

        $this->actingAs($this->operator)->get(route('crm.service-tickets.receipt', $ticket))
            ->assertOk()->assertSee(__('service_ui.print.receipt_title', [], 'ru'))->assertSee('Диагностика 150 000')
            ->assertSee(__('service_ui.print.copy_workshop', [], 'ru'));
        $this->actingAs($this->operator)->get(route('crm.service-tickets.receipt', [$ticket, 'pdf' => 1]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($this->operator)->get(route('crm.service-tickets.handover', $ticket))->assertNotFound();
        $this->actingAs($this->otherManager)->get(route('crm.service-tickets.receipt', $ticket))->assertNotFound();
    }

    public function test_the_equipment_register_lists_filters_and_edits_with_reasons(): void
    {
        Livewire::actingAs($this->purchaser)->test(EquipmentIndex::class)
            ->assertSee($this->oldUnit->serial_number)->assertDontSee('data-chip="conflict"', false)
            ->call('setFilter', 'under_warranty')->assertSee($this->warrantyUnit->serial_number)->assertDontSee($this->oldUnit->serial_number);

        Livewire::actingAs($this->purchaser)->test(EquipmentShow::class, ['equipment' => $this->oldUnit])
            ->assertDontSee('data-action="edit-owner"', false)
            ->call('edit', 'owner')->assertForbidden();

        Livewire::actingAs($this->technician)->test(EquipmentShow::class, ['equipment' => $this->oldUnit])
            ->call('edit', 'owner')->set('form.warranty_until', today()->addYear()->format('Y-m-d'))
            ->call('save')->assertHasErrors('form.reason')
            ->set('reason', 'Shartnoma №17')->call('save')->assertHasNoErrors()->assertSet('editing', null);
        $this->assertTrue($this->oldUnit->fresh()->isUnderWarranty());

        Livewire::actingAs($this->technician)->test(EquipmentShow::class, ['equipment' => $this->oldUnit->fresh()])
            ->call('returnToStock', 'Mijoz qaytardi')->assertReturned(null);
        $this->assertSame(EquipmentStatus::InStock, $this->oldUnit->fresh()->status);
    }

    public function test_a_failed_test_is_decided_on_the_unit_page(): void
    {
        $unit = Equipment::factory()->used()->create(['product_id' => $this->printer->id, 'serial_number' => 'FAIL-UI']);
        $ticket = $this->service()->openPreSale($this->operator, $unit->id);
        $this->service()->assign($ticket, $this->technician, $this->technician->id);
        $this->service()->finishTest($this->service()->startDiagnosis($ticket->fresh(), $this->technician), $this->technician, ['passed' => false, 'diagnosis' => 'Nosoz']);

        Livewire::actingAs($this->technician)->test(EquipmentShow::class, ['equipment' => $unit->fresh()])
            ->assertSee('data-decision', false)
            ->call('decide', 'write_off', '')->assertReturned(__('crm.confirm.reason_required'))
            ->call('decide', 'repair', 'Kallak')->assertReturned(null);

        $this->assertSame(1, $unit->serviceTickets()->where('type', 'repair')->count());
    }

    public function test_the_parts_list_shows_ticket_numbers_as_links_only_in_scope(): void
    {
        $ticket = $this->approvedRepair();
        $this->service()->saveWork($ticket, $this->technician, [['product_id' => $this->toner->id, 'qty' => 1]]);

        Livewire::actingAs($this->purchaser)->test(PartsWanted::class)
            ->assertSee($this->toner->name)->assertSee('data-ticket-plain', false)->assertDontSee('data-ticket-link', false);
        Livewire::actingAs($this->technician)->test(PartsWanted::class)->assertSee('data-ticket-link', false);
    }

    public function test_settings_xizmat_saves_the_product_and_texts(): void
    {
        Livewire::actingAs($this->admin)->test(SettingsService::class)
            ->set('productId', (string) $this->labour->id)
            ->set('feeText.en', 'Diagnosis 150 000')
            ->set('storageText.uz', str_repeat('a', 601))
            ->call('save')->assertHasErrors('storageText.uz')
            ->set('storageText.uz', '30 kun')
            ->call('save')->assertHasNoErrors()->assertSee(__('crm.settings.saved'));

        $this->assertSame($this->labour->id, ServiceSettings::diagnosisProduct()->id);
        $this->assertSame('Diagnosis 150 000', ServiceSettings::feeText('en'));
    }
}
