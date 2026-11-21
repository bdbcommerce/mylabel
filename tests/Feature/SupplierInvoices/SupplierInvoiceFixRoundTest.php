<?php

namespace Tests\Feature\SupplierInvoices;

use App\Enums\DocumentHistoryEvent;
use App\Enums\SupplierInvoiceLineType;
use App\Enums\SupplierInvoiceStatus;
use App\Enums\SyncState;
use App\Jobs\PushSupplierInvoiceToOneC;
use App\Models\User;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\OneC\SupplierInvoiceSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * S13 Part A QA fix round: every preparer is remembered (M1), the bank-mismatch override needs the phone confirmation
 * (user E), expense lines wait for their receipt expense in 1C (m2), a prepayment goes to 1C on approval (user F).
 */
class SupplierInvoiceFixRoundTest extends TestCase
{
    use RefreshDatabase, SupplierInvoiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupplierInvoices();
        Queue::fake();
    }

    public function test_whoever_marked_a_prepayment_stays_a_preparer_after_it_is_unmarked(): void
    {
        $po = $this->receivedPo();
        $invoice = $this->keyedIn($po, [[1, 100, 1_000_000]]);

        $this->invoices()->markPrepayment($invoice, $this->admin, 'Oldindan');
        $this->invoices()->unmarkPrepayment($invoice->refresh(), $this->purchaser);
        $matched = $this->invoices()->confirmMatch($invoice->refresh(), $this->purchaser);

        $this->assertContains($this->admin->id, $matched->preparers());
        $this->assertTrue($this->admin->can('approve', $matched), 'The sole admin may still approve…');
        $this->assertTrue($this->invoices()->approve($matched, $this->admin)->self_approved, '…logged as self-approved.');

        $other = $this->keyedIn($po, [[0, 2, 6_000_000]], ['supplier_number' => 'M-2']);
        $this->invoices()->markPrepayment($other, $this->admin, 'Oldindan');
        $this->invoices()->unmarkPrepayment($other->refresh(), $this->purchaser);
        User::factory()->create()->assignRole('admin');
        $this->assertFalse($this->admin->can('approve', $this->invoices()->confirmMatch($other->refresh(), $this->purchaser)));
    }

    public function test_approve_anyway_past_a_bank_mismatch_needs_the_phone_confirmation(): void
    {
        $po = $this->receivedPo();
        $matched = $this->invoices()->confirmMatch($this->keyedIn($po, [[1, 100, 1_000_000]], ['supplier_bank_account' => '20208000900999999001']), $this->purchaser, 'Yangi hisob');

        try {
            $this->invoices()->approveAnyway($matched, $this->admin, 'Yetkazib beruvchi yangi hisob ochgan');
            $this->fail('A reason alone is not enough past a bank mismatch.');
        } catch (TransitionNotAllowed $exception) {
            $this->assertSame('bank_confirmed', $exception->field);
            $this->assertSame(__('supplier_invoices.errors.bank_confirmation_required'), $exception->getMessage());
        }

        $approved = $this->invoices()->approveAnyway($matched, $this->admin, 'Yetkazib beruvchi yangi hisob ochgan', bankConfirmed: true);

        $this->assertSame(SupplierInvoiceStatus::Approved, $approved->status);
        $this->assertSame([$this->admin->id, true], [(int) $approved->bank_confirmed_by, $approved->bank_confirmed_at !== null]);
        $row = $approved->statusHistory()->latest('id')->first();
        $this->assertSame(DocumentHistoryEvent::ApprovedAnyway, $row->event);
        $this->assertTrue($row->meta['bank_confirmed']);
    }

    public function test_an_approved_prepayment_is_queued_and_pushed_to_1c_after_its_po(): void
    {
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm', 'one_c.token' => 'secret', 'one_c.retries' => 0,
            'one_c.endpoints.purchase_orders.method' => 'POST', 'one_c.endpoints.purchase_orders.path' => '/purchase-orders', 'one_c.endpoints.purchase_orders.response_id_path' => 'guid',
            'one_c.endpoints.supplier_invoices.method' => 'POST', 'one_c.endpoints.supplier_invoices.path' => '/supplier-invoices', 'one_c.endpoints.supplier_invoices.response_id_path' => 'guid',
        ]);
        Http::fake([
            '1c.test/hs/crm/purchase-orders' => Http::response(['guid' => 'po-1c']),
            '1c.test/hs/crm/supplier-invoices' => Http::response(['guid' => 'sinv-1c']),
        ]);
        $po = $this->orderedPo();
        $invoice = $this->keyedIn($po, [[0, 3, 9_000_000]]);
        $this->invoices()->markPrepayment($invoice, $this->purchaser, 'Import, 100% oldindan');

        $approved = $this->invoices()->approveAnyway($this->invoices()->confirmMatch($invoice->refresh(), $this->purchaser), $this->admin, 'Shartnoma boʻyicha');

        $this->assertSame(SyncState::Pending, $approved->sync_state);
        Queue::assertPushed(PushSupplierInvoiceToOneC::class);
        $this->assertSame('created', app(SupplierInvoiceSync::class)->push($approved->id));
        $payload = collect(Http::recorded())->map(fn (array $pair): Request => $pair[0])->last()->data();
        $this->assertTrue($payload['is_prepayment']);
        $this->assertSame([], $payload['goods_receipt_external_ids'], 'No receipt yet: sent against the PO alone.');
    }

    public function test_an_expense_line_waits_for_its_receipt_expense_in_1c(): void
    {
        $po = $this->orderedPo();
        $receipt = $this->waiting($po);
        $expense = $this->receipts()->addExpense($receipt, $this->admin, ['type' => 'delivery', 'amount' => 560_000, 'provider_company_id' => $this->supplier->id])['expense'];
        $this->receipts()->approve($receipt, $this->admin);
        $receipt->refresh()->forceFill(['external_1c_id' => 'gr-1c'])->save();
        $po->refresh()->forceFill(['external_1c_id' => 'po-1c'])->save();

        $invoice = $this->invoices()->create($this->purchaser, $this->header(), [
            ['line_type' => SupplierInvoiceLineType::Expense->value, 'goods_receipt_expense_id' => $expense->id, 'name' => 'Yetkazib berish', 'qty' => 1, 'line_total' => 560_000],
        ]);
        $invoice = $this->invoices()->approve($this->invoices()->confirmMatch($invoice, $this->purchaser), $this->finance);

        $this->assertSame([$expense->id], SupplierInvoiceSync::missingInOneC($invoice)['expenses']->pluck('id')->all());
        $this->assertTrue(SupplierInvoiceSync::awaitsReceiptsInOneC($invoice));

        $expense->forceFill(['external_1c_id' => 'exp-1c'])->save();
        $this->assertFalse(SupplierInvoiceSync::awaitsReceiptsInOneC($invoice));
    }
}
