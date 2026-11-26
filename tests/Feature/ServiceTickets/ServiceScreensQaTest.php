<?php

namespace Tests\Feature\ServiceTickets;

use App\Enums\EquipmentStatus;
use App\Enums\ServiceTicketStatus;
use App\Livewire\Crm\Service\Equipment\Show as EquipmentShow;
use App\Livewire\Crm\Service\Tickets\Index;
use App\Livewire\Crm\Service\Tickets\Show;
use App\Livewire\Crm\Settings\Service as SettingsService;
use App\Models\Company;
use App\Models\Equipment;
use App\Models\ServiceTicket;
use App\Services\Documents\InvoiceWorkflow;
use App\Services\ServiceTickets\ServiceTicketWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * QA (S14 Part B): direct Livewire calls by roles that may only read (or not see) a ticket or a unit change nothing.
 */
class ServiceScreensQaTest extends TestCase
{
    use RefreshDatabase, ServiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpService();
    }

    public function test_read_only_roles_change_nothing_through_direct_livewire_calls(): void
    {
        $ticket = $this->diagnosing();
        $this->service()->saveWork($ticket, $this->technician, $this->partAndLabour(), 'Kallak', true);
        $ticket = $ticket->fresh();

        // Sales manager (own client) and finance: page opens read-only; edits 403, commands refused.
        foreach ([$this->salesManager, $this->finance] as $user) {
            Livewire::actingAs($user)->test(Show::class, ['ticket' => $ticket])->call('addProduct', $this->labour->id)->assertForbidden();
            Livewire::actingAs($user)->test(Show::class, ['ticket' => $ticket])->call('removeLine', 0)->assertForbidden();
            $page = Livewire::actingAs($user)->test(Show::class, ['ticket' => $ticket]);
            $this->assertNotNull($page->instance()->save(app(ServiceTicketWorkflow::class)));
            $page->call('cancelTicket', 'x')->call('sendEstimate')->call('assignTechnician', (string) $user->id);
        }

        // Another technician: no line edits, no work commands.
        Livewire::actingAs($this->otherTechnician)->test(Show::class, ['ticket' => $ticket])->call('addProduct', $this->labour->id)->assertForbidden();
        Livewire::actingAs($this->otherTechnician)->test(Show::class, ['ticket' => $ticket])->call('sendEstimate');

        // Operator: front desk only.
        Livewire::actingAs($this->operator)->test(Show::class, ['ticket' => $ticket])->call('sendEstimate')->call('assignTechnician', (string) $this->operator->id);

        $fresh = $ticket->fresh();
        $this->assertSame(ServiceTicketStatus::Diagnosing, $fresh->status);
        $this->assertSame($this->technician->id, $fresh->technician_id);
        $this->assertSame(2, $fresh->items()->count());

        // Out of scope / no access.
        Livewire::actingAs($this->otherManager)->test(Show::class, ['ticket' => $ticket])->assertNotFound();
        Livewire::actingAs($this->courier)->test(Show::class, ['ticket' => $ticket])->assertNotFound();
        Livewire::actingAs($this->purchaser)->test(Show::class, ['ticket' => $ticket])->assertNotFound();

        // Quick view of an out-of-scope ticket on the list: nothing loads, a command reports it gone.
        $foreign = ServiceTicket::factory()->create(['company_id' => Company::factory()->create(['manager_id' => $this->otherManager->id])->id]);
        $list = Livewire::actingAs($this->salesManager)->test(Index::class)->call('openTicket', $foreign->id);
        $this->assertNull($list->instance()->selectedTicket);
        $list->call('cancelTicket', 'x');
        $this->assertSame(ServiceTicketStatus::New, $foreign->fresh()->status);
    }

    public function test_equipment_commands_need_equipment_manage_and_settings_need_admin(): void
    {
        $sold = Equipment::factory()->soldTo($this->annualClient)->create(['product_id' => $this->printer->id]);

        foreach ([$this->operator, $this->salesManager, $this->purchaser] as $user) {
            $page = Livewire::actingAs($user)->test(EquipmentShow::class, ['equipment' => $sold]);
            $page->call('edit', 'owner')->assertForbidden();
            $page = Livewire::actingAs($user)->test(EquipmentShow::class, ['equipment' => $sold]);
            $page->call('returnToStock', 'x');
            $page->call('manualDone');
        }

        $this->assertSame(EquipmentStatus::Sold, $sold->fresh()->status);
        Livewire::actingAs($this->finance)->test(EquipmentShow::class, ['equipment' => $sold])->assertForbidden();
        Livewire::actingAs($this->technician)->test(SettingsService::class)->assertForbidden();
    }

    public function test_the_invoice_page_shows_the_parts_wait_for_an_issued_ticket_invoice(): void
    {
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm', 'one_c.token' => 'secret', 'one_c.retries' => 0,
            'one_c.endpoints.service_parts.method' => 'POST', 'one_c.endpoints.service_parts.path' => '/service-parts',
            'one_c.endpoints.client_invoices.method' => 'POST', 'one_c.endpoints.client_invoices.path' => '/invoices',
        ]);
        Queue::fake();
        $ready = $this->service()->workDone($this->approvedRepair(), $this->technician, ['resolution' => 'repaired']);
        $closed = $this->service()->handOver($ready, $this->operator, ['recipient' => 'Dilshod']);
        $workflow = app(InvoiceWorkflow::class);
        $invoice = $workflow->issue($workflow->createForServiceTicket($closed, $this->finance), $this->finance);

        $this->assertTrue($invoice->fresh()->awaitsServicePartsInOneC());
        Livewire::actingAs($this->finance)->test(\App\Livewire\Crm\Invoices\Show::class, ['invoice' => $invoice->fresh()])
            ->assertSee('data-sync-state="awaiting_service_parts"', false)
            ->assertSee(__('purchasing.one_c.awaiting.service_parts'));
    }
}
