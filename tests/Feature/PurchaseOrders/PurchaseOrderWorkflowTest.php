<?php

namespace Tests\Feature\PurchaseOrders;

use App\Enums\CompanyStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SyncState;
use App\Jobs\NotifyAdminsOfPurchaseOrderApproval;
use App\Jobs\NotifyPurchaseOrderDecision;
use App\Models\Company;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Setting;
use App\Models\User;
use App\Services\Documents\PurchaseOrderExpectations;
use App\Services\Documents\PurchaseOrderWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Telegram\BotApi;
use App\Services\Telegram\NavBadges;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * S12 part A: the purchase order lifecycle (review §2.1, G1–G14, G31; user 2026-11-16 D1, D3, G10, G28).
 */
class PurchaseOrderWorkflowTest extends TestCase
{
    use PurchaseOrderFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPurchaseOrders();
        Queue::fake();
    }

    public function test_create_numbers_the_draft_and_fills_the_defaults(): void
    {
        $purchaseOrder = $this->draft([[$this->printer, 2, 4_000_000]]);

        $this->assertMatchesRegularExpression('/^PO-\d{4}-\d{6}$/', $purchaseOrder->number);
        $this->assertSame(PurchaseOrderStatus::Draft, $purchaseOrder->status);
        $this->assertSame($this->warehouse->id, $purchaseOrder->warehouse_id);
        $this->assertSame('uz', $purchaseOrder->language);
        $this->assertSame('UZS', $purchaseOrder->currency);
        $this->assertNull($purchaseOrder->exchange_rate);
        $this->assertNull($purchaseOrder->exchange_rate_date);
        $this->assertSame([$this->purchaser->id, $this->purchaser->id], [$purchaseOrder->created_by, $purchaseOrder->manager_id]);
        $this->assertSame(['8000000.00', '857143.00'], [$purchaseOrder->total, $purchaseOrder->vat_total]);
        $this->assertSame(['ZD421', 'Zebra ZD421', 'pcs'], [$purchaseOrder->items[0]->sku, $purchaseOrder->items[0]->name, $purchaseOrder->items[0]->unit]);
        $this->assertTrue($purchaseOrder->statusHistory()->whereNull('from_status')->where('to_status', 'draft')->exists());

        $this->assertSame('ru', $this->draft(supplier: $this->foreignSupplier)->language);
    }

    public function test_only_uzs_is_accepted(): void
    {
        $this->expectExceptionObject(new TransitionNotAllowed(__('purchase_orders.errors.currency')));

        $this->workflow()->create($this->purchaser, ['company_id' => $this->supplier->id, 'currency' => 'USD']);
    }

    public function test_only_eligible_suppliers_get_a_purchase_order(): void
    {
        $cases = [
            'not_supplier' => Company::factory()->client()->create(),
            'supplier_blocked' => Company::factory()->supplier()->blocked()->create(),
            'supplier_pending' => Company::factory()->supplier()->pendingRegistration()->create(),
        ];
        $archived = Company::factory()->supplier()->create();
        $archived->delete();
        $cases['supplier_archived'] = $archived;

        foreach ($cases as $key => $company) {
            try {
                $this->workflow()->create($this->purchaser, ['company_id' => $company->id]);
                $this->fail("{$key} was accepted.");
            } catch (TransitionNotAllowed $exception) {
                $this->assertSame(__("purchase_orders.errors.{$key}"), $exception->getMessage());
            }
        }

        $this->assertSame(0, PurchaseOrder::count());
    }

    public function test_lines_hold_goods_known_to_1c_only(): void
    {
        $service = Product::factory()->service()->create(['external_1c_id' => 'svc-1']);
        $no1c = Product::factory()->create(['external_1c_id' => null]);
        $archived = Product::factory()->archived()->create(['external_1c_id' => 'arch-1']);

        foreach ([[$service, 'product_service'], [$no1c, 'product_not_in_1c'], [$archived, 'product_unavailable']] as [$product, $key]) {
            try {
                $this->draft([[$product, 1, 1000]]);
                $this->fail("{$key} was accepted.");
            } catch (TransitionNotAllowed $exception) {
                $this->assertSame(__("purchase_orders.errors.{$key}", ['name' => $product->name]), $exception->getMessage());
            }
        }
    }

    public function test_quantities_and_prices_follow_the_unit_and_whole_sum_rules(): void
    {
        $purchaseOrder = $this->draft();

        $refusals = [
            [[$this->printer, 1.5, 1000], 'purchase_orders.errors.whole_qty'],
            [[$this->printer, 0, 1000], 'purchase_orders.errors.bad_qty'],
            [[$this->printer, 1, 1000.5], 'purchase_orders.errors.whole_price'],
            [[$this->printer, 1, -5], 'purchase_orders.errors.bad_price'],
        ];

        foreach ($refusals as [$line, $key]) {
            try {
                $this->workflow()->update($purchaseOrder, $this->purchaser, [], [['product_id' => $line[0]->id, 'qty' => $line[1], 'unit_price' => $line[2]]]);
                $this->fail("{$key} was accepted.");
            } catch (TransitionNotAllowed $exception) {
                $this->assertSame(__($key, ['line' => 1, 'unit' => __('crm.units.pcs')]), $exception->getMessage());
            }
        }

        $ribbonByMetre = Product::factory()->create(['unit' => 'm', 'external_1c_id' => 'p-m']);
        $this->workflow()->update($purchaseOrder, $this->purchaser, [], [['product_id' => $ribbonByMetre->id, 'qty' => '12.5', 'unit_price' => 70_000]]);
        $this->assertSame('12.500', $purchaseOrder->fresh()->items->sole()->qty);
    }

    public function test_the_same_product_twice_is_refused_and_add_product_raises_the_qty(): void
    {
        $purchaseOrder = $this->draft([[$this->printer, 2, 4_000_000]]);

        $result = $this->workflow()->addProduct($purchaseOrder, $this->purchaser, $this->printer->id);
        $this->assertTrue($result['merged']);
        $this->assertSame('3.000', $result['purchase_order']->items->sole()->qty);
        $this->assertSame('12000000.00', $result['purchase_order']->total);

        $added = $this->workflow()->addProduct($purchaseOrder, $this->purchaser, $this->labels->id);
        $this->assertFalse($added['merged']);
        $this->assertSame(2, $added['line_no']);

        $this->assertRefused(fn () => $this->workflow()->update($purchaseOrder, $this->purchaser, [], [
            ['product_id' => $this->printer->id, 'qty' => 1, 'unit_price' => 1],
            ['product_id' => $this->printer->id, 'qty' => 1, 'unit_price' => 1],
        ]), __('purchase_orders.errors.line_twice', ['name' => 'Zebra ZD421']));
    }

    public function test_the_last_price_from_the_same_supplier_prefills_and_vat_defaults_by_supplier(): void
    {
        $this->draft([[$this->printer, 1, 3_900_000]]);
        $other = Company::factory()->supplier()->create();
        $this->draft([[$this->printer, 1, 9_999_000]], supplier: $other);

        $prefilled = $this->draft([[$this->printer, 1, null]]);
        $this->assertSame('3900000.00', $prefilled->items->sole()->unit_price);
        $this->assertSame('12.00', $prefilled->items->sole()->vat_rate);

        $fresh = $this->draft([[$this->labels, 1, null]]);
        $this->assertSame('0.00', $fresh->items->sole()->unit_price, 'No earlier price: empty until typed.');

        $import = $this->draft([[$this->printer, 1, 100]], supplier: $this->foreignSupplier);
        $this->assertSame('0.00', $import->items->sole()->vat_rate, 'A foreign supplier defaults to 0% VAT.');

        $typed = $this->workflow()->update($import, $this->purchaser, [], [['product_id' => $this->printer->id, 'qty' => 1, 'unit_price' => 100, 'vat_rate' => 15]]);
        $this->assertSame('15.00', $typed->items->sole()->vat_rate);

        $cancelled = $this->draft([[$this->labels, 1, 55_000]]);
        $this->workflow()->cancel($cancelled, $this->purchaser, 'Xato');
        $this->assertNull($this->workflow()->lastPrice($this->supplier->id, $this->labels->id), 'A cancelled PO is not a price source.');
    }

    public function test_submit_auto_approves_at_or_under_the_threshold(): void
    {
        $purchaseOrder = $this->workflow()->submit($this->draft([[$this->printer, 2, 5_000_000]]), $this->purchaser);

        $this->assertSame(PurchaseOrderStatus::Approved, $purchaseOrder->status, 'Equal to the threshold is auto-approved.');
        $this->assertNull($purchaseOrder->approved_by);
        $this->assertNotNull($purchaseOrder->approved_at);
        $this->assertTrue($purchaseOrder->isAutoApproved());
        $this->assertSame([$this->purchaser->id, 1, SyncState::Pending], [$purchaseOrder->submitted_by, $purchaseOrder->sync_version, $purchaseOrder->sync_state]);
        $this->assertSame(DocumentHistoryEvent::AutoApproved, $purchaseOrder->statusHistory()->latest('id')->first()->event);
        Queue::assertNotPushed(NotifyAdminsOfPurchaseOrderApproval::class);
    }

    public function test_submit_above_the_threshold_waits_for_an_admin_and_tells_them(): void
    {
        $purchaseOrder = $this->pending();

        $this->assertSame(PurchaseOrderStatus::PendingApproval, $purchaseOrder->status);
        $this->assertNull($purchaseOrder->approved_at);
        $this->assertNull($purchaseOrder->sync_state);
        $entry = $purchaseOrder->statusHistory()->latest('id')->first();
        $this->assertSame(DocumentHistoryEvent::SubmittedForApproval, $entry->event);
        $this->assertEquals(['total' => 15000000, 'threshold' => 10000000], $entry->meta);
        Queue::assertPushed(NotifyAdminsOfPurchaseOrderApproval::class, fn ($job) => $job->purchaseOrderId === $purchaseOrder->id);
        $this->assertSame(1, PurchaseOrderWorkflow::pendingApprovalCount($this->admin));
        $this->assertSame(1, app(NavBadges::class)->for($this->admin)['purchase-orders']);
        $this->assertArrayNotHasKey('purchase-orders', app(NavBadges::class)->for($this->purchaser));
    }

    public function test_an_empty_or_missing_threshold_means_every_po_needs_approval_and_zero_too(): void
    {
        foreach ([null, '', 0] as $value) {
            Setting::where('key', PurchaseOrderWorkflow::THRESHOLD_SETTING)->first()->update(['value' => $value]);
            $this->assertSame(PurchaseOrderStatus::PendingApproval, $this->workflow()->submit($this->draft([[$this->printer, 1, 1000]]), $this->purchaser)->status);
        }

        Setting::where('key', PurchaseOrderWorkflow::THRESHOLD_SETTING)->first()->delete();
        $this->assertSame(PurchaseOrderStatus::PendingApproval, $this->workflow()->submit($this->draft([[$this->printer, 1, 1000]]), $this->purchaser)->status);
    }

    public function test_submit_needs_lines_with_prices_and_an_eligible_supplier(): void
    {
        $empty = $this->draft();
        $this->assertRefused(fn () => $this->workflow()->submit($empty, $this->purchaser), __('purchase_orders.errors.no_lines'));

        $unpriced = $this->draft([[$this->labels, 1, null]]);
        $this->assertRefused(fn () => $this->workflow()->submit($unpriced, $this->purchaser), __('purchase_orders.errors.price_required', ['line' => 1]));

        $draft = $this->smallDraft();
        $this->supplier->update(['status' => CompanyStatus::Blocked]);
        $this->assertRefused(fn () => $this->workflow()->submit($draft, $this->purchaser), __('purchase_orders.errors.supplier_blocked'));
        $this->assertSame(PurchaseOrderStatus::Draft, $draft->fresh()->status);
    }

    public function test_an_admin_approves_someone_elses_po_and_the_submitter_is_told(): void
    {
        $purchaseOrder = $this->workflow()->approve($this->pending(), $this->admin);

        $this->assertSame(PurchaseOrderStatus::Approved, $purchaseOrder->status);
        $this->assertSame($this->admin->id, $purchaseOrder->approved_by);
        $this->assertFalse($purchaseOrder->self_approved);
        $this->assertSame(SyncState::Pending, $purchaseOrder->sync_state);
        $this->assertSame(DocumentHistoryEvent::Approved, $purchaseOrder->statusHistory()->latest('id')->first()->event);
        Queue::assertPushed(NotifyPurchaseOrderDecision::class, fn ($job) => $job->purchaseOrderId === $purchaseOrder->id && $job->decision === 'approved');
    }

    public function test_nobody_approves_their_own_po_unless_they_are_the_only_admin(): void
    {
        $secondAdmin = User::factory()->create()->assignRole('admin');
        $own = $this->pending($this->admin);

        $this->assertRefused(fn () => $this->workflow()->approve($own, $this->admin), __('purchase_orders.errors.own_po'));
        $this->assertSame(PurchaseOrderStatus::PendingApproval, $own->fresh()->status);

        // Submitted by someone else, but created by the admin: still own.
        $created = $this->largeDraft($this->admin);
        $this->workflow()->submit($created, $this->purchaser);
        $this->assertRefused(fn () => $this->workflow()->approve($created, $this->admin), __('purchase_orders.errors.own_po'));

        $this->assertSame(PurchaseOrderStatus::Approved, $this->workflow()->approve($own, $secondAdmin)->status);

        $this->expectException(AuthorizationException::class);
        $this->workflow()->approve($this->pending(), $this->purchaser);
    }

    public function test_a_sole_admin_may_approve_their_own_po_logged_as_self_approved(): void
    {
        $purchaseOrder = $this->pending($this->admin);
        $this->assertTrue(PurchaseOrderWorkflow::isSelfApproval($purchaseOrder, $this->admin));

        $approved = $this->workflow()->approve($purchaseOrder, $this->admin);

        $this->assertTrue($approved->self_approved);
        $entry = $approved->statusHistory()->latest('id')->first();
        $this->assertSame(DocumentHistoryEvent::SelfApproved, $entry->event);
        $this->assertTrue($entry->meta['self_approved']);
        Queue::assertNotPushed(NotifyPurchaseOrderDecision::class, 'The admin is not told about their own decision.');
    }

    public function test_approve_rechecks_the_supplier(): void
    {
        $purchaseOrder = $this->pending();
        $approved = $this->approved();
        $this->supplier->update(['status' => CompanyStatus::Blocked]);

        $this->assertRefused(fn () => $this->workflow()->approve($purchaseOrder, $this->admin), __('purchase_orders.errors.supplier_blocked'));
        $this->assertSame(PurchaseOrderStatus::Sent, $this->workflow()->markSent($approved, $this->purchaser)->status, 'An approved PO of a blocked supplier still goes ahead (G3).');
    }

    public function test_return_needs_a_comment_and_withdraw_is_for_the_owner(): void
    {
        $purchaseOrder = $this->pending();
        $this->assertRefused(fn () => $this->workflow()->returnToDraft($purchaseOrder, $this->admin, '  '), __('crm.confirm.reason_required'));

        $returned = $this->workflow()->returnToDraft($purchaseOrder, $this->admin, 'Narxni tekshiring');
        $this->assertSame(PurchaseOrderStatus::Draft, $returned->status);
        $entry = $returned->statusHistory()->latest('id')->first();
        $this->assertSame([DocumentHistoryEvent::Returned, 'Narxni tekshiring'], [$entry->event, $entry->comment]);
        Queue::assertPushed(NotifyPurchaseOrderDecision::class, fn ($job) => $job->decision === 'returned' && $job->comment === 'Narxni tekshiring');

        $again = $this->workflow()->submit($returned, $this->purchaser);
        $otherPurchaser = User::factory()->create()->assignRole('purchase-manager');

        try {
            $this->workflow()->withdraw($again, $otherPurchaser);
            $this->fail('Someone else withdrew it.');
        } catch (AuthorizationException) {
        }

        $withdrawn = $this->workflow()->withdraw($again, $this->purchaser);
        $this->assertSame(DocumentHistoryEvent::Withdrawn, $withdrawn->statusHistory()->latest('id')->first()->event);
        $this->assertSame(PurchaseOrderStatus::Draft, $withdrawn->status);
    }

    public function test_mark_sent_then_reopen_clears_the_approval_and_reapplies_the_threshold(): void
    {
        $sent = $this->workflow()->markSent($this->approved(), $this->purchaser);
        $this->assertSame(PurchaseOrderStatus::Sent, $sent->status);
        $this->assertNotNull($sent->sent_at);

        $this->assertRefused(fn () => $this->workflow()->reopen($sent, $this->purchaser, ''), __('crm.confirm.reason_required'));
        $reopened = $this->workflow()->reopen($sent, $this->purchaser, 'Miqdor oʻzgaradi');

        $this->assertSame(PurchaseOrderStatus::Draft, $reopened->status);
        $this->assertNull($reopened->approved_at);
        $this->assertNull($reopened->sync_state, 'The unsent version is dropped.');
        $this->assertSame(DocumentHistoryEvent::Reopened, $reopened->statusHistory()->latest('id')->first()->event);

        $bigger = $this->workflow()->update($reopened, $this->purchaser, [], [['product_id' => $this->printer->id, 'qty' => 5, 'unit_price' => 4_000_000]]);
        $this->assertTrue($bigger->statusHistory()->where('event', DocumentHistoryEvent::LinesChanged)->exists(), 'Lines changed after a submit are logged.');
        $this->assertSame(PurchaseOrderStatus::PendingApproval, $this->workflow()->submit($bigger, $this->purchaser)->status);
    }

    public function test_reopen_and_cancel_are_refused_once_a_receipt_exists(): void
    {
        $sent = $this->workflow()->markSent($this->approved(), $this->purchaser);
        $draftReceipt = $this->receipt($sent, 'draft');

        $this->assertRefused(fn () => $this->workflow()->reopen($sent, $this->purchaser, 'x'), __('purchase_orders.errors.has_receipts'));
        $this->assertRefused(fn () => $this->workflow()->cancel($sent, $this->purchaser, 'x'), __('purchase_orders.errors.draft_receipt'));

        $draftReceipt->update(['status' => 'posted']);
        $this->assertRefused(fn () => $this->workflow()->cancel($sent, $this->purchaser, 'x'), __('purchase_orders.errors.cancel_received'));

        $draftReceipt->update(['status' => 'cancelled']);
        $this->assertSame(PurchaseOrderStatus::Draft, $this->workflow()->reopen($sent, $this->purchaser, 'x')->status, 'A cancelled receipt does not count.');
    }

    public function test_close_remaining_needs_a_posted_receipt_and_no_draft_one(): void
    {
        $purchaseOrder = $this->approved();
        $purchaseOrder->update(['status' => PurchaseOrderStatus::PartiallyReceived]);

        $this->assertRefused(fn () => $this->workflow()->closeRemaining($purchaseOrder, $this->purchaser, 'Qolgani kelmaydi'), __('purchase_orders.errors.nothing_received'));

        $this->receipt($purchaseOrder, 'posted', 1);
        $draft = $this->receipt($purchaseOrder, 'draft', 1);
        $this->assertRefused(fn () => $this->workflow()->closeRemaining($purchaseOrder, $this->purchaser, 'Qolgani kelmaydi'), __('purchase_orders.errors.draft_receipt'));

        $draft->update(['status' => 'cancelled']);
        $closed = $this->workflow()->closeRemaining($purchaseOrder, $this->purchaser, 'Qolgani kelmaydi');

        $this->assertSame(PurchaseOrderStatus::Closed, $closed->status);
        $this->assertSame($this->purchaser->id, $closed->closed_by);
        $this->assertEquals([['line_no' => 1, 'open' => 1]], $closed->statusHistory()->latest('id')->first()->meta['open']);
        $this->assertFalse($closed->needsManualOneCClose(), '1C never had it.');
        $closed->update(['external_1c_id' => 'po-1c']);
        $this->assertTrue($closed->fresh()->needsManualOneCClose());
    }

    public function test_cancel_needs_a_reason_is_never_sent_and_reminds_when_1c_had_it(): void
    {
        $approved = $this->approved();
        $this->assertRefused(fn () => $this->workflow()->cancel($approved, $this->purchaser, ''), __('crm.confirm.reason_required'));

        $approved->update(['external_1c_id' => 'po-1c', 'sync_state' => SyncState::Synced]);
        $cancelled = $this->workflow()->cancel($approved, $this->purchaser, 'Taʼminotchi rad etdi');

        $this->assertSame(PurchaseOrderStatus::Cancelled, $cancelled->status);
        $this->assertSame($this->purchaser->id, $cancelled->cancelled_by);
        $this->assertNull($cancelled->sync_state);
        $this->assertTrue($cancelled->needsManualOneCCancel());
        $this->assertSame(['in_1c' => true], $cancelled->statusHistory()->latest('id')->first()->meta);

        $this->assertFalse($this->workflow()->cancel($this->draft(), $this->purchaser, 'x')->needsManualOneCCancel());
        $this->assertRefused(fn () => $this->workflow()->markSent($cancelled, $this->purchaser), __('crm.documents.errors.wrong_status', ['status' => PurchaseOrderStatus::Cancelled->label()]));
    }

    public function test_header_fields_stay_editable_after_approval_but_lines_and_supplier_do_not(): void
    {
        $approved = $this->approved();
        $other = Company::factory()->supplier()->create();

        $updated = $this->workflow()->update($approved, $this->purchaser, ['expected_at' => '2026-12-01', 'supplier_ref' => 'ZK-77', 'notes' => 'Ichki izoh']);
        $this->assertSame(['2026-12-01', 'ZK-77', 'Ichki izoh', PurchaseOrderStatus::Approved], [$updated->expected_at->toDateString(), $updated->supplier_ref, $updated->notes, $updated->status]);
        $this->assertSame(1, $updated->sync_version, 'Header-only changes are not re-approved or re-sent.');
        $this->assertTrue($updated->statusHistory()->where('event', DocumentHistoryEvent::FieldChanged)->where('meta->field', 'supplier_ref')->exists());

        $wrong = __('crm.documents.errors.wrong_status', ['status' => PurchaseOrderStatus::Approved->label()]);
        $this->assertRefused(fn () => $this->workflow()->update($approved, $this->purchaser, [], [['product_id' => $this->printer->id, 'qty' => 9, 'unit_price' => 1]]), $wrong);
        $this->assertRefused(fn () => $this->workflow()->update($approved, $this->purchaser, ['company_id' => $other->id]), $wrong);
    }

    public function test_only_a_never_submitted_draft_is_deleted_by_its_creator_or_an_admin(): void
    {
        $draft = $this->smallDraft();
        $otherPurchaser = User::factory()->create()->assignRole('purchase-manager');

        try {
            $this->workflow()->delete($draft, $otherPurchaser);
            $this->fail('Another purchaser deleted it.');
        } catch (AuthorizationException) {
        }

        $this->workflow()->delete($draft, $this->admin);
        $this->assertSoftDeleted($draft);

        $returned = $this->workflow()->returnToDraft($this->pending(), $this->admin, 'Qayta');
        $this->assertRefused(fn () => $this->workflow()->delete($returned, $this->purchaser), __('purchase_orders.errors.delete_submitted'));
    }

    public function test_roles_without_manage_cannot_create_or_change(): void
    {
        foreach ([$this->finance, $this->operator, $this->salesManager, $this->technician, $this->courier] as $user) {
            try {
                $this->workflow()->create($user, ['company_id' => $this->supplier->id]);
                $this->fail("{$user->getRoleNames()->first()} created a PO.");
            } catch (AuthorizationException) {
            }
        }

        $this->expectException(AuthorizationException::class);
        $this->workflow()->submit($this->smallDraft(), $this->finance);
    }

    public function test_expected_quantities_come_from_open_lines_of_live_pos(): void
    {
        $sent = $this->workflow()->markSent($this->approved(), $this->purchaser);
        $this->receipt($sent, 'posted', 0.5 + 0.5);
        $this->receipt($sent, 'draft', 1);
        $this->pending();
        $this->draft([[$this->labels, 10, 1000]]);

        $expected = app(PurchaseOrderExpectations::class)->forProducts([$this->printer->id, $this->labels->id], $this->salesManager);

        $this->assertSame([$this->printer->id], array_keys($expected), 'Drafts and pending POs are not expected yet.');
        $this->assertSame([['purchase_order_id' => $sent->id, 'number' => $sent->number, 'expected_at' => $sent->expected_at?->toDateString(), 'open' => 1.0, 'unit' => 'pcs']], $expected[$this->printer->id]);
        $this->assertSame([$this->printer->id => 1.0], app(PurchaseOrderExpectations::class)->totals([$this->printer->id]));
        $this->assertSame([], app(PurchaseOrderExpectations::class)->forProducts([$this->printer->id], $this->courier), 'Only for purchase-orders.view.');
    }

    public function test_telegram_notices_reach_admins_and_the_submitter_in_their_language(): void
    {
        Log::spy();
        $this->admin->forceFill(['telegram_chat_id' => 111, 'locale' => 'ru'])->save();
        $this->purchaser->forceFill(['telegram_chat_id' => 222, 'locale' => 'uz'])->save();
        $purchaseOrder = $this->pending();

        $this->assertSame([$this->admin->id], NotifyAdminsOfPurchaseOrderApproval::recipients($purchaseOrder)->pluck('id')->all());
        (new NotifyAdminsOfPurchaseOrderApproval($purchaseOrder->id))->handle(app(BotApi::class));
        Log::shouldHaveReceived('info')->withArgs(fn ($message, $context) => str_contains($message, 'sendMessage') && $context['chat_id'] === 111
            && str_contains($context['text'], 'ждёт вашего согласования') && str_contains($context['text'], $purchaseOrder->number)
            && str_contains($context['text'], 'Bekzod'));

        $this->workflow()->returnToDraft($purchaseOrder, $this->admin, 'Narx baland');
        (new NotifyPurchaseOrderDecision($purchaseOrder->id, 'returned', 'Narx baland'))->handle(app(BotApi::class));
        Log::shouldHaveReceived('info')->withArgs(fn ($message, $context) => str_contains($message, 'sendMessage') && $context['chat_id'] === 222
            && str_contains($context['text'], 'qoralamaga qaytarildi') && str_contains($context['text'], 'Narx baland'));

        $ownByAdmin = $this->pending($this->admin);
        $this->assertSame([], NotifyAdminsOfPurchaseOrderApproval::recipients($ownByAdmin)->pluck('id')->all(), 'The submitting admin is not told.');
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
