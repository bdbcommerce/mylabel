<?php

namespace Tests\Feature\Kpi;

use App\Enums\KpiCode;
use App\Enums\KpiMeasure;
use App\Models\KpiEntry;
use App\Models\KpiExportLog;
use App\Models\KpiPlan;
use App\Models\KpiPlanChange;
use App\Models\User;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Kpi\KpiExport;
use App\Services\Kpi\KpiMonthClose;
use App\Services\Kpi\KpiPeriods;
use App\Services\Kpi\KpiPlans;
use App\Services\Kpi\KpiScoring;
use App\Services\Kpi\KpiTicketMix;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Payments\PaymentFixtures;
use Tests\TestCase;

/**
 * S15a Part B data: scoring bounds (U8), weights scaled over what is scored, plans (kpi.manage, reasons after the
 * start, closed months, change log), new paying clients, visibility per role (U6) and the export of a closed month.
 */
class KpiPlansScoringTest extends TestCase
{
    use KpiFixtures, PaymentFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        $this->fakeQueueButKpi();
        $this->travelTo(CarbonImmutable::parse('2026-12-10 11:00', config('app.timezone')));
    }

    private function plans(): KpiPlans
    {
        return app(KpiPlans::class);
    }

    private function refused(callable $call, ?string $message = null): void
    {
        try {
            $call();
            $this->fail('Expected a refusal.');
        } catch (TransitionNotAllowed $exception) {
            if ($message !== null) {
                $this->assertSame($message, $exception->getMessage());
            }
        }
    }

    private function paidOrder(): void
    {
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 1]]);
        $this->pay($this->issuedInvoice($this->deliver($order, $this->printer, 1)));
    }

    public function test_scoring_bounds_69_70_150_and_above(): void
    {
        $this->assertSame(0.0, KpiScoring::score(KpiScoring::achievement(69, 100)));
        $this->assertSame(70.0, KpiScoring::score(KpiScoring::achievement(70, 100)));
        $this->assertSame(150.0, KpiScoring::score(KpiScoring::achievement(150, 100)));
        $this->assertSame(150.0, KpiScoring::score(KpiScoring::achievement(230, 100)), 'Capped at 150 %.');
        $this->assertSame(230.0, KpiScoring::achievement(230, 100), 'The real achievement stays visible.');
        $this->assertNull(KpiScoring::achievement(100, null), 'No plan, no score.');
        $this->assertNull(KpiScoring::score(KpiScoring::achievement(100, 0)));
    }

    public function test_the_total_scales_weights_over_scored_kpis_and_needs_a_plan(): void
    {
        $this->paidOrder();
        $scoring = app(KpiScoring::class);

        $person = fn (): array => collect($scoring->compute('2026-12')['people'])->firstWhere('user_id', $this->salesManager->id);
        $this->assertNull($person()['kpis']['sales_revenue']['score']);
        $this->assertNull($person()['total'], 'No plan: no score and no total.');

        // Only S1 planned: S3 (scored, no plan) has no score, so there is no total (Q1); weights still scale over S1 + S3.
        $this->plans()->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2026-12', 6_000_000, 'Boshlangʻich reja');
        $this->assertSame(115.0, $person()['kpis']['sales_revenue']['achievement']);
        $this->assertSame(115.0, $person()['kpis']['sales_revenue']['score']);
        $this->assertNull($person()['kpis']['new_paying_clients']['score']);
        $this->assertNull($person()['total']);
        $this->assertEqualsWithDelta(84.615, $person()['kpis']['sales_revenue']['weight'], 0.001);
        $this->assertSame('scored', $person()['kpis']['sales_revenue']['mode']);

        // S1 55 + S3 10 scaled to 100: one new client of a plan of 1 = 100 %.
        $this->plans()->set($this->admin, $this->salesManager, KpiCode::NewPayingClients, '2026-12', 1, 'Yangi mijozlar');
        $this->assertSame(1.0, $person()['kpis']['new_paying_clients']['fact']);
        $this->assertEqualsWithDelta(15.385, $person()['kpis']['new_paying_clients']['weight'], 0.001);
        $this->assertEqualsWithDelta((55 * 115 + 10 * 100) / 65, $person()['total'], 0.0001);
    }

    public function test_technical_service_gets_achievement_without_a_total_and_the_company_row_is_information(): void
    {
        $technician = User::factory()->create()->assignRole('technical-service');
        $this->plans()->set($this->admin, $technician, KpiCode::ServiceRevenue, '2026-12', 1_000_000, 'Reja');
        $this->plans()->set($this->admin, null, KpiCode::CompanyRevenue, '2026-12', 10_000_000, 'Reja');
        $this->paidOrder();

        $report = app(KpiScoring::class)->compute('2026-12');
        $row = collect($report['people'])->firstWhere('user_id', $technician->id);
        $this->assertSame(['service_revenue'], array_keys($row['kpis']));
        $this->assertSame(0.0, $row['kpis']['service_revenue']['achievement']);
        $this->assertSame('plain', $row['kpis']['service_revenue']['mode']);
        $this->assertNull($row['kpis']['service_revenue']['score'], 'No score for technical service until Part C2.');
        $this->assertNull($row['total']);
        $this->assertSame(69.0, $report['company']['achievement']);
        $this->assertSame('info', $report['company']['mode']);
    }

    public function test_plans_are_free_before_the_month_then_need_a_reason_and_never_touch_a_closed_month(): void
    {
        $plan = $this->plans()->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2027-01', '50 000 000');
        $this->assertEquals(50_000_000, (float) $plan->target);
        $this->assertFalse(KpiPlanChange::query()->sole()->after_start);

        $this->refused(fn () => $this->plans()->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2026-12', 1), __('kpi.errors.plan_reason_required'));
        $this->plans()->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2026-12', 40_000_000, 'Yangi mijoz qoʻshildi');
        $change = KpiPlanChange::query()->latest('id')->first();
        $this->assertTrue($change->after_start);
        $this->assertSame('Yangi mijoz qoʻshildi', $change->reason);

        $this->refused(fn () => $this->plans()->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2027-01', '12.5'), __('kpi.errors.bad_target'));
        $this->refused(fn () => $this->plans()->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2027-01', '0'), __('kpi.errors.bad_target'));
        $this->refused(fn () => $this->plans()->set($this->admin, $this->salesManager, KpiCode::NewPayingClients, '2027-01', 1000), __('kpi.errors.bad_count_target'));
        $this->refused(fn () => $this->plans()->set($this->admin, $this->salesManager, KpiCode::NewPayingClients, '2027-01', 0), __('kpi.errors.bad_count_target'));
        $this->assertEquals(999, (float) $this->plans()->set($this->admin, $this->salesManager, KpiCode::NewPayingClients, '2027-01', 999)->target);
        $this->refused(fn () => $this->plans()->set($this->admin, null, KpiCode::SalesRevenue, '2027-01', 1), __('kpi.errors.plan_needs_person'));
        $this->refused(fn () => $this->plans()->set($this->admin, $this->salesManager, KpiCode::CompanyRevenue, '2027-01', 1), __('kpi.errors.plan_company_only'));
        $this->refused(fn () => $this->plans()->set($this->admin, $this->contact, KpiCode::SalesRevenue, '2027-01', 1), __('kpi.errors.plan_not_staff'));

        try {
            $this->plans()->set($this->finance, $this->salesManager, KpiCode::SalesRevenue, '2027-01', 1);
            $this->fail('Finance set a plan.');
        } catch (AuthorizationException) {
        }

        // Removal is logged too; a closed month is refused.
        $this->plans()->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2027-01', null);
        $this->assertNull(KpiPlan::query()->where('period', '2027-01')->where('kpi_code', KpiCode::SalesRevenue)->first());
        $this->assertNull(KpiPlanChange::query()->latest('id')->first()->new_target);

        $this->travelTo(CarbonImmutable::parse('2027-01-05 10:00', config('app.timezone')));
        app(KpiMonthClose::class)->close('2026-12', $this->finance);
        $this->refused(fn () => $this->plans()->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2026-12', 1, 'x'), __('kpi.errors.month_closed', ['period' => '2026-12']));
    }

    public function test_copy_from_last_month_fills_only_missing_plans(): void
    {
        $this->plans()->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2026-12', 30_000_000, 'Reja');
        $this->plans()->set($this->admin, $this->otherManager, KpiCode::SalesRevenue, '2026-12', 20_000_000, 'Reja');
        $this->plans()->set($this->admin, null, KpiCode::CompanyRevenue, '2026-12', 90_000_000, 'Reja');
        $this->plans()->set($this->admin, $this->otherManager, KpiCode::SalesRevenue, '2027-01', 25_000_000);

        $this->assertSame(2, $this->plans()->copyFromPrevious($this->admin, '2027-01'));
        $this->assertEquals(25_000_000, (float) KpiPlan::query()->where('period', '2027-01')->where('user_id', $this->otherManager->id)->value('target'));
        $this->assertSame(3, KpiPlan::query()->where('period', '2027-01')->count());
    }

    public function test_a_new_paying_client_belongs_to_the_first_order_and_survives_an_unpost_and_re_post_in_an_open_month(): void
    {
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 1]]);
        $payment = $this->pay($this->issuedInvoice($this->deliver($order, $this->printer, 1)));
        $scoring = app(KpiScoring::class);
        $this->assertSame([$this->salesManager->id => [$this->annualClient->id]], $scoring->newPayingClients('2026-12'));

        // 1C unposts (here: finance removes) the only payment: the order has no counted money, the company stops counting.
        $this->removeAllocations($payment);
        $this->assertSame([], $scoring->newPayingClients('2026-12'));

        // Re-posted: the same first order has counted money again, so the company counts once (note 2026-12-03).
        $this->pay($order->clientInvoices()->first());
        $this->assertSame([$this->salesManager->id => [$this->annualClient->id]], $scoring->newPayingClients('2026-12'));
        $this->assertFalse($this->ledger()->last()->new_client, 'The flag stays on the first row only.');

        // A second order of the same client never makes it new again.
        $this->pay($this->issuedInvoice($this->deliver($this->acceptedOrder($this->annualClient, [[$this->printer, 1]]), $this->printer, 1)));
        $this->assertSame([$this->salesManager->id => [$this->annualClient->id]], $scoring->newPayingClients('2026-12'));
    }

    public function test_a_first_order_reversed_before_its_month_closed_counts_in_the_re_payment_month(): void
    {
        KpiPeriods::setStartMonth('2026-11');
        $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', config('app.timezone')));
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 1]]);
        $payment = $this->pay($this->issuedInvoice($this->deliver($order, $this->printer, 1)));
        $this->removeAllocations($payment);

        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', config('app.timezone')));
        $november = app(KpiMonthClose::class)->close('2026-11', $this->finance);
        $this->assertSame([], collect($november->snapshot['people'])->firstWhere('user_id', $this->salesManager->id)['new_client_ids']);

        $this->pay($order->clientInvoices()->first());

        $scoring = app(KpiScoring::class);
        $this->assertSame([$this->salesManager->id => [$this->annualClient->id]], $scoring->newPayingClients('2026-12'));
        $this->assertSame([], collect($scoring->report('2026-11')['people'])->firstWhere('user_id', $this->salesManager->id)['new_client_ids'], 'The closed month never changes.');
    }

    public function test_a_first_order_counted_in_a_closed_month_is_not_counted_again_after_a_re_payment(): void
    {
        KpiPeriods::setStartMonth('2026-11');
        $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', config('app.timezone')));
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 1]]);
        $payment = $this->pay($this->issuedInvoice($this->deliver($order, $this->printer, 1)));

        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', config('app.timezone')));
        app(KpiMonthClose::class)->close('2026-11', $this->finance);
        $this->removeAllocations($payment);
        $this->pay($order->clientInvoices()->first());

        $this->assertSame([], app(KpiScoring::class)->newPayingClients('2026-12'));
    }

    public function test_each_role_reads_only_its_own_kpi_data_admin_and_finance_read_everything(): void
    {
        $this->paidOrder();
        $this->plans()->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2026-12', 10_000_000, 'Reja');
        $this->plans()->set($this->admin, $this->otherManager, KpiCode::SalesRevenue, '2026-12', 10_000_000, 'Reja');
        $scoring = app(KpiScoring::class);

        foreach ([$this->admin, $this->finance] as $viewer) {
            $this->assertSame(1, KpiEntry::query()->visibleTo($viewer)->count());
            $this->assertSame(2, KpiPlan::query()->visibleTo($viewer)->count());
            $this->assertNotNull($scoring->reportFor($viewer, '2026-12')['company']);
            $this->assertIsArray(app(KpiTicketMix::class)->forPeriod('2026-12', $viewer));
        }

        $this->assertSame(1, KpiEntry::query()->visibleTo($this->salesManager)->count());
        $this->assertSame(0, KpiEntry::query()->visibleTo($this->otherManager)->count());
        $this->assertSame([$this->otherManager->id], KpiPlan::query()->visibleTo($this->otherManager)->pluck('user_id')->all());
        $this->assertSame([$this->otherManager->id], KpiPlanChange::query()->visibleTo($this->otherManager)->pluck('user_id')->unique()->values()->all());

        $own = $scoring->reportFor($this->otherManager, '2026-12');
        $this->assertNull($own['company']);
        $this->assertSame([$this->otherManager->id], array_column($own['people'], 'user_id'));

        $this->assertTrue($this->salesManager->can('view', KpiEntry::query()->first()));
        $this->assertFalse($this->otherManager->can('view', KpiEntry::query()->first()));
        $this->assertFalse($this->admin->can('update', KpiEntry::query()->first()));

        $noKpi = User::factory()->create()->assignRole('customer');
        $this->assertSame(0, KpiEntry::query()->visibleTo($noKpi)->count());
        $this->assertSame([], $scoring->reportFor($noKpi, '2026-12')['people']);

        foreach ([$this->salesManager, $this->operator, $this->courier] as $viewer) {
            try {
                app(KpiTicketMix::class)->forPeriod('2026-12', $viewer);
                $this->fail('Ticket mix for '.$viewer->name);
            } catch (AuthorizationException) {
            }
        }
    }

    public function test_the_export_of_a_closed_month_has_a_summary_and_a_ledger_sheet_and_is_logged(): void
    {
        $this->plans()->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2026-12', 6_000_000, 'Reja');
        $this->plans()->set($this->admin, $this->salesManager, KpiCode::NewPayingClients, '2026-12', 1, 'Reja');
        $this->paidOrder();
        $export = app(KpiExport::class);

        $this->refused(fn () => $export->summary('2026-12', $this->finance), __('kpi.errors.export_open_month', ['period' => '2026-12']));

        $this->travelTo(CarbonImmutable::parse('2027-01-04 10:00', config('app.timezone')));
        app(KpiMonthClose::class)->close('2026-12', $this->finance);

        $summary = $export->summary('2026-12', $this->finance);
        $this->assertSame([__('kpi.export.month'), __('kpi.export.person')], array_slice($summary[0], 0, 2));
        $this->assertCount(20 + count(KpiMeasure::cases()) * 4 + 4, $summary[0], '20 v1 columns + 4 per measure + the D2 plan columns (S15a-2).');
        $this->assertSame(__('kpi.export.status'), $summary[0][19]);
        $row = collect($summary)->first(fn (array $row): bool => $row[1] === 'Aziza Karimova');
        $this->assertSame('2026-12', $row[0]);
        $this->assertSame(['6900000', '6000000', '115,0', '115,0'], array_slice($row, 3, 4), 'Whole money, one decimal with a comma.');
        $this->assertSame('112,7', $row[15]);
        $this->assertSame(['1', '1', '100,0', '100,0'], array_slice($row, 7, 4));
        $this->assertSame(__('crm.roles.sales-manager'), $row[2]);
        $this->assertSame(__('kpi.export.status_scored'), $row[19]);

        $ledger = $export->ledger('2026-12', $this->finance);
        $this->assertCount(2, $ledger);
        $this->assertSame('Aziza Karimova', $ledger[1][2]);
        $this->assertSame('6900000', $ledger[1][5]);
        $this->assertNotNull($ledger[1][18], 'The paying invoice number.');

        $files = $export->files('2026-12', $this->admin);
        $this->assertStringStartsWith("\u{FEFF}".__('kpi.export.month').';'.__('kpi.export.person').';'.__('kpi.export.role').';', $files['summary'], 'Semicolon separated (K18).');
        $this->assertStringContainsString("\r\n", $files['ledger']);
        $this->assertStringContainsString('Aziza Karimova', $files['ledger']);
        $this->assertSame(['summary', 'ledger'], KpiExportLog::query()->orderBy('id')->pluck('file')->all());
        $this->assertSame($this->admin->id, KpiExportLog::query()->first()->user_id);

        try {
            $export->summary('2026-12', $this->salesManager);
            $this->fail('A sales manager exported the month.');
        } catch (AuthorizationException) {
        }
    }
}
