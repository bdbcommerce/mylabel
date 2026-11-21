<?php

namespace Tests\Feature\SupplierInvoices;

use App\Enums\DocumentHistoryEvent;
use App\Enums\MatchState;
use App\Enums\StatusChangeSource;
use App\Enums\SupplierInvoiceSource;
use App\Enums\SupplierInvoiceStatus;
use App\Enums\SyncState;
use App\Models\Company;
use App\Models\Payment;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * S13 Part A: supplier invoice intake, the auto path, confirm / approve / approve anyway, prepayment, duplicates,
 * reject / reopen / send back (review §3–§5, user U1–U9 and the 2026-11-20 intake-group + auto-path decisions).
 */
class SupplierInvoiceWorkflowTest extends TestCase
{
    use RefreshDatabase, SupplierInvoiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupplierInvoices();
        Queue::fake();
    }

    private function assertRefused(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail('Expected TransitionNotAllowed: '.$message);
        } catch (TransitionNotAllowed $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    /**
     * @return list<string>
     */
    private static function codes(array $checks): array
    {
        // Keyed-in invoices always carry edited_by_person (never automatic); left out where it isn't the point.
        return array_values(array_diff(array_column($checks, 'code'), ['edited_by_person']));
    }

    public function test_bot_intake_keeps_only_telegram_ids_and_who_posted_it(): void
    {
        $invoice = $this->fromBot([['ZD421', 2, 6_000_000]]);

        $this->assertMatchesRegularExpression('/^SINV-\d{4}-\d{6}$/', $invoice->number);
        $this->assertSame(SupplierInvoiceStatus::New, $invoice->status);
        $this->assertSame(SupplierInvoiceSource::TelegramOcr, $invoice->source);
        $this->assertNull($invoice->created_by, 'Bot intake: whoever posted in the group, no CRM author.');
        $this->assertSame([777001, 'Bekzod', $this->purchaser->id], [(int) $invoice->telegram_sender_id, $invoice->telegram_sender_name, (int) $invoice->submitted_by]);
        $this->assertNull($invoice->exchange_rate, 'UZS keeps no rate.');
        $file = $invoice->files()->sole();
        $this->assertSame([1, -1002000000001, 501, 'AgAC-file-1', 'AQAD-u1'], [$file->page_no, $file->telegram_chat_id, $file->telegram_message_id, $file->telegram_file_id, $file->telegram_file_unique_id]);
        $this->assertSame(StatusChangeSource::Telegram, $invoice->statusHistory()->sole()->source);
        $this->assertEquals(6_000_000, $invoice->total);
        $this->assertEquals(642_857, $invoice->vat_total);
    }

    public function test_only_admin_purchase_manager_and_finance_see_supplier_invoices(): void
    {
        foreach ([$this->admin, $this->purchaser, $this->finance] as $user) {
            $this->assertTrue($user->can('viewAny', SupplierInvoice::class), $user->name);
        }

        foreach ([$this->operator, $this->salesManager, $this->technician, $this->courier] as $user) {
            $this->assertFalse($user->can('viewAny', SupplierInvoice::class), $user->name);
        }

        $this->assertFalse($this->purchaser->can('supplier-invoices.approve'));
        $this->assertFalse($this->purchaser->can('supplier-invoices.override'));
        $this->assertFalse($this->finance->can('supplier-invoices.override'));
        $this->assertTrue($this->admin->can('supplier-invoices.override'));
    }

    public function test_only_supplier_invoice_managers_key_invoices_in(): void
    {
        $this->assertSame(SupplierInvoiceStatus::New, $this->keyedIn($this->orderedPo(), [[0, 1, 3_000_000]])->status);

        $this->expectException(AuthorizationException::class);
        $this->keyedIn($this->orderedPo(), [[0, 1, 3_000_000]], ['supplier_number' => 'X-2'], $this->finance);
    }

    public function test_a_clean_invoice_is_linked_and_approved_automatically_and_queued_for_1c(): void
    {
        $po = $this->receivedPo();
        $invoice = $this->fromBot([['ZD421', 2, 6_000_000], ['ML-58', 100, 1_000_000]]);

        $this->assertSame([], $this->invoices()->evaluate($invoice));
        $invoice->refresh();

        $this->assertSame(SupplierInvoiceStatus::Approved, $invoice->status);
        $this->assertTrue($invoice->auto_approved);
        $this->assertNull($invoice->approved_by);
        $this->assertSame($po->id, $invoice->purchase_order_id);
        $this->assertSame([$po->items[0]->id, $po->items[1]->id], $invoice->items->pluck('purchase_order_item_id')->all());
        $this->assertSame([MatchState::Matched, MatchState::Matched], $invoice->items->pluck('match_state')->all());
        $this->assertSame(SyncState::Pending, $invoice->sync_state);
        $row = $invoice->statusHistory()->latest('id')->first();
        $this->assertSame([SupplierInvoiceStatus::New->value, SupplierInvoiceStatus::Approved->value, DocumentHistoryEvent::AutoApproved], [$row->from_status, $row->to_status, $row->event]);
    }

    public function test_any_failed_check_leaves_it_for_a_person_and_says_why(): void
    {
        $this->receivedPo();
        $invoice = $this->fromBot([['ZD421', 3, 9_300_000]], ['supplier_bank_account' => null]);

        $checks = $this->invoices()->evaluate($invoice);
        $invoice->refresh();

        $this->assertSame(SupplierInvoiceStatus::NeedsReview, $invoice->status);
        $this->assertSame(['bank_missing', 'qty_over_received', 'price_above'], self::codes($checks));
        $this->assertSame($checks, $invoice->review_reasons);
        $this->assertSame(MatchState::QtyMismatch, $invoice->items->first()->match_state);
        $this->assertSame($checks, $this->invoices()->cleanChecks($invoice), 'cleanChecks() is the same list, read-only.');
        $this->assertSame(SupplierInvoiceStatus::NeedsReview, $invoice->fresh()->status);
    }

    public function test_price_tolerance_is_one_sided_cheaper_passes_with_a_note(): void
    {
        $po = $this->receivedPo();

        $cheaper = $this->fromBot([['ZD421', 2, 5_950_000]]);
        $this->assertSame([], $this->invoices()->evaluate($cheaper), 'Up to 1% cheaper: a note, still automatic.');
        $line = $cheaper->refresh()->items->first();
        $this->assertSame(MatchState::PriceBelow, $line->match_state);
        $this->assertSame('price_below', $line->match_issues[0]['code']);
        $this->assertSame(SupplierInvoiceStatus::Approved, $cheaper->status);

        $muchCheaper = $this->fromBot([['ML-58', 50, 450_000]], ['supplier_number' => 'B-2']);
        $this->assertSame(['price_far_below'], self::codes($this->invoices()->evaluate($muchCheaper)));
        $this->assertSame(SupplierInvoiceStatus::Matched, $muchCheaper->refresh()->status, 'More than 1% cheaper: waits for finance, no admin needed.');
        $this->assertSame(MatchState::PriceBelow, $muchCheaper->items->first()->match_state);
        $this->assertSame(SupplierInvoiceStatus::Approved, $this->invoices()->approve($muchCheaper, $this->finance)->status);

        $withinOnePercent = $this->keyedIn($po, [[1, 50, 505_000]], ['supplier_number' => 'L-1']);
        $this->assertSame([], self::codes($this->invoices()->cleanChecks($withinOnePercent)));

        $dearer = $this->keyedIn($po, [[1, 50, 506_000]], ['supplier_number' => 'L-2']);
        $this->assertSame(['price_above'], self::codes($this->invoices()->cleanChecks($dearer)));
        $this->assertSame('+1.2%', collect($this->invoices()->cleanChecks($dearer))->firstWhere('code', 'price_above')['pct']);
    }

    public function test_received_not_invoiced_is_taken_once_by_committed_invoices(): void
    {
        $po = $this->receivedPo();
        $first = $this->keyedIn($po, [[0, 2, 6_000_000]]);
        $second = $this->keyedIn($po, [[0, 1, 3_000_000]], ['supplier_number' => '1453']);

        $this->assertSame([], self::codes($this->invoices()->cleanChecks($second)), 'Unconfirmed invoices take no RNI.');

        $this->invoices()->confirmMatch($first, $this->purchaser);
        $this->assertSame(['qty_over_received'], self::codes($this->invoices()->cleanChecks($second)));

        $this->invoices()->reject($first->refresh(), $this->finance, 'price');
        $this->assertSame([], self::codes($this->invoices()->cleanChecks($second)), 'Rejecting frees its RNI.');
    }

    public function test_confirm_refuses_blocking_checks_and_needs_a_comment_for_exceptions(): void
    {
        $po = $this->receivedPo();

        $foreign = $this->keyedIn($po, [[0, 1, 3_000_000]], ['currency' => 'USD', 'exchange_rate' => 12_700]);
        $this->assertRefused(fn () => $this->invoices()->confirmMatch($foreign, $this->purchaser), __('supplier_invoices.checks.foreign_currency', ['currency' => 'USD']));
        $this->assertEquals(12_700, $foreign->refresh()->exchange_rate, 'U8: stored and readable, never approvable.');

        $unlinked = $this->invoices()->create($this->purchaser, $this->header(['supplier_number' => 'U-1']), [['name' => 'Nomaʼlum', 'qty' => 1, 'line_total' => 100]]);
        $this->assertRefused(fn () => $this->invoices()->confirmMatch($unlinked, $this->purchaser), __('supplier_invoices.checks.product_unlinked', ['line' => 1]));

        $over = $this->keyedIn($po, [[0, 3, 9_000_000]], ['supplier_number' => 'O-1']);
        $this->assertRefused(fn () => $this->invoices()->confirmMatch($over, $this->purchaser), __('supplier_invoices.errors.exceptions_comment_required'));

        $matched = $this->invoices()->confirmMatch($over, $this->purchaser, 'Uchinchi printer yoʻlda');
        $this->assertSame(SupplierInvoiceStatus::Matched, $matched->status);
        $this->assertTrue($matched->has_exceptions);
        $this->assertSame($this->purchaser->id, (int) $matched->matched_by);
    }

    public function test_finance_approves_clean_invoices_only_and_admin_approves_anyway_with_a_reason(): void
    {
        $po = $this->receivedPo();
        $secondAdmin = User::factory()->create()->assignRole('admin');
        $over = $this->invoices()->confirmMatch($this->keyedIn($po, [[0, 3, 9_000_000]]), $this->purchaser, 'Uchinchi printer yoʻlda');

        $this->assertRefused(fn () => $this->invoices()->approve($over, $this->finance), __('supplier_invoices.checks.qty_over_received', ['line' => 1, 'qty' => '3', 'open' => '2']));

        try {
            $this->invoices()->approveAnyway($over, $this->finance, 'Kerak');
            $this->fail('Finance may not approve anyway.');
        } catch (AuthorizationException) {
        }

        $this->assertRefused(fn () => $this->invoices()->approveAnyway($over, $this->admin, ' '), __('crm.confirm.reason_required'));

        $approved = $this->invoices()->approveAnyway($over, $secondAdmin, 'Yetkazib beruvchi bilan kelishilgan');
        $this->assertSame(SupplierInvoiceStatus::Approved, $approved->status);
        $this->assertTrue($approved->approved_anyway);
        $this->assertFalse($approved->self_approved);
        $row = $approved->statusHistory()->latest('id')->first();
        $this->assertSame(DocumentHistoryEvent::ApprovedAnyway, $row->event);
        $this->assertSame(['qty_over_received'], $row->meta['checks']);
        $this->assertSame(SyncState::Pending, $approved->sync_state);

        $clean = $this->invoices()->confirmMatch($this->keyedIn($po, [[1, 100, 1_000_000]], ['supplier_number' => 'C-1']), $this->purchaser);
        $this->assertRefused(fn () => $this->invoices()->approveAnyway($clean, $this->admin, 'Sabab'), __('supplier_invoices.errors.nothing_to_override'));
        $this->assertSame(DocumentHistoryEvent::Approved, $this->invoices()->approve($clean, $this->finance)->statusHistory()->latest('id')->first()->event);
    }

    public function test_preparers_never_approve_unless_they_are_the_sole_admin(): void
    {
        $po = $this->receivedPo();
        $byAdmin = $this->invoices()->confirmMatch($this->keyedIn($po, [[1, 100, 1_000_000]], by: $this->admin), $this->admin);

        $selfApproved = $this->invoices()->approve($byAdmin, $this->admin);
        $this->assertTrue($selfApproved->self_approved, 'The sole admin may, logged.');
        $this->assertSame(DocumentHistoryEvent::SelfApproved, $selfApproved->statusHistory()->latest('id')->first()->event);

        User::factory()->create()->assignRole('admin');
        $second = $this->invoices()->confirmMatch($this->keyedIn($po, [[0, 2, 6_000_000]], ['supplier_number' => 'A-2'], $this->admin), $this->admin);
        $this->assertRefused(fn () => $this->invoices()->approve($second, $this->admin), __('supplier_invoices.errors.own_invoice'));

        // The CRM user behind the Telegram sender counts as a preparer too.
        $this->purchaser->syncRoles([]);
        $this->purchaser->assignRole('finance');
        $fromBot = $this->fromBot([['ML-58', 1, 10_000]], ['supplier_number' => 'B-3']);
        $this->assertSame(['qty_over_received'], self::codes($this->invoices()->evaluate($fromBot)), 'Linked even with no RNI left.');
        $fromBot = $this->invoices()->confirmMatch($fromBot->refresh(), $this->admin, 'Qoʻshimcha rulon');
        $this->assertRefused(fn () => $this->invoices()->approve($fromBot, $this->purchaser->fresh()), __('supplier_invoices.errors.own_invoice'));
    }

    public function test_a_prepayment_is_approved_by_an_admin_against_the_po_and_matched_again_on_receipt(): void
    {
        $po = $this->orderedPo();
        $invoice = $this->keyedIn($po, [[0, 3, 9_000_000]]);

        $this->assertSame(['qty_over_received'], self::codes($this->invoices()->cleanChecks($invoice)));
        $this->assertRefused(fn () => $this->invoices()->markPrepayment($invoice, $this->purchaser, ''), __('crm.confirm.reason_required'));
        $this->invoices()->markPrepayment($invoice, $this->purchaser, 'Import uchun 100% oldindan');
        $this->assertSame(['prepayment'], self::codes($this->invoices()->cleanChecks($invoice)), 'Matched against the PO alone.');

        $matched = $this->invoices()->confirmMatch($invoice->refresh(), $this->purchaser);
        $this->assertRefused(fn () => $this->invoices()->approve($matched, $this->finance), __('supplier_invoices.checks.prepayment'));
        $approved = $this->invoices()->approveAnyway($matched, $this->admin, 'Shartnoma boʻyicha oldindan toʻlov');
        $this->assertTrue($approved->awaitsGoods());

        $this->assertRefused(fn () => $this->workflow()->cancel($po->refresh(), $this->purchaser, 'Kerak emas'), __('supplier_invoices.errors.po_invoiced', ['number' => $approved->number]));

        $this->posted($po);
        $this->assertNull($approved->refresh()->goods_received_at, 'Only 2 of 3 printers arrived.');

        $this->workflow()->closeRemaining($po->refresh(), $this->purchaser, 'Uchinchisi kelmaydi');
        $approved->refresh();
        $this->assertEquals([['line' => 1, 'invoiced' => 3, 'received' => 2]], $approved->goods_mismatch);
        $this->assertSame(DocumentHistoryEvent::GoodsMismatch, $approved->statusHistory()->latest('id')->first()->event);
    }

    public function test_a_prepayment_covered_by_the_receipt_is_marked_goods_arrived(): void
    {
        $po = $this->orderedPo();
        $invoice = $this->keyedIn($po, [[0, 2, 6_000_000]]);
        $this->invoices()->markPrepayment($invoice, $this->purchaser, 'Oldindan');
        $approved = $this->invoices()->approveAnyway($this->invoices()->confirmMatch($invoice->refresh(), $this->purchaser), $this->admin, 'Oldindan toʻlov');

        $this->posted($po);

        $this->assertNotNull($approved->refresh()->goods_received_at);
        $this->assertFalse($approved->awaitsGoods());
        $this->assertSame(DocumentHistoryEvent::GoodsArrived, $approved->statusHistory()->latest('id')->first()->event);
    }

    public function test_duplicates_are_flagged_and_the_database_refuses_a_second_live_one(): void
    {
        $po = $this->receivedPo();
        $original = $this->keyedIn($po, [[1, 100, 1_000_000]], ['supplier_number' => ' sf 0077 ']);
        $copy = $this->keyedIn($po, [[1, 100, 1_000_000]], ['supplier_number' => 'SF0077']);

        $this->assertSame('SF0077', $original->supplier_number_key);
        $this->assertSame($original->id, $copy->duplicate_of_id);
        $this->assertRefused(fn () => $this->invoices()->confirmMatch($copy, $this->purchaser), __('supplier_invoices.checks.duplicate', ['number' => $original->number]));

        $nextYear = $this->keyedIn($po, [[1, 1, 10_000]], ['supplier_number' => 'SF0077', 'supplier_date' => today()->addYear()->format('Y-m-d')]);
        $this->assertNull($nextYear->duplicate_of_id, 'Numbers restart yearly.');

        try {
            DB::transaction(fn () => SupplierInvoice::query()->whereKey($copy->id)->toBase()->update(['duplicate_of_id' => null]));
            $this->fail('The unique index must refuse a second live invoice with the same number.');
        } catch (UniqueConstraintViolationException) {
        }

        $this->invoices()->reject($original, $this->purchaser, 'other', 'Notoʻgʻri kiritilgan');
        $this->invoices()->update($copy, $this->purchaser, ['notes' => 'Asl nusxa']);
        $this->assertNull($copy->refresh()->duplicate_of_id, 'Once the original is rejected the copy may go on.');
    }

    public function test_bank_details_not_on_the_card_are_an_exception(): void
    {
        $po = $this->receivedPo();
        $invoice = $this->keyedIn($po, [[1, 100, 1_000_000]], ['supplier_bank_account' => '20208000900999999001']);

        $this->assertSame(['bank_mismatch'], self::codes($this->invoices()->cleanChecks($invoice)));
        $matched = $this->invoices()->confirmMatch($invoice, $this->purchaser, 'Yangi hisob raqam');
        $this->assertRefused(fn () => $this->invoices()->approve($matched, $this->finance), __('supplier_invoices.checks.bank_mismatch'));
    }

    public function test_send_back_reopen_and_reject_rules(): void
    {
        $po = $this->receivedPo();
        $matched = $this->invoices()->confirmMatch($this->keyedIn($po, [[1, 100, 1_000_000]]), $this->purchaser);

        $this->expectRefusalOfSendBackByPurchaser($matched);
        $back = $this->invoices()->sendBack($matched, $this->finance, 'Sana notoʻgʻri');
        $this->assertSame(SupplierInvoiceStatus::NeedsReview, $back->status);
        $this->assertNull($back->matched_by);
        $this->assertSame(DocumentHistoryEvent::Returned, $back->statusHistory()->latest('id')->first()->event);

        $approved = $this->invoices()->approve($this->invoices()->confirmMatch($back, $this->purchaser), $this->finance);
        $reopened = $this->invoices()->reopen($approved, $this->finance, 'Raqam xato');
        $this->assertSame(SupplierInvoiceStatus::Matched, $reopened->status);
        $this->assertNull($reopened->sync_state, 'A push not yet sent is dropped.');

        $approved = $this->invoices()->approve($reopened, $this->finance);
        $approved->forceFill(['external_1c_id' => 'sinv-1c'])->save();
        $this->assertRefused(fn () => $this->invoices()->reopen($approved, $this->finance, 'Yana'), __('supplier_invoices.errors.reopen_in_1c'));

        $payment = Payment::factory()->outgoing()->confirmed()->create(['company_id' => $this->supplier->id, 'amount' => 100_000, 'unallocated_amount' => 100_000]);
        $payment->allocations()->create(['allocatable_type' => $approved->getMorphClass(), 'allocatable_id' => $approved->id, 'amount' => 100_000]);
        $this->assertRefused(fn () => $this->invoices()->reject($approved, $this->finance, 'price'), Str::before(__('supplier_invoices.errors.has_allocations', ['payments' => '#']), '#'));

        $payment->allocations()->update(['removed_at' => now()]);
        $this->assertRefused(fn () => $this->invoices()->reject($approved, $this->finance, 'other'), __('crm.confirm.reason_required'));

        try {
            $this->invoices()->reject($approved, $this->purchaser, 'price');
            $this->fail('An approved invoice is rejected by finance / admin only.');
        } catch (AuthorizationException) {
        }

        $rejected = $this->invoices()->reject($approved, $this->finance, 'price');
        $this->assertSame(SupplierInvoiceStatus::Rejected, $rejected->status);
        $this->assertTrue($rejected->needsManualOneCCancel());
        $this->assertTrue($rejected->statusHistory()->latest('id')->first()->meta['cancel_in_1c']);
    }

    private function expectRefusalOfSendBackByPurchaser(SupplierInvoice $invoice): void
    {
        try {
            $this->invoices()->sendBack($invoice, $this->purchaser, 'Yoʻq');
            $this->fail('Purchase managers never decide (SoD).');
        } catch (AuthorizationException) {
        }
    }

    public function test_a_receipt_cannot_be_cancelled_while_its_goods_are_invoiced(): void
    {
        $po = $this->orderedPo();
        $receipt = $this->posted($po);
        $po->refresh()->load('items');
        $invoice = $this->invoices()->confirmMatch($this->keyedIn($po, [[1, 100, 1_000_000]]), $this->purchaser);

        $this->assertRefused(fn () => $this->receipts()->cancel($receipt, $this->admin, 'Xato'), __('goods_receipts.errors.cancel_invoiced'));

        $this->invoices()->reject($invoice, $this->purchaser, 'not_ordered');
        $this->assertSame('cancelled', $this->receipts()->cancel($receipt->refresh(), $this->admin, 'Xato')->status->value);
    }

    public function test_editing_is_for_open_invoices_and_logged(): void
    {
        $po = $this->receivedPo();
        $invoice = $this->keyedIn($po, [[1, 100, 1_000_000]]);

        $saved = $this->invoices()->update($invoice, $this->purchaser, ['supplier_number' => '1452-A'], [
            ['purchase_order_item_id' => $po->items[1]->id, 'qty' => 50, 'line_total' => '500 000', 'vat_amount' => 53_571],
        ]);
        $this->assertSame('1452-A', $saved->supplier_number);
        $this->assertEquals(500_000, $saved->total);
        $this->assertEquals(53_571, $saved->items->sole()->vat_amount);
        $this->assertSame(['supplier_number', 'lines'], $saved->statusHistory()->latest('id')->first()->meta['fields']);

        $this->assertRefused(fn () => $this->invoices()->update($saved, $this->purchaser, [], [['purchase_order_item_id' => $po->items[0]->id, 'qty' => 1.5, 'line_total' => 1]]), __('supplier_invoices.errors.qty', ['line' => 1]));
        $this->assertRefused(fn () => $this->invoices()->update($saved, $this->purchaser, ['company_id' => Company::factory()->create()->id]), __('supplier_invoices.errors.not_a_supplier'));

        $approved = $this->invoices()->approve($this->invoices()->confirmMatch($saved, $this->purchaser), $this->finance);
        $this->assertRefused(fn () => $this->invoices()->update($approved, $this->purchaser, ['notes' => 'x']), __('crm.documents.errors.wrong_status', ['status' => SupplierInvoiceStatus::Approved->label()]));
    }
}
