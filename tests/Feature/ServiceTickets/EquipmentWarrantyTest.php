<?php

namespace Tests\Feature\ServiceTickets;

use App\Enums\DeliveryStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\EquipmentManualTask;
use App\Enums\EquipmentOrigin;
use App\Enums\EquipmentStatus;
use App\Enums\EquipmentTestDecision;
use App\Enums\ReservationStatus;
use App\Enums\SerialConflictKind;
use App\Enums\ServiceBilling;
use App\Enums\ServiceTicketStatus;
use App\Enums\ServiceTicketType;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\DeliveryItemSerial;
use App\Models\Equipment;
use App\Models\Order;
use App\Models\Product;
use App\Models\StockReservation;
use App\Services\Documents\DeliveryWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\ServiceTickets\EquipmentRegister;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * S14 Q1, R3–R5, R12: delivery serials and the equipment register, warranty ends, conflicts, return to stock, the
 * one-time backfill and pre-sale tests.
 */
class EquipmentWarrantyTest extends TestCase
{
    use RefreshDatabase, ServiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpService();
        $this->printer->update(['is_serialized' => true, 'warranty_months' => 12]);
    }

    private function register(): EquipmentRegister
    {
        return app(EquipmentRegister::class);
    }

    /**
     * Ship and complete $serials of the printer on a new accepted order.
     *
     * @param  list<string>  $serials
     */
    private function deliverSerials(array $serials, ?Company $company = null, ?Order $order = null): Delivery
    {
        $workflow = app(DeliveryWorkflow::class);
        $order ??= $this->acceptedOrder($company ?? $this->annualClient, [[$this->printer, count($serials)]]);
        $line = $order->items()->where('product_id', $this->printer->id)->value('id');
        $delivery = $workflow->create($order->fresh(), $this->operator, ['lines' => [['order_item_id' => $line, 'qty' => count($serials)]], 'method' => 'pickup'])['delivery'];

        return $workflow->complete($delivery, $this->operator, ['recipient_name' => 'Dilshod', 'serials' => [$delivery->items->sole()->id => $serials]])->fresh();
    }

    public function test_a_delivered_serial_creates_a_sold_unit_with_warranty_to_sale_date_plus_months_minus_one_day(): void
    {
        $this->travelTo(now()->setDate(2026, 3, 31)->setTime(11, 0));
        $delivery = $this->deliverSerials(['ZD-NEW-1']);

        $unit = Equipment::where('serial_number', 'ZD-NEW-1')->sole();
        $this->assertSame(EquipmentStatus::Sold, $unit->status);
        $this->assertSame(EquipmentOrigin::Delivery, $unit->origin);
        $this->assertSame($this->annualClient->id, $unit->company_id);
        $this->assertSame($delivery->items->sole()->id, $unit->delivery_item_id);
        $this->assertSame('2026-03-31', $unit->sold_at->toDateString());
        $this->assertSame('2027-03-30', $unit->warranty_until->toDateString());
        $this->assertSame(DocumentHistoryEvent::UnitSold, $unit->statusHistory()->sole()->event);
    }

    public function test_an_in_stock_unit_is_sold_and_a_later_product_change_never_moves_its_warranty(): void
    {
        $unit = Equipment::factory()->create(['product_id' => $this->printer->id, 'serial_number' => 'GR-001', 'origin' => EquipmentOrigin::Receipt]);

        $this->deliverSerials(['gr-001']);
        $this->printer->update(['warranty_months' => 36]);

        $unit->refresh();
        $this->assertSame(EquipmentStatus::Sold, $unit->status);
        $this->assertSame(EquipmentOrigin::Receipt, $unit->origin);
        $this->assertSame(today()->addMonths(12)->subDay()->toDateString(), $unit->warranty_until->toDateString());
    }

    public function test_no_warranty_months_means_no_data_and_zero_means_ended(): void
    {
        $this->printer->update(['warranty_months' => null]);
        $this->deliverSerials(['NOW-1']);
        $this->assertNull(Equipment::where('serial_number', 'NOW-1')->sole()->warranty_until);

        $this->printer->update(['warranty_months' => 0]);
        $this->deliverSerials(['NOW-2']);
        $this->assertFalse(Equipment::where('serial_number', 'NOW-2')->sole()->isUnderWarranty());
    }

    public function test_a_unit_owned_by_another_company_is_flagged_never_overwritten_and_never_blocks(): void
    {
        $other = Company::factory()->create(['legal_name' => 'DENTAL PLUS']);
        $unit = Equipment::factory()->soldTo($other)->create(['product_id' => $this->printer->id, 'serial_number' => 'G23K0441']);

        $delivery = $this->deliverSerials(['G23K0441']);

        $this->assertSame(DeliveryStatus::Delivered, $delivery->status);
        $unit->refresh();
        $this->assertSame($other->id, $unit->company_id);
        $this->assertSame(SerialConflictKind::OtherOwner, $unit->serial_conflict_kind);
        $this->assertSame($delivery->items->sole()->id, $unit->serial_conflict_delivery_item_id);

        try {
            $this->register()->resolveConflict($unit, $this->operator, 'keep');
            $this->fail('Operators read the register only.');
        } catch (AuthorizationException) {
        }

        // Resolution: move the owner (reason), the unit becomes the delivery's sale.
        $this->expectsRefusal(fn () => $this->register()->resolveConflict($unit, $this->technician, 'move_owner'), __('crm.confirm.reason_required'));
        $moved = $this->register()->resolveConflict($unit, $this->technician, 'move_owner', 'Hujjat boʻyicha Optika');
        $this->assertSame($this->annualClient->id, $moved->company_id);
        $this->assertFalse($moved->hasSerialConflict());
    }

    public function test_a_unit_held_for_a_pre_sale_test_is_sold_and_the_ticket_noted(): void
    {
        $unit = Equipment::factory()->used()->create(['product_id' => $this->printer->id, 'serial_number' => 'USED-1']);
        $ticket = $this->service()->openPreSale($this->operator, $unit->id);

        $this->deliverSerials(['USED-1']);

        $unit->refresh();
        $this->assertSame(EquipmentStatus::Sold, $unit->status);
        $this->assertSame(SerialConflictKind::UnderTest, $unit->serial_conflict_kind);
        $this->assertSame(1, $ticket->statusHistory()->where('event', DocumentHistoryEvent::SoldDuringTest)->count());
    }

    public function test_return_to_stock_lets_the_serial_go_on_a_new_delivery_and_reminds_1c(): void
    {
        $this->deliverSerials(['RES-1']);
        $unit = Equipment::where('serial_number', 'RES-1')->sole();

        // S10 uniqueness still holds before the return.
        $this->expectsRefusal(fn () => $this->deliverSerials(['RES-1']));

        $this->expectsRefusal(fn () => $this->register()->returnToStock($unit, $this->technician, ' '), __('crm.confirm.reason_required'));
        $returned = $this->register()->returnToStock($unit, $this->technician, 'Mijoz 3 kun ichida qaytardi');

        $this->assertSame(EquipmentStatus::InStock, $returned->status);
        $this->assertNull($returned->company_id);
        $this->assertNull($returned->warranty_until);
        $this->assertSame($this->printer->id, $returned->product_id, 'B: the product is kept.');
        $this->assertSame(EquipmentManualTask::ReturnToStock, $returned->manual_1c_reminder);
        $this->assertSame(1, $returned->stock_returns);

        $other = Company::factory()->managedBy($this->salesManager)->create(['price_type_id' => $this->priceType->id]);
        $this->deliverSerials(['RES-1'], $other);

        $this->assertSame(2, DeliveryItemSerial::where('serial_normalized', 'res-1')->count());
        $this->assertSame($other->id, $returned->fresh()->company_id);
    }

    private function expectsRefusal(callable $action, ?string $message = null): void
    {
        try {
            $action();
            $this->fail('Expected a refusal.');
        } catch (TransitionNotAllowed $exception) {
            if ($message !== null) {
                $this->assertSame($message, $exception->getMessage());
            }
        }
    }

    public function test_manual_1c_task_is_cleared_by_an_admin_only(): void
    {
        $unit = Equipment::factory()->create(['product_id' => $this->printer->id, 'manual_1c_reminder' => EquipmentManualTask::WriteOff]);

        try {
            $this->register()->markManualOneCDone($unit, $this->technician);
            $this->fail('Only an admin.');
        } catch (AuthorizationException) {
        }

        $this->assertFalse($this->register()->markManualOneCDone($unit, $this->admin)->hasManualOneCTask());
    }

    public function test_owner_and_warranty_edits_need_a_reason_and_are_logged_and_purchase_managers_cannot_edit(): void
    {
        $this->expectsRefusal(fn () => $this->register()->update($this->oldUnit, $this->technician, ['warranty_until' => '2027-12-31']), __('service.errors.reason_required_owner_warranty'));

        $unit = $this->register()->update($this->oldUnit, $this->technician, ['warranty_until' => '2027-12-31', 'counter_reading' => 4120], 'Shartnoma №17: 24 oy');
        $this->assertSame('2027-12-31', $unit->warranty_until->toDateString());
        $this->assertSame(2, $unit->statusHistory()->where('event', DocumentHistoryEvent::FieldChanged)->count());

        $this->expectException(AuthorizationException::class);
        $this->register()->update($this->oldUnit, $this->purchaser, ['notes' => 'x']);
    }

    public function test_the_owner_must_be_an_existing_approved_visible_company(): void
    {
        $pending = Company::factory()->create(['registration_status' => 'pending']);
        $archived = Company::factory()->create();
        $archived->delete();
        $investor = Company::factory()->create(['is_client' => false, 'is_supplier' => false, 'is_transport' => false, 'is_other' => false, 'is_investor' => true]);

        foreach ([999999, $pending->id, $archived->id, $investor->id] as $companyId) {
            $this->expectsRefusal(fn () => $this->register()->update($this->oldUnit, $this->technician, ['company_id' => $companyId], 'Egasi oʻzgardi'), __('service.errors.unit_owner_invalid'));
        }

        // An admin (investments.view) may give it to the investor.
        $this->assertSame($investor->id, $this->register()->update($this->oldUnit, $this->admin, ['company_id' => $investor->id], 'Investor')->company_id);
    }

    public function test_backfill_links_earlier_delivery_serials_once(): void
    {
        $delivery = $this->deliverSerials(['BF-1']);
        // Simulate an S10 delivery: the serial is stored but the unit doesn't exist yet.
        Equipment::where('serial_number', 'BF-1')->forceDelete();

        Artisan::call('equipment:link-delivery-serials');
        $unit = Equipment::where('serial_number', 'BF-1')->sole();
        $this->assertSame(EquipmentStatus::Sold, $unit->status);
        $this->assertSame($delivery->items->sole()->id, $unit->delivery_item_id);

        Artisan::call('equipment:link-delivery-serials');
        $this->assertSame(1, Equipment::where('serial_number', 'BF-1')->count());
        $this->assertStringContainsString('skipped: 1', Artisan::output());
    }

    public function test_intake_serial_search_works_across_products_from_three_characters(): void
    {
        Equipment::factory()->clientOwned($this->annualClient)->create(['serial_number' => 'D4J182701145']);

        $this->assertCount(0, $this->register()->searchSerial('d4'));
        $this->assertCount(3, $this->register()->searchSerial(' D4J '));
        $this->assertSame('D4J182701145', $this->register()->searchSerial('d4j1827')->sole()->serial_number);
    }

    public function test_pre_sale_test_holds_the_unit_pass_returns_it_and_fail_keeps_it_until_decided(): void
    {
        $passUnit = Equipment::factory()->used()->create(['product_id' => $this->printer->id, 'serial_number' => 'PS-PASS']);
        $failUnit = Equipment::factory()->used()->create(['product_id' => $this->printer->id, 'serial_number' => 'PS-FAIL']);

        $pass = $this->service()->openPreSale($this->operator, $passUnit->id);
        $this->assertSame(ServiceTicketType::PreSale, $pass->type);
        $this->assertSame(ServiceBilling::Internal, $pass->billing);
        $this->assertNull($pass->company_id);
        $this->assertSame(EquipmentStatus::Reserved, $passUnit->fresh()->status);
        $this->assertSame(1.0, (float) $pass->reservations()->where('status', ReservationStatus::Active)->sum('qty'));
        $this->assertSame(__('service.errors.pre_sale_billing_fixed'), Gate::forUser($this->admin)->inspect('changeBilling', $pass)->message());

        $this->service()->assign($pass, $this->technician, $this->technician->id);
        $testing = $this->service()->startDiagnosis($pass->fresh(), $this->technician);
        $done = $this->service()->finishTest($testing, $this->technician, ['passed' => true, 'diagnosis' => 'Hammasi ishlaydi']);
        $this->assertSame(ServiceTicketStatus::Closed, $done->status);
        $this->assertSame(['new', 'diagnosing', 'ready', 'closed'], $done->statusHistory()->whereNull('event')->orderBy('id')->pluck('to_status')->all());
        $this->assertSame(EquipmentStatus::InStock, $passUnit->fresh()->status);
        $this->assertNotNull($passUnit->fresh()->tested_at);
        $this->assertSame(0.0, (float) $pass->reservations()->where('status', ReservationStatus::Active)->sum('qty'));

        $fail = $this->service()->openPreSale($this->operator, $failUnit->id);
        $this->service()->assign($fail, $this->technician, $this->technician->id);
        $this->service()->finishTest($this->service()->startDiagnosis($fail->fresh(), $this->technician), $this->technician, ['passed' => false, 'diagnosis' => 'Kallakda 30 % nuqta yoʻq']);
        $held = $failUnit->fresh();
        $this->assertSame(EquipmentStatus::Reserved, $held->status);
        $this->assertTrue($held->awaitsTestDecision());
        $this->assertSame(1.0, (float) $fail->reservations()->where('status', ReservationStatus::Active)->sum('qty'), 'Held: reservation kept.');

        // R12 Repair: an internal workshop repair; repaired → back in stock.
        $this->register()->decideFailedTest($held, $this->technician, EquipmentTestDecision::Repair);
        $repair = $held->serviceTickets()->where('type', ServiceTicketType::Repair)->sole();
        $this->assertSame(ServiceBilling::Internal, $repair->billing);
        $this->assertNull($repair->company_id);
        $this->service()->assign($repair, $this->technician, $this->technician->id);
        $work = $this->service()->startRepair($this->service()->startDiagnosis($repair->fresh(), $this->technician), $this->technician);
        $ready = $this->service()->workDone($work, $this->technician, ['resolution' => 'repaired', 'diagnosis' => 'Kallak almashtirildi']);
        $this->service()->handOver($ready, $this->operator, []);
        $this->assertSame(EquipmentStatus::InStock, $failUnit->fresh()->status);
        $this->assertSame(0.0, (float) StockReservation::where('reservable_id', $fail->id)->where('status', ReservationStatus::Active)->sum('qty'));
    }

    public function test_failed_unit_write_off_and_return_to_supplier_end_the_hold_with_a_manual_1c_task(): void
    {
        foreach ([EquipmentTestDecision::WriteOff, EquipmentTestDecision::ReturnToSupplier] as $index => $decision) {
            $unit = Equipment::factory()->used()->create(['product_id' => $this->printer->id, 'serial_number' => "WO-{$index}"]);
            $ticket = $this->service()->openPreSale($this->operator, $unit->id);
            $this->service()->assign($ticket, $this->technician, $this->technician->id);
            $this->service()->finishTest($this->service()->startDiagnosis($ticket->fresh(), $this->technician), $this->technician, ['passed' => false, 'diagnosis' => 'Nosoz']);

            $this->expectsRefusal(fn () => $this->register()->decideFailedTest($unit, $this->technician, $decision, ''), __('crm.confirm.reason_required'));
            $decided = $this->register()->decideFailedTest($unit, $this->technician, $decision, 'Taʼmir uskunadan qimmat');

            $this->assertSame(EquipmentStatus::WrittenOff, $decided->status);
            $this->assertTrue($decided->hasManualOneCTask());
            $this->assertSame(0.0, (float) $ticket->reservations()->where('status', ReservationStatus::Active)->sum('qty'));
        }
    }

    public function test_cancelling_a_pre_sale_test_returns_the_unit_to_stock(): void
    {
        $unit = Equipment::factory()->used()->create(['product_id' => $this->printer->id]);
        $ticket = $this->service()->openPreSale($this->operator, $unit->id);

        $this->service()->cancel($ticket, $this->operator, 'Xato ochildi');

        $this->assertSame(EquipmentStatus::InStock, $unit->fresh()->status);
        $this->assertSame(0.0, (float) $ticket->reservations()->where('status', ReservationStatus::Active)->sum('qty'));
    }

    public function test_pre_sale_only_for_our_in_stock_units(): void
    {
        $this->expectsRefusal(fn () => $this->service()->openPreSale($this->operator, $this->oldUnit->id), __('service.errors.pre_sale_needs_stock_unit'));
        $this->expectsRefusal(fn () => $this->openRepair(Equipment::factory()->create(['product_id' => Product::factory()->equipment()->create()->id])), __('service.errors.unit_in_our_stock'));
    }
}
