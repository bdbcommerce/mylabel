<?php

namespace Tests\Feature\ServiceTickets;

use App\Enums\LeadKind;
use App\Enums\LeadStatus;
use App\Models\Lead;
use App\Models\ServiceTicket;
use App\Policies\ServiceTicketPolicy;
use App\Services\Companies\CompanyManager;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\ServiceTickets\PartsWanted;
use App\Services\ServiceTickets\ServiceSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * S14 Q4, user decision A (lead → ticket), C19 (parts list), E5 (archive), R8 (Settings → Xizmat) and the policy
 * per role.
 */
class ServiceAccessTest extends TestCase
{
    use RefreshDatabase, ServiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpService();
    }

    public function test_who_opens_assigns_and_sees_tickets(): void
    {
        $ticket = $this->openRepair();

        foreach (['admin', 'operator', 'technician'] as $who) {
            $this->assertTrue(Gate::forUser($this->{$who})->allows('create', ServiceTicket::class), $who);
        }

        foreach (['salesManager', 'finance', 'purchaser', 'courier'] as $who) {
            $this->assertFalse(Gate::forUser($this->{$who})->allows('create', ServiceTicket::class), $who);
        }

        $this->assertTrue(ServiceTicketPolicy::isTechnical($this->technician));
        $this->assertFalse(ServiceTicketPolicy::isTechnical($this->operator));

        // Sales managers: own clients only, read-only; finance all read-only; purchase managers and couriers 404.
        $this->assertTrue(Gate::forUser($this->salesManager)->allows('view', $ticket));
        $this->assertFalse(Gate::forUser($this->salesManager)->allows('frontDesk', $ticket));
        $this->assertTrue(Gate::forUser($this->otherManager)->inspect('view', $ticket)->status() === 404);
        $this->assertTrue(Gate::forUser($this->finance)->allows('view', $ticket));
        $this->assertFalse(Gate::forUser($this->finance)->allows('frontDesk', $ticket));
        $this->assertSame(404, Gate::forUser($this->purchaser)->inspect('view', $ticket)->status());
        $this->assertSame(404, Gate::forUser($this->courier)->inspect('view', $ticket)->status());
    }

    public function test_a_sales_manager_opens_a_ticket_only_from_a_repair_lead_they_can_see_and_the_lead_converts(): void
    {
        $lead = Lead::factory()->fromWebsiteForm(LeadKind::Repair)->create(['manager_id' => $this->salesManager->id]);
        $foreign = Lead::factory()->fromWebsiteForm(LeadKind::Repair)->create(['manager_id' => $this->otherManager->id]);
        $callback = Lead::factory()->fromWebsiteForm(LeadKind::Callback)->create(['manager_id' => $this->salesManager->id]);

        try {
            $this->openRepair(by: $this->salesManager);
            $this->fail('No direct ticket for sales managers.');
        } catch (AuthorizationException) {
        }

        $this->assertSame(404, Gate::forUser($this->salesManager)->inspect('createFromLead', [ServiceTicket::class, $foreign])->status());
        $this->assertSame(__('service.errors.lead_not_repair'), Gate::forUser($this->salesManager)->inspect('createFromLead', [ServiceTicket::class, $callback])->message());
        // Operators have no leads at all.
        $this->assertFalse(Gate::forUser($this->operator)->allows('createFromLead', [ServiceTicket::class, $lead]));

        $ticket = $this->openRepair(overrides: ['lead_id' => $lead->id], by: $this->salesManager);

        $this->assertSame($lead->id, $ticket->source_lead_id);
        $this->assertSame(LeadStatus::Converted, $lead->fresh()->status);
        $this->assertSame($this->annualClient->id, $lead->fresh()->company_id);
        $this->assertTrue($ticket->isVisibleTo($this->salesManager));

        try {
            $this->openRepair(overrides: ['lead_id' => $lead->id, 'equipment_id' => $this->warrantyUnit->id], by: $this->salesManager);
            $this->fail('A converted lead opens no second ticket.');
        } catch (AuthorizationException $exception) {
            $this->assertSame(__('service.errors.lead_not_repair'), $exception->getMessage());
        }
    }

    public function test_parts_wanted_lists_short_lines_and_counts_products_not_covered_by_pos(): void
    {
        $ticket = $this->approvedRepair();
        $this->service()->saveWork($ticket, $this->technician, [['product_id' => $this->toner->id, 'qty' => 2]]);

        $parts = app(PartsWanted::class);
        $rows = $parts->rows();

        $this->assertSame([[$this->toner->id, 2.0, $ticket->number]], $rows->map(fn (array $row): array => [$row['product_id'], $row['qty'], $row['ticket_number']])->all());
        $this->assertSame(1, $parts->uncoveredCount());
        $this->assertTrue(PartsWanted::canView($this->purchaser));
        $this->assertTrue(PartsWanted::canView($this->salesManager));
        $this->assertFalse(PartsWanted::canView($this->courier));
    }

    public function test_open_tickets_block_archiving_the_company(): void
    {
        $this->openRepair();

        $this->assertSame(1, app(CompanyManager::class)->openDocuments($this->annualClient)['service_tickets']);
    }

    public function test_settings_xizmat_save_needs_settings_manage_and_a_service_product(): void
    {
        try {
            ServiceSettings::save($this->operator, ['fee_text' => ['uz' => 'x']]);
            $this->fail('Admin only.');
        } catch (TransitionNotAllowed) {
        }

        try {
            ServiceSettings::save($this->admin, ['diagnosis_product_id' => $this->printhead->id]);
            $this->fail('Only a service product.');
        } catch (TransitionNotAllowed $exception) {
            $this->assertSame(__('service.errors.diagnosis_product_invalid'), $exception->getMessage());
        }

        ServiceSettings::save($this->admin, ['diagnosis_product_id' => $this->labour->id, 'fee_text' => ['uz' => '  Diagnostika 200 000  ', 'ru' => '', 'en' => 'Fee'], 'storage_text' => ['uz' => '30 kun']]);

        $this->assertSame($this->labour->id, ServiceSettings::diagnosisProduct()->id);
        $this->assertSame('Diagnostika 200 000', ServiceSettings::feeText('uz'));
        $this->assertNull(ServiceSettings::feeText('ru'));
        $this->assertFalse(ServiceSettings::feeAnnounced('ru'));
        $this->assertSame('30 kun', ServiceSettings::storageText('uz'));
    }
}
