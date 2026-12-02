<?php

namespace Tests\Feature\Kpi;

use App\Enums\KpiCode;
use App\Enums\KpiEntryKind;
use App\Enums\KpiPeriodReason;
use App\Enums\KpiTrigger;
use App\Jobs\EvaluateKpiSource;
use App\Models\ClientInvoice;
use App\Models\KpiEntry;
use App\Models\KpiMonth;
use App\Models\KpiSource;
use App\Models\Payment;
use App\Services\Documents\OrderWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Kpi\KpiMonthClose;
use App\Services\Kpi\KpiPeriods;
use App\Services\Kpi\KpiPlans;
use App\Services\Kpi\KpiScoring;
use App\Services\Payments\PaymentAllocations;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Payments\PaymentFixtures;
use Tests\TestCase;

/**
 * S15a Part A review §3.2 worked examples (case 16, D3), the closed-month guards (case 17) and the month close rules
 * (case 24: in order, after the end, once, the own-rows ban, warnings, the frozen snapshot).
 */
class KpiMonthsTest extends TestCase
{
    use KpiFixtures, PaymentFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        $this->fakeQueueButKpi();
    }

    private function at(string $moment): CarbonImmutable
    {
        $time = CarbonImmutable::parse($moment, config('app.timezone'));
        $this->travelTo($time);

        return $time;
    }

    private function closer(): KpiMonthClose
    {
        return app(KpiMonthClose::class);
    }

    /**
     * An order of one printer delivered and invoiced at $at (not paid).
     */
    private function invoicedOrder(string $at, int $qty = 1): ClientInvoice
    {
        $this->at($at);
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, $qty]]);

        return $this->issuedInvoice($this->deliver($order, $this->printer, $qty));
    }

    private function closeMonths(string ...$periods): void
    {
        foreach ($periods as $period) {
            $this->closer()->close($period, $this->finance);
        }
    }

    public function test_example_1_a_bank_date_in_an_open_month_puts_the_plus_there(): void
    {
        $invoice = $this->invoicedOrder('2026-11-25 10:00');
        $this->at('2026-12-01 09:00');
        $this->pay($invoice, bankAt: CarbonImmutable::parse('2026-11-30 15:00'));

        $entry = $this->ledger()->sole();
        $this->assertSame('2026-11', $entry->period);
        $this->assertSame(KpiPeriodReason::BankDate, $entry->reason);
        $this->assertSame('2026-11-30', $entry->bank_date->toDateString());
        $this->assertSame('2026-12-01', $entry->event_at->toDateString());
    }

    public function test_example_2_a_closed_bank_month_moves_the_plus_to_the_event_month(): void
    {
        KpiPeriods::setStartMonth('2026-11');
        $invoice = $this->invoicedOrder('2026-11-20 10:00');
        $this->at('2026-12-07 10:00');
        $this->closeMonths('2026-11');

        $this->at('2026-12-09 10:00');
        $this->pay($invoice, bankAt: CarbonImmutable::parse('2026-11-28 12:00'));

        $entry = $this->ledger()->sole();
        $this->assertSame('2026-12', $entry->period);
        $this->assertSame(KpiPeriodReason::MonthClosed, $entry->reason);
    }

    public function test_example_3_d3_a_prepayment_lands_in_the_month_of_the_invoice(): void
    {
        $this->at('2026-11-10 10:00');
        $prepayment = Payment::factory()->confirmed()->create([
            'company_id' => $this->annualClient->id, 'amount' => 6_900_000, 'unallocated_amount' => 6_900_000,
            'auto_matched_at' => now(), 'paid_at' => now(),
        ]);
        $invoice = $this->invoicedOrder('2026-12-03 10:00');

        app(PaymentAllocations::class)->allocate($prepayment, $this->finance, [$invoice->id => 6_900_000]);

        $entry = $this->ledger()->sole();
        $this->assertSame('2026-12', $entry->period, 'November is open, but the order can’t be paid before it is invoiced.');
        $this->assertSame(KpiPeriodReason::IssueDate, $entry->reason);
        $this->assertSame('2026-11-10', $entry->bank_date->toDateString());
    }

    public function test_example_4_paid_in_a_closed_month_and_completed_later_counts_in_the_event_month(): void
    {
        KpiPeriods::setStartMonth('2026-10');
        $this->at('2026-10-10 10:00');
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 2]]);
        $this->pay($this->issuedInvoice($this->deliver($order, $this->printer, 1)));
        $this->at('2026-12-02 10:00');
        $this->closeMonths('2026-10', '2026-11');

        $this->at('2026-12-20 10:00');
        app(OrderWorkflow::class)->closeRemaining($order->fresh(), $this->operator, 'Qolgani kerak emas');

        $entry = $this->ledger()->sole();
        $this->assertSame('2026-12', $entry->period);
        $this->assertSame(KpiPeriodReason::MonthClosed, $entry->reason);
        $this->assertSame(KpiTrigger::OrderDelivered, $entry->trigger);
    }

    public function test_example_5_minus_and_plus_after_a_closed_month_both_go_to_the_open_month(): void
    {
        KpiPeriods::setStartMonth('2026-11');
        $invoice = $this->invoicedOrder('2026-11-05 10:00');
        $payment = $this->pay($invoice);
        $this->at('2026-12-04 10:00');
        $this->closeMonths('2026-11');

        $this->at('2026-12-15 10:00');
        $this->removeAllocations($payment, 'Bekor qilindi');
        $this->at('2026-12-20 10:00');
        $this->pay($invoice, bankAt: CarbonImmutable::parse('2026-12-19 10:00'));

        $this->assertSame(['2026-11', '2026-12', '2026-12'], $this->ledger()->pluck('period')->all());
        $this->assertEquals([6_900_000.0, -6_900_000.0, 6_900_000.0], $this->amounts());
        $this->assertSame(KpiPeriodReason::EventMonth, $this->ledger()[1]->reason);
    }

    public function test_example_6_a_correction_while_the_plus_month_is_open_nets_out_there(): void
    {
        $invoice = $this->invoicedOrder('2026-11-20 10:00');
        $this->at('2026-12-01 10:00');
        $wrong = $this->pay($invoice, bankAt: CarbonImmutable::parse('2026-11-30 10:00'));

        $this->at('2026-12-03 10:00');
        $this->removeAllocations($wrong, 'Boshqa toʻlov');
        $this->pay($invoice, bankAt: CarbonImmutable::parse('2026-11-29 10:00'));

        $this->assertSame(['2026-11', '2026-11', '2026-11'], $this->ledger()->pluck('period')->all());
        $this->assertSame(KpiPeriodReason::PlusMonth, $this->ledger()[1]->reason);
        $this->assertEquals(6_900_000, (float) KpiEntry::query()->counted()->where('period', '2026-11')->sum('amount'));
    }

    public function test_example_7_a_minus_of_a_closed_month_plus_goes_to_the_event_month(): void
    {
        KpiPeriods::setStartMonth('2026-10');
        $invoice = $this->invoicedOrder('2026-10-10 10:00');
        $payment = $this->pay($invoice);
        $this->at('2026-11-06 10:00');
        $this->closeMonths('2026-10');

        $this->at('2026-12-02 10:00');
        $this->removeAllocations($payment, 'Qaytarish uchun');

        $minus = $this->ledger()->last();
        $this->assertSame('2026-12', $minus->period, 'November is open, but the event is in December.');
        $this->assertSame(KpiPeriodReason::EventMonth, $minus->reason);
    }

    public function test_a_live_payment_bank_dated_before_the_start_month_counts_in_the_open_month_never_as_opening(): void
    {
        KpiPeriods::setStartMonth('2026-12');
        $invoice = $this->invoicedOrder('2026-11-25 10:00');

        $this->at('2026-12-02 10:00');
        $this->pay($invoice, bankAt: CarbonImmutable::parse('2026-11-30 15:00'));

        $entry = $this->ledger()->sole();
        $this->assertSame(KpiEntryKind::FullyPaid, $entry->kind);
        $this->assertSame('2026-12', $entry->period);
        $this->assertSame(KpiPeriodReason::BeforeStart, $entry->reason);
        $this->assertSame('2026-11-30', $entry->bank_date->toDateString());
        $this->assertTrue($entry->new_client);
    }

    public function test_17_no_row_lands_in_a_closed_month_at_the_database_level(): void
    {
        KpiMonth::factory()->closed()->create(['period' => '2026-11']);

        try {
            KpiEntry::factory()->create(['period' => '2026-11']);
            $this->fail('A row was written into a closed month.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('KPI month is closed', $exception->getMessage());
        }

        KpiEntry::factory()->create(['period' => '2026-12']);
        $this->assertSame(1, KpiEntry::count());
    }

    public function test_17_the_close_counts_every_dirty_source_first(): void
    {
        $invoice = $this->invoicedOrder('2026-11-20 10:00');
        // The evaluation job is lost (queue faked): the payment's mark stays on the source.
        Queue::fake();
        $this->pay($invoice, bankAt: CarbonImmutable::parse('2026-11-25'));
        Queue::assertPushed(EvaluateKpiSource::class);
        $this->assertCount(0, $this->ledger());
        $this->assertNotNull(KpiSource::query()->sole()->dirty_at);

        $this->at('2026-12-02 10:00');
        $month = $this->closer()->close('2026-11', $this->finance);

        $this->assertSame('2026-11', $this->ledger()->sole()->period);
        $this->assertSame(KpiTrigger::Payment, $this->ledger()->sole()->trigger);
        $this->assertEquals(6_900_000, collect($month->snapshot['people'])->firstWhere('user_id', $this->salesManager->id)['kpis']['sales_revenue']['fact']);
    }

    public function test_24_months_close_in_order_after_their_end_once_and_never_by_whoever_holds_rows_there(): void
    {
        KpiPeriods::setStartMonth('2026-10');
        $this->annualClient->update(['manager_id' => $this->admin->id]);
        $invoice = $this->invoicedOrder('2026-11-10 10:00');
        $this->pay($invoice);
        $this->assertSame($this->admin->id, $this->ledger()->sole()->user_id);

        $this->at('2026-11-20 10:00');
        $this->assertSame(__('kpi.errors.not_ended', ['period' => '2026-11']), $this->closer()->refusal('2026-11', $this->finance));

        $this->at('2026-12-03 10:00');
        $this->assertSame(__('kpi.errors.close_earlier_first', ['period' => '2026-10']), $this->closer()->refusal('2026-11', $this->finance));
        $this->closeMonths('2026-10');

        // The admin holds a row in November and finance can close it too: refused.
        $this->assertSame(__('kpi.errors.own_rows'), $this->closer()->refusal('2026-11', $this->admin));
        $this->expectRefusal(fn () => $this->closer()->close('2026-11', $this->admin));

        try {
            $this->closer()->close('2026-11', $this->salesManager);
            $this->fail('A sales manager closed a month.');
        } catch (AuthorizationException) {
        }

        $month = $this->closer()->close('2026-11', $this->finance);
        $this->assertTrue($month->isClosed());
        $this->assertFalse($month->self_closed);
        $this->assertSame($this->finance->id, $month->closed_by);
        $this->expectRefusal(fn () => $this->closer()->close('2026-11', $this->finance));
    }

    public function test_24_the_only_closer_may_close_a_month_with_own_rows_and_it_is_flagged(): void
    {
        $this->annualClient->update(['manager_id' => $this->admin->id]);
        $this->pay($this->invoicedOrder('2026-11-10 10:00'));
        $this->finance->removeRole('finance');

        $this->at('2026-12-02 10:00');
        $month = $this->closer()->close('2026-11', $this->admin);

        $this->assertTrue($month->self_closed);
    }

    public function test_the_close_freezes_figures_plans_roles_ticket_mix_and_warnings(): void
    {
        KpiPeriods::setStartMonth('2026-11');
        $this->at('2026-10-20 10:00');
        app(KpiPlans::class)->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2026-11', '10 000 000');
        app(KpiPlans::class)->set($this->admin, null, KpiCode::CompanyRevenue, '2026-11', 20_000_000);
        $this->pay($this->invoicedOrder('2026-11-10 10:00'));
        // An unallocated payment bank-dated in November.
        Payment::factory()->confirmed()->create(['company_id' => $this->annualClient->id, 'amount' => 300_000, 'unallocated_amount' => 300_000, 'paid_at' => now(), 'auto_matched_at' => now()]);

        $this->at('2026-12-04 10:00');
        $warnings = $this->closer()->warnings('2026-11');
        $this->assertSame(1, $warnings['unallocated']['count']);
        $this->assertEquals(300_000, $warnings['unallocated']['amount']);
        $this->assertTrue($warnings['payments_import']['stale']);
        $this->assertContains($this->otherManager->id, array_column($warnings['no_plan'], 'user_id'));

        $month = $this->closer()->close('2026-11', $this->finance);
        $person = collect($month->snapshot['people'])->firstWhere('user_id', $this->salesManager->id);
        $this->assertSame(['sales-manager'], $person['roles']);
        $this->assertEquals(6_900_000, $person['kpis']['sales_revenue']['fact']);
        $this->assertEquals(10_000_000, $person['kpis']['sales_revenue']['plan']);
        $this->assertEquals(69.0, $person['kpis']['sales_revenue']['achievement']);
        $this->assertEquals(0.0, $person['kpis']['sales_revenue']['score'], 'Below 70 %.');
        $this->assertSame([], $month->snapshot['ticket_mix']);
        $this->assertSame(1, $month->snapshot['warnings']['unallocated']['count']);
        $this->assertEquals(20_000_000, $month->snapshot['company']['plan']);
        $this->assertSame('2026-12-07', $month->snapshot['deadline']);
        $this->assertTrue($month->snapshot['on_time']);

        // Later changes never touch the closed month: a role change, a new plan refused, the report reads the snapshot.
        $this->salesManager->syncRoles(['operator']);
        $this->expectRefusal(fn () => app(KpiPlans::class)->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2026-11', 1, 'x'));
        $report = app(KpiScoring::class)->report('2026-11');
        $this->assertTrue($report['closed']);
        $this->assertSame(['sales-manager'], collect($report['people'])->firstWhere('user_id', $this->salesManager->id)['roles']);
    }

    public function test_the_nav_badge_data_counts_ended_unclosed_months_for_closers_only(): void
    {
        KpiPeriods::setStartMonth('2026-10');
        $this->at('2026-12-09 10:00');

        $pending = $this->closer()->pending($this->finance);
        $this->assertSame(['2026-10', '2026-11'], $pending['periods']);
        $this->assertTrue($pending['late'], 'Working day 5 of December has passed.');
        $this->assertSame(0, $this->closer()->pending($this->salesManager)['count']);
        $this->assertSame('ended', KpiMonthClose::state('2026-11'));
        $this->assertSame('open', KpiMonthClose::state('2026-12'));
        $this->assertSame('closed', KpiMonthClose::state('2026-09'));
    }

    private function expectRefusal(callable $call): void
    {
        try {
            $call();
            $this->fail('Expected a refusal.');
        } catch (TransitionNotAllowed) {
            $this->addToAssertionCount(1);
        }
    }
}
