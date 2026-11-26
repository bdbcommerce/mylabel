<?php

namespace Tests\Feature\ServiceTickets;

use App\Enums\EquipmentTestDecision;
use App\Enums\ServiceResolution;
use App\Enums\ServiceTicketStatus;
use App\Models\Equipment;
use App\Models\ServiceTicket;
use App\Services\Documents\InvoiceBilling;
use App\Services\Documents\InvoiceWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Payments\CreditPosition;
use App\Services\ServiceTickets\EquipmentRegister;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * QA retest (S14 Part A, M1 fix): the declined_by_client exception bills the diagnosis fee only; no path turns it into
 * billing parts or labour without a client approval. Also the paid-switch status rules.
 */
class ServiceFeeExceptionQaTest extends TestCase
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
            $this->fail('Expected a refusal.');
        } catch (TransitionNotAllowed $exception) {
            if ($message !== null) {
                $this->assertSame($message, $exception->getMessage());
            }
            $this->addToAssertionCount(1);
        }
    }

    private function declinedWithFee(): ServiceTicket
    {
        $ticket = $this->diagnosing();
        $this->service()->saveWork($ticket, $this->technician, $this->partAndLabour(), 'Kallak kuygan', true);
        $this->service()->sendEstimate($ticket->fresh(), $this->technician);

        return $this->service()->clientRefused($ticket->fresh(), $this->operator, ['fee' => true, 'name' => 'D', 'method' => 'phone']);
    }

    private function billable(ServiceTicket $ticket): bool
    {
        return app(InvoiceBilling::class)->ticketRefusal($ticket->fresh()) === null;
    }

    public function test_the_fee_alone_is_billable_after_a_refusal(): void
    {
        $declined = $this->declinedWithFee();

        $this->assertSame(ServiceResolution::DeclinedByClient, $declined->resolution);
        $this->assertSame([$this->diagnosis->id], $declined->items()->pluck('product_id')->all());
        $this->assertSame(150_000.0, (float) $declined->total);
        $this->assertTrue($this->billable($declined));
        $this->assertSame(150_000.0, (float) CreditPosition::unbilledTickets($this->annualClient)->sum('amount'));

        $invoice = app(InvoiceWorkflow::class)->createForServiceTicket($declined, $this->finance);
        $this->assertSame(150_000.0, (float) $invoice->total);
        $this->assertSame(1, $invoice->items()->count());
    }

    public function test_no_path_from_a_refusal_bills_parts_or_labour_without_approval(): void
    {
        $declined = $this->declinedWithFee();

        // Lines are locked at ready (a switch to warranty there only waives, it never bills).
        $this->refused(fn () => $this->service()->saveWork($declined, $this->technician, $this->partAndLabour()));

        // Back to work clears the refusal; adding work needs a new approval.
        $back = $this->service()->backToWork($declined, $this->technician, 'Mijoz fikrini oʻzgartirdi');
        $this->assertNull($back->resolution);
        $this->assertFalse($this->billable($back));

        $lines = $back->items()->get()->map(fn ($item): array => ['item_id' => $item->id, 'product_id' => $item->product_id, 'qty' => (float) $item->qty])->all();
        $lines = [...$lines, ...$this->partAndLabour()];
        $saved = $this->service()->saveWork($back, $this->technician, $lines)['ticket'];
        $this->assertSame(ServiceTicketStatus::AwaitingApproval, $saved->status);
        $this->assertFalse($this->billable($saved));

        // Refused again → only the fee again.
        $again = $this->service()->clientRefused($saved, $this->operator, ['fee' => true, 'name' => 'D', 'method' => 'phone']);
        $this->assertSame(1, $again->items()->count());
        $this->assertSame(150_000.0, (float) $again->total);

        // Back to work and straight to "work done" without approval: nothing billable (the fee went with the refusal).
        $back = $this->service()->backToWork($again, $this->technician, 'Qayta koʻrish');
        $done = $this->service()->workDone($back, $this->technician, ['resolution' => 'not_repairable']);
        $this->assertFalse($this->billable($done));
        $this->assertSame(0, app(InvoiceBilling::class)->queueCount());
        $this->assertSame(0.0, (float) CreditPosition::unbilledTickets($this->annualClient)->sum('amount'));
        $this->refused(fn () => app(InvoiceWorkflow::class)->createForServiceTicket($done, $this->finance), __('service.errors.invoice_not_approved'));
    }

    public function test_paid_switch_rules_after_the_fix(): void
    {
        // Ready / awaiting approval: refused.
        $warranty = $this->openRepair($this->warrantyUnit);
        $this->service()->assign($warranty, $this->technician, $this->technician->id);
        $warranty = $this->service()->startDiagnosis($warranty->fresh(), $this->technician);
        $this->service()->saveWork($warranty, $this->technician, $this->partAndLabour(), 'Kallak', true);
        $ready = $this->service()->workDone($this->service()->startRepair($warranty->fresh(), $this->technician), $this->technician, ['resolution' => 'repaired']);
        $this->refused(fn () => $this->service()->changeBilling($ready, $this->technician, 'paid', 'Suyuqlik'), __('service.errors.paid_needs_work_status'));

        // Back to work → paid → re-approval, then billable after approval only.
        $back = $this->service()->backToWork($ready, $this->technician, 'Suyuqlik topildi');
        $paid = $this->service()->changeBilling($back, $this->technician, 'paid', 'Suyuqlik');
        $this->assertSame(ServiceTicketStatus::AwaitingApproval, $paid->status);
        $approved = $this->service()->clientApproved($paid, $this->operator, ['name' => 'D', 'method' => 'phone']);
        $done = $this->service()->workDone($approved, $this->technician, ['resolution' => 'repaired']);
        $this->assertTrue($this->billable($done));

        // A clientless ticket can't become paid.
        $unit = Equipment::factory()->used()->create(['product_id' => $this->printer->id]);
        $test = $this->service()->openPreSale($this->operator, $unit->id);
        $this->service()->assign($test, $this->technician, $this->technician->id);
        $test = $this->service()->startDiagnosis($test->fresh(), $this->technician);
        $this->service()->finishTest($test, $this->technician, ['passed' => false, 'diagnosis' => 'Nosoz']);
        app(EquipmentRegister::class)->decideFailedTest($unit->fresh(), $this->technician, EquipmentTestDecision::Repair);
        $internal = ServiceTicket::where('equipment_id', $unit->id)->open()->sole();
        $this->refused(fn () => $this->service()->changeBilling($internal, $this->admin, 'paid', 'x'), __('service.errors.paid_needs_client'));

        // Register owner validation: unknown company → refusal, not a 500.
        $this->refused(fn () => app(EquipmentRegister::class)->update($this->oldUnit, $this->technician, ['company_id' => 999999], 'x'), __('service.errors.unit_owner_invalid'));
    }
}
