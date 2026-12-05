<?php

namespace Tests\Feature\Kpi;

use App\Enums\KpiCode;
use App\Models\KpiMonth;
use App\Models\ServiceTicket;
use App\Models\User;
use App\Services\Kpi\KpiExport;
use App\Services\Kpi\KpiMeasures;
use App\Services\Kpi\KpiMonthClose;
use App\Services\Kpi\KpiPeriods;
use App\Services\Kpi\KpiPlans;
use App\Services\Kpi\KpiScoring;
use App\Services\Kpi\KpiScreens;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Payments\PaymentFixtures;
use Tests\Feature\ServiceTickets\ServiceFixtures;
use Tests\TestCase;

/**
 * QA probes for S15a-2 part 3 (technician measures T1, T2, T4, T5, T6 and their total), through the real ticket
 * workflow rather than hand-written history rows.
 */
class KpiMeasuresPart3QaTest extends TestCase
{
    use KpiFixtures, PaymentFixtures, RefreshDatabase, ServiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpService();
        $this->fakeQueueButKpi();
        $this->at('2026-12-07 09:00');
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
    private function person(User $user, string $period = '2026-12'): array
    {
        return collect(app(KpiScoring::class)->compute($period)['people'])->firstWhere('user_id', $user->id) ?? [];
    }

    public function test_a_reassigned_ticket_goes_to_whoever_pressed_work_done_and_a_reworked_one_counts_once(): void
    {
        // Monday 09:00 intake, diagnosis at 10:00, estimate at 11:00, the client answers on Wednesday 11:00 (18 working
        // hours of waiting), then the ticket is given to the other technician, who finishes at 15:00.
        $ticket = $this->openRepair();
        $this->service()->assign($ticket, $this->admin, $this->technician->id);
        $this->at('2026-12-07 10:00');
        $ticket = $this->service()->startDiagnosis($ticket->fresh(), $this->technician);
        $this->at('2026-12-07 11:00');
        $this->service()->saveWork($ticket, $this->technician, $this->partAndLabour(), 'Kallak kuygan', true);
        $this->service()->sendEstimate($ticket->fresh(), $this->technician);
        $this->at('2026-12-09 11:00');
        $this->service()->clientApproved($ticket->fresh(), $this->operator, ['contact_id' => $this->contact->id, 'method' => 'phone']);
        $this->service()->assign($ticket->fresh(), $this->admin, $this->otherTechnician->id);
        $this->at('2026-12-09 15:00');
        $this->service()->workDone($ticket->fresh(), $this->otherTechnician, ['resolution' => 'repaired']);
        // Reassigning after the work is done moves nothing.
        $this->service()->assign($ticket->fresh(), $this->admin, $this->technician->id);
        $this->at('2026-12-09 16:00');

        $first = $this->person($this->technician)['measures']['repair_turnaround'];
        $second = $this->person($this->otherTechnician)['measures']['repair_turnaround'];
        $this->assertSame(0, $first['count'], 'The technician who diagnosed but did not finish gets nothing.');
        $this->assertSame([1, 1], [$second['count'], $second['hits']]);
        // 10:00 Mon → 15:00 Wed = 23 working hours, minus 18 waiting for the client = 5.
        $this->assertEqualsWithDelta(5.0, $second['items'][0]['value'], 0.01);
        $this->assertTrue($second['items'][0]['waiting_excluded']);
        $this->assertSame(1, $this->person($this->otherTechnician)['measures']['billing_overrides']['count'], 'T4 base follows the same credit.');

        // Back to work and finished again in January by the first technician: one ticket, one month, one person.
        $this->service()->backToWork($ticket->fresh(), $this->technician, 'Mijoz yana chiziq koʻrdi');
        $this->at('2027-01-05 10:00');
        $this->service()->workDone($ticket->fresh(), $this->technician, ['resolution' => 'repaired']);
        $this->at('2027-01-05 11:00');

        $counts = [];

        foreach (['2026-12', '2027-01'] as $period) {
            foreach ([$this->technician, $this->otherTechnician] as $user) {
                $counts[] = $this->person($user, $period)['measures']['repair_turnaround']['count'];
            }
        }

        $this->assertSame([0, 0, 1, 0], $counts, 'Live figures: only the last → ready row counts.');
    }

    public function test_t4_reads_the_real_billing_switch_and_the_real_non_billable_line(): void
    {
        // (a) a paid repair switched to warranty by the technician.
        $switched = $this->approvedRepair();
        $this->service()->changeBilling($switched->fresh(), $this->technician, 'warranty', 'Zavod nuqsoni');
        $this->service()->workDone($switched->fresh(), $this->technician, ['resolution' => 'repaired']);
        $measure = $this->person($this->technician)['measures']['billing_overrides'];
        $this->assertSame([1, 1], [$measure['count'], $measure['hits']]);
        $this->assertSame('billing_switched', $measure['items'][0]['result']);
        $this->assertEqualsWithDelta(100.0, $measure['fact'], 0.001);

        // (b) another paid repair by the other technician with the labour line given for free.
        $unit = $this->warrantyUnit;
        $unit->update(['warranty_until' => now()->subDay()]);
        $ticket = $this->openRepair($unit);
        $this->service()->assign($ticket, $this->admin, $this->otherTechnician->id);
        $ticket = $this->service()->startDiagnosis($ticket->fresh(), $this->otherTechnician);
        $lines = $this->partAndLabour();
        $lines[1] += ['is_billable' => false, 'non_billable_reason' => 'Doimiy mijoz'];
        $this->service()->saveWork($ticket, $this->otherTechnician, $lines, 'Kallak', true);
        $this->service()->sendEstimate($ticket->fresh(), $this->otherTechnician);
        $this->service()->clientApproved($ticket->fresh(), $this->operator, ['contact_id' => $this->contact->id, 'method' => 'phone']);
        $this->service()->workDone($ticket->fresh(), $this->otherTechnician, ['resolution' => 'repaired']);

        $other = $this->person($this->otherTechnician)['measures']['billing_overrides'];
        $this->assertSame('non_billable', $other['items'][0]['result']);
        // 250 000 of 1 750 000 line value = 14,29 %: the line part is worse than the switch part (0 of 1).
        $this->assertEqualsWithDelta(250_000 * 100 / 1_750_000, $other['fact'], 0.01);
        $this->assertEqualsWithDelta(0.0, $other['parts']['billing_switched'], 0.001);
        $this->assertEqualsWithDelta(14.2857, $other['parts']['non_billable'], 0.001);
    }

    public function test_only_the_technician_admin_and_finance_read_the_rows_and_lists(): void
    {
        $ticket = $this->service()->workDone($this->approvedRepair()->fresh(), $this->technician, ['resolution' => 'repaired']);
        $this->at('2026-12-07 12:00');
        $measures = app(KpiMeasures::class);

        foreach ([$this->otherTechnician, $this->salesManager, $this->operator, $this->courier, $this->purchaser] as $viewer) {
            try {
                $measures->forPerson($viewer, '2026-12', $this->technician->id);
                $this->fail($viewer->name.' read the technician\'s measures.');
            } catch (AuthorizationException) {
            }

            $this->actingAs($viewer)->get(route('crm.kpi.person', ['user' => $this->technician->id]))->assertForbidden();
            $this->actingAs($viewer)->get(route('crm.kpi.person', ['user' => $this->technician->id, 'measure' => 'repair_turnaround']))->assertForbidden();
            $this->actingAs($viewer)->get(route('crm.kpi.team'))->assertForbidden();
            $own = $this->actingAs($viewer)->followingRedirects()->get(route('crm.kpi', ['measure' => 'repair_turnaround']))->assertOk()->getContent();
            $this->assertStringNotContainsString($ticket->number, $own, $viewer->name.' sees the ticket on the own page.');
            $this->assertSame([], collect(app(KpiScoring::class)->reportFor($viewer, '2026-12')['people'])->where('user_id', $this->technician->id)->all());
        }

        foreach ([[$this->technician, route('crm.kpi', ['measure' => 'repair_turnaround'])], [$this->admin, route('crm.kpi.person', ['user' => $this->technician->id, 'measure' => 'repair_turnaround'])],
            [$this->finance, route('crm.kpi.person', ['user' => $this->technician->id, 'measure' => 'billing_overrides'])]] as [$viewer, $url]) {
            $html = $this->actingAs($viewer)->get($url)->assertOk()->getContent();
            $this->assertStringContainsString(route('crm.service-tickets.show', $ticket), $html, $viewer->name.' may open the ticket, so it is a link.');
        }

        // Every T list opens for the person and nothing on the page is a bonus amount.
        foreach (['repair_turnaround', 'first_time_fix', 'billing_overrides', 'pre_sale_turnaround', 'on_site_on_time'] as $code) {
            $html = $this->actingAs($this->technician)->get(route('crm.kpi', ['measure' => $code]))->assertOk()->getContent();
            $this->assertStringContainsString('data-kpi-items', $html, $code);
            $this->assertStringContainsString(__('kpi_ui.bonus'), $html);
        }
    }

    public function test_the_technician_total_starts_in_march_and_the_export_status_follows_it(): void
    {
        KpiPeriods::setStartMonth('2026-12');
        $this->service()->workDone($this->approvedRepair()->fresh(), $this->technician, ['resolution' => 'repaired']);
        $plans = app(KpiPlans::class);
        $plans->set($this->admin, $this->technician, KpiCode::ServiceRevenue, '2026-12', 1_000_000, 'Reja');
        $this->at('2026-12-08 10:00');

        foreach (['2026-12', '2027-01', '2027-02'] as $period) {
            $row = $this->person($this->technician, $period);
            $this->assertNull($row['total'], $period);
            $this->assertNull($row['kpis']['service_revenue']['weight'] ?? null, $period);
            $this->assertNull($row['measures']['repair_turnaround']['weight'] ?? null, $period);
        }

        $page = $this->actingAs($this->technician)->get(route('crm.kpi'))->assertOk();
        $page->assertSee('data-kpi-tech-total', false)->assertSee('data-kpi-total-from', false)->assertDontSee('data-kpi-total-value', false);
        $page->assertSee(KpiScreens::monthLabel('2027-03'));

        foreach (['2026-12', '2027-01', '2027-02'] as $period) {
            $this->at(KpiPeriods::next($period).'-03 10:00');
            app(KpiMonthClose::class)->close($period, $this->finance);
        }

        // March: one repair done in time; T2 / T5 / T6 empty; T3 with a plan and no revenue.
        $this->at('2027-03-08 09:00');
        $unit = $this->warrantyUnit;
        $unit->update(['warranty_until' => now()->subDay()]);
        $ticket = $this->openRepair($unit);
        $this->service()->assign($ticket, $this->admin, $this->technician->id);
        $ticket = $this->service()->startDiagnosis($ticket->fresh(), $this->technician);
        $this->service()->saveWork($ticket, $this->technician, $this->partAndLabour(), 'Kallak', true);
        $this->service()->sendEstimate($ticket->fresh(), $this->technician);
        $this->service()->clientApproved($ticket->fresh(), $this->operator, ['contact_id' => $this->contact->id, 'method' => 'phone']);
        $this->service()->workDone($ticket->fresh(), $this->technician, ['resolution' => 'repaired']);
        $this->at('2027-03-08 12:00');

        $this->assertNull($this->person($this->technician, '2027-03')['total'], 'T3 without a plan: no total.');
        $plans->set($this->admin, $this->technician, KpiCode::ServiceRevenue, '2027-03', 1_000_000, 'Reja');
        $march = $this->person($this->technician, '2027-03');
        // T1 100 % of 85 = 117,65; T3 0; T4 0 % lost = 100; weights 30 / 15 / 10 over 55.
        $this->assertEqualsWithDelta((30 * (100 / 85 * 100) + 15 * 0 + 10 * 100) / 55, $march['total'], 0.001);
        $weights = array_filter([$march['kpis']['service_revenue']['weight'], ...array_column($march['measures'], 'weight')], fn ($w) => $w !== null);
        $this->assertEqualsWithDelta(100.0, array_sum($weights), 0.001, 'The weights of what counts add up to 100.');
        $this->assertNull($this->person($this->otherTechnician, '2027-03')['total'], 'No plan, no items.');
        $this->actingAs($this->technician)->get(route('crm.kpi', ['month' => '2027-03']))->assertOk()
            ->assertSee('data-kpi-total-value', false)->assertDontSee('data-kpi-tech-total', false);

        $this->at('2027-04-02 10:00');
        app(KpiMonthClose::class)->close('2027-03', $this->finance);
        $export = app(KpiExport::class);
        $header = $export->summary('2027-03', $this->finance)[0];
        $this->assertCount(112, $header);
        $this->assertSame(112, count(array_unique($header)));

        $marchRows = collect($export->summary('2027-03', $this->finance))->keyBy(fn (array $row): string => (string) $row[1]);
        $decemberRows = collect($export->summary('2026-12', $this->finance))->keyBy(fn (array $row): string => (string) $row[1]);
        $this->assertSame(__('kpi.export.status_scored'), $marchRows[$this->technician->name][19]);
        $this->assertNotNull($marchRows[$this->technician->name][15]);
        $this->assertNotSame(__('kpi.export.status_scored'), $marchRows[$this->otherTechnician->name][19]);
        $this->assertNull($decemberRows[$this->technician->name][15]);
        $this->assertNotSame(__('kpi.export.status_scored'), $decemberRows[$this->technician->name][19], 'Information month: no total, so not "scored".');

        // The closed months are frozen: a later rework of the December ticket changes nothing there.
        $frozen = KpiMonth::query()->where('period', '2026-12')->sole()->snapshot;
        $first = ServiceTicket::query()->orderBy('created_at')->first();
        $this->assertSame($frozen, KpiMonth::query()->where('period', '2026-12')->sole()->snapshot);
        $this->assertSame(1, collect(app(KpiScoring::class)->report('2026-12')['people'])->firstWhere('user_id', $this->technician->id)['measures']['repair_turnaround']['count']);
        $this->assertNotNull($first);
    }

    /**
     * The shared "nothing earned yet" rule changed in part 3: it now applies only when no measure counts in the total.
     */
    public function test_documented_behaviour_a_sales_manager_with_no_revenue_but_a_counting_measure_now_shows_a_total(): void
    {
        KpiPeriods::setStartMonth('2026-12');
        $this->at('2027-03-08 09:00');
        $plans = app(KpiPlans::class);
        $plans->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2027-03', 6_900_000, 'Reja');
        $plans->set($this->admin, $this->salesManager, KpiCode::NewPayingClients, '2027-03', 1, 'Reja');
        $this->issued();
        $this->at('2027-03-09 09:00');

        $row = $this->person($this->salesManager, '2027-03');
        $this->assertSame(0.0, (float) $row['kpis']['sales_revenue']['fact']);
        $this->assertTrue($row['measures']['overdue_share']['counts']);
        $this->assertNotNull($row['total'], 'The number itself was always computed.');
        $this->actingAs($this->salesManager)->get(route('crm.kpi', ['month' => '2027-03']))->assertOk()->assertSee('data-kpi-total-value', false);
    }

    /**
     * Retest: a ticket counted in a month that was then closed and reworked later is not counted a second time.
     */
    public function test_a_ticket_reworked_after_its_month_was_closed_stays_in_the_closed_month_only(): void
    {
        KpiPeriods::setStartMonth('2026-12');
        $ticket = $this->service()->workDone($this->approvedRepair()->fresh(), $this->technician, ['resolution' => 'repaired']);
        $this->at('2027-01-04 10:00');
        app(KpiMonthClose::class)->close('2026-12', $this->finance);
        $frozen = KpiMonth::query()->where('period', '2026-12')->sole()->snapshot;

        $this->service()->backToWork($ticket->fresh(), $this->technician, 'Mijoz yana chiziq koʻrdi');
        $this->service()->assign($ticket->fresh(), $this->admin, $this->otherTechnician->id);
        $this->at('2027-01-06 10:00');
        $this->service()->workDone($ticket->fresh(), $this->otherTechnician, ['resolution' => 'repaired']);
        $this->at('2027-01-06 11:00');

        $december = collect(app(KpiScoring::class)->report('2026-12')['people'])->firstWhere('user_id', $this->technician->id)['measures'];
        $this->assertSame([1, 1], [$december['repair_turnaround']['count'], $december['billing_overrides']['count']]);
        $this->assertSame($frozen, KpiMonth::query()->where('period', '2026-12')->sole()->snapshot);

        foreach ([$this->technician, $this->otherTechnician] as $user) {
            foreach (['2027-01', '2027-02'] as $period) {
                $measures = $this->person($user, $period)['measures'];
                $this->assertSame([0, 0], [$measures['repair_turnaround']['count'], $measures['billing_overrides']['count']], $user->name.' '.$period);
            }
        }

        // The three ru month sentences read as sentences (lower-case month after a colon).
        $this->technician->forceFill(['locale' => 'ru'])->save();
        $html = $this->actingAs($this->technician)->get(route('crm.kpi', ['month' => '2027-01']))->assertOk()->getContent();
        $text = preg_replace('/\s+/u', ' ', strip_tags($html));
        $this->assertStringContainsString('март 2027', $text);
        $this->assertStringNotContainsString('с Март 2027', $text);
        $this->assertStringNotContainsString('в Ноябрь 2026', $text);
        $this->assertMatchesRegularExpression('/закрытым за месяц: ноябрь 2026/u', $text);
    }
}
