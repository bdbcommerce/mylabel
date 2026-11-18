<?php

namespace Tests\Feature\Investments;

use App\Enums\AttachmentKind;
use App\Enums\ClientInvoiceStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\GoodsReceiptStatus;
use App\Enums\InvestmentAgreementStatus;
use App\Enums\PaymentReviewFlag;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentCarryItem;
use App\Models\InvestmentContribution;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Investments\InvestmentPool;
use App\Services\Investments\InvestmentSettlementWorkflow;
use App\Services\Investments\InvestmentWriteoffs;
use App\Services\Payments\PaymentAllocations;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Payments\PaymentFixtures;
use Tests\TestCase;

/**
 * S12b gaps against the approved spec: B13 ("Not an investor payment" runs the matcher once), B9 / §8.9 optional files
 * behind the policy, and §8.4 "final run-off settlement due at once".
 */
class SettlementGapsTest extends TestCase
{
    use PaymentFixtures, RefreshDatabase;

    private InvestmentAgreement $agreement;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        Queue::fake();
        $this->printer->stockBalances()->update(['on_hand' => 50]);
        $investor = Company::factory()->investorOnly()->create();
        $this->agreement = InvestmentAgreement::factory()->active()->create([
            'company_id' => $investor->id, 'starts_on' => today()->subMonths(6)->toDateString(), 'ends_on' => today()->toDateString(),
        ]);
        $purchaseOrder = PurchaseOrder::factory()->create(['company_id' => Company::factory()->supplier()]);
        app(InvestmentPool::class)->tag($this->agreement, $purchaseOrder, $this->finance);
        $poItem = PurchaseOrderItem::factory()->create(['purchase_order_id' => $purchaseOrder->id, 'product_id' => $this->printer->id, 'qty' => 1, 'unit_price' => 1_120_000]);
        $receipt = GoodsReceipt::factory()->create(['purchase_order_id' => $purchaseOrder->id, 'status' => GoodsReceiptStatus::Posted, 'received_at' => now()->subDays(10), 'approved_at' => now()->subDays(10)]);
        GoodsReceiptItem::factory()->create(['goods_receipt_id' => $receipt->id, 'purchase_order_item_id' => $poItem->id, 'qty_received' => 1]);
        $payment = Payment::factory()->confirmed()->create(['company_id' => $investor->id, 'amount' => 1_000_000, 'unallocated_amount' => 1_000_000, 'auto_matched_at' => now(), 'investment_agreement_id' => $this->agreement->id]);
        InvestmentContribution::factory()->create(['investment_agreement_id' => $this->agreement->id, 'payment_id' => $payment->id, 'amount' => 1_000_000]);
        $this->agreement->forceFill(['status' => InvestmentAgreementStatus::Ended])->save();
    }

    private function settlements(): InvestmentSettlementWorkflow
    {
        return app(InvestmentSettlementWorkflow::class);
    }

    private function intoRunOff(): void
    {
        $settlement = $this->settlements()->start($this->agreement, $this->finance);
        $this->settlements()->saveInputs($settlement, $this->finance, ['final_profit' => '0']);
        $this->settlements()->approve($this->settlements()->confirm($settlement->fresh(), $this->finance), $this->admin);
        $this->assertSame(InvestmentAgreementStatus::RunOff, $this->agreement->fresh()->status);
    }

    // B13

    public function test_not_an_investor_payment_runs_the_matcher_once_and_is_never_held_again(): void
    {
        $client = $this->annualClient;
        $client->forceFill(['external_1c_id' => 'C-1', 'is_investor' => true])->save();
        InvestmentAgreement::factory()->active()->create(['company_id' => $client->id]);
        $invoice = $this->issued();

        // Held: it names an agreement as well as the invoice.
        $this->import([$this->record('P1', (float) $invoice->total, ['purpose' => "{$invoice->number} IA-2026-000099"])]);
        $payment = $this->paymentByOneC('P1');
        $this->assertSame(PaymentReviewFlag::InvestorPayment, $payment->review_flag);
        $this->assertSame(ClientInvoiceStatus::Issued, $invoice->fresh()->status);

        app(PaymentAllocations::class)->markReviewed($payment, $this->finance);

        $this->assertSame(ClientInvoiceStatus::Paid, $invoice->fresh()->status, 'The matcher ran once, straight away.');
        $this->assertSame('auto', $payment->allocations()->sole()->source->value);

        $this->import([$this->record('P1', (float) $invoice->total, ['purpose' => "{$invoice->number} IA-2026-000099", 'reference' => 'X'])]);
        $this->assertNull($payment->fresh()->review_flag, 'Not held again.');
        $this->assertSame(1, $payment->allocations()->count(), 'Matched once only.');
    }

    // B9 / §8.9 files

    public function test_the_settlement_source_file_and_write_off_document_are_private_and_policy_gated(): void
    {
        Storage::fake('local');
        $settlement = $this->settlements()->start($this->agreement, $this->finance);

        $file = $this->settlements()->uploadFile($settlement, $this->finance, UploadedFile::fake()->create('foyda.pdf', 300, 'application/pdf'));

        $this->assertSame(AttachmentKind::SettlementSource, $file->kind);
        Storage::disk('local')->assertExists($file->path);
        $this->actingAs($this->finance)->get(route('crm.investments.files.show', $file->id))->assertOk();
        $this->actingAs($this->salesManager)->get(route('crm.investments.files.show', $file->id))->assertNotFound();

        try {
            $this->settlements()->uploadFile($settlement, $this->finance, UploadedFile::fake()->create('big.pdf', 11 * 1024, 'application/pdf'));
            $this->fail('10 MB limit.');
        } catch (TransitionNotAllowed $exception) {
            $this->assertSame('file', $exception->field);
        }

        $this->settlements()->removeFile($settlement, $this->finance);
        Storage::disk('local')->assertMissing($file->path);

        // Write-off document, while the proposal waits.
        $this->settlements()->saveInputs($settlement, $this->finance, ['final_profit' => '0']);
        $this->settlements()->approve($this->settlements()->confirm($settlement->fresh(), $this->finance), $this->admin);
        $writeoff = app(InvestmentWriteoffs::class)->propose(InvestmentCarryItem::sole(), $this->finance, 'damaged');
        $document = app(InvestmentWriteoffs::class)->attachDocument($writeoff, $this->finance, UploadedFile::fake()->image('akt.png'));

        $this->assertSame(AttachmentKind::WriteoffDocument, $document->kind);
        $this->actingAs($this->admin)->get(route('crm.investments.files.show', $document->id))->assertOk();
        $this->assertTrue(InvestmentCarryItem::sole()->statusHistory()->where('event', DocumentHistoryEvent::ScanUploaded)->exists());

        app(InvestmentWriteoffs::class)->approve($writeoff, $this->admin);
        $this->expectException(AuthorizationException::class);
        app(InvestmentWriteoffs::class)->attachDocument($writeoff->fresh(), $this->finance, UploadedFile::fake()->image('late.png'));
    }

    public function test_other_attachments_are_not_served_by_the_investment_route(): void
    {
        $delivery = Delivery::factory()->create();
        $photo = $delivery->attachments()->create(['disk' => 'local', 'path' => 'x.jpg', 'original_name' => 'x.jpg', 'kind' => AttachmentKind::SignedDeliveryNote]);

        $this->actingAs($this->admin)->get(route('crm.investments.files.show', $photo->id))->assertNotFound();
    }

    // §8.4 final settlement due at once

    public function test_the_last_pending_sale_paid_in_run_off_makes_the_final_settlement_due_today(): void
    {
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 1]]);
        $delivery = $this->deliver($order, $this->printer, 1);
        $invoice = $this->issuedInvoice($delivery);
        $this->intoRunOff();
        $this->assertTrue($this->agreement->fresh()->run_off_next_settlement_on->gt(today()));

        $payment = $this->confirmedPayment((float) $invoice->total);
        app(PaymentAllocations::class)->allocate($payment, $this->finance, [$invoice->id => (float) $invoice->total]);

        $agreement = $this->agreement->fresh();
        $this->assertSame(today()->toDateString(), $agreement->run_off_next_settlement_on->toDateString());
        $this->assertTrue($agreement->statusHistory()->where('event', DocumentHistoryEvent::FinalSettlementDue)->exists());
        $this->assertNotNull(ClientInvoice::find($invoice->id));
    }

    public function test_writing_off_the_last_item_makes_the_final_settlement_due_today(): void
    {
        $this->intoRunOff();
        $writeoff = app(InvestmentWriteoffs::class)->propose(InvestmentCarryItem::sole(), $this->finance, 'dead_stock');

        app(InvestmentWriteoffs::class)->approve($writeoff, $this->admin);

        $this->assertSame(today()->toDateString(), $this->agreement->fresh()->run_off_next_settlement_on->toDateString());
    }

    public function test_the_daily_backstop_and_nothing_moves_while_items_stay_open(): void
    {
        $this->intoRunOff();

        $this->artisan('investments:run-off-due')->expectsOutputToContain('Final settlement due for 0 run-off agreement(s).')->assertSuccessful();
        $this->assertTrue($this->agreement->fresh()->run_off_next_settlement_on->gt(today()));

        // The item cleared without going through the write-off path (e.g. data fixed by hand): the job catches it.
        InvestmentCarryItem::query()->update(['status' => 'written_off']);
        $this->artisan('investments:run-off-due')->expectsOutputToContain('Final settlement due for 1 run-off agreement(s).')->assertSuccessful();
        $this->assertSame(today()->toDateString(), $this->agreement->fresh()->run_off_next_settlement_on->toDateString());
    }
}
