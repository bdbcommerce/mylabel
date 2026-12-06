<?php

namespace Tests\Feature\Kpi;

use App\Enums\DocumentHistoryEvent;
use App\Enums\GoodsReceiptStatus;
use App\Enums\KpiMeasure;
use App\Enums\OrderStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\RegistrationStatus;
use App\Models\CompanyRegistration;
use App\Models\DocumentStatusHistory;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\InvestmentCarryWriteoff;
use App\Models\InvestmentPayout;
use App\Models\InvestmentSettlement;
use App\Models\KpiMonth;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PurchaseOrder;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\Kpi\KpiExport;
use App\Services\Kpi\KpiMeasures;
use App\Services\Kpi\KpiMonthClose;
use App\Services\Kpi\KpiPeriods;
use App\Services\Kpi\KpiScoring;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\PurchaseOrders\PurchaseOrderFixtures;
use Tests\TestCase;

/**
 * S15a-2 part 4: purchase manager P1–P5b and admin A1, A3 (addendum §3, §5; original review §2.6, §2.7), information
 * only and never in a total; the P2 expected-date snapshot taken at approval.
 */
class KpiMeasuresPart4Test extends TestCase
{
    use PurchaseOrderFixtures, RefreshDatabase;

    private User $secondAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPurchaseOrders();
        $this->secondAdmin = User::factory()->create(['name' => 'Ikkinchi Admin'])->assignRole('admin');
        $this->at('2026-12-01 09:00');
    }

    private function at(string $moment): CarbonImmutable
    {
        $time = CarbonImmutable::parse($moment, config('app.timezone'));
        $this->travelTo($time);

        return $time;
    }

    private static function moment(string $value): CarbonImmutable
    {
        return CarbonImmutable::parse($value, config('app.timezone'));
    }

    /**
     * @return array<string, mixed>
     */
    private function measure(KpiMeasure $measure, User $user, string $period = '2026-12'): array
    {
        return collect(app(KpiScoring::class)->compute($period)['people'])->firstWhere('user_id', $user->id)['measures'][$measure->value];
    }

    private function history(Model $document, ?string $from, string $to, string $at, ?User $user, ?DocumentHistoryEvent $event = null, ?array $meta = null): void
    {
        DocumentStatusHistory::query()->create([
            'documentable_type' => $document->getMorphClass(), 'documentable_id' => (string) $document->getKey(),
            'from_status' => $from, 'to_status' => $to, 'event' => $event, 'user_id' => $user?->id, 'meta' => $meta, 'created_at' => self::moment($at),
        ]);
    }

    private function postedReceipt(PurchaseOrder $po, string $receivedAt, float $qty, ?string $approvedAt = null): GoodsReceipt
    {
        $receipt = GoodsReceipt::factory()->create([
            'purchase_order_id' => $po->id, 'status' => GoodsReceiptStatus::Posted, 'received_at' => self::moment($receivedAt),
            'created_by' => $this->purchaser->id, 'submitted_by' => $this->purchaser->id, 'submitted_at' => self::moment($receivedAt),
            'approved_by' => $this->admin->id, 'approved_at' => self::moment($approvedAt ?? $receivedAt),
        ]);
        $line = $po->items()->first();
        GoodsReceiptItem::factory()->create(['goods_receipt_id' => $receipt->id, 'purchase_order_item_id' => $line->id, 'product_id' => $line->product_id, 'qty_received' => $qty]);

        return $receipt;
    }

    public function test_the_expected_date_snapshot_is_taken_at_every_approval_and_cleared_on_reopen(): void
    {
        $small = $this->draft([[$this->printer, 2, 4_000_000]]);
        $this->workflow()->update($small, $this->purchaser, ['expected_at' => '2026-12-10']);
        $small = $this->workflow()->submit($small->fresh(), $this->purchaser);
        $this->assertSame(PurchaseOrderStatus::Approved, $small->status, 'Auto-approved.');
        $this->assertSame('2026-12-10', $small->fresh()->expected_at_approval->toDateString());

        $large = $this->largeDraft();
        $this->workflow()->update($large, $this->purchaser, ['expected_at' => '2026-12-12']);
        $large = $this->workflow()->submit($large->fresh(), $this->purchaser);
        $this->assertNull($large->fresh()->expected_at_approval, 'Pending: no snapshot yet.');
        $large = $this->workflow()->approve($large->fresh(), $this->admin);
        $this->assertSame('2026-12-12', $large->fresh()->expected_at_approval->toDateString());

        $large = $this->workflow()->reopen($large->fresh(), $this->admin, 'Narx oʻzgardi');
        $this->assertNull($large->fresh()->expected_at_approval);
        $this->workflow()->update($large->fresh(), $this->purchaser, ['expected_at' => '2026-12-20']);
        $this->workflow()->submit($large->fresh(), $this->purchaser);
        $this->workflow()->approve($large->fresh(), $this->admin);
        $this->assertSame('2026-12-20', $large->fresh()->expected_at_approval->toDateString(), 'Re-approval takes the date again.');

        // A later edit of the expected date never moves the snapshot.
        $large->fresh()->forceFill(['expected_at' => '2027-01-15'])->save();
        $this->assertSame('2026-12-20', $large->fresh()->expected_at_approval->toDateString());
    }

    public function test_p2_counts_lines_due_by_the_approval_date_and_leaves_out_pos_without_a_snapshot(): void
    {
        $onTime = $this->approved();
        $onTime->forceFill(['expected_at_approval' => '2026-12-05', 'expected_at' => '2026-12-20'])->save();
        $this->postedReceipt($onTime, '2026-12-05 17:00', 2);
        $late = $this->approved();
        $late->forceFill(['expected_at_approval' => '2026-12-06'])->save();
        $this->postedReceipt($late, '2026-12-07 10:00', 2);
        $short = $this->approved();
        $short->forceFill(['expected_at_approval' => '2026-12-06'])->save();
        $this->postedReceipt($short, '2026-12-05 10:00', 1);
        $old = $this->approved();
        $old->forceFill(['expected_at_approval' => null, 'expected_at' => '2026-12-04'])->save();
        $future = $this->approved();
        $future->forceFill(['expected_at_approval' => '2026-12-29'])->save();

        $this->at('2026-12-28 10:00');
        $result = $this->measure(KpiMeasure::SupplierOnTime, $this->purchaser);
        $this->assertSame(3, $result['count'], 'Not yet due: not counted.');
        $this->assertSame(1, $result['hits'], 'A late receipt and a short one are misses.');
        $this->assertSame(['no_expected_at_approval' => 1], $result['excluded']);
        $this->assertTrue($result['info_only']);
        $this->assertSame('2027-02', $result['info_until'], 'Information only for its first 3 months (U4).');
    }

    public function test_p3_receipts_approved_without_a_return(): void
    {
        $po = $this->approved();
        $clean = $this->postedReceipt($po, '2026-12-07 10:00', 1, '2026-12-08 10:00');
        $returned = $this->postedReceipt($po, '2026-12-07 10:00', 1, '2026-12-09 10:00');
        $this->history($returned, 'draft', 'draft', '2026-12-08 12:00', $this->admin, DocumentHistoryEvent::Returned);

        $result = $this->measure(KpiMeasure::ReceiptFirstPass, $this->purchaser);
        $this->assertSame(2, $result['count']);
        $this->assertSame(50.0, $result['fact']);
        $this->assertSame('returned', collect($result['items'])->firstWhere('id', $returned->id)['result']);
        $this->assertSame('clean', collect($result['items'])->firstWhere('id', $clean->id)['result']);
    }

    public function test_p4_price_change_against_the_last_price_net_of_vat(): void
    {
        $this->at('2026-11-10 10:00');
        $this->approved();
        $this->at('2026-12-10 10:00');
        $po = $this->workflow()->submit($this->draft([[$this->printer, 2, 4_400_000], [$this->labels, 5, 100_000]]), $this->purchaser);

        $result = $this->measure(KpiMeasure::PurchasePriceChange, $this->purchaser);
        $this->assertSame(1, $result['count']);
        $this->assertEqualsWithDelta(10.0, $result['fact'], 0.01, '4 400 000 against 4 000 000.');
        $this->assertSame(['no_previous_price' => 1], $result['excluded'], 'The labels have no earlier price.');
        $this->assertEqualsWithDelta(2 * 400_000 * 100 / 112, (float) $result['control']['price_difference_amount'], 1);
        $this->assertSame('dearer', $result['items'][0]['result']);
        $this->assertSame(0.0, $result['score'], 'Target ≤ 0: dearer = 0 (would-be score only).');
        $this->assertFalse($result['counts']);
        $this->assertSame((string) $po->id, $result['items'][0]['id']);
    }

    public function test_p1_backorder_lines_covered_within_two_working_days(): void
    {
        $order = Order::factory()->create(['status' => OrderStatus::Accepted]);
        $line = OrderItem::factory()->create(['order_id' => $order->id, 'is_backorder' => true]);
        $uncoveredOrder = Order::factory()->create(['status' => OrderStatus::Accepted]);
        OrderItem::factory()->create(['order_id' => $uncoveredOrder->id, 'is_backorder' => true]);
        $this->history($order, 'new', 'accepted', '2026-12-07 09:00', $this->operator);
        $po = $this->draft([[$this->printer, 1, 4_000_000]]);
        $po->items()->first()->forceFill(['order_item_id' => $line->id])->save();
        $this->at('2026-12-08 18:00');
        $this->workflow()->submit($po->fresh(), $this->purchaser);

        $this->at('2026-12-28 10:00');
        $result = $this->measure(KpiMeasure::BackorderCover, $this->purchaser);
        $this->assertSame(1, $result['count']);
        $this->assertSame(1, $result['hits'], 'Exactly 2 working days.');
        $this->assertEqualsWithDelta(2.0, $result['fact'], 0.0001);
        $this->assertSame(1, $result['control']['uncovered_backorders']);
    }

    public function test_p5a_and_p5b_review_time_and_first_pass_confirmation(): void
    {
        $fast = SupplierInvoice::factory()->approved()->create(['company_id' => $this->supplier->id]);
        $this->history($fast, null, 'new', '2026-12-07 08:00', null);
        $this->history($fast, 'new', 'needs_review', '2026-12-07 09:00', null, null, ['checks' => ['product_unlinked']]);
        $this->history($fast, 'needs_review', 'matched', '2026-12-07 15:00', $this->purchaser);
        $this->history($fast, 'matched', 'approved', '2026-12-08 10:00', $this->finance, DocumentHistoryEvent::Approved);

        $back = SupplierInvoice::factory()->matched()->create(['company_id' => $this->supplier->id]);
        $this->history($back, 'new', 'needs_review', '2026-12-07 09:00', null);
        $this->history($back, 'needs_review', 'matched', '2026-12-09 12:00', $this->purchaser);
        $this->history($back, 'matched', 'needs_review', '2026-12-10 10:00', $this->finance, DocumentHistoryEvent::Returned);

        $waiting = SupplierInvoice::factory()->matched()->create(['company_id' => $this->supplier->id]);
        $this->history($waiting, 'new', 'needs_review', '2026-12-07 09:00', null, null, ['checks' => ['qty_over_received']]);
        $this->history($waiting, 'needs_review', 'matched', '2026-12-14 09:00', $this->purchaser);

        $review = $this->measure(KpiMeasure::SupplierInvoiceReview, $this->purchaser);
        $this->assertSame(2, $review['count']);
        $this->assertSame(['goods_not_received' => 1], $review['excluded']);
        $this->assertSame(1, $review['hits'], '6 h within 2 days; 21 h is not.');
        $this->assertEqualsWithDelta(13.5, $review['fact'], 0.0001, 'Median of 6 and 21 working hours.');

        $firstPass = $this->measure(KpiMeasure::SupplierInvoiceFirstPass, $this->purchaser);
        $this->assertSame(2, $firstPass['count'], 'The undecided confirmation is not counted.');
        $this->assertSame(1, $firstPass['hits']);
        $this->assertSame('returned', collect($firstPass['items'])->firstWhere('id', $back->id)['result']);
    }

    public function test_a1_is_one_team_queue_for_every_admin_with_self_decisions_apart_and_investments_hidden(): void
    {
        $fast = $this->draft([[$this->printer, 3, 5_000_000]]);
        $this->history($fast, 'draft', 'pending_approval', '2026-12-07 09:00', $this->purchaser, DocumentHistoryEvent::SubmittedForApproval);
        $this->history($fast, 'pending_approval', 'approved', '2026-12-07 12:00', $this->admin, DocumentHistoryEvent::Approved);
        $self = $this->draft([[$this->printer, 3, 5_000_000]]);
        $this->history($self, 'draft', 'pending_approval', '2026-12-07 09:00', $this->admin, DocumentHistoryEvent::SubmittedForApproval);
        $this->history($self, 'pending_approval', 'approved', '2026-12-07 10:00', $this->admin, DocumentHistoryEvent::SelfApproved);
        $receipt = GoodsReceipt::factory()->create(['purchase_order_id' => $fast->id]);
        $this->history($receipt, 'draft', 'draft', '2026-12-08 09:00', $this->purchaser, DocumentHistoryEvent::SubmittedForApproval);
        $this->history($receipt, 'draft', 'draft', '2026-12-08 16:00', $this->admin, DocumentHistoryEvent::Returned);
        $payout = InvestmentPayout::factory()->create(['created_at' => self::moment('2026-12-09 09:00'), 'approved_at' => self::moment('2026-12-09 10:00')]);
        $open = $this->draft([[$this->printer, 3, 5_000_000]]);
        $this->history($open, 'draft', 'pending_approval', '2026-12-10 09:00', $this->purchaser, DocumentHistoryEvent::SubmittedForApproval);

        $this->at('2026-12-28 10:00');
        $result = $this->measure(KpiMeasure::ApprovalTurnaround, $this->admin);
        $this->assertSame(4, $result['count'], 'The PO still open past its limit counts as a miss with its age so far.');
        $this->assertSame(2, $result['hits'], 'The receipt returned after 7 working hours is late.');
        $this->assertSame('open', collect($result['items'])->firstWhere('id', $open->id)['result']);
        $this->assertSame(['self_decided' => 1], $result['excluded']);
        $this->assertSame(0, $result['control']['decided_late_counted_earlier']);
        $this->assertSame($result['items'], $this->measure(KpiMeasure::ApprovalTurnaround, $this->secondAdmin)['items'], 'A team figure on every admin.');
        $this->assertTrue((bool) collect($result['items'])->firstWhere('id', (string) $payout->id)['investment']);

        $linked = app(KpiMeasures::class)->link($result['items'], $this->purchaser);
        $this->assertCount(3, $linked, 'Investment items are dropped for viewers without investments.view.');
        $this->assertSame(route('crm.purchase-orders.show', $fast), collect(app(KpiMeasures::class)->link($result['items'], $this->admin))->firstWhere('id', $fast->id)['url']);
    }

    public function test_a3_registrations_decided_within_one_working_day(): void
    {
        CompanyRegistration::factory()->create(['status' => RegistrationStatus::Approved, 'created_at' => self::moment('2026-12-07 09:00'), 'reviewed_at' => self::moment('2026-12-07 18:00')]);
        CompanyRegistration::factory()->create(['status' => RegistrationStatus::Rejected, 'created_at' => self::moment('2026-12-07 09:00'), 'reviewed_at' => self::moment('2026-12-08 10:00')]);
        CompanyRegistration::factory()->create(['status' => RegistrationStatus::Pending, 'created_at' => self::moment('2026-12-07 09:00')]);

        $result = $this->measure(KpiMeasure::RegistrationDecisions, $this->admin);
        $this->assertSame(2, $result['count']);
        $this->assertSame(1, $result['hits'], '9 working hours exactly is on time, 10 is late.');
        $this->assertStringContainsString('registration=', app(KpiMeasures::class)->link($result['items'], $this->admin)[0]['url']);
    }

    public function test_purchase_managers_are_information_only_for_three_months_and_admins_always(): void
    {
        KpiPeriods::setStartMonth('2026-11');
        $this->at('2026-11-10 10:00');
        $this->postedReceipt($this->approved(), '2026-11-10 10:00', 2);
        $this->at('2026-12-02 10:00');
        $november = app(KpiMonthClose::class)->close('2026-11', $this->finance);

        foreach ([$this->purchaser, $this->admin] as $user) {
            $row = collect($november->snapshot['people'])->firstWhere('user_id', $user->id);
            $this->assertNull($row['total']);

            foreach ($row['measures'] as $code => $measure) {
                $this->assertTrue($measure['info_only'], $code);
                $this->assertFalse($measure['counts'], $code);
                $this->assertNull($measure['weight'], $code);
                $this->assertSame($user->is($this->admin) ? null : '2027-02', $measure['scored_from'] === null ? null : KpiPeriods::previous($measure['scored_from']), $code);
            }
        }

        $this->assertSame(1, collect($november->snapshot['people'])->firstWhere('user_id', $this->purchaser->id)['measures']['receipt_first_pass']['count']);
        $summary = app(KpiExport::class)->summary('2026-11', $this->admin);
        $status = array_search(__('kpi.export.status'), $summary[0], true);
        $this->assertContains(KpiMeasure::ApprovalTurnaround->label().' — '.__('kpi.export.fact'), $summary[0]);
        $this->assertSame(__('kpi.export.status_no_total'), collect($summary)->first(fn (array $row): bool => $row[1] === $this->purchaser->name)[$status]);
        $this->assertSame(__('kpi.export.status_info_only'), collect($summary)->first(fn (array $row): bool => $row[1] === $this->admin->name)[$status]);
    }

    public function test_the_purchase_manager_total_from_the_first_scored_month_spreads_empty_weights_and_admins_stay_unscored(): void
    {
        foreach (['backorder_cover', 'supplier_on_time', 'receipt_first_pass', 'purchase_price_change', 'supplier_invoice_review', 'supplier_invoice_first_pass'] as $code) {
            config(["crm.kpi.measures.{$code}.first_month" => '2026-08']);
        }

        $this->at('2026-11-10 10:00');
        $this->approved();
        $this->at('2026-12-07 10:00');
        $po = $this->approved();
        $this->postedReceipt($po, '2026-12-07 11:00', 2);
        $this->at('2026-12-28 10:00');

        $row = collect(app(KpiScoring::class)->compute('2026-12')['people'])->firstWhere('user_id', $this->purchaser->id);
        // P3 (20) 100 % of 95 → 105,3; P4 (15) same price 0 % → 100; P1, P2, P5a, P5b have no items: weight spread.
        $this->assertEqualsWithDelta(20 * 100 / 35, $row['measures']['receipt_first_pass']['weight'], 0.0001);
        $this->assertSame('empty', $row['measures']['backorder_cover']['mode']);
        $this->assertEqualsWithDelta((20 * (100 / 95 * 100) + 15 * 100) / 35, $row['total'], 0.0001);

        $admin = collect(app(KpiScoring::class)->compute('2026-12')['people'])->firstWhere('user_id', $this->admin->id);
        $this->assertNull($admin['total'], 'Admins are information only (U7).');
        $this->actingAs($this->purchaser)->get(route('crm.kpi'))->assertOk()->assertSee('data-kpi-total-value', false);

        $this->assertSame(100.0, KpiMeasures::score(KpiMeasure::PurchasePriceChange, -3.0));
        $this->assertSame(100.0, KpiMeasures::score(KpiMeasure::PurchasePriceChange, 0.0));
        $this->assertSame(50.0, KpiMeasures::score(KpiMeasure::PurchasePriceChange, 2.5));
        $this->assertSame(0.0, KpiMeasures::score(KpiMeasure::PurchasePriceChange, 5.0));
    }

    public function test_p2_due_today_waits_due_yesterday_counts_and_the_months_last_day_counts_after_it_ends(): void
    {
        foreach (['2026-12-10' => 'today', '2026-12-09' => 'yesterday', '2026-11-30' => 'last_day'] as $due => $label) {
            $po = $this->approved();
            $po->forceFill(['expected_at_approval' => $due])->save();
            $this->postedReceipt($po, $due.' 12:00', 2);
        }

        $this->at('2026-12-10 10:00');
        $this->assertSame(1, $this->measure(KpiMeasure::SupplierOnTime, $this->purchaser)['count'], 'Due today has not passed yet; due yesterday counts.');
        $this->assertSame(1, $this->measure(KpiMeasure::SupplierOnTime, $this->purchaser, '2026-11')['count'], 'Due on 30 November counts in November.');
        $this->at('2026-12-11 08:00');
        $this->assertSame(2, $this->measure(KpiMeasure::SupplierOnTime, $this->purchaser)['count'], 'Before working hours, but the 10th has passed in Tashkent.');
    }

    /**
     * QA: no blank rows: settlements, write-offs, payouts and registrations get a readable label; links only where the
     * viewer may open the record; investment rows still dropped without investments.view.
     */
    public function test_every_a1_and_a3_row_has_a_readable_label(): void
    {
        $settlement = InvestmentSettlement::factory()->create();
        $this->history($settlement, 'draft', 'confirmed', '2026-12-07 09:00', $this->finance);
        $this->history($settlement, 'confirmed', 'approved', '2026-12-07 11:00', $this->admin);
        InvestmentCarryWriteoff::factory()->create(['proposed_at' => self::moment('2026-12-08 09:00'), 'approved_at' => self::moment('2026-12-08 10:00')]);
        InvestmentPayout::factory()->create(['created_at' => self::moment('2026-12-09 09:00'), 'approved_at' => self::moment('2026-12-09 10:00')]);
        $nameless = CompanyRegistration::factory()->create(['status' => RegistrationStatus::Approved, 'company_name' => null, 'created_at' => self::moment('2026-12-07 09:00'), 'reviewed_at' => self::moment('2026-12-07 12:00')]);
        $this->at('2026-12-28 10:00');

        $a1 = $this->measure(KpiMeasure::ApprovalTurnaround, $this->admin)['items'];
        $this->assertCount(3, $a1);

        foreach ($a1 as $item) {
            $this->assertNotEmpty($item['number'], $item['stream']);
        }

        $agreementNumber = $settlement->agreement->number;
        $settlementRow = collect($a1)->firstWhere('stream', 'investment_settlement');
        $this->assertStringContainsString($agreementNumber, $settlementRow['number']);
        $linked = collect(app(KpiMeasures::class)->link($a1, $this->admin))->firstWhere('stream', 'investment_settlement');
        $this->assertSame(route('crm.investments.settlements.show', ['agreement' => $settlement->investment_agreement_id, 'settlement' => $settlement->id]), $linked['url']);
        $this->assertSame([], app(KpiMeasures::class)->link($a1, $this->purchaser), 'Investment rows only with investments.view.');

        $a3 = $this->measure(KpiMeasure::RegistrationDecisions, $this->admin)['items'];
        $this->assertSame($nameless->user->name, app(KpiMeasures::class)->link($a3, $this->admin)[0]['number']);
        $this->assertSame(__('kpi.registration_label', ['id' => $nameless->id]), app(KpiMeasures::class)->link($a3, $this->finance)[0]['number'], 'No registrations.view: neutral label only.');
        $this->assertNull(app(KpiMeasures::class)->link($a3, $this->finance)[0]['url']);
    }

    public function test_a1_a_request_open_past_its_limit_at_a_month_end_counts_once(): void
    {
        $po = $this->draft([[$this->printer, 3, 5_000_000]]);
        $this->history($po, 'draft', 'pending_approval', '2026-11-25 09:00', $this->purchaser, DocumentHistoryEvent::SubmittedForApproval);
        $still = $this->draft([[$this->printer, 3, 5_000_000]]);
        $this->history($still, 'draft', 'pending_approval', '2026-11-26 09:00', $this->purchaser, DocumentHistoryEvent::SubmittedForApproval);
        $this->at('2026-12-02 10:00');
        $november = $this->measure(KpiMeasure::ApprovalTurnaround, $this->admin, '2026-11');
        $this->assertSame(2, $november['count']);
        $this->assertSame(['open', 'open'], array_column($november['items'], 'result'));
        $this->assertSame(0, $november['hits']);

        $this->history($po, 'pending_approval', 'approved', '2026-12-03 10:00', $this->admin, DocumentHistoryEvent::Approved);
        $this->at('2026-12-28 10:00');
        $december = $this->measure(KpiMeasure::ApprovalTurnaround, $this->admin);
        $this->assertSame(0, $december['count'], 'Neither request is counted a second time.');
        $this->assertSame(1, $december['control']['decided_late_counted_earlier']);
        $this->assertSame(2, $this->measure(KpiMeasure::ApprovalTurnaround, $this->admin, '2026-11')['count'], 'November is unchanged.');
    }

    public function test_a_purchase_manager_reads_only_own_and_other_roles_are_refused(): void
    {
        $this->at('2026-11-10 10:00');
        $this->approved();
        $this->at('2026-12-10 10:00');
        $this->workflow()->submit($this->draft([[$this->printer, 2, 4_400_000]]), $this->purchaser);
        $other = User::factory()->create(['name' => 'Boshqa Taʼminot'])->assignRole('purchase-manager');
        $measures = app(KpiMeasures::class);

        $own = collect($measures->forPerson($this->purchaser, '2026-12', $this->purchaser->id))->firstWhere('code', 'purchase_price_change');
        $this->assertNotNull($own['items'][0]['value'], 'The purchase manager sees the money of their own POs.');
        $this->assertNotEmpty($measures->forPerson($this->finance, '2026-12', $this->purchaser->id));

        foreach ([$other, $this->salesManager, $this->operator, $this->technician, $this->courier] as $viewer) {
            try {
                $measures->forPerson($viewer, '2026-12', $this->purchaser->id);
                $this->fail("{$viewer->name} read the purchase manager's measures.");
            } catch (AuthorizationException) {
            }

            $this->actingAs($viewer)->get(route('crm.kpi.person', ['user' => $this->purchaser->id]))->assertForbidden();
            $this->assertSame([], collect(app(KpiScoring::class)->reportFor($viewer, '2026-12')['people'])->where('user_id', $this->purchaser->id)->all());
        }

        // The investment tag never appears on a KPI item.
        $this->assertStringNotContainsString('investment_agreement', json_encode($own['items']));
    }

    public function test_every_new_measure_renders_its_list_and_the_later_lines_are_gone(): void
    {
        $this->at('2026-11-10 10:00');
        $this->approved();
        $this->at('2026-12-07 09:00');
        $po = $this->approved();
        $po->forceFill(['expected_at_approval' => '2026-12-08'])->save();
        $this->postedReceipt($po, '2026-12-08 10:00', 2);
        $this->workflow()->submit($this->draft([[$this->printer, 2, 4_400_000]]), $this->purchaser);
        $order = Order::factory()->create(['status' => OrderStatus::Accepted]);
        $line = OrderItem::factory()->create(['order_id' => $order->id, 'is_backorder' => true]);
        $this->history($order, 'new', 'accepted', '2026-12-07 09:00', $this->operator);
        $covering = $this->draft([[$this->labels, 1, 100_000]]);
        $covering->items()->first()->forceFill(['order_item_id' => $line->id])->save();
        $this->workflow()->submit($covering->fresh(), $this->purchaser);
        $invoice = SupplierInvoice::factory()->approved()->create(['company_id' => $this->supplier->id]);
        $this->history($invoice, 'new', 'needs_review', '2026-12-07 09:00', null);
        $this->history($invoice, 'needs_review', 'matched', '2026-12-07 15:00', $this->purchaser);
        $this->history($invoice, 'matched', 'approved', '2026-12-08 10:00', $this->finance, DocumentHistoryEvent::Approved);
        $big = $this->draft([[$this->printer, 3, 5_000_000]]);
        $this->history($big, 'draft', 'pending_approval', '2026-12-07 09:00', $this->purchaser, DocumentHistoryEvent::SubmittedForApproval);
        $this->history($big, 'pending_approval', 'approved', '2026-12-07 12:00', $this->secondAdmin, DocumentHistoryEvent::Approved);
        CompanyRegistration::factory()->create(['status' => RegistrationStatus::Approved, 'created_at' => self::moment('2026-12-07 09:00'), 'reviewed_at' => self::moment('2026-12-07 12:00')]);
        $this->at('2026-12-28 10:00');

        $codes = ['backorder_cover' => $this->purchaser, 'supplier_on_time' => $this->purchaser, 'receipt_first_pass' => $this->purchaser, 'purchase_price_change' => $this->purchaser,
            'supplier_invoice_review' => $this->purchaser, 'supplier_invoice_first_pass' => $this->purchaser, 'approval_turnaround' => $this->admin, 'registration_decisions' => $this->admin];

        foreach ($codes as $code => $user) {
            foreach ([[$user, route('crm.kpi', ['measure' => $code])], [$this->finance, route('crm.kpi.person', ['user' => $user->id, 'measure' => $code])]] as [$viewer, $url]) {
                $response = $this->actingAs($viewer)->get($url);
                $this->assertSame(200, $response->getStatusCode(), "{$code} for {$viewer->name}: ".mb_substr((string) ($response->exception?->getMessage() ?? ''), 0, 200));
                $response->assertSee('data-item-row', false)->assertSee('data-kpi-items="'.$code.'"', false);
            }
        }

        foreach ([$this->purchaser, $this->admin, $this->salesManager, $this->technician] as $viewer) {
            $this->actingAs($viewer)->get(route('crm.kpi'))->assertOk()->assertDontSee('data-kpi-later', false);
        }

        $this->actingAs($this->admin)->get(route('crm.kpi'))->assertSee('data-admin-info', false)->assertSee('data-kpi-measure="approval_turnaround"', false);
        $this->actingAs($this->purchaser)->get(route('crm.kpi'))->assertSee('data-kpi-measure="supplier_on_time"', false)->assertDontSee('data-kpi-total-value', false)
            // QA: a screen reader hears the measure's own unit, not "percent".
            ->assertSee('koʻpi bilan 2,0 ish kuni')->assertDontSee('koʻpi bilan 2,0 foiz')->assertSee('koʻpi bilan 8,0 ish soati');
        $this->actingAs($this->admin)->get(route('crm.kpi.team'))->assertOk()->assertSee(__('kpi_ui.team.purchase'))->assertSee(__('kpi_ui.team.admin'))->assertDontSee('data-team-later', false);
    }

    public function test_a_month_closed_before_part_4_still_renders_and_team_queries_stay_flat(): void
    {
        KpiPeriods::setStartMonth('2026-11');
        $this->at('2026-12-02 10:00');
        $november = app(KpiMonthClose::class)->close('2026-11', $this->finance);
        $snapshot = $november->snapshot;
        $snapshot['people'] = array_map(fn (array $person): array => in_array('admin', $person['roles'], true) || in_array('purchase-manager', $person['roles'], true)
            ? array_merge($person, ['measures' => []]) : $person, $snapshot['people']);
        KpiMonth::query()->where('period', '2026-11')->sole()->forceFill(['snapshot' => $snapshot])->save();

        $this->actingAs($this->purchaser)->get(route('crm.kpi', ['month' => '2026-11']))->assertOk();
        $this->actingAs($this->admin)->get(route('crm.kpi', ['month' => '2026-11']))->assertOk()->assertSee('data-admin-info', false);
        $this->actingAs($this->admin)->get(route('crm.kpi.team', ['month' => '2026-11']))->assertOk();

        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->admin)->get(route('crm.kpi.team'))->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };
        $grow = function (int $people): void {
            foreach (range(1, $people) as $index) {
                $buyer = User::factory()->create()->assignRole('purchase-manager');
                $this->workflow()->submit($this->draft([[$this->printer, 1, 4_000_000 + $index]], $buyer), $buyer);
            }
        };

        $grow(2);
        $count();
        $before = $count();
        $grow(4);
        $this->assertSame($before, $count());
    }
}
