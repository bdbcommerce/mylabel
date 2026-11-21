<?php

namespace Tests\Feature\SupplierInvoices;

use App\Enums\DocumentHistoryEvent;
use App\Enums\PaymentDirection;
use App\Enums\PaymentStatus;
use App\Enums\ProductStatus;
use App\Enums\SupplierInvoiceStatus;
use App\Livewire\Crm\Purchasing\GoodsReceipts\Show as GoodsReceiptShow;
use App\Livewire\Crm\Purchasing\PurchaseOrders\Show as PurchaseOrderShow;
use App\Livewire\Crm\Purchasing\SupplierInvoices\Dictionary;
use App\Livewire\Crm\Purchasing\SupplierInvoices\Index;
use App\Livewire\Crm\Purchasing\SupplierInvoices\Show;
use App\Livewire\Crm\Purchasing\SupplierInvoices\Unmatched;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\SupplierInvoice;
use App\Models\SupplierProductAlias;
use App\Services\Documents\SupplierInvoiceWorkflow;
use App\Services\Documents\SupplierProductAliases;
use App\Services\Telegram\BotApi;
use App\Services\Telegram\NavBadges;
use App\Services\Telegram\TelegramFileUnavailable;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

/**
 * S13 Part C: the supplier-invoice screens — list, invoice page, unmatched items, dictionary, the file route, the PO /
 * receipt sections and the sidebar badge — per role (spec §1, addendum §9). Commands go through the workflow; these
 * tests check that the screens offer, refuse and call them as the spec says.
 */
class SupplierInvoiceScreensTest extends TestCase
{
    use RefreshDatabase, SupplierInvoiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupplierInvoices();
        Queue::fake();
    }

    /**
     * A bot invoice billing one printer more than was received: needs review, one exception.
     */
    private ?PurchaseOrder $received = null;

    private function received(): PurchaseOrder
    {
        return $this->received ??= $this->receivedPo();
    }

    private function needsReview(): SupplierInvoice
    {
        $this->received();
        $invoice = $this->fromBot([['ZD421', 3, 9_000_000]], ['supplier_number' => 'NR-1']);
        $this->invoices()->evaluate($invoice);

        return $invoice->refresh();
    }

    /**
     * A clean invoice a person edited: matched, waits for finance.
     */
    private function cleanMatched(): SupplierInvoice
    {
        $this->received();
        $invoice = $this->fromBot([['ZD421', 2, 6_000_000]], ['supplier_number' => 'CM-1']);
        $this->invoices()->update($invoice, $this->purchaser, ['supplier_number' => 'CM-2']);
        $this->invoices()->evaluate($invoice);

        return $invoice->refresh();
    }

    public function test_list_and_page_are_404_for_roles_without_supplier_invoice_access(): void
    {
        $invoice = $this->needsReview();

        foreach ([$this->admin, $this->purchaser, $this->finance] as $user) {
            $this->actingAs($user)->get(route('crm.supplier-invoices'))->assertOk()->assertSee($invoice->number);
            $this->actingAs($user)->get(route('crm.supplier-invoices.show', $invoice))->assertOk();
        }

        foreach ([$this->operator, $this->salesManager, $this->technician, $this->courier] as $user) {
            $this->actingAs($user)->get(route('crm.supplier-invoices'))->assertNotFound();
            $this->actingAs($user)->get(route('crm.supplier-invoices.show', $invoice))->assertNotFound();
        }
    }

    public function test_unmatched_and_dictionary_are_for_purchase_managers_and_admins_only(): void
    {
        foreach ([$this->admin, $this->purchaser] as $user) {
            $this->actingAs($user)->get(route('crm.supplier-invoices.unmatched'))->assertOk();
            $this->actingAs($user)->get(route('crm.supplier-invoices.dictionary'))->assertOk();
        }

        $this->actingAs($this->finance)->get(route('crm.supplier-invoices.unmatched'))->assertForbidden();
        $this->actingAs($this->finance)->get(route('crm.supplier-invoices.dictionary'))->assertForbidden();
        $this->actingAs($this->finance)->get(route('crm.supplier-invoices'))->assertDontSee('data-si-tabs', false);
        $this->actingAs($this->purchaser)->get(route('crm.supplier-invoices'))->assertSee('data-si-tabs', false);
    }

    public function test_sidebar_item_and_badge_per_role(): void
    {
        $this->needsReview();
        $this->cleanMatched();

        $this->assertSame(1, app(NavBadges::class)->for($this->purchaser)['supplier-invoices'] ?? 0, 'Purchase manager: needs review.');
        $this->assertSame(1, app(NavBadges::class)->for($this->finance)['supplier-invoices'] ?? 0, 'Finance: clean matched.');
        $this->assertArrayNotHasKey('supplier-invoices', app(NavBadges::class)->for($this->admin), 'Admin: only exceptions / prepayment / differences.');
        $this->assertArrayNotHasKey('supplier-invoices', app(NavBadges::class)->for($this->operator));

        $this->actingAs($this->purchaser)->get(route('crm.supplier-invoices'))->assertSee(route('crm.supplier-invoices'), false)->assertSee('data-nav-badge-warn', false);
        $this->actingAs($this->operator)->get(route('crm.dashboard'))->assertDontSee(route('crm.supplier-invoices'), false);
    }

    public function test_list_chips_search_and_no_create_button(): void
    {
        $review = $this->needsReview();
        $matched = $this->cleanMatched();

        Livewire::actingAs($this->purchaser)->test(Index::class)
            ->assertSee($review->number)->assertSee($matched->number)
            ->call('toggleFilter', 'review')->assertSee($review->number)->assertDontSee($matched->number)
            ->call('toggleFilter', 'waiting')->assertSee($matched->number)->assertDontSee($review->number)
            ->call('clearFilters')->set('search', 'NR-1')->assertSee($review->number)->assertDontSee($matched->number)
            ->assertDontSee('data-action="create"', false);
    }

    public function test_purchase_manager_edits_header_marks_edited_and_confirms_with_exceptions(): void
    {
        $invoice = $this->needsReview();

        $page = Livewire::actingAs($this->purchaser)->test(Show::class, ['invoice' => $invoice])
            ->assertSee(__('supplier_invoices.ui.checks.title'))
            ->assertSee(__('supplier_invoices.ui.actions.send_exceptions'))
            ->set('header.supplier_number', 'NR-1A')
            ->call('save')->assertHasNoErrors();
        $this->assertSame($this->purchaser->id, (int) $invoice->refresh()->edited_by);

        $this->assertSame(__('supplier_invoices.errors.exceptions_comment_required'), $page->instance()->confirmMatch(app(SupplierInvoiceWorkflow::class)));
        $page->call('confirmMatch', 'Supplier sends the third unit next week');
        $invoice->refresh();
        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->status);
        $this->assertTrue($invoice->has_exceptions);
    }

    public function test_finance_sees_the_invoice_read_only_and_cannot_edit(): void
    {
        $invoice = $this->needsReview();

        Livewire::actingAs($this->finance)->test(Show::class, ['invoice' => $invoice])
            ->assertDontSee('data-action="save"', false)
            ->assertDontSee(__('supplier_invoices.ui.actions.send_exceptions'))
            ->call('save')->assertForbidden();
    }

    public function test_finance_approves_a_clean_matched_invoice_and_the_preparer_cannot(): void
    {
        $invoice = $this->cleanMatched();
        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->status);

        Livewire::actingAs($this->purchaser)->test(Show::class, ['invoice' => $invoice])->assertDontSee(__('supplier_invoices.ui.actions.approve'));

        Livewire::actingAs($this->finance)->test(Show::class, ['invoice' => $invoice])
            ->assertSee(__('supplier_invoices.ui.actions.approve'))
            ->call('approve')->assertReturned(null);
        $this->assertSame(SupplierInvoiceStatus::Approved, $invoice->refresh()->status);
        $this->assertSame($this->finance->id, (int) $invoice->approved_by);
    }

    public function test_exceptions_are_approved_by_an_admin_only_and_finance_is_told_so(): void
    {
        $invoice = $this->needsReview();
        $this->invoices()->confirmMatch($invoice, $this->purchaser, 'Third unit comes later');

        Livewire::actingAs($this->finance)->test(Show::class, ['invoice' => $invoice->refresh()])
            ->assertSee('data-admin-decides', false)->assertDontSee(__('supplier_invoices.ui.actions.approve_anyway'));

        Livewire::actingAs($this->admin)->test(Show::class, ['invoice' => $invoice])
            ->assertSee(__('supplier_invoices.ui.actions.approve_anyway'))
            ->call('approveAnyway', '', false)->assertReturned(__('crm.confirm.reason_required'))
            ->call('approveAnyway', 'Agreed with the supplier', false)->assertReturned(null);
        $invoice->refresh();
        $this->assertSame(SupplierInvoiceStatus::Approved, $invoice->status);
        $this->assertTrue($invoice->approved_anyway);
    }

    public function test_approve_anyway_over_a_bank_mismatch_needs_the_tick(): void
    {
        $this->receivedPo();
        $invoice = $this->fromBot([['ZD421', 2, 6_000_000]], ['supplier_number' => 'BK-1', 'supplier_bank_account' => '20208000999999999999']);
        $this->invoices()->evaluate($invoice);
        $this->invoices()->confirmMatch($invoice->refresh(), $this->purchaser, 'New account per supplier letter');

        Livewire::actingAs($this->admin)->test(Show::class, ['invoice' => $invoice->refresh()])
            ->assertSee(__('supplier_invoices.ui.dialogs.bank_tick'))
            ->call('approveAnyway', 'Phoned them', false)->assertReturned(__('supplier_invoices.errors.bank_confirmation_required'))
            ->call('approveAnyway', 'Phoned them', true)->assertReturned(null);
        $this->assertSame($this->admin->id, (int) $invoice->refresh()->bank_confirmed_by);
    }

    public function test_send_back_reopen_and_reject_with_a_reason(): void
    {
        $invoice = $this->cleanMatched();
        $page = Livewire::actingAs($this->finance)->test(Show::class, ['invoice' => $invoice]);

        $page->call('sendBack', 'Check the quantity')->assertReturned(null);
        $this->assertSame(SupplierInvoiceStatus::NeedsReview, $invoice->refresh()->status);

        $this->invoices()->confirmMatch($invoice, $this->purchaser);
        $page->call('approve');
        $page->call('reopen', 'Wrong date')->assertReturned(null);
        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->refresh()->status);

        $page->call('reject', 'other', '')->assertReturned(__('crm.confirm.reason_required'));
        $page->call('reject', 'duplicate', '')->assertReturned(null);
        $invoice->refresh();
        $this->assertSame(SupplierInvoiceStatus::Rejected, $invoice->status);
        $this->assertSame('duplicate', $invoice->reject_reason_code->value);
    }

    public function test_prepayment_mark_and_admin_approval(): void
    {
        $po = $this->orderedPo();
        $invoice = $this->fromBot([['ZD421', 3, 9_000_000]], ['supplier_number' => 'PP-1']);
        $this->invoices()->evaluate($invoice);

        $page = Livewire::actingAs($this->purchaser)->test(Show::class, ['invoice' => $invoice->refresh()]);
        $page->call('markPrepayment', '')->assertReturned(__('crm.confirm.reason_required'));
        $page->call('markPrepayment', '100% up front per contract')->assertReturned(null);
        $this->assertTrue($invoice->refresh()->is_prepayment);
        $page->call('confirmMatch')->assertReturned(null);

        Livewire::actingAs($this->admin)->test(Show::class, ['invoice' => $invoice->refresh()])
            ->assertSee(__('supplier_invoices.ui.actions.approve_prepayment'))
            ->assertSee('data-flag="prepayment"', false)
            ->call('approveAnyway', 'Contract clause 3.2', false)->assertReturned(null);
        $this->assertSame(SupplierInvoiceStatus::Approved, $invoice->refresh()->status);
        $this->assertTrue($po->is($invoice->purchaseOrder));
    }

    public function test_line_dialog_links_a_product_and_saves_the_dictionary_entry(): void
    {
        $this->receivedPo();
        $invoice = $this->fromBot([['', 2, 6_000_000, ['sku' => null, 'name' => 'Printer Zebra 421', 'raw_description' => 'Printer Zebra 421']]], ['supplier_number' => 'LN-1']);
        $this->invoices()->evaluate($invoice);

        Livewire::actingAs($this->purchaser)->test(Show::class, ['invoice' => $invoice->refresh()])
            ->assertSee('product_unlinked', false)
            ->call('openLine', 0)->assertSee('data-line-dialog', false)
            ->set('productSearch', 'ZD4')->assertSee('Zebra ZD421')
            ->call('useSuggestion', $this->printer->id)
            ->call('linkProduct')->assertHasNoErrors();

        $this->assertSame($this->printer->id, SupplierProductAlias::query()->sole()->product_id);
        $invoice->refresh();
        $this->assertSame($this->printer->id, $invoice->items->first()->product_id);
        $this->assertSame(SupplierInvoiceStatus::Approved, $invoice->status, 'Linking is not an edit: a clean invoice is approved automatically.');
    }

    public function test_archived_products_are_listed_disabled_in_the_picker(): void
    {
        $invoice = $this->needsReview();
        $this->labels->update(['status' => ProductStatus::Archived]);

        Livewire::actingAs($this->purchaser)->test(Show::class, ['invoice' => $invoice])
            ->call('openLine', 0)->set('productSearch', 'Termoetiketka')
            ->assertSee(__('supplier_invoices.ui.archived'));
    }

    public function test_unmatched_items_link_once_for_every_waiting_invoice(): void
    {
        $this->receivedPo();
        $first = $this->fromBot([['', 1, 3_000_000, ['sku' => null, 'name' => 'Printer ZD 421', 'raw_description' => 'Printer ZD 421']]], ['supplier_number' => 'U-1']);
        $second = $this->fromBot([['', 1, 3_000_000, ['sku' => null, 'name' => 'printer zd 421', 'raw_description' => 'printer zd 421']]], ['supplier_number' => 'U-2']);
        $this->invoices()->evaluate($first);
        $this->invoices()->evaluate($second);

        $row = app(SupplierProductAliases::class)->unmatched()->sole();
        $rowKey = $row['company_id'].'|'.md5($row['key']);

        Livewire::actingAs($this->purchaser)->test(Unmatched::class)
            ->assertSee('Printer ZD 421')
            ->call('choose', $rowKey)->call('pick', $this->printer->id)->call('link')
            ->assertSee($first->number)->assertSee($second->number)
            ->assertSee(__('supplier_invoices.ui.unmatched.empty'));

        $this->assertSame(1, SupplierProductAlias::query()->count());
        $this->assertSame([$this->printer->id, $this->printer->id], [$first->refresh()->items->first()->product_id, $second->refresh()->items->first()->product_id]);
    }

    public function test_dictionary_edits_and_deletes_entries_and_badges_archived_products(): void
    {
        $alias = SupplierProductAlias::create(['company_id' => $this->supplier->id, 'key' => SupplierProductAlias::keyFor('Rulon 58'), 'text' => 'Rulon 58', 'product_id' => $this->labels->id, 'created_by' => $this->purchaser->id]);
        $this->labels->update(['status' => ProductStatus::Archived]);

        $page = Livewire::actingAs($this->purchaser)->test(Dictionary::class)
            ->assertSee('Rulon 58')->assertSee('data-archived', false)
            ->call('edit', $alias->id)->call('pick', $this->printer->id)->call('saveEdit')->assertHasNoErrors();
        $this->assertSame($this->printer->id, $alias->refresh()->product_id);
        $this->assertSame($this->purchaser->id, (int) $alias->updated_by);

        $page->call('delete', $alias->id);
        $this->assertModelMissing($alias);

        Livewire::actingAs($this->finance)->test(Dictionary::class)->assertForbidden();
    }

    public function test_reviewed_clears_post_receipt_differences_for_an_admin(): void
    {
        $invoice = $this->cleanMatched();
        $invoice->forceFill(['goods_mismatch' => [['line' => 1, 'invoiced' => 2, 'received' => 1]]])->save();

        $this->assertSame(1, app(NavBadges::class)->for($this->admin)['supplier-invoices'] ?? 0);
        Livewire::actingAs($this->purchaser)->test(Show::class, ['invoice' => $invoice])->assertDontSee('data-action="reviewed"', false);
        Livewire::actingAs($this->admin)->test(Show::class, ['invoice' => $invoice])
            ->assertSee('data-flag="goods_mismatch"', false)
            ->call('reviewDifferences', 'Supplier credits 1 unit')->assertReturned(null);

        $this->assertNull($invoice->refresh()->goods_mismatch);
        $this->assertSame(DocumentHistoryEvent::Reviewed, $invoice->statusHistory()->latest('id')->first()->event);
    }

    public function test_payments_section_allocates_and_removes_for_finance_only(): void
    {
        $invoice = $this->cleanMatched();
        $this->invoices()->approve($invoice, $this->finance);
        $payment = Payment::factory()->create([
            'company_id' => $this->supplier->id, 'direction' => PaymentDirection::Outgoing, 'status' => PaymentStatus::Confirmed,
            'amount' => 4_000_000, 'unallocated_amount' => 4_000_000, 'currency' => 'UZS', 'auto_matched_at' => now(),
        ]);

        Livewire::actingAs($this->purchaser)->test(Show::class, ['invoice' => $invoice->refresh()])->assertDontSee('data-allocate-form', false);

        $page = Livewire::actingAs($this->finance)->test(Show::class, ['invoice' => $invoice])
            ->assertSee('data-allocate-form', false)
            ->set('allocatePaymentId', $payment->id)->set('allocateAmount', '4 000 000')
            ->call('allocate')->assertReturned(null);
        $invoice->refresh();
        $this->assertSame(SupplierInvoiceStatus::PartiallyPaid, $invoice->status);

        $allocation = $invoice->allocations()->sole();
        $page->call('removeAllocation', $allocation->id, '')->assertReturned(__('crm.confirm.reason_required'));
        $page->call('removeAllocation', $allocation->id, 'Wrong invoice')->assertReturned(null);
        $this->assertSame(SupplierInvoiceStatus::Approved, $invoice->refresh()->status);
    }

    public function test_file_route_resolves_through_telegram_and_answers_gone_or_404(): void
    {
        $invoice = $this->needsReview();
        $file = $invoice->files()->sole();
        $bot = Mockery::mock(BotApi::class);
        $bot->shouldReceive('getFile')->with('AgAC-file-1')->andReturn(['file_path' => 'photos/a.jpg', 'file_size' => 10]);
        $bot->shouldReceive('downloadFile')->andReturn(Utils::streamFor('JPEGDATA'));
        $this->app->instance(BotApi::class, $bot);

        $this->actingAs($this->purchaser)->getJson(route('crm.supplier-invoices.files.status', [$invoice, $file->id]))
            ->assertOk()->assertJson(['ok' => true, 'mime' => 'image/jpeg', 'url' => route('crm.supplier-invoices.files.show', [$invoice, $file->id])]);
        $response = $this->actingAs($this->purchaser)->get(route('crm.supplier-invoices.files.show', [$invoice, $file->id]));
        $response->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame('JPEGDATA', $response->streamedContent());

        $this->actingAs($this->operator)->getJson(route('crm.supplier-invoices.files.status', [$invoice, $file->id]))->assertNotFound();

        cache()->flush();
        $gone = Mockery::mock(BotApi::class);
        $gone->shouldReceive('getFile')->andThrow(TelegramFileUnavailable::unavailable());
        $this->app->instance(BotApi::class, $gone);
        $this->actingAs($this->purchaser)->getJson(route('crm.supplier-invoices.files.status', [$invoice, $file->id]))
            ->assertStatus(410)->assertJson(['ok' => false, 'reason' => 'unavailable']);
    }

    public function test_po_and_receipt_pages_list_invoices_only_for_supplier_invoice_roles(): void
    {
        $invoice = $this->needsReview();
        $po = $invoice->items->first()->purchaseOrderItem->purchaseOrder;
        $receipt = $po->goodsReceipts()->first();

        Livewire::actingAs($this->purchaser)->test(PurchaseOrderShow::class, ['purchaseOrder' => $po])
            ->assertSee('data-supplier-invoices', false)->assertSee($invoice->number);
        Livewire::actingAs($this->operator)->test(PurchaseOrderShow::class, ['purchaseOrder' => $po])
            ->assertDontSee('data-supplier-invoices', false)->assertDontSee($invoice->number);
        Livewire::actingAs($this->finance)->test(GoodsReceiptShow::class, ['receipt' => $receipt])
            ->assertSee($invoice->number);
        Livewire::actingAs($this->operator)->test(GoodsReceiptShow::class, ['receipt' => $receipt])
            ->assertDontSee($invoice->number);
    }

    public function test_an_invoice_with_no_supplier_renders_and_its_lines_cannot_be_remembered(): void
    {
        $invoice = $this->fromBot([['', 1, 100_000, ['sku' => null, 'name' => 'Termobumaga 80', 'raw_description' => 'Termobumaga 80']]], ['company_id' => null, 'supplier_number' => 'NS-1', 'supplier_tax_id' => '301445902']);
        $this->invoices()->evaluate($invoice);

        Livewire::actingAs($this->purchaser)->test(Show::class, ['invoice' => $invoice->refresh()])
            ->assertSee(__('supplier_invoices.ui.header.new_supplier'))
            ->call('openLine', 0)->assertDontSee('data-remember', false);
        Livewire::actingAs($this->purchaser)->test(Unmatched::class)
            ->assertSee('Termobumaga 80')->assertSee(__('supplier_invoices.ui.unmatched.no_supplier'))->assertDontSee(__('supplier_invoices.ui.unmatched.choose'));
    }

    public function test_fix_round_reject_needs_a_reason_and_confirm_refusals_reach_the_error_summary(): void
    {
        $invoice = $this->fromBot([['', 1, 100_000, ['sku' => null, 'name' => 'Unknown thing', 'raw_description' => 'Unknown thing']]], ['supplier_number' => 'FR-1']);
        $this->invoices()->evaluate($invoice);

        $page = Livewire::actingAs($this->purchaser)->test(Show::class, ['invoice' => $invoice->refresh()])
            ->assertSee('data-bar-reason', false)
            ->call('confirmMatch')->assertHasErrors('transition');
        $this->assertSame(SupplierInvoiceStatus::NeedsReview, $invoice->refresh()->status);

        $page->call('reject', '', '')->assertReturned(__('supplier_invoices.errors.reason_required'));
        $this->assertSame(SupplierInvoiceStatus::NeedsReview, $invoice->refresh()->status);
    }

    public function test_apply_in_the_line_dialog_links_the_picked_product_with_the_dictionary_tick(): void
    {
        $this->received();
        $invoice = $this->fromBot([['', 2, 6_000_000, ['sku' => null, 'name' => 'Printer Zebra 421', 'raw_description' => 'Printer Zebra 421']]], ['supplier_number' => 'AP-1']);
        $this->invoices()->evaluate($invoice);

        Livewire::actingAs($this->purchaser)->test(Show::class, ['invoice' => $invoice->refresh()])
            ->call('openLine', 0)->assertDontSee('data-action="link-product"', false)
            ->call('useSuggestion', $this->printer->id)->call('applyLine')
            ->assertHasNoErrors()->assertDispatched('si-line-closed', index: 0)->assertSet('editLine', null);

        $this->assertSame($this->printer->id, $invoice->refresh()->items->first()->product_id);
        $this->assertSame(1, SupplierProductAlias::query()->count());
    }

    public function test_being_read_locks_the_fields_and_polls(): void
    {
        $invoice = $this->needsReview();
        $invoice->forceFill(['parse_state' => 'queued'])->save();

        Livewire::actingAs($this->purchaser)->test(Show::class, ['invoice' => $invoice->refresh()])
            ->assertSee('data-alert="reading"', false)
            ->assertSee('wire:poll.5s', false)
            ->assertDontSee('data-action="save"', false);
    }
}
