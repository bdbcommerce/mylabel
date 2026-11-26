<?php

namespace Tests\Feature\ServiceTickets;

use App\Enums\EquipmentStatus;
use App\Enums\ReservationStatus;
use App\Enums\ServiceBilling;
use App\Enums\ServiceTicketStatus;
use App\Enums\ServiceTicketType;
use App\Models\Equipment;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\ServiceTicket;
use App\Models\StockReservation;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\ServiceTickets\ServiceTicketWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\PurchaseOrders\GoodsReceiptFixtures;
use Tests\TestCase;

/**
 * S14 R2: approving a goods receipt opens one pre-sale test per used / refurbished unit (config
 * crm.service.pre_sale_testing_required_for) and holds the unit; cancelling that receipt cancels the untouched tests.
 */
class ReceiptPreSaleTest extends TestCase
{
    use GoodsReceiptFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPurchaseOrders();
        $this->printer->update(['is_serialized' => true]);
    }

    private function postedWithConditions(PurchaseOrder $po, string $condition): GoodsReceipt
    {
        $lines = $this->lines($po, 2, ['USED-A', 'USED-B'], 100);
        $lines[0]['condition'] = $condition;
        $receipt = $this->receipts()->create($po, $this->purchaser, [], $lines);
        $this->receipts()->submit($receipt, $this->purchaser);

        return $this->receipts()->approve($receipt->fresh(), $this->admin)['receipt'];
    }

    public function test_used_units_get_an_unassigned_held_pre_sale_test_each(): void
    {
        $receipt = $this->postedWithConditions($this->orderedPo(), 'used');

        $tickets = ServiceTicket::query()->where('source_goods_receipt_id', $receipt->id)->get();
        $this->assertCount(2, $tickets);
        $this->assertTrue($tickets->every(fn (ServiceTicket $ticket): bool => $ticket->type === ServiceTicketType::PreSale
            && $ticket->billing === ServiceBilling::Internal && $ticket->technician_id === null && $ticket->created_by === null
            && $ticket->status === ServiceTicketStatus::New));
        $this->assertSame([EquipmentStatus::Reserved], Equipment::whereIn('serial_number', ['USED-A', 'USED-B'])->pluck('status')->unique()->values()->all());
        $this->assertSame(2.0, (float) StockReservation::where('reservable_type', 'service_ticket')->where('status', ReservationStatus::Active)->sum('qty'));
    }

    public function test_new_units_get_no_test(): void
    {
        $this->postedWithConditions($this->orderedPo(), 'new');

        $this->assertSame(0, ServiceTicket::count());
        $this->assertSame([EquipmentStatus::InStock], Equipment::pluck('status')->unique()->values()->all());
    }

    public function test_cancelling_the_receipt_cancels_its_untouched_tests(): void
    {
        $receipt = $this->postedWithConditions($this->orderedPo(), 'refurbished');

        $this->receipts()->cancel($receipt, $this->admin, 'Notoʻgʻri kirim');

        $this->assertSame([ServiceTicketStatus::Cancelled], ServiceTicket::pluck('status')->unique()->values()->all());
        $this->assertSame(0, Equipment::count());
        $this->assertSame(0.0, (float) StockReservation::where('reservable_type', 'service_ticket')->where('status', ReservationStatus::Active)->sum('qty'));
    }

    public function test_a_started_test_blocks_the_receipt_cancel(): void
    {
        $receipt = $this->postedWithConditions($this->orderedPo(), 'used');
        $ticket = ServiceTicket::first();
        app(ServiceTicketWorkflow::class)->assign($ticket, $this->technician, $this->technician->id);
        app(ServiceTicketWorkflow::class)->startDiagnosis($ticket->fresh(), $this->technician);

        $this->expectException(TransitionNotAllowed::class);
        $this->receipts()->cancel($receipt, $this->admin, 'Xato');
    }
}
