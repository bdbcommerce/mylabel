<?php

namespace Tests\Feature\ServiceTickets;

use App\Enums\DocumentHistoryEvent;
use App\Enums\EquipmentStatus;
use App\Enums\EquipmentTestDecision;
use App\Enums\LeadKind;
use App\Enums\ReservationStatus;
use App\Enums\SerialConflictKind;
use App\Enums\ServiceBilling;
use App\Enums\ServiceNotice;
use App\Enums\ServiceTicketStatus;
use App\Jobs\NotifyClientOfServiceTicket;
use App\Livewire\Crm\Invoices\Index as InvoicesIndex;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\Equipment;
use App\Models\Lead;
use App\Models\Product;
use App\Models\ServiceTicket;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\Companies\CompanyManager;
use App\Services\Documents\DeliveryWorkflow;
use App\Services\Documents\InvoiceWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Pricing\StockAvailability;
use App\Services\ServiceTickets\EquipmentRegister;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use ReflectionClass;
use Tests\TestCase;

/**
 * QA (S14 Part A): role matrix per command, re-approval paths, estimate change, cancel from awaiting_parts, DB-level
 * uniqueness, warranty dates, delivery conflicts, the failed-test repair path, override report, ticket invoices, the
 * notice payload, archive block and enum translations.
 */
class ServiceTicketsQaTest extends TestCase
{
    use RefreshDatabase, ServiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpService();
    }

    private function denied(callable $action, ?int $status = null): void
    {
        try {
            $action();
            $this->fail('Expected an authorization failure.');
        } catch (AuthorizationException $exception) {
            if ($status !== null) {
                $this->assertSame($status, $exception->status() ?? 403);
            }
            $this->addToAssertionCount(1);
        }
    }

    private function refused(callable $action, ?string $message = null): void
    {
        try {
            $action();
            $this->fail('Expected a refusal.');
        } catch (TransitionNotAllowed $exception) {
            if ($message !== null) {
                $this->assertSame($message, $exception->getMessage());
            }
            $this->addToAssertionCount(1);
        }
    }

    /**
     * @param  list<string>  $serials
     */
    private function deliverSerials(array $serials, Company $company): Delivery
    {
        $workflow = app(DeliveryWorkflow::class);
        $order = $this->acceptedOrder($company, [[$this->printer, count($serials)]]);
        $line = $order->items()->where('product_id', $this->printer->id)->value('id');
        $delivery = $workflow->create($order->fresh(), $this->operator, ['lines' => [['order_item_id' => $line, 'qty' => count($serials)]], 'method' => 'pickup'])['delivery'];

        return $workflow->complete($delivery, $this->operator, ['recipient_name' => 'Dilshod', 'serials' => [$delivery->items->sole()->id => $serials]])->fresh();
    }

    public function test_every_command_refuses_roles_outside_the_matrix(): void
    {
        $ticket = $this->openRepair();
        $this->service()->assign($ticket, $this->technician, $this->technician->id);
        $ticket = $ticket->fresh();

        // Finance and sales managers: read only (403, they can see it); courier and purchase manager: 404.
        foreach (['finance', 'salesManager'] as $who) {
            $user = $this->{$who};
            $this->denied(fn () => $this->service()->cancel($ticket, $user, 'x'), 403);
            $this->denied(fn () => $this->service()->assign($ticket, $user, $this->technician->id), 403);
            $this->denied(fn () => $this->service()->startDiagnosis($ticket, $user), 403);
            $this->denied(fn () => $this->service()->changeBilling($ticket, $user, 'warranty', 'x'), 403);
            $this->denied(fn () => $this->service()->reviewOverride($ticket, $user), 403);
        }

        foreach (['courier', 'purchaser'] as $who) {
            $user = $this->{$who};
            $this->denied(fn () => $this->service()->cancel($ticket, $user, 'x'), 404);
            $this->denied(fn () => $this->service()->startDiagnosis($ticket, $user), 404);
        }

        // Operator: front desk only; no assign, no technician work.
        $this->denied(fn () => $this->service()->assign($ticket, $this->operator, $this->technician->id), 403);
        $this->denied(fn () => $this->service()->startDiagnosis($ticket, $this->operator), 403);

        // Another technician: front desk + assign yes, the work no.
        $this->denied(fn () => $this->service()->startDiagnosis($ticket, $this->otherTechnician));

        // Only technical staff can be assigned (not an operator), and setting one at intake needs the assign right.
        $this->refused(fn () => $this->service()->assign($ticket, $this->technician, $this->operator->id), __('service.errors.not_a_technician'));
        $this->refused(fn () => $this->openRepair($this->warrantyUnit, ['technician_id' => $this->technician->id]), __('service.errors.assign_technical_only'));

        // Admin works an unassigned ticket.
        $this->assertSame(ServiceTicketStatus::Diagnosing, $this->service()->startDiagnosis($ticket, $this->admin)->status);
        // A stale object is re-checked inside the lock.
        $this->refused(fn () => $this->service()->startDiagnosis($ticket, $this->technician));
    }

    public function test_a_sales_manager_from_a_lead_cannot_override_billing_or_pick_a_technician(): void
    {
        $lead = Lead::factory()->fromWebsiteForm(LeadKind::Repair)->create(['manager_id' => $this->salesManager->id]);

        $this->refused(fn () => $this->openRepair($this->warrantyUnit, ['lead_id' => $lead->id, 'billing' => 'paid', 'billing_reason' => 'x'], $this->salesManager), __('service.errors.override_technical_only'));
        $this->refused(fn () => $this->openRepair(null, ['lead_id' => $lead->id, 'technician_id' => $this->technician->id], $this->salesManager), __('service.errors.assign_technical_only'));
        $this->assertTrue($lead->fresh()->isOpen(), 'A refused open leaves the lead open.');

        // A pre-sale test can't come from a lead.
        $this->refused(fn () => $this->openRepair(null, ['lead_id' => $lead->id, 'type' => 'pre_sale'], $this->salesManager), __('service.errors.lead_not_repair'));
    }

    public function test_reapproval_on_a_price_increase_of_an_existing_line_and_in_awaiting_parts(): void
    {
        $ticket = $this->approvedRepair();
        $this->assertSame(ServiceTicketStatus::InProgress, $ticket->status);
        $this->assertSame(1_750_000.0, (float) $ticket->approved_total);
        $items = $ticket->items()->get();
        $lines = $items->map(fn ($item): array => ['item_id' => $item->id, 'product_id' => $item->product_id, 'qty' => (float) $item->qty])->all();

        // Manual price on the labour line one soʻm higher → back for approval.
        $lines[1]['unit_price'] = 250_001;
        $result = $this->service()->saveWork($ticket, $this->technician, $lines);
        $this->assertSame(ServiceTicketStatus::AwaitingApproval, $result['ticket']->status);
        $this->assertSame(1_750_001.0, (float) $result['ticket']->estimate_total);
        $this->assertSame(1, $result['ticket']->statusHistory()->where('event', DocumentHistoryEvent::ReapprovalNeeded)->count());

        // Approved; a short part added (increase) → approval again → then awaiting_parts after the approval.
        $ticket = $this->service()->clientApproved($result['ticket'], $this->operator, ['name' => 'Dilshod', 'method' => 'in_person']);
        $lines[] = ['product_id' => $this->toner->id, 'qty' => 1];
        $ticket = $this->service()->saveWork($ticket, $this->technician, $lines)['ticket'];
        $this->assertSame(ServiceTicketStatus::AwaitingApproval, $ticket->status);
        $ticket = $this->service()->clientApproved($ticket, $this->operator, ['name' => 'Dilshod', 'method' => 'phone']);
        $this->assertSame(ServiceTicketStatus::AwaitingParts, $ticket->status);

        // In awaiting_parts a qty increase needs approval too.
        $current = $ticket->items()->get()->map(fn ($item): array => ['item_id' => $item->id, 'product_id' => $item->product_id, 'qty' => (float) $item->qty, 'unit_price' => (float) $item->unit_price])->all();
        $current[0]['qty'] = 2;
        $this->assertSame(ServiceTicketStatus::AwaitingApproval, $this->service()->saveWork($ticket, $this->technician, $current)['ticket']->status);
    }

    public function test_billing_switch_to_warranty_and_back_needs_a_new_approval(): void
    {
        $ticket = $this->approvedRepair();
        $this->refused(fn () => $this->service()->changeBilling($ticket, $this->technician, 'warranty', '  '), __('crm.confirm.reason_required'));
        $this->refused(fn () => $this->service()->changeBilling($ticket, $this->technician, 'contract', 'x'), __('service.errors.billing_invalid'));

        $warranty = $this->service()->changeBilling($ticket, $this->technician, 'warranty', 'Kafolat taloni topildi');
        $this->assertSame(ServiceTicketStatus::InProgress, $warranty->status);
        $this->assertSame(0.0, (float) $warranty->total);
        $this->assertNull($warranty->approved_total);

        $paid = $this->service()->changeBilling($warranty, $this->technician, 'paid', 'Suyuqlik tushgan');
        $this->assertSame(ServiceTicketStatus::AwaitingApproval, $paid->status);
        $this->assertTrue($paid->hasUnreviewedOverride());
    }

    /**
     * Defect reproduction (review §2 / §4, Q5, R7): a switch warranty → paid counts as a new approval, so a ready
     * ticket must never become billable without the client's approval.
     */
    public function test_switching_a_ready_warranty_ticket_to_paid_never_bills_without_client_approval(): void
    {
        $ticket = $this->openRepair($this->warrantyUnit);
        $this->service()->assign($ticket, $this->technician, $this->technician->id);
        $ticket = $this->service()->startDiagnosis($ticket->fresh(), $this->technician);
        $this->service()->saveWork($ticket, $this->technician, $this->partAndLabour(), 'Kallak kuygan', true);
        $ready = $this->service()->workDone($this->service()->startRepair($ticket->fresh(), $this->technician), $this->technician, ['resolution' => 'repaired']);

        try {
            $this->service()->changeBilling($ready, $this->technician, 'paid', 'Suyuqlik tushgan');
        } catch (TransitionNotAllowed) {
            // Refusing at ready is one acceptable fix.
        }

        $ticket = $ready->fresh();
        $approvedCovers = $ticket->approved_total !== null && $ticket->billableTotal() <= (float) $ticket->approved_total;

        if (! $approvedCovers) {
            // Without an approval covering the billable total, no invoice can be made.
            $this->refused(fn () => app(InvoiceWorkflow::class)->createForServiceTicket($ticket, $this->finance));
        }

        $this->addToAssertionCount(1);
    }

    public function test_estimate_change_locks_lines_while_waiting_and_keeps_the_old_estimate_in_history(): void
    {
        $ticket = $this->diagnosing();
        $this->service()->saveWork($ticket, $this->technician, $this->partAndLabour(), 'Kallak kuygan', true);
        $this->refused(fn () => $this->service()->startRepair($ticket->fresh(), $this->technician), __('service.errors.needs_client_approval'));
        $waiting = $this->service()->sendEstimate($ticket->fresh(), $this->technician);
        $this->assertSame(ServiceTicketStatus::AwaitingApproval, $waiting->status);

        // Lines locked while the client decides.
        $this->refused(fn () => $this->service()->saveWork($waiting, $this->technician, $this->partAndLabour(1, 2)));
        // "Smetani oʻzgartirish" is the technician's (not the front desk's).
        $this->denied(fn () => $this->service()->reopenEstimate($waiting, $this->operator));
        $back = $this->service()->reopenEstimate($waiting, $this->technician);
        $this->assertSame(ServiceTicketStatus::Diagnosing, $back->status);

        $this->service()->saveWork($back, $this->technician, $this->partAndLabour(1, 2));
        $again = $this->service()->sendEstimate($back->fresh(), $this->technician);
        $this->assertSame(2_000_000.0, (float) $again->estimate_total);

        $amounts = $again->statusHistory()->where('event', DocumentHistoryEvent::EstimateSent)->orderBy('id')->get()->map(fn ($row) => (float) $row->meta['amount'])->all();
        $this->assertSame([1_750_000.0, 2_000_000.0], $amounts);
        $this->assertSame(1_750_000.0, (float) $again->statusHistory()->where('event', DocumentHistoryEvent::EstimateReopened)->sole()->meta['estimate']);
    }

    public function test_cancel_from_awaiting_parts_releases_everything_and_is_refused_later(): void
    {
        $ticket = $this->diagnosing();
        $this->service()->saveWork($ticket, $this->technician, [['product_id' => $this->toner->id, 'qty' => 1], ['product_id' => $this->printhead->id, 'qty' => 1], ['product_id' => $this->labour->id, 'qty' => 1]], 'Toner kerak', true);
        $this->service()->sendEstimate($ticket->fresh(), $this->technician);
        $parts = $this->service()->clientApproved($ticket->fresh(), $this->operator, ['name' => 'D', 'method' => 'phone']);
        $this->assertSame(ServiceTicketStatus::AwaitingParts, $parts->status);
        $this->assertSame(2, StockReservation::where('status', ReservationStatus::Active)->where('reservable_type', 'service_ticket_item')->count());

        $this->refused(fn () => $this->service()->cancel($parts, $this->operator, ''), __('crm.confirm.reason_required'));
        $cancelled = $this->service()->cancel($parts, $this->operator, 'Mijoz rad etdi');
        $this->assertSame(ServiceTicketStatus::Cancelled, $cancelled->status);
        $this->assertNotNull($cancelled->cancelled_at);
        $this->assertSame(0, StockReservation::where('status', ReservationStatus::Active)->count());
        $this->assertSame(0, $cancelled->items()->whereNotNull('short_since')->count());

        // Ready / closed are never cancelled.
        $ready = $this->service()->workDone($this->approvedRepair(), $this->technician, ['resolution' => 'repaired']);
        $this->refused(fn () => $this->service()->cancel($ready, $this->operator, 'x'));
    }

    public function test_the_database_allows_one_open_ticket_per_unit(): void
    {
        $unit = Equipment::factory()->soldTo($this->annualClient)->create(['product_id' => $this->printer->id]);
        $first = ServiceTicket::factory()->create(['company_id' => $this->annualClient->id, 'equipment_id' => $unit->id]);

        try {
            ServiceTicket::factory()->create(['company_id' => $this->annualClient->id, 'equipment_id' => $unit->id, 'status' => ServiceTicketStatus::Diagnosing]);
            $this->fail('A second open ticket must hit the unique index.');
        } catch (UniqueConstraintViolationException) {
            $this->addToAssertionCount(1);
        }

        $first->update(['status' => ServiceTicketStatus::Closed]);
        $second = ServiceTicket::factory()->create(['company_id' => $this->annualClient->id, 'equipment_id' => $unit->id]);
        $second->update(['status' => ServiceTicketStatus::Cancelled]);
        $third = ServiceTicket::factory()->create(['company_id' => $this->annualClient->id, 'equipment_id' => $unit->id]);
        $third->delete();
        ServiceTicket::factory()->create(['company_id' => $this->annualClient->id, 'equipment_id' => $unit->id]);

        $this->assertSame(1, ServiceTicket::where('equipment_id', $unit->id)->open()->count());
    }

    public function test_warranty_end_dates_and_the_tashkent_sale_day(): void
    {
        $this->printer->update(['warranty_months' => 12, 'is_serialized' => true]);
        $this->assertSame('2027-03-14', Equipment::warrantyEnd($this->printer, Carbon::parse('2026-03-15'))->toDateString());
        $this->assertSame('2026-02-27', Equipment::warrantyEnd(new Product(['warranty_months' => 1]), Carbon::parse('2026-01-31'))->toDateString());
        $this->assertNull(Equipment::warrantyEnd(new Product(['warranty_months' => null]), Carbon::parse('2026-01-31')));

        // Just after midnight in Tashkent (still the previous day in UTC): the Tashkent day counts.
        $this->travelTo(Carbon::parse('2026-06-01 00:30', 'Asia/Tashkent'));
        $this->deliverSerials(['TZ-1'], $this->annualClient);
        $unit = Equipment::where('serial_number', 'TZ-1')->sole();
        $this->assertSame('2026-06-01', $unit->sold_at->toDateString());
        $this->assertSame('2027-05-31', $unit->warranty_until->toDateString());

        // Intake on the last warranty day → warranty; the day after → paid.
        $this->travelTo(Carbon::parse('2027-05-31 23:00', 'Asia/Tashkent'));
        $ticket = $this->openRepair($unit);
        $this->assertSame(ServiceBilling::Warranty, $ticket->billing);
        $this->service()->cancel($ticket, $this->operator, 'Xato');
        $this->travelTo(Carbon::parse('2027-06-01 00:10', 'Asia/Tashkent'));
        $this->assertSame(ServiceBilling::Paid, $this->openRepair($unit->fresh())->billing);
    }

    public function test_conflicts_are_flagged_and_never_block_a_delivery(): void
    {
        $this->printer->update(['warranty_months' => 12, 'is_serialized' => true]);
        $other = Company::factory()->create();
        $onTicket = Equipment::factory()->soldTo($this->annualClient)->create(['product_id' => $this->printer->id, 'serial_number' => 'OT-1']);
        $this->openRepair($onTicket);
        $writtenOff = Equipment::factory()->create(['product_id' => $this->printer->id, 'serial_number' => 'WO-1', 'status' => EquipmentStatus::WrittenOff]);
        $deleted = Equipment::factory()->create(['product_id' => $this->printer->id, 'serial_number' => 'DEL-1']);
        $deleted->delete();
        $foreign = Equipment::factory()->soldTo($other)->create(['product_id' => $this->printer->id, 'serial_number' => 'FO-1']);

        $delivery = $this->deliverSerials(['OT-1', 'WO-1', 'DEL-1', 'FO-1'], $this->annualClient);

        $this->assertTrue($delivery->status->value === 'delivered');
        $this->assertSame(SerialConflictKind::OpenTicket, $onTicket->fresh()->serial_conflict_kind);
        $this->assertSame(SerialConflictKind::WrittenOff, $writtenOff->fresh()->serial_conflict_kind);
        $this->assertSame(SerialConflictKind::Deleted, Equipment::withTrashed()->find($deleted->id)->serial_conflict_kind);
        $this->assertSame(SerialConflictKind::OtherOwner, $foreign->fresh()->serial_conflict_kind);
        $this->assertSame($other->id, $foreign->fresh()->company_id, 'Never overwritten.');
        $this->assertSame(EquipmentStatus::WrittenOff, $writtenOff->fresh()->status);
    }

    public function test_resale_is_refused_until_the_unit_is_returned_to_stock(): void
    {
        $this->printer->update(['warranty_months' => 12, 'is_serialized' => true]);
        $this->deliverSerials(['RS-1'], $this->annualClient);
        $unit = Equipment::where('serial_number', 'RS-1')->sole();

        $this->refused(fn () => $this->deliverSerials(['RS-1'], $this->perOrderClient));
        $this->denied(fn () => app(EquipmentRegister::class)->returnToStock($unit, $this->operator, 'Qaytdi'));
        $this->denied(fn () => app(EquipmentRegister::class)->returnToStock($unit, $this->purchaser, 'Qaytdi'));
        app(EquipmentRegister::class)->returnToStock($unit, $this->technician, 'Mijoz qaytardi');

        $this->deliverSerials(['rs-1'], $this->perOrderClient);
        $unit->refresh();
        $this->assertSame(EquipmentStatus::Sold, $unit->status);
        $this->assertSame($this->perOrderClient->id, $unit->company_id);
        $this->assertNull($unit->serial_conflict_kind);

        // A second resale without another return is refused again.
        $this->refused(fn () => $this->deliverSerials(['RS-1'], $this->annualClient));
    }

    public function test_a_failed_test_held_unit_is_repaired_internally_and_returns_to_stock(): void
    {
        $unit = Equipment::factory()->used()->create(['product_id' => $this->printer->id, 'serial_number' => 'USED-QA']);
        $stock = app(StockAvailability::class);
        $before = $stock->forProducts([$this->printer->id])[$this->printer->id];

        $test = $this->service()->openPreSale($this->operator, $unit->id);
        $this->assertSame($before - 1, $stock->forProducts([$this->printer->id])[$this->printer->id], 'Held while tested.');
        $this->service()->assign($test, $this->technician, $this->technician->id);
        $test = $this->service()->startDiagnosis($test->fresh(), $this->technician);
        $this->refused(fn () => $this->service()->finishTest($test, $this->technician, ['passed' => false]), __('service.errors.diagnosis_required'));
        $closed = $this->service()->finishTest($test, $this->technician, ['passed' => false, 'diagnosis' => 'Motor shovqinli']);
        $this->assertSame(ServiceTicketStatus::Closed, $closed->status);
        $this->assertTrue($unit->fresh()->awaitsTestDecision());
        $this->assertSame($before - 1, $stock->forProducts([$this->printer->id])[$this->printer->id], 'Still held after failing.');

        // The held unit can't be opened as a client repair or a new test.
        $this->refused(fn () => $this->openRepair($unit->fresh()), __('service.errors.unit_in_our_stock'));
        $this->denied(fn () => app(EquipmentRegister::class)->decideFailedTest($unit->fresh(), $this->operator, EquipmentTestDecision::Repair));

        app(EquipmentRegister::class)->decideFailedTest($unit->fresh(), $this->technician, EquipmentTestDecision::Repair, 'Motor almashtiriladi');
        $repair = ServiceTicket::where('equipment_id', $unit->id)->open()->sole();
        $this->assertNull($repair->company_id);
        $this->assertSame(ServiceBilling::Internal, $repair->billing);

        $this->service()->assign($repair, $this->technician, $this->technician->id);
        $repair = $this->service()->startDiagnosis($repair->fresh(), $this->technician);
        $this->service()->saveWork($repair, $this->technician, null, 'Motor almashtirildi', true);
        $repair = $this->service()->startRepair($repair->fresh(), $this->technician);
        $ready = $this->service()->workDone($repair, $this->technician, ['resolution' => 'repaired']);
        $this->service()->handOver($ready, $this->operator, []);

        $unit->refresh();
        $this->assertSame(EquipmentStatus::InStock, $unit->status);
        $this->assertNotNull($unit->tested_at);
        $this->assertSame($before, $stock->forProducts([$this->printer->id])[$this->printer->id], 'Hold released.');
    }

    public function test_overrides_need_a_reason_and_land_in_the_admin_report_until_reviewed(): void
    {
        // Intake: the warranty unit billed as paid (technical service, reason).
        $this->refused(fn () => $this->openRepair($this->warrantyUnit, ['billing' => 'paid'], $this->operator), __('service.errors.override_technical_only'));
        $this->refused(fn () => $this->openRepair($this->warrantyUnit, ['billing' => 'paid'], $this->technician), __('crm.confirm.reason_required'));
        $intake = $this->openRepair($this->warrantyUnit, ['billing' => 'paid', 'billing_reason' => 'Plomba buzilgan'], $this->technician);
        $plain = $this->openRepair($this->oldUnit);

        $this->assertSame([$intake->id], ServiceTicket::query()->unreviewedOverride()->pluck('id')->all());

        $this->denied(fn () => $this->service()->reviewOverride($intake, $this->technician));
        $this->service()->reviewOverride($intake, $this->admin, 'OK');
        $this->assertSame([], ServiceTicket::query()->unreviewedOverride()->pluck('id')->all());
        $this->refused(fn () => $this->service()->reviewOverride($plain, $this->admin), __('service.errors.no_override'));

        // A paid line made non-billable (reason) is an override again.
        $this->service()->assign($plain, $this->technician, $this->technician->id);
        $plain = $this->service()->startDiagnosis($plain->fresh(), $this->technician);
        $this->travel(1)->minutes();
        $this->service()->saveWork($plain, $this->technician, [['product_id' => $this->printhead->id, 'qty' => 1, 'is_billable' => false, 'non_billable_reason' => 'Bonus']]);
        $this->assertSame([$plain->id], ServiceTicket::query()->unreviewedOverride()->pluck('id')->all());
    }

    public function test_one_active_invoice_per_ticket_also_in_the_database_and_direct_livewire_calls_are_authorised(): void
    {
        $ticket = $this->approvedRepair();
        $ready = $this->service()->workDone($ticket, $this->technician, ['resolution' => 'repaired']);
        $draft = app(InvoiceWorkflow::class)->createForServiceTicket($ready, $this->finance);

        try {
            ClientInvoice::factory()->create(['company_id' => $this->annualClient->id, 'service_ticket_id' => $ready->id, 'order_id' => null, 'delivery_id' => null]);
            $this->fail('The virtual unique index must refuse a second active invoice.');
        } catch (UniqueConstraintViolationException) {
            $this->addToAssertionCount(1);
        }

        // The ticket's lines and billing are locked while the draft exists.
        $this->refused(fn () => $this->service()->changeBilling($ready, $this->technician, 'warranty', 'x'));
        // Handover at ready with an invoice draft is allowed.
        $this->assertSame(ServiceTicketStatus::Closed, $this->service()->handOver($ready, $this->operator, ['recipient' => 'D'])->status);
        app(InvoiceWorkflow::class)->deleteDraft($draft, $this->finance);

        // Direct Livewire call: operators and technicians see invoices but can't create one; finance can.
        foreach ([$this->operator, $this->technician] as $user) {
            Livewire::actingAs($user)->test(InvoicesIndex::class)->call('createTicketInvoice', $ready->id)->assertForbidden();
        }

        Livewire::actingAs($this->finance)->test(InvoicesIndex::class)->call('createTicketInvoice', $ready->id)->assertRedirect();
        $this->assertSame(1, ClientInvoice::where('service_ticket_id', $ready->id)->count());
    }

    public function test_notices_carry_ids_only_and_skip_pre_sale_and_visit_ready(): void
    {
        Queue::fake();
        $this->contact->forceFill(['telegram_chat_id' => 777])->save();
        $ticket = $this->openRepair();

        Queue::assertPushed(NotifyClientOfServiceTicket::class, function (NotifyClientOfServiceTicket $job) use ($ticket): bool {
            // Constructor = ids only (two strings); no model is serialised into the payload.
            $params = collect((new ReflectionClass($job))->getConstructor()->getParameters())
                ->map(fn ($parameter): string => $parameter->getName().':'.$parameter->getType())->all();

            return $params === ['ticketId:string', 'notice:string']
                && $job->ticketId === $ticket->id && $job->notice === ServiceNotice::Received->value
                && ! str_contains(serialize($job), 'App\\Models\\');
        });

        // Language: uz / en / ru texts differ and carry the number.
        $ticket->load('equipment.product');
        $texts = collect(['uz', 'ru', 'en'])->map(fn (string $locale): string => NotifyClientOfServiceTicket::text($ticket, ServiceNotice::Ready, (new User)->forceFill(['locale' => $locale])));
        $this->assertCount(3, $texts->unique());
        $texts->each(fn (string $text) => $this->assertStringContainsString($ticket->number, $text));

        // A pre-sale test sends nothing.
        Queue::fake();
        $unit = Equipment::factory()->used()->create(['product_id' => $this->printer->id]);
        $this->service()->openPreSale($this->operator, $unit->id);
        Queue::assertNotPushed(NotifyClientOfServiceTicket::class);
    }

    public function test_an_open_ticket_blocks_archiving_and_archived_or_pending_clients_get_no_ticket(): void
    {
        $ticket = $this->openRepair();
        $this->refused(fn () => app(CompanyManager::class)->archive($this->annualClient, $this->admin, 'Yopildi'));

        $this->service()->cancel($ticket, $this->operator, 'Xato');
        $this->assertSame(0, app(CompanyManager::class)->openDocuments($this->annualClient->fresh())['service_tickets']);

        $archived = Company::factory()->create();
        $archived->delete();
        $this->refused(fn () => $this->openRepair(null, ['company_id' => $archived->id]), __('service.errors.client_required'));
    }

    public function test_every_enum_label_is_translated_in_uz_ru_and_en(): void
    {
        $enums = ['ServiceTicketStatus', 'ServiceBilling', 'ServiceResolution', 'ServiceTicketType', 'ServiceItemKind', 'ServiceApprovalMethod',
            'ServiceNotice', 'EquipmentStatus', 'EquipmentOrigin', 'EquipmentManualTask', 'EquipmentTestDecision', 'SerialConflictKind', 'EquipmentCondition', 'OneCSyncType', 'DocumentHistoryEvent'];

        foreach (['uz', 'ru', 'en'] as $locale) {
            app()->setLocale($locale);

            foreach ($enums as $short) {
                $class = "App\\Enums\\{$short}";

                if (! method_exists($class, 'label')) {
                    continue;
                }

                foreach ($class::cases() as $case) {
                    if ($class === ServiceBilling::class && $case === ServiceBilling::Contract) {
                        continue;
                    }

                    $label = $case->label();
                    $this->assertDoesNotMatchRegularExpression('/^[a-z_]+\.[a-z0-9_.\-]+$/', $label, "{$locale} {$short}::{$case->name}");
                }
            }
        }
    }
}
