<?php

namespace Tests\Feature\PurchaseOrders;

use App\Enums\PurchaseOrderStatus;
use App\Livewire\Crm\Purchasing\ExpectedHints;
use App\Livewire\Crm\Purchasing\GoodsReceipts\Show as ReceiptShow;
use App\Livewire\Crm\Purchasing\PurchaseOrders\Create as PoCreate;
use App\Livewire\Crm\Purchasing\PurchaseOrders\Form as PoForm;
use App\Livewire\Crm\Purchasing\PurchaseOrders\Index as PoIndex;
use App\Livewire\Crm\Purchasing\PurchaseOrders\Show as PoShow;
use App\Livewire\Crm\Settings\Purchasing as PurchasingSettings;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptExpense;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\Documents\PurchaseOrderWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S12 part C: the purchasing screens for every role (spec §1): who opens what (403), the no-money variant (D2), B4,
 * admin-only approval and expenses, the sidebar group, the settings page and the main Livewire actions.
 */
class PurchasingScreensTest extends TestCase
{
    use GoodsReceiptFixtures, RefreshDatabase;

    private PurchaseOrder $po;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPurchaseOrders();
        Queue::fake();
        $this->po = $this->orderedPo();
    }

    /**
     * @return array<string, User>
     */
    private function roles(): array
    {
        return [
            'admin' => $this->admin, 'purchase-manager' => $this->purchaser, 'finance' => $this->finance, 'operator' => $this->operator,
            'technical-service' => $this->technician, 'sales-manager' => $this->salesManager, 'delivery' => $this->courier,
        ];
    }

    public function test_the_sidebar_has_a_purchasing_group_with_suppliers_moved_and_admin_badges(): void
    {
        $this->waiting($this->po);
        $this->pending();

        $admin = $this->actingAs($this->admin)->get(route('crm.dashboard'))->assertOk();
        $admin->assertSee('nav-group-purchasing', false)->assertSee(route('crm.purchase-orders'), false)->assertSee(route('crm.goods-receipts'), false);
        $admin->assertSee('data-nav-badge="purchase-orders"', false)->assertSee('data-nav-badge="goods-receipts"', false);
        $this->assertSame(['suppliers', 'purchase-orders', 'goods-receipts', 'supplier-invoices', 'service-parts'], config('crm.groups.purchasing'));
        $this->assertNotContains('suppliers', config('crm.groups.sales'));

        $sales = $this->actingAs($this->salesManager)->get(route('crm.dashboard'))->assertOk();
        $sales->assertSee(route('crm.purchase-orders'), false)->assertDontSee(route('crm.goods-receipts'), false)->assertDontSee('data-nav-badge="purchase-orders"', false);
        $this->actingAs($this->technician)->get(route('crm.dashboard'))->assertSee(route('crm.purchase-orders'), false)->assertDontSee(route('crm.goods-receipts'), false);
    }

    public function test_who_opens_the_po_screens_and_who_sees_money(): void
    {
        foreach ($this->roles() as $role => $user) {
            $list = $this->actingAs($user)->get(route('crm.purchase-orders'));
            $page = $this->actingAs($user)->get(route('crm.purchase-orders.show', $this->po));

            if ($role === 'delivery') {
                $list->assertForbidden();
                $page->assertForbidden();

                continue;
            }

            $list->assertOk();
            $page->assertOk();
            $money = in_array($role, ['admin', 'purchase-manager', 'finance'], true);
            $this->assertSame($money, str_contains($page->getContent(), 'data-bar-total'), "{$role} bar total");
            $this->assertSame(! $money, str_contains($page->getContent(), 'data-no-money'), "{$role} no-money note");
            $this->assertSame($money, str_contains($page->getContent(), '3 000 000') || str_contains($page->getContent(), "3\u{00A0}000\u{00A0}000"), "{$role} sees the price");
            $this->actingAs($user)->get(route('crm.purchase-orders.pdf', $this->po))->assertStatus($money ? 200 : 403);
            $this->actingAs($user)->get(route('crm.purchase-orders.print', $this->po))->assertStatus($money ? 200 : 403);
        }
    }

    public function test_b4_the_supplier_is_a_link_only_with_suppliers_view(): void
    {
        $this->actingAs($this->purchaser)->get(route('crm.purchase-orders.show', $this->po))->assertSee('data-supplier-link', false);
        $this->actingAs($this->salesManager)->get(route('crm.purchase-orders.show', $this->po))
            ->assertDontSee('data-supplier-link', false)->assertSee('Texno Distribyutsiya MChJ');
    }

    public function test_only_purchasing_creates_and_a_draft_opens_its_editor(): void
    {
        foreach ([$this->finance, $this->operator, $this->salesManager] as $user) {
            $this->actingAs($user)->get(route('crm.purchase-orders.create'))->assertForbidden();
        }

        $component = Livewire::actingAs($this->purchaser)->test(PoCreate::class)
            ->set('supplierSearch', 'Texno')->assertSee('Texno Distribyutsiya MChJ')
            ->call('pickSupplier', $this->supplier->id)->set('expectedAt', today()->addWeek()->toDateString())
            ->call('continueToLines');
        $draft = PurchaseOrder::query()->whereKeyNot($this->po->id)->sole();
        $component->assertRedirect(route('crm.purchase-orders.edit', $draft));

        $this->actingAs($this->purchaser)->get(route('crm.purchase-orders.show', $draft))->assertRedirect(route('crm.purchase-orders.edit', $draft));
        $this->actingAs($this->finance)->get(route('crm.purchase-orders.show', $draft))->assertOk();
    }

    public function test_the_editor_adds_products_prefills_the_last_price_and_submits(): void
    {
        $draft = $this->draft();

        $editor = Livewire::actingAs($this->purchaser)->test(PoForm::class, ['purchaseOrder' => $draft])
            ->set('productSearch', 'Zebra')->assertSee('Zebra ZD421')
            ->call('addProduct', $this->printer->id)
            ->assertSet('lines.0.unit_price', '3000000')->assertSet('lines.0.prefilled', true)
            ->call('addProduct', $this->printer->id)->assertSet('lines.0.qty', '2')
            ->call('save')->assertHasNoErrors();

        $this->assertSame('6000000.00', $draft->fresh()->total);
        $editor->call('saveAndSubmit');
        $this->assertSame(PurchaseOrderStatus::Approved, $draft->fresh()->status, 'Under the threshold: auto-approved.');
    }

    public function test_panel_actions_from_the_page_and_the_quick_view(): void
    {
        $pending = $this->pending();

        Livewire::actingAs($this->purchaser)->test(PoShow::class, ['purchaseOrder' => $pending])->assertDontSee('data-action="approve"', false);
        Livewire::actingAs($this->admin)->test(PoIndex::class)->call('openPurchaseOrder', $pending->id)
            ->assertSee('data-quick-view', false)->assertSee('data-action="approve"', false)
            ->call('approvePurchaseOrder')->assertReturned(null);
        $this->assertSame(PurchaseOrderStatus::Approved, $pending->fresh()->status);

        $show = Livewire::actingAs($this->purchaser)->test(PoShow::class, ['purchaseOrder' => $pending->fresh()])
            ->call('markPurchaseOrderSent')->assertReturned(null)
            ->set('supplierRef', 'ZK-1')->call('saveHeader')->assertHasNoErrors();
        $this->assertSame([PurchaseOrderStatus::Sent, 'ZK-1'], [$pending->fresh()->status, $pending->fresh()->supplier_ref]);

        $show->call('receiveGoods');
        $receipt = GoodsReceipt::query()->where('purchase_order_id', $pending->id)->sole();
        $show->assertRedirect(route('crm.goods-receipts.show', $receipt));

        Livewire::actingAs($this->purchaser)->test(PoShow::class, ['purchaseOrder' => $pending->fresh()])->call('receiveGoods')->assertRedirect(route('crm.goods-receipts.show', $receipt));
        $this->assertSame(1, GoodsReceipt::query()->where('purchase_order_id', $pending->id)->count(), 'The open draft opens again.');
    }

    public function test_an_own_po_shows_approve_disabled_for_a_second_admin_case(): void
    {
        User::factory()->create()->assignRole('admin');
        $own = $this->pending($this->admin);

        $html = Livewire::actingAs($this->admin)->test(PoShow::class, ['purchaseOrder' => $own])->html();
        $this->assertMatchesRegularExpression('/<button[^>]*disabled[^>]*data-action="approve"|data-action="approve"[^>]*disabled/', $html);
        $this->assertStringContainsString(e(__('purchasing.po.own_po_hint', ['name' => User::role('admin')->whereKeyNot($this->admin->id)->value('name')])), $html);
        Livewire::actingAs($this->admin)->test(PoShow::class, ['purchaseOrder' => $own])->call('approvePurchaseOrder')->assertReturned(__('purchase_orders.errors.own_po'));
    }

    public function test_who_opens_the_receipt_screens_and_who_sees_expenses(): void
    {
        $receipt = $this->waiting($this->po);
        $this->receipts()->addExpense($receipt, $this->admin, ['type' => 'delivery', 'provider_name' => 'Haydovchi', 'amount' => 560_000]);

        foreach ($this->roles() as $role => $user) {
            $list = $this->actingAs($user)->get(route('crm.goods-receipts'));
            $page = $this->actingAs($user)->get(route('crm.goods-receipts.show', $receipt));

            if (in_array($role, ['delivery', 'technical-service', 'sales-manager'], true)) {
                $list->assertForbidden();
                $page->assertForbidden();

                continue;
            }

            $page->assertOk();
            $money = $role !== 'operator';
            $this->assertSame($money, str_contains($page->getContent(), 'data-expenses'), "{$role} expenses");
            $this->assertSame($money, str_contains($page->getContent(), 'data-landed-cost'), "{$role} landed cost");
            $this->assertSame($role === 'admin', str_contains($page->getContent(), 'data-action="add-expense"'), "{$role} add expense");
            $this->assertSame($role === 'admin', str_contains($page->getContent(), 'data-action="approve"'), "{$role} approve");
            $this->assertStringContainsString('SN-1', $page->getContent());
        }
    }

    public function test_counting_saving_and_submitting_a_receipt(): void
    {
        $receipt = $this->receipts()->create($this->po, $this->purchaser);

        $page = Livewire::actingAs($this->purchaser)->test(ReceiptShow::class, ['receipt' => $receipt])
            ->assertSee('data-sticky-bar', false)
            ->set('lines.0.qty_received', '2')->set('lines.0.serials', ['SN-1', 'SN-2'])
            ->set('lines.1.qty_received', '90')->set('lines.1.qty_rejected', '20')
            ->call('save')->assertSee(__('goods_receipts.errors.over_open', ['line' => 2, 'open' => '100', 'unit' => __('crm.units.roll')]));

        $page->set('lines.1.qty_rejected', '10')->set('lines.1.reject_reason_code', 'damaged')->call('save')->assertHasNoErrors();
        $this->assertSame(['2.000', '90.000'], $receipt->fresh()->items->sortBy('line_no')->pluck('qty_received')->values()->all());

        $page->call('submitReceipt')->assertReturned(null);
        $this->assertTrue($receipt->fresh()->isWaiting());
        Livewire::actingAs($this->purchaser)->test(ReceiptShow::class, ['receipt' => $receipt->fresh()])
            ->assertDontSee('data-sticky-bar', false)->assertSee('data-action="withdraw"', false);
    }

    public function test_the_admin_adds_an_expense_in_the_dialog_and_approves(): void
    {
        $receipt = $this->waiting($this->po);

        $page = Livewire::actingAs($this->admin)->test(ReceiptShow::class, ['receipt' => $receipt])
            ->call('newExpense')->assertSee('data-expense-dialog', false)
            ->set('expense.amount', '560 000')->set('expense.provider_mode', 'name')->set('expense.provider_name', 'Haydovchi')
            ->set('expense.vat_rate', '15')->call('saveExpense')->assertSee(__('goods_receipts.errors.expense_vat'))
            ->set('expense.vat_rate', '12')->call('saveExpense')->assertHasNoErrors()->assertSet('expenseOpen', false);

        $this->assertSame('560000.00', GoodsReceiptExpense::sole()->amount);
        $page->assertSee('data-landed-cost', false);

        Livewire::actingAs($this->purchaser)->test(ReceiptShow::class, ['receipt' => $receipt])->call('newExpense')->assertForbidden();
        $this->actingAs($this->admin);
        $page->call('approveReceipt')->assertReturned(null);
        $this->assertTrue($receipt->fresh()->isPosted());
        $page->assertSee(__('purchasing.gr.stored_at_approval'));
    }

    public function test_settings_purchasing_holds_the_threshold_and_contracts_no_longer_does(): void
    {
        foreach ([$this->purchaser, $this->finance] as $user) {
            $this->actingAs($user)->get(route('crm.settings.purchasing'))->assertForbidden();
        }

        $this->actingAs($this->admin)->get(route('crm.settings.contracts'))->assertOk()->assertDontSee('data-po-threshold-card', false);
        $this->actingAs($this->admin)->get(route('crm.settings.purchasing'))->assertOk()->assertSee('data-po-threshold-card', false)->assertSee('10 000 000');

        Livewire::actingAs($this->admin)->test(PurchasingSettings::class)
            ->set('threshold', '25 000 000')->call('save')->assertHasNoErrors()->assertSet('threshold', '25 000 000')
            ->set('threshold', '-5')->call('save')->assertHasErrors('threshold')
            ->set('threshold', '')->call('save')->assertHasNoErrors()->assertSee('data-po-threshold-empty', false);

        $this->assertNull(PurchaseOrderWorkflow::threshold());
    }

    public function test_expected_hints_on_the_product_card_for_purchase_order_viewers(): void
    {
        $this->workflow()->markSent($this->po, $this->purchaser);
        $pending = $this->pending();

        $this->actingAs($this->salesManager)->get(route('crm.products.show', $this->printer))->assertOk()
            ->assertSee('data-expected', false)->assertSee($this->po->number)->assertSee($pending->number)->assertSee(__('purchasing.expected.not_counted'));
        $this->assertSame([], ExpectedHints::for([$this->printer->id], $this->courier));
        $this->assertStringContainsString($this->po->number, ExpectedHints::for([$this->printer->id], $this->operator)[$this->printer->id]);
    }
}
