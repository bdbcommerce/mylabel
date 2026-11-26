<?php

namespace Tests\Feature\ServiceTickets;

use App\Enums\DocumentHistoryEvent;
use App\Enums\EquipmentStatus;
use App\Enums\ReservationStatus;
use App\Enums\ServiceBilling;
use App\Enums\ServiceNotice;
use App\Enums\ServiceResolution;
use App\Enums\ServiceTicketStatus;
use App\Enums\SyncState;
use App\Jobs\NotifyClientOfServiceTicket;
use App\Models\Equipment;
use App\Models\ServiceTicket;
use App\Models\StockReservation;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ServiceTicketWorkflowTest extends TestCase
{
    use RefreshDatabase, ServiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpService();
    }

    private function refused(callable $action, ?string $message = null): void
    {
        try {
            $action();
            $this->fail('Expected the action to be refused.');
        } catch (TransitionNotAllowed $exception) {
            if ($message !== null) {
                $this->assertSame($message, $exception->getMessage());
            }
        }
    }

    private function events(ServiceTicket $ticket): array
    {
        return $ticket->statusHistory()->orderBy('id')->get()->map(fn ($row): string => $row->event?->value ?? $row->to_status)->all();
    }

    public function test_opening_snapshots_the_warranty_rule_contact_language_and_manager(): void
    {
        $paid = $this->openRepair();
        $warranty = $this->openRepair($this->warrantyUnit);

        $this->assertSame(ServiceTicketStatus::New, $paid->status);
        $this->assertMatchesRegularExpression('/^SRV-\d{4}-\d{6}$/', $paid->number);
        $this->assertSame(ServiceBilling::Paid, $paid->billing);
        $this->assertSame(ServiceBilling::Warranty, $warranty->billing);
        $this->assertSame(ServiceBilling::Warranty, $warranty->billing_at_intake);
        $this->assertSame($this->warrantyUnit->warranty_until->toDateString(), $warranty->warranty_until_at_intake->toDateString());
        $this->assertSame('ru', $paid->language);
        $this->assertSame($this->contact->id, $paid->contact_id);
        $this->assertSame($this->salesManager->id, $paid->manager_id);
        $this->assertNull($paid->overridden_at);
        // The contact has no Telegram: notice #1 is logged as not sent.
        $this->assertContains(DocumentHistoryEvent::NoticeSkipped->value, $this->events($paid));
    }

    public function test_intake_needs_an_approved_client_its_contact_a_unit_and_the_fault(): void
    {
        $this->refused(fn () => $this->openRepair(overrides: ['contact_id' => $this->operator->id]), __('service.errors.contact_required'));
        $this->refused(fn () => $this->openRepair(overrides: ['reported_fault' => ' ']), __('service.errors.fault_required'));
        $this->refused(fn () => $this->openRepair(overrides: ['equipment_id' => null]), __('service.errors.unit_required'));
        $this->annualClient->update(['registration_status' => 'pending']);
        $this->refused(fn () => $this->openRepair(), __('service.errors.client_not_approved'));
    }

    public function test_a_blocked_client_is_allowed_and_flagged(): void
    {
        $this->annualClient->update(['status' => 'blocked']);
        $ticket = $this->openRepair();

        $this->assertTrue((bool) $ticket->statusHistory()->first()->meta['client_blocked']);
    }

    public function test_a_manual_unit_is_created_as_the_clients_own(): void
    {
        $ticket = $this->openRepair(overrides: ['equipment_id' => null, 'unit' => ['model_text' => 'Canon LBP2900', 'serial' => 'CN-778812']]);

        $unit = $ticket->equipment;
        $this->assertSame('CN-778812', $unit->serial_number);
        $this->assertSame(EquipmentStatus::ClientOwned, $unit->status);
        $this->assertSame($this->annualClient->id, $unit->company_id);
        $this->assertSame(ServiceBilling::Paid, $ticket->billing);
    }

    public function test_a_second_open_ticket_for_the_same_unit_is_refused_also_by_the_database(): void
    {
        $first = $this->openRepair();

        $this->refused(fn () => $this->openRepair(), __('service.errors.unit_has_open_ticket', ['number' => $first->number]));

        $this->expectException(UniqueConstraintViolationException::class);
        ServiceTicket::factory()->create(['company_id' => $this->annualClient->id, 'equipment_id' => $this->oldUnit->id]);
    }

    public function test_billing_override_at_intake_is_for_technical_service_with_a_reason_and_admin_reviews_it(): void
    {
        $this->refused(fn () => $this->openRepair(overrides: ['billing' => 'warranty', 'billing_reason' => 'Muhr butun']), __('service.errors.override_technical_only'));
        $this->refused(fn () => $this->openRepair(overrides: ['billing' => 'warranty'], by: $this->technician), __('crm.confirm.reason_required'));

        $ticket = $this->openRepair(overrides: ['billing' => 'warranty', 'billing_reason' => 'Shartnoma №17: 24 oy kafolat'], by: $this->technician);

        $this->assertSame(ServiceBilling::Warranty, $ticket->billing);
        $this->assertSame(ServiceBilling::Paid, $ticket->billing_at_intake);
        $this->assertSame('Shartnoma №17: 24 oy kafolat', $ticket->warranty_override_reason);
        $this->assertTrue($ticket->hasUnreviewedOverride());
        $this->assertSame(1, ServiceTicket::query()->unreviewedOverride()->count());

        $this->expectException(AuthorizationException::class);

        try {
            $this->service()->reviewOverride($ticket, $this->technician);
        } finally {
            $reviewed = $this->service()->reviewOverride($ticket, $this->admin, 'Tekshirildi');
            $this->assertFalse($reviewed->hasUnreviewedOverride());
            $this->assertSame(0, ServiceTicket::query()->unreviewedOverride()->count());
        }
    }

    public function test_only_the_assigned_technician_or_an_admin_works_the_ticket(): void
    {
        $ticket = $this->openRepair();

        $this->refused(fn () => $this->service()->startDiagnosis($ticket, $this->admin), __('service.errors.needs_technician'));

        $this->expectException(AuthorizationException::class);
        $this->service()->assign($ticket, $this->operator, $this->technician->id);
    }

    public function test_another_technician_cannot_work_a_ticket_not_assigned_to_them(): void
    {
        $ticket = $this->diagnosing();

        $this->assertSame(__('service.errors.not_assigned_to_you'), Gate::forUser($this->otherTechnician)->inspect('work', $ticket)->message());
        $this->assertTrue(Gate::forUser($this->admin)->allows('work', $ticket));

        $this->expectException(AuthorizationException::class);
        $this->service()->saveWork($ticket, $this->otherTechnician, $this->partAndLabour());
    }

    public function test_paid_repair_estimate_approval_work_done_and_handover(): void
    {
        Storage::fake('local');
        $ticket = $this->diagnosing();

        $result = $this->service()->saveWork($ticket, $this->technician, $this->partAndLabour(1, 2));
        $ticket = $result['ticket'];
        $part = $ticket->items->firstWhere('product_id', $this->printhead->id);
        $labour = $ticket->items->firstWhere('product_id', $this->labour->id);

        $this->assertSame('part', $part->kind->value);
        $this->assertSame('labour', $labour->kind->value);
        $this->assertSame('price_type', $part->price_source->value);
        $this->assertSame([1_500_000.0, 500_000.0], [(float) $part->line_total, (float) $labour->line_total]);
        $this->assertSame(2_000_000.0, (float) $ticket->total);
        // Goods lines reserve on save, labour holds nothing.
        $this->assertSame(1.0, (float) $part->activeReservations()->sum('qty'));
        $this->assertSame(0, $labour->reservations()->count());

        $this->refused(fn () => $this->service()->sendEstimate($ticket, $this->technician), __('service.errors.diagnosis_required'));
        $this->refused(fn () => $this->service()->startRepair($ticket, $this->technician), __('service.errors.needs_client_approval'));

        $this->service()->saveWork($ticket, $this->technician, null, 'Kallakda 14 nuqta kuygan', true);
        $sent = $this->service()->sendEstimate($ticket, $this->technician);
        $this->assertSame(ServiceTicketStatus::AwaitingApproval, $sent->status);
        $this->assertSame(2_000_000.0, (float) $sent->estimate_total);

        // C3: lines are locked while the client decides.
        $this->refused(fn () => $this->service()->saveWork($sent, $this->technician, $this->partAndLabour()));
        $this->refused(fn () => $this->service()->clientApproved($sent, $this->operator, ['method' => 'phone']), __('service.errors.approver_required'));

        $approved = $this->service()->clientApproved($sent, $this->operator, ['name' => 'Aziza Karimova', 'method' => 'in_person']);
        $this->assertSame(ServiceTicketStatus::InProgress, $approved->status);
        $this->assertSame(2_000_000.0, (float) $approved->approved_total);
        $this->assertSame('Aziza Karimova', $approved->estimate_approved_by_name);
        $this->assertSame($this->operator->id, $approved->estimate_approved_recorded_by);

        $this->refused(fn () => $this->service()->workDone($approved, $this->technician, []), __('service.errors.resolution_required'));
        $ready = $this->service()->workDone($approved, $this->technician, ['resolution' => 'repaired']);
        $this->assertSame(ServiceTicketStatus::Ready, $ready->status);
        $this->assertNotNull($ready->completed_at);

        $this->refused(fn () => $this->service()->handOver($ready, $this->operator, []), __('service.errors.recipient_required'));
        $closed = $this->service()->handOver($ready, $this->operator, ['recipient' => 'Dilshod Rahimov', 'photos' => [UploadedFile::fake()->image('slip.jpg')]]);

        $this->assertSame(ServiceTicketStatus::Closed, $closed->status);
        $this->assertSame('Dilshod Rahimov', $closed->handed_over_to);
        $this->assertSame(1, $closed->attachments()->count());
        // Parts consumed; the 1C parts document is queued (R6).
        $this->assertSame(0.0, (float) $part->activeReservations()->sum('qty'));
        $this->assertSame(1.0, (float) $part->reservations()->where('status', ReservationStatus::Consumed)->sum('qty'));
        $this->assertNotNull($part->fresh()->written_off_at);
        $this->assertSame(SyncState::Pending, $closed->sync_state);

        $events = $this->events($closed);
        foreach (['new', 'diagnosing', 'estimate_sent', 'client_approved', 'ready', 'handed_over'] as $event) {
            $this->assertContains($event, $events);
        }
    }

    public function test_any_increase_above_the_approved_total_needs_a_new_approval_and_a_decrease_does_not(): void
    {
        Queue::fake();
        $this->contact->forceFill(['telegram_chat_id' => 5550001])->save();
        $ticket = $this->approvedRepair();
        $this->assertSame(2, Queue::pushed(NotifyClientOfServiceTicket::class)->count());

        // Same total: still at work.
        $same = $this->service()->saveWork($ticket, $this->technician, $this->partAndLabour())['ticket'];
        $this->assertSame(ServiceTicketStatus::InProgress, $same->status);

        // +1 som is an increase (R7, no tolerance).
        $up = $this->service()->saveWork($same, $this->technician, [
            ['product_id' => $this->printhead->id, 'qty' => 1],
            ['product_id' => $this->labour->id, 'qty' => 1, 'unit_price' => 250_001],
        ])['ticket'];
        $this->assertSame(ServiceTicketStatus::AwaitingApproval, $up->status);
        $this->assertSame(1_750_001.0, (float) $up->estimate_total);
        $this->assertContains(DocumentHistoryEvent::ReapprovalNeeded->value, $this->events($up));
        Queue::assertPushed(NotifyClientOfServiceTicket::class, fn (NotifyClientOfServiceTicket $job): bool => $job->notice === ServiceNotice::Estimate->value);

        $again = $this->service()->clientApproved($up, $this->operator, ['contact_id' => $this->contact->id, 'method' => 'phone']);
        $down = $this->service()->saveWork($again, $this->technician, [['product_id' => $this->printhead->id, 'qty' => 1]])['ticket'];
        $this->assertSame(ServiceTicketStatus::InProgress, $down->status);
        $this->assertSame(1_750_001.0, (float) $down->approved_total);
    }

    public function test_reopening_the_estimate_goes_back_to_diagnosing(): void
    {
        $ticket = $this->diagnosing();
        $this->service()->saveWork($ticket, $this->technician, $this->partAndLabour(), 'Kallak kuygan', true);
        $sent = $this->service()->sendEstimate($ticket->fresh(), $this->technician);

        $reopened = $this->service()->reopenEstimate($sent, $this->technician);

        $this->assertSame(ServiceTicketStatus::Diagnosing, $reopened->status);
        $this->assertSame(1_750_000.0, (float) $reopened->statusHistory()->where('event', DocumentHistoryEvent::EstimateReopened)->sole()->meta['estimate']);
    }

    public function test_client_refusal_removes_the_lines_and_adds_the_optional_diagnosis_fee(): void
    {
        $ticket = $this->diagnosing();
        $this->service()->saveWork($ticket, $this->technician, $this->partAndLabour(), 'Kallak kuygan', true);
        $sent = $this->service()->sendEstimate($ticket->fresh(), $this->technician);
        $part = $sent->items()->where('product_id', $this->printhead->id)->sole();

        $refused = $this->service()->clientRefused($sent, $this->operator, ['fee' => true, 'name' => 'Aziza', 'method' => 'phone']);

        $this->assertSame(ServiceTicketStatus::Ready, $refused->status);
        $this->assertSame(ServiceResolution::DeclinedByClient, $refused->resolution);
        $this->assertSame(['SRV-DIAG'], $refused->items()->pluck('sku')->all());
        $this->assertSame(150_000.0, (float) $refused->total);
        $this->assertSame(ReservationStatus::Released, StockReservation::where('reservable_id', (string) $part->id)->sole()->status);
    }

    public function test_a_waived_fee_is_logged_when_it_was_announced(): void
    {
        $ticket = $this->diagnosing();
        $this->service()->saveWork($ticket, $this->technician, $this->partAndLabour(), 'Kallak kuygan', true);
        $sent = $this->service()->sendEstimate($ticket->fresh(), $this->technician);

        $refused = $this->service()->clientRefused($sent, $this->operator, ['fee' => false]);

        $this->assertSame(0, $refused->items()->count());
        $this->assertTrue($refused->statusHistory()->where('event', DocumentHistoryEvent::ClientRefused)->sole()->meta['fee_waived']);
    }

    public function test_short_parts_wait_and_cancel_releases_reservations_but_not_once_in_progress(): void
    {
        $ticket = $this->openRepair($this->warrantyUnit);
        $this->service()->assign($ticket, $this->technician, $this->technician->id);
        $ticket = $this->service()->startDiagnosis($ticket->fresh(), $this->technician);

        $result = $this->service()->saveWork($ticket, $this->technician, [['product_id' => $this->printhead->id, 'qty' => 5]]);
        $this->assertNotEmpty($result['warnings']);
        $line = $result['ticket']->items->sole();
        $this->assertFalse($line->is_billable, 'Warranty lines never bill.');
        $this->assertNotNull($line->short_since);

        $waiting = $this->service()->startRepair($result['ticket'], $this->technician);
        $this->assertSame(ServiceTicketStatus::AwaitingParts, $waiting->status);

        // D: cancel from awaiting_parts is allowed, releasing everything.
        $cancelled = $this->service()->cancel($waiting, $this->operator, 'Mijoz uskunani olib ketdi');
        $this->assertSame(ServiceTicketStatus::Cancelled, $cancelled->status);
        $this->assertSame(0.0, (float) $line->activeReservations()->sum('qty'));

        $other = $this->approvedRepair();
        $this->refused(fn () => $this->service()->cancel($other, $this->operator, 'xato'));
    }

    public function test_parts_arrived_rechecks_and_waiting_for_parts_needs_a_short_line(): void
    {
        $ticket = $this->approvedRepair();
        $this->refused(fn () => $this->service()->waitForParts($ticket, $this->technician), __('service.errors.nothing_short'));

        $this->service()->saveWork($ticket, $this->technician, [['product_id' => $this->printhead->id, 'qty' => 1], ['product_id' => $this->toner->id, 'qty' => 1, 'is_billable' => false, 'non_billable_reason' => 'Kafolat boʻyicha']]);
        $waiting = $this->service()->waitForParts($ticket->fresh(), $this->technician);
        $this->assertSame(ServiceTicketStatus::AwaitingParts, $waiting->status);
        // A paid line made non-billable is an override (R11).
        $this->assertTrue($waiting->hasUnreviewedOverride());

        $back = $this->service()->partsArrived($waiting, $this->technician);
        $this->assertSame(ServiceTicketStatus::InProgress, $back['ticket']->status);
        $this->assertNotEmpty($back['warnings'], 'Still short: a warning, allowed.');
    }

    public function test_a_paid_line_cannot_be_made_non_billable_without_a_reason(): void
    {
        $ticket = $this->diagnosing();

        $this->refused(fn () => $this->service()->saveWork($ticket, $this->technician, [['product_id' => $this->labour->id, 'qty' => 1, 'is_billable' => false]]),
            __('service.errors.non_billable_reason', ['line' => 1]));
    }

    public function test_changing_billing_needs_a_reason_flips_the_lines_and_back_to_paid_needs_approval(): void
    {
        $ticket = $this->openRepair($this->warrantyUnit);
        $this->service()->assign($ticket, $this->technician, $this->technician->id);
        $ticket = $this->service()->startDiagnosis($ticket->fresh(), $this->technician);
        $this->service()->saveWork($ticket, $this->technician, $this->partAndLabour(), 'Suyuqlik tushgan', true);
        $working = $this->service()->startRepair($ticket->fresh(), $this->technician);
        $this->assertSame(ServiceTicketStatus::InProgress, $working->status);

        $this->refused(fn () => $this->service()->changeBilling($working, $this->technician, 'paid', ' '), __('crm.confirm.reason_required'));
        $paid = $this->service()->changeBilling($working, $this->technician, 'paid', 'Suyuqlik: kafolat bekor');

        $this->assertSame(ServiceBilling::Paid, $paid->billing);
        $this->assertTrue($paid->items->every(fn ($item): bool => $item->is_billable));
        $this->assertSame(ServiceTicketStatus::AwaitingApproval, $paid->status, 'Warranty → paid at work is a new approval.');
        $this->assertTrue($paid->hasUnreviewedOverride());

        $this->refused(fn () => $this->service()->changeBilling($paid, $this->technician, 'contract', 'x'), __('service.errors.billing_invalid'));
    }

    public function test_back_to_work_needs_a_reason(): void
    {
        $ticket = $this->approvedRepair();
        $ready = $this->service()->workDone($ticket, $this->technician, ['resolution' => 'repaired']);

        $this->refused(fn () => $this->service()->backToWork($ready, $this->technician, ''), __('crm.confirm.reason_required'));
        $back = $this->service()->backToWork($ready, $this->technician, 'Topshirishda tekshiruvdan oʻtmadi');
        $this->assertSame(ServiceTicketStatus::InProgress, $back->status);
        $this->assertNull($back->resolution);
    }

    public function test_replacement_needs_a_serialized_part_which_gets_a_fresh_warranty_and_the_old_unit_is_written_off(): void
    {
        $replacement = Equipment::factory()->create(['product_id' => $this->printer->id, 'serial_number' => 'NEW-001']);
        $ticket = $this->openRepair($this->warrantyUnit);
        $this->service()->assign($ticket, $this->technician, $this->technician->id);
        $ticket = $this->service()->startDiagnosis($ticket->fresh(), $this->technician);
        $ticket = $this->service()->startRepair($ticket, $this->technician);

        $this->refused(fn () => $this->service()->workDone($ticket, $this->technician, ['resolution' => 'replaced', 'diagnosis' => 'Plata kuygan']), __('service.errors.replacement_needs_unit'));

        $this->service()->saveWork($ticket, $this->technician, [['product_id' => $this->printer->id, 'qty' => 1]]);
        $this->refused(fn () => $this->service()->workDone($ticket->fresh(), $this->technician, ['resolution' => 'replaced', 'diagnosis' => 'Plata kuygan']), __('service.errors.part_serial_missing', ['line' => 1]));

        $this->service()->saveWork($ticket, $this->technician, [['product_id' => $this->printer->id, 'qty' => 1, 'equipment_id' => $replacement->id]]);
        $this->assertSame(EquipmentStatus::Reserved, $replacement->fresh()->status, 'A picked unit is held.');

        $ready = $this->service()->workDone($ticket->fresh(), $this->technician, ['resolution' => 'replaced', 'diagnosis' => 'Plata kuygan']);
        $this->service()->handOver($ready, $this->operator, ['recipient' => 'Dilshod']);

        $new = $replacement->fresh();
        $this->assertSame(EquipmentStatus::Sold, $new->status);
        $this->assertSame($this->annualClient->id, $new->company_id);
        $this->assertSame(today()->addMonths(12)->subDay()->toDateString(), $new->warranty_until->toDateString(), 'R5: fresh warranty from the handover date.');

        $old = $this->warrantyUnit->fresh();
        $this->assertSame(EquipmentStatus::WrittenOff, $old->status);
        $this->assertNull($old->company_id);
        $this->assertTrue($old->hasManualOneCTask());
    }

    public function test_on_site_visit_snapshots_the_address_reschedules_and_closes_without_a_slip(): void
    {
        Queue::fake();
        $this->contact->forceFill(['telegram_chat_id' => 5550002])->save();
        $address = $this->annualClient->addresses()->first();

        $this->refused(fn () => $this->service()->open($this->operator, ['type' => 'on_site', 'company_id' => $this->annualClient->id, 'contact_id' => $this->contact->id, 'reported_fault' => 'Printerlarni ulash']),
            __('service.errors.visit_time_required'));

        $visit = $this->service()->open($this->technician, [
            'type' => 'on_site', 'company_id' => $this->annualClient->id, 'contact_id' => $this->contact->id,
            'reported_fault' => 'Printerlarni tarmoqqa ulash', 'scheduled_at' => now()->addDay()->setTime(10, 0)->toDateTimeString(),
            'site_address_id' => $address->id, 'technician_id' => $this->technician->id,
        ]);
        $this->assertSame($address->address, $visit->site_address_text);
        $this->assertNull($visit->equipment_id);
        Queue::assertPushed(NotifyClientOfServiceTicket::class, fn (NotifyClientOfServiceTicket $job): bool => $job->notice === 'received');

        $moved = $this->service()->reschedule($visit, $this->technician, ['scheduled_at' => now()->addDays(2)->setTime(14, 0)->toDateTimeString(), 'site_address_id' => null, 'site_address_text' => 'Chilonzor 9-kv., 14'], 'Mijoz iltimosi');
        $this->assertSame('Chilonzor 9-kv., 14', $moved->site_address_text);
        $this->assertSame(1, $moved->statusHistory()->where('event', DocumentHistoryEvent::Rescheduled)->count());

        $work = $this->service()->startDiagnosis($moved, $this->technician);
        $this->service()->saveWork($work, $this->technician, [['product_id' => $this->labour->id, 'qty' => 2]], 'Ulandi', true);
        $this->service()->sendEstimate($work->fresh(), $this->technician);
        $approved = $this->service()->clientApproved($work->fresh(), $this->operator, ['contact_id' => $this->contact->id, 'method' => 'in_person']);
        $ready = $this->service()->workDone($approved, $this->technician, ['resolution' => 'repaired']);
        $this->refused(fn () => $this->service()->handOver($ready, $this->operator, ['recipient' => 'X']), __('service.errors.handover_repair_only'));

        $closed = $this->service()->closeVisit($ready, $this->operator, 'Aziza');
        $this->assertSame(ServiceTicketStatus::Closed, $closed->status);
        $this->assertSame('Aziza', $closed->visit_confirmed_by);
        $this->assertNull($closed->sync_state, 'No goods: no 1C parts document.');
        // #3 "ready" is skipped for visits.
        Queue::assertNotPushed(NotifyClientOfServiceTicket::class, fn (NotifyClientOfServiceTicket $job): bool => $job->notice === 'ready');
    }

    public function test_the_notice_job_sends_in_the_contacts_language_and_logs_it(): void
    {
        $this->contact->forceFill(['telegram_chat_id' => 5550003])->save();
        $ticket = $this->openRepair();

        $text = NotifyClientOfServiceTicket::text($ticket, ServiceNotice::Received, $this->contact);
        $this->assertStringContainsString('Ваше оборудование принято', $text);
        $this->assertStringContainsString($ticket->number, $text);
        $this->assertContains(DocumentHistoryEvent::NoticeSent->value, $this->events($ticket->fresh()));
    }
}
