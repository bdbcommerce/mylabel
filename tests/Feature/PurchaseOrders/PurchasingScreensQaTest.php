<?php

namespace Tests\Feature\PurchaseOrders;

use App\Livewire\Crm\Purchasing\GoodsReceipts\Show as ReceiptShow;
use App\Livewire\Crm\Purchasing\PurchaseOrders\Form as PoForm;
use App\Livewire\Crm\Purchasing\PurchaseOrders\Index as PoIndex;
use App\Livewire\Crm\Purchasing\PurchaseOrders\Show as PoShow;
use App\Livewire\Crm\Settings\Purchasing as PurchasingSettings;
use App\Services\Documents\PurchaseOrderWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S12 part C QA: gaps next to PurchasingScreensTest — the quick view and the receiving sheet without money for D2
 * roles, direct Livewire calls refused for roles without the right, and whole-sum inputs on the PO editor and the
 * threshold page.
 */
class PurchasingScreensQaTest extends TestCase
{
    use GoodsReceiptFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPurchaseOrders();
        Queue::fake();
    }

    public function test_the_quick_view_shows_no_money_and_no_supplier_document_to_no_money_roles(): void
    {
        $pending = $this->pending();

        foreach ([$this->operator, $this->salesManager, $this->technician] as $user) {
            $html = Livewire::actingAs($user)->test(PoIndex::class)->call('openPurchaseOrder', $pending->id)->assertSee('data-quick-view', false)->html();
            $this->assertStringNotContainsString('15 000 000', str_replace("\u{00A0}", ' ', $html), $user->name);
            $this->assertStringNotContainsString('5 000 000', str_replace("\u{00A0}", ' ', $html), $user->name);
            $this->assertStringNotContainsString('data-action="print"', $html, $user->name);
            $this->assertStringNotContainsString('data-action="approve"', $html, $user->name);
            $this->assertStringNotContainsString('data-flag="auto-approved"', $html, $user->name);
        }

        $finance = Livewire::actingAs($this->finance)->test(PoIndex::class)->call('openPurchaseOrder', $pending->id)->html();
        $this->assertStringContainsString('data-action="print"', $finance);
        $this->assertStringNotContainsString('data-action="approve"', $finance, 'Finance sees money but never approves.');
    }

    public function test_the_receiving_sheet_has_no_prices_for_anyone_who_may_view_the_receipt(): void
    {
        $receipt = $this->posted($this->orderedPo());

        foreach ([$this->operator, $this->purchaser, $this->admin] as $user) {
            $sheet = $this->actingAs($user)->get(route('crm.goods-receipts.print', $receipt))->assertOk();
            $sheet->assertSee($receipt->number)->assertSee('SN-1')->assertDontSee('3 000 000')->assertDontSee('3000000');
        }

        $this->actingAs($this->salesManager)->get(route('crm.goods-receipts.print', $receipt))->assertForbidden();
    }

    public function test_direct_livewire_calls_without_the_right_are_refused(): void
    {
        $pending = $this->pending();

        foreach ([$this->operator, $this->finance, $this->salesManager, $this->purchaser] as $user) {
            Livewire::actingAs($user)->test(PoShow::class, ['purchaseOrder' => $pending])->call('approvePurchaseOrder')->assertForbidden();
        }

        foreach ([$this->operator, $this->finance, $this->salesManager] as $user) {
            Livewire::actingAs($user)->test(PoShow::class, ['purchaseOrder' => $pending])->call('cancelPurchaseOrder', 'x')->assertForbidden();
        }

        $waiting = $this->waiting($this->orderedPo());

        foreach ([$this->operator, $this->finance, $this->purchaser] as $user) {
            Livewire::actingAs($user)->test(ReceiptShow::class, ['receipt' => $waiting])->call('approveReceipt')->assertForbidden();
            Livewire::actingAs($user)->test(ReceiptShow::class, ['receipt' => $waiting])->call('newExpense')->assertForbidden();
        }

        $this->assertTrue($pending->fresh()->status->value === 'pending_approval');
        $this->assertTrue($waiting->fresh()->isWaiting());
    }

    public function test_a_posted_receipt_shows_no_expenses_to_the_operator_but_shows_them_to_finance(): void
    {
        $receipt = $this->waiting($this->orderedPo());
        $this->receipts()->addExpense($receipt, $this->admin, ['type' => 'delivery', 'provider_name' => 'Haydovchi', 'amount' => 777_000]);
        $this->receipts()->approve($receipt, $this->admin);

        $operator = Livewire::actingAs($this->operator)->test(ReceiptShow::class, ['receipt' => $receipt->fresh()]);
        $this->assertStringNotContainsString('777', $operator->html());
        $this->assertStringNotContainsString('777', json_encode($operator->snapshot));

        $this->assertStringContainsString('777', str_replace(["\u{00A0}", ' '], '', Livewire::actingAs($this->finance)->test(ReceiptShow::class, ['receipt' => $receipt->fresh()])->html()));
    }

    public function test_the_po_editor_refuses_a_decimal_or_negative_price(): void
    {
        $draft = $this->draft([[$this->printer, 1, 1_000_000]]);

        foreach (['1000000,50', '1000000.5', '-5', '12abc'] as $price) {
            Livewire::actingAs($this->purchaser)->test(PoForm::class, ['purchaseOrder' => $draft])
                ->set('lines.0.unit_price', $price)->call('save')->assertHasErrors('lines');
            $this->assertSame('1000000.00', $draft->fresh()->items->first()->unit_price, $price);
        }
    }

    public function test_the_threshold_page_refuses_decimals_letters_and_minus_on_the_server(): void
    {
        foreach (['50 000 000,00', '50000000.5', '-1', '5e7'] as $typed) {
            Livewire::actingAs($this->admin)->test(PurchasingSettings::class)->set('threshold', $typed)->call('save')->assertHasErrors('threshold');
        }

        $this->assertSame(10_000_000, PurchaseOrderWorkflow::threshold());
    }
}
