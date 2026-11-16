<?php

namespace Tests\Feature\PurchaseOrders;

use App\Enums\DocumentHistoryEvent;
use App\Enums\EquipmentStatus;
use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SyncState;
use App\Jobs\NotifyAdminsOfGoodsReceiptApproval;
use App\Jobs\NotifyGoodsReceiptDecision;
use App\Models\Equipment;
use App\Models\GoodsReceipt;
use App\Models\User;
use App\Services\Documents\GoodsReceiptWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Telegram\BotApi;
use App\Services\Telegram\NavBadges;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * S12 part B: goods receipts with admin approval (review §2.2, G15–G23, G37 as replaced by the addendum §1; D5, D6,
 * B3, B5).
 */
class GoodsReceiptWorkflowTest extends TestCase
{
    use GoodsReceiptFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPurchaseOrders();
        Queue::fake();
    }

    public function test_receive_goods_prefills_the_open_qty_of_a_receivable_po(): void
    {
        $po = $this->orderedPo();
        $receipt = $this->receipts()->create($po, $this->purchaser);

        $this->assertMatchesRegularExpression('/^GR-\d{4}-\d{6}$/', $receipt->number);
        $this->assertSame(GoodsReceiptStatus::Draft, $receipt->status);
        $this->assertSame([$po->company_id, $po->warehouse_id, $this->purchaser->id], [$receipt->company_id, $receipt->warehouse_id, $receipt->received_by]);
        $this->assertTrue($receipt->received_at->diffInSeconds(now(), true) < 5, 'Received date defaults to now (B3).');
        $this->assertSame([['3.000', '0.000'], ['100.000', '0.000']], $receipt->items->map(fn ($item) => [$item->qty_received, $item->qty_rejected])->all());
        $this->assertFalse($receipt->isWaiting());

        $draftPo = $this->draft([[$this->printer, 1, 1000]]);
        $this->expectException(AuthorizationException::class);
        $this->receipts()->create($draftPo, $this->purchaser);
    }

    public function test_quantities_never_exceed_the_open_qty_and_a_second_open_receipt_takes_the_rest(): void
    {
        $po = $this->orderedPo();

        $this->assertRefused(fn () => $this->counted($po, 3, ['A', 'B', 'C'], 99, labelsRejected: 2),
            __('goods_receipts.errors.over_open', ['line' => 2, 'open' => '100', 'unit' => __('crm.units.roll')]));

        $first = $this->counted($po, 1, ['A'], 60, labelsRejected: 5);
        $second = $this->counted($po, 2, ['B', 'C'], 35);
        $this->assertSame(GoodsReceiptStatus::Draft, $second->status, 'B5: a second open receipt while open qty remains.');

        $this->assertRefused(fn () => $this->receipts()->create($po, $this->purchaser), __('goods_receipts.errors.nothing_open'));

        $this->receipts()->delete($first, $this->purchaser);
        $this->assertSoftDeleted($first);
        $this->assertSame(['1.000', '65.000'], $this->receipts()->create($po, $this->purchaser)->items->pluck('qty_received')->all());
    }

    public function test_line_rules_reasons_whole_units_and_serials(): void
    {
        $po = $this->orderedPo();
        $printerLine = $po->items[0]->id;
        $labelLine = $po->items[1]->id;
        $create = fn (array $line) => $this->receipts()->create($po, $this->purchaser, [], [$line]);

        $this->assertRefused(fn () => $create(['purchase_order_item_id' => $labelLine, 'qty_received' => 1, 'qty_rejected' => 1]), __('goods_receipts.errors.reject_reason', ['line' => 2]));
        $this->assertRefused(fn () => $create(['purchase_order_item_id' => $labelLine, 'qty_received' => 1, 'qty_rejected' => 1, 'reject_reason_code' => 'other']), __('goods_receipts.errors.reject_reason_text', ['line' => 2]));
        $this->assertRefused(fn () => $create(['purchase_order_item_id' => $labelLine, 'qty_received' => 1.5]), __('goods_receipts.errors.whole_qty', ['line' => 2, 'unit' => __('crm.units.roll')]));
        $this->assertRefused(fn () => $create(['purchase_order_item_id' => $labelLine, 'qty_received' => 1, 'serials' => ['X']]), __('goods_receipts.errors.serials_not_serialized', ['line' => 2]));
        $this->assertRefused(fn () => $create(['purchase_order_item_id' => $printerLine, 'qty_received' => 1, 'serials' => ['A', 'B']]), __('goods_receipts.errors.serials_too_many', ['line' => 1, 'count' => 2, 'qty' => 1]));
        $this->assertRefused(fn () => $create(['purchase_order_item_id' => $printerLine, 'qty_received' => 2, 'serials' => ['sn-7', ' SN-7 ']]), __('goods_receipts.errors.serial_duplicate', ['serial' => 'SN-7']));
        $this->assertRefused(fn () => $create(['purchase_order_item_id' => $printerLine, 'qty_received' => 1, 'condition' => 'broken']), __('goods_receipts.errors.bad_condition', ['line' => 1]));
        $this->assertRefused(fn () => $create(['purchase_order_item_id' => $printerLine, 'qty_received' => 1, 'supplier_warranty_months' => 500]), __('goods_receipts.errors.bad_warranty', ['line' => 1, 'max' => 120]));
        $this->assertRefused(fn () => $this->receipts()->create($po, $this->purchaser, ['received_at' => now()->addHour()]), __('goods_receipts.errors.future_date'));

        Equipment::factory()->create(['product_id' => $this->printer->id, 'serial_number' => 'OLD-1']);
        $this->assertRefused(fn () => $create(['purchase_order_item_id' => $printerLine, 'qty_received' => 1, 'serials' => ['old-1']]),
            __('goods_receipts.errors.serial_taken', ['serial' => 'old-1', 'number' => '—', 'status' => 'in_stock']));

        // A draft may hold fewer serials than units; submit needs them all (D6).
        $partial = $create(['purchase_order_item_id' => $printerLine, 'qty_received' => 2, 'serials' => ['A']]);
        $this->assertRefused(fn () => $this->receipts()->submit($partial, $this->purchaser), __('goods_receipts.errors.serials_missing', ['line' => 1, 'count' => 1, 'qty' => 2]));
    }

    public function test_submit_makes_it_wait_read_only_and_tells_the_admins(): void
    {
        $po = $this->orderedPo();
        $receipt = $this->receipts()->submit($this->counted($po), $this->purchaser);

        $this->assertTrue($receipt->isWaiting());
        $this->assertSame($this->purchaser->id, $receipt->submitted_by);
        $this->assertSame(DocumentHistoryEvent::SubmittedForApproval, $receipt->statusHistory()->latest('id')->first()->event);
        Queue::assertPushed(NotifyAdminsOfGoodsReceiptApproval::class, fn ($job) => $job->receiptId === $receipt->id);
        $this->assertSame(1, app(NavBadges::class)->for($this->admin)['goods-receipts']);
        $this->assertArrayNotHasKey('goods-receipts', app(NavBadges::class)->for($this->purchaser));

        $this->assertRefused(fn () => $this->receipts()->update($receipt, $this->purchaser, ['notes' => 'x']), __('goods_receipts.errors.waiting_read_only'));
        $this->assertRefused(fn () => $this->receipts()->delete($receipt, $this->purchaser), __('goods_receipts.errors.waiting_read_only'));
        $this->assertRefused(fn () => $this->workflow()->cancel($po, $this->purchaser, 'x'), __('purchase_orders.errors.draft_receipt'));
        $this->assertRefused(fn () => $this->workflow()->reopen($po, $this->purchaser, 'x'), __('purchase_orders.errors.has_receipts'));
    }

    public function test_withdraw_by_the_submitter_or_an_admin_and_return_with_a_comment(): void
    {
        $po = $this->orderedPo();
        $receipt = $this->waiting($po);
        $otherPurchaser = User::factory()->create()->assignRole('purchase-manager');

        try {
            $this->receipts()->withdraw($receipt, $otherPurchaser);
            $this->fail('Another purchaser withdrew it.');
        } catch (AuthorizationException) {
        }

        $withdrawn = $this->receipts()->withdraw($receipt, $this->purchaser);
        $this->assertFalse($withdrawn->isWaiting());
        $this->assertSame(DocumentHistoryEvent::Withdrawn, $withdrawn->statusHistory()->latest('id')->first()->event);

        $again = $this->receipts()->submit($withdrawn, $this->purchaser);
        $this->assertRefused(fn () => $this->receipts()->returnToDraft($again, $this->admin, ' '), __('crm.confirm.reason_required'));
        $returned = $this->receipts()->returnToDraft($again, $this->admin, 'Yorliqlarni qayta sanang');

        $this->assertTrue($returned->isReturned());
        $this->assertSame('Yorliqlarni qayta sanang', $returned->return_comment);
        Queue::assertPushed(NotifyGoodsReceiptDecision::class, fn ($job) => $job->decision === 'returned' && $job->submitterId === $this->purchaser->id);

        $this->receipts()->update($returned, $this->purchaser, [], $this->lines($po, 2, ['SN-1', 'SN-2'], 98, 2));
        $resubmitted = $this->receipts()->submit($returned, $this->purchaser);
        $this->assertFalse($resubmitted->isReturned());
        $this->assertNull($resubmitted->return_comment);

        $byAdmin = $this->receipts()->withdraw($resubmitted, $this->admin);
        $this->assertFalse($byAdmin->isWaiting(), 'An admin may withdraw too.');
    }

    public function test_approve_posts_creates_units_derives_the_po_and_queues_1c(): void
    {
        $po = $this->orderedPo();
        $receipt = $this->waiting($po);

        ['receipt' => $posted] = $this->receipts()->approve($receipt, $this->admin);

        $this->assertSame(GoodsReceiptStatus::Posted, $posted->status);
        $this->assertSame([$this->admin->id, false, SyncState::Pending], [$posted->approved_by, $posted->self_approved, $posted->sync_state]);
        $this->assertSame(DocumentHistoryEvent::Approved, $posted->statusHistory()->where('to_status', 'posted')->sole()->event);
        Queue::assertPushed(NotifyGoodsReceiptDecision::class, fn ($job) => $job->decision === 'approved');

        $units = Equipment::query()->where('product_id', $this->printer->id)->orderBy('serial_number')->get();
        $this->assertSame(['SN-1', 'SN-2'], $units->pluck('serial_number')->all());
        $this->assertSame(['sn-1', 'sn-2'], $units->pluck('serial_normalized')->all());
        $this->assertSame(EquipmentStatus::InStock, $units[0]->status);
        $this->assertSame($posted->received_at->copy()->addMonths(12)->toDateString(), $units[0]->supplier_warranty_until->toDateString(), 'Supplier warranty from the line, not the client warranty (C7).');

        $po->refresh();
        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $po->status);
        $this->assertNotNull($po->sent_at, 'Receiving on an approved PO implies it was sent.');
        $entry = $po->statusHistory()->where('event', DocumentHistoryEvent::ReceiptPosted)->sole();
        $this->assertSame([$posted->number, true], [$entry->meta['receipt'], $entry->meta['sent_implied']]);

        $rest = $this->receipts()->approve($this->receipts()->submit($this->counted($po, 1, ['SN-3'], 0), $this->purchaser), $this->admin)['receipt'];
        $this->assertSame(PurchaseOrderStatus::Received, $po->fresh()->status);
        $this->assertSame(GoodsReceiptStatus::Posted, $rest->status);
        $this->assertRefused(fn () => $this->workflow()->closeRemaining($po->fresh(), $this->purchaser, 'x'), __('crm.documents.errors.wrong_status', ['status' => PurchaseOrderStatus::Received->label()]));
    }

    public function test_nobody_approves_their_own_receipt_unless_they_are_the_only_admin(): void
    {
        $po = $this->orderedPo();
        $secondAdmin = User::factory()->create()->assignRole('admin');
        $own = $this->waiting($po, $this->admin);

        $this->assertRefused(fn () => $this->receipts()->approve($own, $this->admin), __('goods_receipts.errors.own_receipt'));
        $this->assertSame(GoodsReceiptStatus::Posted, $this->receipts()->approve($own, $secondAdmin)['receipt']->status);

        try {
            $this->receipts()->approve($this->waiting($this->orderedPo(), serials: ['X-1', 'X-2']), $this->purchaser);
            $this->fail('A purchaser approved.');
        } catch (AuthorizationException) {
        }
    }

    public function test_a_sole_admin_approves_their_own_receipt_logged_as_self_approved(): void
    {
        $receipt = $this->waiting($this->orderedPo(), $this->admin);
        $this->assertTrue(GoodsReceiptWorkflow::isSelfApproval($receipt, $this->admin));

        $posted = $this->receipts()->approve($receipt, $this->admin)['receipt'];

        $this->assertTrue($posted->self_approved);
        $this->assertSame(DocumentHistoryEvent::SelfApproved, $posted->statusHistory()->where('to_status', 'posted')->sole()->event);
        Queue::assertNotPushed(NotifyGoodsReceiptDecision::class);
    }

    public function test_approve_rechecks_the_po_and_the_serials_under_the_lock(): void
    {
        $po = $this->orderedPo();
        $receipt = $this->waiting($po);

        Equipment::factory()->create(['product_id' => $this->printer->id, 'serial_number' => 'sn-1']);
        $this->assertRefused(fn () => $this->receipts()->approve($receipt, $this->admin), __('goods_receipts.errors.serial_taken', ['serial' => 'SN-1', 'number' => '—', 'status' => 'in_stock']));

        Equipment::query()->forceDelete();
        $po->update(['status' => PurchaseOrderStatus::Closed]);
        $this->assertRefused(fn () => $this->receipts()->approve($receipt, $this->admin), __('goods_receipts.errors.po_not_receivable', ['status' => PurchaseOrderStatus::Closed->label()]));
        $this->assertTrue($receipt->fresh()->isWaiting());
    }

    public function test_everything_rejected_is_approved_without_expenses_and_never_sent(): void
    {
        $po = $this->orderedPo();
        $receipt = $this->receipts()->submit($this->receipts()->create($po, $this->purchaser, [], [
            ['purchase_order_item_id' => $po->items[1]->id, 'qty_received' => 0, 'qty_rejected' => 10, 'reject_reason_code' => 'wrong_item'],
        ]), $this->purchaser);

        $this->assertRefused(fn () => $this->receipts()->addExpense($receipt, $this->admin, ['type' => 'delivery', 'provider_name' => 'Haydovchi', 'amount' => 100_000]),
            __('goods_receipts.errors.expense_nothing_accepted'));

        $posted = $this->receipts()->approve($receipt, $this->admin)['receipt'];
        $this->assertSame(GoodsReceiptStatus::Posted, $posted->status);
        $this->assertNull($posted->sync_state);
        $this->assertSame(PurchaseOrderStatus::Sent, $po->fresh()->status, 'Rejected qty stays open on the PO.');
    }

    public function test_cancel_removes_the_units_keeps_expenses_rederives_the_po_and_reminds_about_1c(): void
    {
        $po = $this->orderedPo();
        $receipt = $this->waiting($po);
        $this->receipts()->addExpense($receipt, $this->admin, ['type' => 'delivery', 'provider_name' => 'Haydovchi', 'amount' => 560_000]);
        $posted = $this->receipts()->approve($receipt, $this->admin)['receipt'];

        $this->assertRefused(fn () => $this->receipts()->cancel($posted, $this->admin, ''), __('crm.confirm.reason_required'));

        try {
            $this->receipts()->cancel($posted, $this->purchaser, 'x');
            $this->fail('A purchaser cancelled a posted receipt.');
        } catch (AuthorizationException) {
        }

        Equipment::query()->where('serial_number', 'SN-2')->update(['status' => EquipmentStatus::Sold]);
        $this->assertRefused(fn () => $this->receipts()->cancel($posted, $this->admin, 'Xato'), __('goods_receipts.errors.cancel_units_gone', ['serials' => 'SN-2']));
        Equipment::query()->where('serial_number', 'SN-2')->update(['status' => EquipmentStatus::InStock]);

        $posted->update(['external_1c_id' => 'gr-1c', 'sync_state' => SyncState::Synced]);
        $cancelled = $this->receipts()->cancel($posted, $this->admin, 'Xato kiritilgan');

        $this->assertSame(GoodsReceiptStatus::Cancelled, $cancelled->status);
        $this->assertSame(0, Equipment::withTrashed()->count(), 'Units are hard-deleted.');
        $this->assertNotNull($cancelled->expenses()->sole()->cancelled_at);
        $this->assertNull($cancelled->expenses()->sole()->sync_state, 'An expense 1C never got stops waiting.');
        $this->assertTrue($cancelled->needsManualOneCCancel());
        $this->assertSame(PurchaseOrderStatus::Sent, $po->fresh()->status);
        $this->assertTrue($po->statusHistory()->where('event', DocumentHistoryEvent::ReceiptCancelled)->exists());

        // The same serials can be entered again.
        $again = $this->posted($po);
        $this->assertSame(2, Equipment::query()->whereIn('goods_receipt_item_id', $again->items->pluck('id'))->count());
    }

    public function test_cancelling_a_receipt_of_a_closed_po_keeps_it_closed(): void
    {
        $po = $this->orderedPo();
        $posted = $this->posted($po);
        $this->workflow()->closeRemaining($po->fresh(), $this->purchaser, 'Qolgani kelmaydi');

        $this->receipts()->cancel($posted, $this->admin, 'Xato');

        $this->assertSame(PurchaseOrderStatus::Closed, $po->fresh()->status);
    }

    public function test_telegram_notices_reach_admins_and_the_submitter(): void
    {
        Log::spy();
        $this->admin->forceFill(['telegram_chat_id' => 111, 'locale' => 'en'])->save();
        $this->purchaser->forceFill(['telegram_chat_id' => 222, 'locale' => 'ru'])->save();
        $receipt = $this->waiting($this->orderedPo());

        $this->assertSame([$this->admin->id], NotifyAdminsOfGoodsReceiptApproval::recipients($receipt)->pluck('id')->all());
        (new NotifyAdminsOfGoodsReceiptApproval($receipt->id))->handle(app(BotApi::class));
        Log::shouldHaveReceived('info')->withArgs(fn ($message, $context) => str_contains($message, 'sendMessage') && $context['chat_id'] === 111
            && str_contains($context['text'], 'waiting for your approval') && str_contains($context['text'], $receipt->number) && str_contains($context['text'], 'Accepted: 102'));

        $this->receipts()->approve($receipt, $this->admin);
        (new NotifyGoodsReceiptDecision($receipt->id, $this->purchaser->id, 'approved'))->handle(app(BotApi::class));
        Log::shouldHaveReceived('info')->withArgs(fn ($message, $context) => str_contains($message, 'sendMessage') && $context['chat_id'] === 222 && str_contains($context['text'], 'согласовано'));
    }

    public function test_a_posted_receipt_is_never_changed_again(): void
    {
        $posted = $this->posted($this->orderedPo());
        $wrong = __('crm.documents.errors.wrong_status', ['status' => GoodsReceiptStatus::Posted->label()]);

        $this->assertRefused(fn () => $this->receipts()->update($posted, $this->purchaser, ['notes' => 'x']), $wrong);
        $this->assertRefused(fn () => $this->receipts()->submit($posted, $this->purchaser), $wrong);
        $this->assertRefused(fn () => $this->receipts()->approve($posted, $this->admin), $wrong);
        $this->assertSame(1, GoodsReceipt::count());
    }

    private function assertRefused(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail("Not refused: {$message}");
        } catch (TransitionNotAllowed $exception) {
            $this->assertSame($message, $exception->getMessage());
        }
    }
}
