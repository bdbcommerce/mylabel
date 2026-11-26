<?php

namespace Tests\Feature\ServiceTickets;

use App\Models\Equipment;
use App\Models\ServiceTicket;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\ServiceTickets\ServiceTicketWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\PurchaseOrders\GoodsReceiptFixtures;
use Tests\TestCase;

/**
 * QA (S14 Part A, defect reproduction): review §6.1 "a unit with a ticket or a delivery link is never deleted". Units
 * whose pre-sale test already ran are back in stock, so the S12 receipt cancel (which force-deletes in-stock units)
 * must either refuse or keep them; the closed tickets must keep their unit.
 */
class ReceiptCancelKeepsTestedUnitsQaTest extends TestCase
{
    use GoodsReceiptFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPurchaseOrders();
        $this->printer->update(['is_serialized' => true]);
    }

    public function test_cancelling_a_receipt_never_deletes_units_whose_test_already_ran(): void
    {
        $po = $this->orderedPo();
        $lines = $this->lines($po, 2, ['USED-A', 'USED-B'], 100);
        $lines[0]['condition'] = 'used';
        $receipt = $this->receipts()->create($po, $this->purchaser, [], $lines);
        $this->receipts()->submit($receipt, $this->purchaser);
        $receipt = $this->receipts()->approve($receipt->fresh(), $this->admin)['receipt'];
        $workflow = app(ServiceTicketWorkflow::class);

        foreach (ServiceTicket::all() as $ticket) {
            $workflow->assign($ticket, $this->technician, $this->technician->id);
            $workflow->finishTest($workflow->startDiagnosis($ticket->fresh(), $this->technician), $this->technician, ['passed' => true, 'diagnosis' => 'Sinovdan oʻtdi']);
        }

        try {
            $this->receipts()->cancel($receipt->fresh(), $this->admin, 'Xato kirim');
        } catch (TransitionNotAllowed) {
            // Refusing is one acceptable fix.
        }

        $this->assertSame(2, Equipment::withTrashed()->whereIn('serial_number', ['USED-A', 'USED-B'])->count(), 'Tested units were hard-deleted.');
        $this->assertSame(0, ServiceTicket::whereNull('equipment_id')->count(), 'Closed tests lost their unit.');
    }
}
