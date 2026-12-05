<?php

namespace Tests\Feature\Kpi;

use App\Enums\AttachmentKind;
use App\Enums\DeliveryShortReason;
use App\Enums\DocumentHistoryEvent;
use App\Enums\KpiCode;
use App\Enums\KpiMeasure;
use App\Enums\OfferStatus;
use App\Enums\SupplierInvoiceStatus;
use App\Models\Attachment;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\Documents\OrderWorkflow;
use App\Services\Documents\StatusRecorder;
use App\Services\Kpi\KpiMeasures;
use App\Services\Kpi\KpiMonthClose;
use App\Services\Kpi\KpiPeriods;
use App\Services\Kpi\KpiPlans;
use App\Services\Kpi\KpiScoring;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Payments\PaymentFixtures;
use Tests\TestCase;

/**
 * S15a-2 part 2: operator O1–O4, finance F1–F6, courier D1–D4 (D2 as a plan KPI) on the part 1 framework: each
 * measure's figure and items, the target boundaries, information-only period, empty measures left out of the total,
 * team measures, the month-close snapshot, own-rows visibility and the courier's KPI link.
 */
class KpiMeasuresPart2Test extends TestCase
{
    use KpiFixtures, PaymentFixtures, RefreshDatabase;

    private User $secondOperator;

    private User $secondCourier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        $this->fakeQueueButKpi();
        $this->secondOperator = User::factory()->create(['name' => 'Ikkinchi Operator'])->assignRole('operator');
        $this->secondCourier = User::factory()->create(['name' => 'Ikkinchi Kuryer'])->assignRole('delivery');
        $this->at('2026-12-10 11:00');
    }

    private function at(string $moment): CarbonImmutable
    {
        $time = CarbonImmutable::parse($moment, config('app.timezone'));
        $this->travelTo($time);

        return $time;
    }

    /**
     * @return array<string, mixed>
     */
    private function measure(KpiMeasure $measure, User $user, string $period = '2026-12'): array
    {
        $person = collect(app(KpiScoring::class)->compute($period)['people'])->firstWhere('user_id', $user->id);

        return $person['measures'][$measure->value];
    }

    private function acceptAt(string $created, string $accepted, ?User $by = null): Order
    {
        $this->at($created);
        $order = $this->newOrder($this->annualClient, [[$this->printer, 1]]);
        $this->at($accepted);

        return app(OrderWorkflow::class)->accept($order->fresh(), $by ?? $this->operator)->fresh();
    }

    private function courierDelivery(User $courier, string $planned, string $delivered, ?DeliveryShortReason $reason = null, bool $photo = true, ?string $recipient = 'Dilshod'): Delivery
    {
        $delivery = Delivery::factory()->delivered()->create([
            'assigned_user_id' => $courier->id, 'planned_at' => $planned, 'delivered_at' => $delivered,
            'partial_reason_code' => $reason, 'recipient_name' => $recipient, 'created_by' => $this->operator->id,
        ]);
        DeliveryItem::factory()->create(['delivery_id' => $delivery->id, 'qty_accepted' => 1]);

        if ($photo) {
            Attachment::factory()->attachedTo($delivery)->create(['kind' => AttachmentKind::SignedDeliveryNote]);
        }

        return $delivery;
    }

    public function test_o1_order_processing_counts_working_hours_and_leaves_the_credit_wait_out(): void
    {
        // Monday 7 December: 09:00 → 13:00 = exactly 4 working hours (hit).
        $this->acceptAt('2026-12-07 09:00', '2026-12-07 13:00');
        // 10:00 Monday → 09:30 Tuesday = 8 h + 0,5 h (late).
        $this->acceptAt('2026-12-07 10:00', '2026-12-08 09:30');
        // Waited for a credit approval from 10:00 Monday; accepted Wednesday 10:00: 1 h counts (hit).
        $this->at('2026-12-07 09:00');
        $waited = $this->newOrder($this->annualClient, [[$this->printer, 1]]);
        $waited->forceFill(['credit_approval_requested_at' => CarbonImmutable::parse('2026-12-07 10:00', config('app.timezone'))])->save();
        $this->at('2026-12-09 10:00');
        app(OrderWorkflow::class)->accept($waited->fresh(), $this->operator);

        $result = $this->measure(KpiMeasure::OrderProcessing, $this->operator);
        $this->assertSame(3, $result['count']);
        $this->assertSame(2, $result['hits']);
        $this->assertEqualsWithDelta(200 / 3, $result['fact'], 0.001);
        $this->assertEqualsWithDelta(4.0, $result['median'], 0.001);
        $this->assertSame(['on_time', 'late', 'on_time'], array_column($result['items'], 'result'));
        $this->assertSame('hours', $result['items'][0]['value_unit']);
        $this->assertTrue($result['items'][2]['waiting_excluded']);
        $this->assertSame('info', $result['mode']);
        $this->assertSame('2027-02', $result['info_until']);
        $this->assertFalse($result['counts']);
    }

    public function test_o2_dispatch_time_from_accept_to_the_first_delivery_and_backorders_left_out(): void
    {
        $order = $this->acceptAt('2026-12-07 09:00', '2026-12-07 10:00');
        $this->at('2026-12-08 10:00');
        $this->deliver($order, $this->printer, 1);
        // The toner has no stock: a backorder line, left out.
        $backorder = $this->newOrder($this->annualClient, [[$this->toner, 1]]);
        $backorder = app(OrderWorkflow::class)->accept($backorder, $this->operator)->fresh();
        $this->deliver($backorder, $this->toner, 1);

        $result = $this->measure(KpiMeasure::DispatchTime, $this->operator);
        $this->assertSame(1, $result['count']);
        $this->assertEqualsWithDelta(100.0, $result['fact'], 0.001, '9 working hours = 1 working day: on time.');
        $this->assertSame(['backorder' => 1], $result['excluded']);
    }

    public function test_o3_delivery_accuracy_and_the_twice_the_limit_rule_on_d4(): void
    {
        $this->courierDelivery($this->courier, '2026-12-08', '2026-12-08 12:00');
        $this->courierDelivery($this->courier, '2026-12-08', '2026-12-08 13:00', DeliveryShortReason::WrongItem);
        $this->courierDelivery($this->courier, '2026-12-08', '2026-12-08 14:00', DeliveryShortReason::Damaged);
        $this->courierDelivery($this->courier, '2026-12-08', '2026-12-08 15:00', DeliveryShortReason::ClientChangedMind);

        $accuracy = $this->measure(KpiMeasure::DeliveryAccuracy, $this->operator);
        $this->assertSame(4, $accuracy['count']);
        $this->assertEqualsWithDelta(75.0, $accuracy['fact'], 0.001, 'Only the wrong item is the operator\'s miss.');

        $damage = $this->measure(KpiMeasure::DamageRate, $this->courier);
        $this->assertEqualsWithDelta(25.0, $damage['fact'], 0.001);
        $this->assertSame(0.0, $damage['score'], '25 % is far over twice the 1 % limit.');
        $this->assertSame(0.0, KpiMeasures::score(KpiMeasure::DamageRate, 2.0), 'Exactly twice the limit = 0.');
        $this->assertSame(100.0, KpiMeasures::score(KpiMeasure::DamageRate, 1.0), 'At the limit = 100.');
        $this->assertEqualsWithDelta(100.0, KpiMeasures::score(KpiMeasure::DeliveryAccuracy, 98.0), 0.0001, 'At-least target hit exactly.');
    }

    public function test_o4_website_offers_sent_within_a_working_day(): void
    {
        foreach ([['2026-12-07 10:00', '2026-12-08 09:30'], ['2026-12-07 10:00', '2026-12-08 11:00']] as [$created, $sent]) {
            $this->at($created);
            $offer = Offer::factory()->fromStorefront()->create(['company_id' => $this->annualClient->id, 'status' => OfferStatus::Draft]);
            $this->at($sent);
            app(StatusRecorder::class)->record($offer, OfferStatus::Draft, OfferStatus::Sent, $this->operator);
        }

        $result = $this->measure(KpiMeasure::WebsiteRequests, $this->operator);
        $this->assertSame(2, $result['count']);
        $this->assertSame(['on_time', 'late'], array_column($result['items'], 'result'), '8,5 h is within a working day, 10 h is not.');
    }

    public function test_f1_invoicing_speed_credits_the_issuer(): void
    {
        $order = $this->acceptAt('2026-12-07 09:00', '2026-12-07 09:30');
        $this->at('2026-12-07 10:00');
        $delivery = $this->deliver($order, $this->printer, 1);
        $this->at('2026-12-08 12:00');
        $this->issuedInvoice($delivery);

        $result = $this->measure(KpiMeasure::InvoicingSpeed, $this->finance);
        $this->assertSame(1, $result['count']);
        $this->assertSame('late', $result['items'][0]['result'], '8 + 3 = 11 working hours.');
        $this->assertSame('delivery', $result['items'][0]['source']);
    }

    public function test_f2_payment_backlog_is_a_team_count_and_zero_waiting_is_a_result(): void
    {
        $empty = $this->measure(KpiMeasure::PaymentBacklog, $this->finance);
        $this->assertSame(0.0, $empty['fact'], 'Nothing waiting = 0, not "no items".');
        $this->assertSame(100.0, $empty['score']);

        $this->at('2026-12-01 10:00');
        foreach (range(1, 6) as $n) {
            Payment::factory()->confirmed()->create(['company_id' => $this->annualClient->id, 'amount' => 1_000_000, 'unallocated_amount' => 1_000_000, 'auto_matched_at' => now()]);
        }
        // Imported yesterday: not waiting long enough yet.
        $this->at('2026-12-09 15:00');
        Payment::factory()->confirmed()->create(['company_id' => $this->annualClient->id, 'amount' => 500_000, 'unallocated_amount' => 500_000, 'auto_matched_at' => now()]);
        $this->at('2026-12-10 11:00');

        $other = User::factory()->create()->assignRole('finance');
        $result = $this->measure(KpiMeasure::PaymentBacklog, $this->finance);
        $this->assertSame(6.0, $result['fact']);
        $this->assertSame(0.0, $result['score'], '6 = twice the limit of 3.');
        $this->assertEquals(6_000_000, $result['control']['amount']);
        $this->assertTrue($result['team']);
        $this->assertSame(6.0, $this->measure(KpiMeasure::PaymentBacklog, $other)['fact'], 'The same team figure for every finance user.');
    }

    public function test_f3_company_overdue_includes_every_open_invoice(): void
    {
        $this->at('2026-11-05 10:00');
        $later = $this->acceptedOrder($this->annualClient, [[$this->printer, 1]]);
        $this->issuedInvoice($this->deliver($this->acceptedOrder($this->annualClient, [[$this->printer, 1]]), $this->printer, 1));
        $this->at('2026-12-08 10:00');
        $this->issuedInvoice($this->deliver($later, $this->printer, 1));
        $this->at('2026-12-10 11:00');

        $result = $this->measure(KpiMeasure::CompanyOverdue, $this->finance);
        $this->assertSame(2, $result['count']);
        $this->assertEqualsWithDelta(50.0, $result['fact'], 0.001);
        $this->assertSame('amount', $result['basis']);
    }

    public function test_f4_refund_turnaround_is_the_median_of_working_days(): void
    {
        foreach ([['2026-12-01 09:00', '2026-12-02 09:00'], ['2026-12-01 09:00', '2026-12-04 09:00'], ['2026-12-01 09:00', '2026-12-09 09:00']] as [$requested, $paid]) {
            $this->at($requested);
            $refund = Refund::factory()->paid()->create(['company_id' => $this->annualClient->id, 'created_by' => $this->finance->id]);
            $refund->forceFill(['paid_at' => CarbonImmutable::parse($paid, config('app.timezone'))])->save();
        }

        $this->at('2026-12-10 11:00');
        $result = $this->measure(KpiMeasure::RefundTurnaround, $this->finance);
        $this->assertSame(3, $result['count']);
        $this->assertSame('days', $result['unit']);
        $this->assertEqualsWithDelta(3.0, $result['fact'], 0.001, 'Median of 1, 3 and 6 working days.');
        $this->assertSame(100.0, $result['score'], 'At the limit.');
    }

    public function test_f5_month_close_on_time_late_or_not_yet(): void
    {
        KpiPeriods::setStartMonth('2026-11');
        $this->at('2026-12-03 10:00');
        $this->assertSame('empty', $this->measure(KpiMeasure::MonthClose, $this->finance)['mode'], 'Before the deadline (7 December) and not closed: no item yet.');

        $this->at('2026-12-08 10:00');
        $late = $this->measure(KpiMeasure::MonthClose, $this->finance);
        $this->assertSame(0.0, $late['fact']);
        $this->assertSame('open', $late['items'][0]['result']);

        app(KpiMonthClose::class)->close('2026-11', $this->admin);
        $this->assertSame('late', $this->measure(KpiMeasure::MonthClose, $this->finance)['items'][0]['result']);
    }

    public function test_f6_supplier_invoice_decisions_and_the_reopen_counterweight(): void
    {
        foreach (range(1, 3) as $n) {
            $invoice = SupplierInvoice::factory()->matched()->create(['has_exceptions' => false, 'is_prepayment' => false, 'matched_at' => CarbonImmutable::parse('2026-12-07 09:00', config('app.timezone'))]);
            $this->at('2026-12-07 15:00');
            app(StatusRecorder::class)->record($invoice, SupplierInvoiceStatus::Matched, SupplierInvoiceStatus::Approved, $this->finance, null, null, null, DocumentHistoryEvent::Approved);
        }

        $this->at('2026-12-10 11:00');
        $result = $this->measure(KpiMeasure::SupplierInvoiceApproval, $this->finance);
        $this->assertSame(3, $result['count']);
        $this->assertEqualsWithDelta(6.0, $result['fact'], 0.001);
        $this->assertSame(100.0, $result['score']);

        foreach (SupplierInvoice::all() as $invoice) {
            app(StatusRecorder::class)->record($invoice, SupplierInvoiceStatus::Approved, SupplierInvoiceStatus::Matched, $this->admin, 'Xato', null, null, DocumentHistoryEvent::Reopened);
        }

        $reopened = $this->measure(KpiMeasure::SupplierInvoiceApproval, $this->finance);
        $this->assertSame(3, $reopened['control']['reopened']);
        $this->assertSame(0.0, $reopened['score'], 'Three approvals reopened in the month: score 0.');
    }

    public function test_d1_d3_and_the_d2_plan_count_for_couriers(): void
    {
        $this->courierDelivery($this->courier, '2026-12-08', '2026-12-08 12:00');
        $this->courierDelivery($this->courier, '2026-12-08', '2026-12-09 10:00', photo: false);
        $this->courierDelivery($this->courier, '2026-12-08', '2026-12-08 16:00', recipient: null);
        $planless = $this->courierDelivery($this->courier, '2026-12-08', '2026-12-08 17:00');
        $planless->forceFill(['planned_at' => null])->save();
        $this->courierDelivery($this->secondCourier, '2026-12-08', '2026-12-08 12:00');

        $onTime = $this->measure(KpiMeasure::OnTimeDelivery, $this->courier);
        $this->assertSame(3, $onTime['count']);
        $this->assertSame(2, $onTime['hits']);
        $this->assertSame(['no_planned_date' => 1], $onTime['excluded']);

        $paperwork = $this->measure(KpiMeasure::Paperwork, $this->courier);
        $this->assertSame(4, $paperwork['count']);
        $this->assertSame(2, $paperwork['hits']);

        app(KpiPlans::class)->set($this->admin, $this->courier, KpiCode::CompletedDeliveries, '2026-12', 4, 'Reja');
        $row = collect(app(KpiScoring::class)->compute('2026-12')['people'])->firstWhere('user_id', $this->courier->id);
        $this->assertSame(4.0, $row['kpis']['completed_deliveries']['fact']);
        $this->assertSame(100.0, $row['kpis']['completed_deliveries']['score']);
        $this->assertSame('scored', $row['kpis']['completed_deliveries']['mode']);
        $this->assertEquals(0, collect(app(KpiScoring::class)->compute('2026-12')['company'])->get('fact'), 'Delivery counts never enter company revenue.');
    }

    public function test_after_the_information_period_the_role_total_spreads_an_empty_measures_weight(): void
    {
        foreach (['order_processing', 'dispatch_time', 'delivery_accuracy', 'website_requests'] as $code) {
            config(["crm.kpi.measures.{$code}.first_month" => '2026-08']);
        }

        $this->acceptAt('2026-12-07 09:00', '2026-12-07 10:00');
        $this->courierDelivery($this->courier, '2026-12-08', '2026-12-08 12:00');

        $row = collect(app(KpiScoring::class)->compute('2026-12')['people'])->firstWhere('user_id', $this->operator->id);
        $this->assertTrue($row['measures']['order_processing']['counts']);
        $this->assertTrue($row['measures']['delivery_accuracy']['counts']);
        $this->assertSame('empty', $row['measures']['dispatch_time']['mode']);
        $this->assertSame('empty', $row['measures']['website_requests']['mode']);
        // O1 30 + O3 25 count: weights 54,5 / 45,5; both 100 % → 100 (capped at 150 for O1's 111 %).
        $this->assertEqualsWithDelta(30 * 100 / 55, $row['measures']['order_processing']['weight'], 0.0001);
        $this->assertEqualsWithDelta((30 * (100 / 90 * 100) + 25 * (100 / 98 * 100)) / 55, $row['total'], 0.0001);
    }

    public function test_the_close_freezes_the_new_measures_and_each_role_reads_only_its_own(): void
    {
        KpiPeriods::setStartMonth('2026-11');
        $this->acceptAt('2026-11-09 09:00', '2026-11-09 10:00');
        $this->acceptAt('2026-11-09 09:00', '2026-11-09 10:00', $this->secondOperator);
        $own = $this->courierDelivery($this->courier, '2026-11-10', '2026-11-10 12:00');
        $theirs = $this->courierDelivery($this->secondCourier, '2026-11-10', '2026-11-10 12:00');

        $this->at('2026-12-02 10:00');
        $month = app(KpiMonthClose::class)->close('2026-11', $this->finance);
        $frozen = collect($month->snapshot['people'])->firstWhere('user_id', $this->operator->id)['measures']['order_processing'];
        $this->assertSame(1, $frozen['count']);

        $measures = app(KpiMeasures::class);
        $this->assertSame(1, collect($measures->forPerson($this->operator, '2026-11', $this->operator->id))->firstWhere('code', 'order_processing')['count']);
        $this->assertNotEmpty($measures->forPerson($this->finance, '2026-11', $this->secondOperator->id), 'Finance reads everyone.');

        foreach ([[$this->operator, $this->secondOperator], [$this->courier, $this->secondCourier], [$this->finance, $this->courier]] as [$viewer, $subject]) {
            if ($viewer->is($this->finance)) {
                continue;
            }

            try {
                $measures->forPerson($viewer, '2026-11', $subject->id);
                $this->fail("{$viewer->name} read {$subject->name}'s measures.");
            } catch (AuthorizationException) {
            }
        }

        // A courier's items link only to their own deliveries.
        $items = collect($measures->forPerson($this->courier, '2026-11', $this->courier->id))->firstWhere('code', 'on_time_delivery')['items'];
        $this->assertSame(route('crm.deliveries.show', $own), $items[0]['url']);
        $this->assertNull($measures->link([['type' => $theirs->getMorphClass(), 'id' => $theirs->id, 'number' => $theirs->number, 'client' => 'X']], $this->courier)[0]['url']);
    }

    public function test_every_measure_with_items_renders_its_list_for_the_person_and_for_admin(): void
    {
        KpiPeriods::setStartMonth('2026-11');
        // O1, O2, O3, F1, F3: an order accepted, delivered and invoiced late; a second one left open and overdue.
        $order = $this->acceptAt('2026-12-07 09:00', '2026-12-07 10:00');
        $this->at('2026-12-07 11:00');
        $delivery = $this->deliver($order, $this->printer, 1);
        $this->at('2026-12-08 15:00');
        $this->issuedInvoice($delivery);
        // O4: a website request; D1, D3, D4: courier deliveries; F2: a waiting payment; F4: a refund; F6: an approval.
        $this->at('2026-12-07 10:00');
        $offer = Offer::factory()->fromStorefront()->create(['company_id' => $this->annualClient->id, 'status' => OfferStatus::Draft]);
        $this->at('2026-12-07 12:00');
        app(StatusRecorder::class)->record($offer, OfferStatus::Draft, OfferStatus::Sent, $this->operator);
        $this->courierDelivery($this->courier, '2026-12-08', '2026-12-09 12:00', DeliveryShortReason::Damaged, photo: false);
        $this->at('2026-12-01 10:00');
        Payment::factory()->confirmed()->create(['company_id' => $this->annualClient->id, 'amount' => 1_000_000, 'unallocated_amount' => 1_000_000, 'auto_matched_at' => now()]);
        $refund = Refund::factory()->paid()->create(['company_id' => $this->annualClient->id, 'created_by' => $this->finance->id]);
        $refund->forceFill(['paid_at' => CarbonImmutable::parse('2026-12-03 10:00', config('app.timezone'))])->save();
        $invoice = SupplierInvoice::factory()->matched()->create(['has_exceptions' => false, 'is_prepayment' => false, 'matched_at' => now()]);
        $this->at('2026-12-02 10:00');
        app(StatusRecorder::class)->record($invoice, SupplierInvoiceStatus::Matched, SupplierInvoiceStatus::Approved, $this->finance, null, null, null, DocumentHistoryEvent::Approved);
        // F5: November closed late (after working day 5 of December).
        $this->at('2026-12-09 10:00');
        app(KpiMonthClose::class)->close('2026-11', $this->admin);
        $this->at('2026-12-10 11:00');

        $people = collect(app(KpiScoring::class)->compute('2026-12')['people']);
        $listed = [];

        foreach (KpiMeasure::cases() as $measure) {
            $person = $people->first(fn (array $person): bool => ($person['measures'][$measure->value]['count'] ?? 0) > 0);

            if ($person === null) {
                continue;
            }

            $listed[] = $measure->value;
            $user = User::find($person['user_id']);

            foreach ([[$user, route('crm.kpi', ['measure' => $measure->value])], [$this->admin, route('crm.kpi.person', ['user' => $user->id, 'measure' => $measure->value])]] as [$viewer, $url]) {
                $response = $this->actingAs($viewer)->get($url);
                $this->assertSame(200, $response->getStatusCode(), "{$measure->value} for {$viewer->name}: ".mb_substr((string) ($response->exception?->getMessage() ?? ''), 0, 160));
                $response->assertSee('data-item-row', false);
            }
        }

        $this->assertEqualsCanonicalizing(['order_processing', 'dispatch_time', 'delivery_accuracy', 'website_requests', 'invoicing_speed', 'payment_backlog',
            'company_overdue', 'refund_turnaround', 'month_close', 'supplier_invoice_approval', 'on_time_delivery', 'paperwork', 'damage_rate'],
            array_values(array_diff($listed, ['overdue_share', 'offer_win_rate', 'price_discipline', 'tender_win_rate',
                'repair_turnaround', 'first_time_fix', 'billing_overrides', 'pre_sale_turnaround', 'on_site_on_time'])));
    }

    public function test_new_roles_get_no_total_until_their_measures_leave_the_information_period(): void
    {
        $this->courierDelivery($this->courier, '2026-12-08', '2026-12-08 12:00');
        app(KpiPlans::class)->set($this->admin, $this->courier, KpiCode::CompletedDeliveries, '2026-12', 1, 'Reja');

        $courier = collect(app(KpiScoring::class)->compute('2026-12')['people'])->firstWhere('user_id', $this->courier->id);
        $this->assertNull($courier['total'], 'D2 alone never makes a total in the information months.');
        $this->assertSame(100.0, $courier['kpis']['completed_deliveries']['achievement'], 'D2 fact / plan / achievement still show.');
        $this->assertNull($courier['kpis']['completed_deliveries']['weight'] ?? null, 'No total, so no weight on the D2 card.');
        $this->actingAs($this->courier)->get(route('crm.kpi'))->assertOk()->assertDontSee('vazn 100')->assertDontSee('vazn 25')
            ->assertSee('ta yetkazish', false);

        foreach (['on_time_delivery', 'paperwork', 'damage_rate'] as $code) {
            config(["crm.kpi.measures.{$code}.first_month" => '2026-08']);
        }

        $courier = collect(app(KpiScoring::class)->compute('2026-12')['people'])->firstWhere('user_id', $this->courier->id);
        $this->assertNotNull($courier['total']);
        $this->assertEqualsWithDelta(25.0, $courier['kpis']['completed_deliveries']['weight'], 0.0001, 'With a total, D2 shows its real weight.');
    }

    public function test_the_ru_delivery_unit_has_three_plural_forms_and_on_time_reads_on_time(): void
    {
        app()->setLocale('ru');
        $this->assertSame('доставка', KpiCode::CompletedDeliveries->unitLabel(1));
        $this->assertSame('доставки', KpiCode::CompletedDeliveries->unitLabel(2));
        $this->assertSame('доставок', KpiCode::CompletedDeliveries->unitLabel(5));
        $this->assertSame('доставка', KpiCode::CompletedDeliveries->unitLabel(21));
        $this->assertSame('В срок', __('kpi.measure_result.on_time'));
        app()->setLocale('en');
        $this->assertSame('delivery', KpiCode::CompletedDeliveries->unitLabel(1));
        $this->assertSame('deliveries', KpiCode::CompletedDeliveries->unitLabel(3));
        $this->assertSame('On time', __('kpi.measure_result.on_time'));
    }

    public function test_f1_an_item_invoiced_after_its_month_closed_lands_in_the_issue_month_and_the_uninvoiced_are_a_control_figure(): void
    {
        KpiPeriods::setStartMonth('2026-11');
        $this->at('2026-11-27 10:00');
        $late = $this->deliver($this->acceptedOrder($this->annualClient, [[$this->printer, 1]]), $this->printer, 1);
        $this->at('2026-12-01 10:00');
        $this->assertSame(1, $this->measure(KpiMeasure::InvoicingSpeed, $this->finance, '2026-11')['control']['not_invoiced']);
        app(KpiMonthClose::class)->close('2026-11', $this->admin);

        $this->at('2026-12-04 10:00');
        $open = $this->deliver($this->acceptedOrder($this->annualClient, [[$this->printer, 1]]), $this->printer, 1);
        $this->at('2026-12-10 10:00');
        $this->issuedInvoice($late);

        $december = $this->measure(KpiMeasure::InvoicingSpeed, $this->finance);
        $this->assertSame(1, $december['count'], 'The November delivery lands in December, its issue month.');
        $this->assertSame('2026-11', $december['items'][0]['late_month']);
        $this->assertSame('late', $december['items'][0]['result']);
        $this->assertSame(1, $december['control']['not_invoiced'], 'The December delivery has no invoice yet.');
        $this->assertSame(0, collect(app(KpiScoring::class)->report('2026-11')['people'])->firstWhere('user_id', $this->finance->id)['measures']['invoicing_speed']['count'], 'The closed month never changes.');
        $this->assertNotNull($open->id);
    }

    public function test_f1_an_item_invoiced_next_month_before_the_close_stays_in_its_billable_month(): void
    {
        KpiPeriods::setStartMonth('2026-11');
        $this->at('2026-11-30 16:00');
        $delivery = $this->deliver($this->acceptedOrder($this->annualClient, [[$this->printer, 1]]), $this->printer, 1);
        $this->at('2026-12-01 10:00');
        $this->issuedInvoice($delivery);

        $november = $this->measure(KpiMeasure::InvoicingSpeed, $this->finance, '2026-11');
        $this->assertSame(1, $november['count'], 'November was still open at issue: the item counts in November.');
        $this->assertNull($november['items'][0]['late_month']);
        $this->assertSame('on_time', $november['items'][0]['result'], '2 + 1 = 3 working hours.');
        $this->assertSame(0, $november['control']['not_invoiced']);
        $this->assertSame(0, $this->measure(KpiMeasure::InvoicingSpeed, $this->finance)['count'], 'Never in two months.');

        app(KpiMonthClose::class)->close('2026-11', $this->admin);
        $this->assertSame(1, collect(app(KpiScoring::class)->report('2026-11')['people'])->firstWhere('user_id', $this->finance->id)['measures']['invoicing_speed']['count'], 'The close freezes it in November.');
        $this->assertSame(0, $this->measure(KpiMeasure::InvoicingSpeed, $this->finance)['count']);
    }

    public function test_f1_an_item_invoiced_in_the_same_month_counts_once_in_that_month(): void
    {
        $this->at('2026-12-07 10:00');
        $delivery = $this->deliver($this->acceptedOrder($this->annualClient, [[$this->printer, 1]]), $this->printer, 1);
        $this->at('2026-12-07 11:00');
        $this->issuedInvoice($delivery);

        $december = $this->measure(KpiMeasure::InvoicingSpeed, $this->finance);
        $this->assertSame(1, $december['count']);
        $this->assertNull($december['items'][0]['late_month']);
        $this->assertSame(0, $december['control']['not_invoiced']);
        $this->assertSame(0, $this->measure(KpiMeasure::InvoicingSpeed, $this->finance, '2027-01')['count']);
    }

    public function test_the_courier_layout_has_a_kpi_link_and_the_page_opens(): void
    {
        $this->actingAs($this->courier)->get(route('crm.deliveries'))->assertOk()
            ->assertSee('data-courier-kpi-nav', false)->assertSee(route('crm.kpi'), false);
        $this->actingAs($this->courier)->get(route('crm.kpi'))->assertOk()->assertSee(__('kpi_ui.names.on_time_delivery'));
    }
}
