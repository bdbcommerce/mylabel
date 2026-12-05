<?php

namespace Tests\Feature\Kpi;

use App\Enums\DocumentHistoryEvent;
use App\Enums\KpiCode;
use App\Enums\KpiMeasure;
use App\Enums\ServiceBilling;
use App\Enums\ServiceResolution;
use App\Enums\ServiceTicketStatus;
use App\Enums\ServiceTicketType;
use App\Models\DocumentStatusHistory;
use App\Models\Equipment;
use App\Models\KpiMonth;
use App\Models\ServiceTicket;
use App\Models\ServiceTicketItem;
use App\Models\User;
use App\Services\Kpi\KpiExport;
use App\Services\Kpi\KpiMeasures;
use App\Services\Kpi\KpiMonthClose;
use App\Services\Kpi\KpiPeriods;
use App\Services\Kpi\KpiPlans;
use App\Services\Kpi\KpiScoring;
use App\Services\Kpi\KpiScreens;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * S15a-2 part 3: technical service T1 repair turnaround, T2 first-time fix, T4 lost billing, T5 pre-sale test
 * turnaround, T6 on-site visits on time (addendum §1) and the technicians' total (T1 30 / T2 25 / T3 15 / T4 10 /
 * T5 10 / T6 10, only once T1 and T2 are scored). Every ticket is credited to the user of its last → ready row.
 */
class KpiMeasuresPart3Test extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $tech;

    private User $otherTech;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create(['name' => 'Rustam Admin'])->assignRole('admin');
        $this->tech = User::factory()->create(['name' => 'Sardor Texnik'])->assignRole('technical-service');
        $this->otherTech = User::factory()->create(['name' => 'Bobur Texnik'])->assignRole('technical-service');
        $this->at('2026-12-28 11:00');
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
     * A ticket with its status rows: $steps = [to status, at, user?, event?, meta?] in order (the first from = null).
     *
     * @param  list<array{0: ServiceTicketStatus, 1: string, 2?: ?User, 3?: ?DocumentHistoryEvent, 4?: ?array<string, mixed>}>  $steps
     * @param  array<string, mixed>  $attributes
     */
    private function ticket(string $created, array $steps, array $attributes = []): ServiceTicket
    {
        $factory = ServiceTicket::factory();
        $factory = match ($attributes['type'] ?? ServiceTicketType::Repair) {
            ServiceTicketType::OnSite => $factory->onSite(),
            ServiceTicketType::PreSale => $factory->preSale(),
            default => $factory,
        };
        $last = end($steps)[0];
        $ticket = $factory->create(array_merge([
            'status' => $last, 'created_at' => self::moment($created), 'technician_id' => $this->tech->id,
            'resolution' => $last === ServiceTicketStatus::Ready || $last === ServiceTicketStatus::Closed ? ServiceResolution::Repaired : null,
        ], $attributes));
        $from = null;
        $this->row($ticket, null, ServiceTicketStatus::New, $created, $this->admin);

        foreach ($steps as $step) {
            [$to, $at] = $step;
            $this->row($ticket, $from ?? ServiceTicketStatus::New, $to, $at, $step[2] ?? $this->tech, $step[3] ?? null, $step[4] ?? null);
            $from = $to;
        }

        return $ticket;
    }

    private function row(ServiceTicket $ticket, ?ServiceTicketStatus $from, ServiceTicketStatus $to, string $at, ?User $user, ?DocumentHistoryEvent $event = null, ?array $meta = null): void
    {
        DocumentStatusHistory::query()->create([
            'documentable_type' => $ticket->getMorphClass(), 'documentable_id' => $ticket->id,
            'from_status' => $from?->value, 'to_status' => $to->value, 'event' => $event, 'user_id' => $user?->id,
            'meta' => $meta, 'created_at' => self::moment($at),
        ]);
    }

    private function event(ServiceTicket $ticket, DocumentHistoryEvent $event, string $at, ?array $meta = null): void
    {
        $status = $ticket->status;
        $this->row($ticket, $status, $status, $at, $this->tech, $event, $meta);
    }

    /**
     * @return array<string, mixed>
     */
    private function measure(KpiMeasure $measure, User $user, string $period = '2026-12'): array
    {
        return collect(app(KpiScoring::class)->compute($period)['people'])->firstWhere('user_id', $user->id)['measures'][$measure->value];
    }

    private function scoreAllFrom(string $first = '2026-08'): void
    {
        foreach (['repair_turnaround', 'first_time_fix', 'billing_overrides', 'pre_sale_turnaround', 'on_site_on_time'] as $code) {
            config(["crm.kpi.measures.{$code}.first_month" => $first]);
        }
    }

    public function test_t1_counts_working_hours_from_diagnosis_minus_waiting_and_credits_the_ready_row(): void
    {
        // Exactly 27 working hours (Mon 09:00 → Wed 18:00): on time. Created the Friday before: the personal clock
        // starts at new → diagnosing.
        $exact = $this->ticket('2026-12-04 10:00', [[ServiceTicketStatus::Diagnosing, '2026-12-07 09:00'], [ServiceTicketStatus::InProgress, '2026-12-07 12:00'], [ServiceTicketStatus::Ready, '2026-12-09 18:00']]);
        // 28 hours, 2 of them waiting for parts: 26 → on time, waiting left out.
        $waited = $this->ticket('2026-12-07 08:00', [[ServiceTicketStatus::Diagnosing, '2026-12-07 09:00'], [ServiceTicketStatus::AwaitingParts, '2026-12-08 10:00'],
            [ServiceTicketStatus::InProgress, '2026-12-08 12:00'], [ServiceTicketStatus::Ready, '2026-12-10 10:00']]);
        // 28 hours, no waiting: late. Assigned to the other technician, but the tech pressed "Ish bajarildi".
        $this->ticket('2026-12-07 08:00', [[ServiceTicketStatus::Diagnosing, '2026-12-07 09:00'], [ServiceTicketStatus::Ready, '2026-12-10 10:00']], ['technician_id' => $this->otherTech->id]);
        // Declined: left out; its diagnosis time (intake → estimate) is a control figure.
        $this->ticket('2026-12-07 09:00', [[ServiceTicketStatus::Diagnosing, '2026-12-07 09:30'], [ServiceTicketStatus::Ready, '2026-12-08 10:00', $this->tech, DocumentHistoryEvent::ClientRefused]],
            ['resolution' => ServiceResolution::DeclinedByClient, 'estimate_sent_at' => self::moment('2026-12-07 13:00')]);
        // Finished in November: not this month.
        $this->ticket('2026-11-02 09:00', [[ServiceTicketStatus::Diagnosing, '2026-11-02 10:00'], [ServiceTicketStatus::Ready, '2026-11-03 10:00']]);

        $result = $this->measure(KpiMeasure::RepairTurnaround, $this->tech);
        $this->assertSame(3, $result['count']);
        $this->assertSame(2, $result['hits']);
        $this->assertEqualsWithDelta(200 / 3, $result['fact'], 0.0001);
        $this->assertSame(['declined_by_client' => 1], $result['excluded']);
        $this->assertSame(4.0, (float) $result['control']['declined_diagnosis_hours']);
        $items = collect($result['items'])->keyBy('id');
        $this->assertSame(27.0, (float) $items[$exact->id]['value']);
        $this->assertSame('on_time', $items[$waited->id]['result']);
        $this->assertSame(26.0, (float) $items[$waited->id]['value']);
        $this->assertTrue($items[$waited->id]['waiting_excluded']);
        $this->assertSame(0, $this->measure(KpiMeasure::RepairTurnaround, $this->otherTech)['count'], 'technician_id gets no credit.');
        $this->assertSame('info', $result['mode'], 'Information only in its first 3 months.');
    }

    public function test_t2_reads_the_month_two_back_and_a_new_ticket_on_the_unit_within_30_days_is_a_miss(): void
    {
        $unit = fn (): int => Equipment::factory()->create()->id;
        $closed = fn (string $at, ?int $equipment, array $extra = []): ServiceTicket => $this->ticket('2026-12-01 09:00',
            [[ServiceTicketStatus::Diagnosing, '2026-12-01 10:00'], [ServiceTicketStatus::Ready, '2026-12-02 10:00'], [ServiceTicketStatus::Closed, $at, $this->admin]],
            ['equipment_id' => $equipment, 'closed_at' => self::moment($at)] + $extra);
        $back = $closed('2026-12-05 10:00', $unitA = $unit());
        $this->ticket('2026-12-20 09:00', [[ServiceTicketStatus::Diagnosing, '2026-12-20 10:00']], ['equipment_id' => $unitA, 'technician_id' => $this->otherTech->id]);
        $closed('2026-12-05 10:00', $unitB = $unit());
        $this->ticket('2027-01-05 11:00', [[ServiceTicketStatus::Diagnosing, '2027-01-05 12:00']], ['equipment_id' => $unitB]);
        $closed('2026-12-05 10:00', $unitC = $unit());
        $this->ticket('2026-12-10 09:00', [[ServiceTicketStatus::Cancelled, '2026-12-10 10:00']], ['equipment_id' => $unitC, 'cancelled_at' => self::moment('2026-12-10 10:00')]);
        $closed('2026-12-06 10:00', null);
        $closed('2026-12-06 11:00', $unit(), ['resolution' => ServiceResolution::NotRepairable]);

        $this->at('2027-02-10 10:00');
        $result = $this->measure(KpiMeasure::FirstTimeFix, $this->tech, '2027-02');
        $this->assertSame('2026-12', $result['base_month']);
        $this->assertSame(3, $result['count'], 'The ticket without a unit and the not-repairable one are outside.');
        $this->assertSame(2, $result['hits'], '31 days later and a cancelled ticket are not repeats.');
        $this->assertSame('came_back', collect($result['items'])->firstWhere('id', $back->id)['result']);
        $this->assertEqualsWithDelta(20.0, (float) $result['control']['not_repairable_rate'], 0.01, '1 of the 5 finished workshop repairs.');
        $this->assertSame(0, $this->measure(KpiMeasure::FirstTimeFix, $this->tech, '2027-01')['count'], 'Base November: none.');
    }

    public function test_t4_takes_the_worse_of_switches_away_from_paid_and_non_billable_lines(): void
    {
        $done = [[ServiceTicketStatus::Diagnosing, '2026-12-07 09:00'], [ServiceTicketStatus::Ready, '2026-12-08 10:00']];
        $switched = $this->ticket('2026-12-07 08:00', $done, ['billing' => ServiceBilling::Warranty]);
        $this->event($switched, DocumentHistoryEvent::BillingChanged, '2026-12-07 12:00', ['from' => 'paid', 'to' => 'warranty']);
        $towardsPaid = $this->ticket('2026-12-07 08:00', $done);
        $this->event($towardsPaid, DocumentHistoryEvent::BillingChanged, '2026-12-07 12:00', ['from' => 'warranty', 'to' => 'paid']);
        $paid = $this->ticket('2026-12-07 08:00', $done);
        ServiceTicketItem::factory()->labour()->create(['service_ticket_id' => $paid->id, 'unit_price' => 900_000, 'line_total' => 900_000]);
        ServiceTicketItem::factory()->labour()->create(['service_ticket_id' => $paid->id, 'line_no' => 2, 'unit_price' => 100_000, 'line_total' => 100_000, 'is_billable' => false, 'non_billable_reason' => 'Mijozga sovgʻa']);
        $intake = $this->ticket('2026-12-07 08:00', $done, ['billing' => ServiceBilling::Internal]);
        DocumentStatusHistory::query()->where('documentable_id', $intake->id)->whereNull('from_status')->update(['meta' => json_encode(['billing' => 'internal', 'billing_rule' => 'paid', 'override' => 'Doimiy mijoz'])]);
        $this->ticket('2026-12-07 08:00', $done, ['type' => ServiceTicketType::PreSale]);

        $result = $this->measure(KpiMeasure::BillingOverrides, $this->tech);
        $this->assertSame(4, $result['count'], 'Pre-sale tests are never billed.');
        $this->assertEqualsWithDelta(50.0, $result['parts']['billing_switched'], 0.0001, 'The switch away from paid and the intake override; never a switch to paid.');
        $this->assertEqualsWithDelta(10.0, $result['parts']['non_billable'], 0.0001);
        $this->assertEqualsWithDelta(50.0, $result['fact'], 0.0001, 'The worse part is the figure.');
        $this->assertSame(0.0, $result['score'], 'Twice the 5 % limit or more = 0.');
        $this->assertSame('non_billable', collect($result['items'])->firstWhere('id', $paid->id)['result']);

        $this->assertSame(100.0, KpiMeasures::score(KpiMeasure::BillingOverrides, 5.0), 'At the limit: 100.');
        $this->assertSame(50.0, KpiMeasures::score(KpiMeasure::BillingOverrides, 7.5));
        $this->assertSame(0.0, KpiMeasures::score(KpiMeasure::BillingOverrides, 10.0));
    }

    public function test_t5_pre_sale_tests_within_two_working_days_and_sold_during_test_is_a_company_figure(): void
    {
        $preSale = ['type' => ServiceTicketType::PreSale];
        $this->ticket('2026-12-07 09:00', [[ServiceTicketStatus::Diagnosing, '2026-12-07 10:00'], [ServiceTicketStatus::Ready, '2026-12-08 18:00']], $preSale);
        $late = $this->ticket('2026-12-07 09:00', [[ServiceTicketStatus::Diagnosing, '2026-12-07 10:00'], [ServiceTicketStatus::Ready, '2026-12-09 10:00']], $preSale);
        $this->event($late, DocumentHistoryEvent::SoldDuringTest, '2026-12-08 11:00');

        $result = $this->measure(KpiMeasure::PreSaleTurnaround, $this->tech);
        $this->assertSame(2, $result['count']);
        $this->assertSame(1, $result['hits'], '18 working hours exactly is on time, 19 is late.');
        $this->assertSame(1, $result['control']['sold_during_test']);
        $this->assertSame(1, $this->measure(KpiMeasure::PreSaleTurnaround, $this->otherTech)['control']['sold_during_test']);
        $this->assertSame(90.0, (float) config('crm.kpi.measures.pre_sale_turnaround.target'));
    }

    public function test_t6_visits_on_the_scheduled_day_and_reschedules_beside_it(): void
    {
        $onSite = fn (?string $scheduled): array => ['type' => ServiceTicketType::OnSite, 'scheduled_at' => $scheduled !== null ? self::moment($scheduled) : null];
        $onDay = $this->ticket('2026-12-07 09:00', [[ServiceTicketStatus::Ready, '2026-12-08 15:00']], $onSite('2026-12-08 10:00'));
        $this->event($onDay, DocumentHistoryEvent::Rescheduled, '2026-12-07 12:00');
        $this->ticket('2026-12-07 09:00', [[ServiceTicketStatus::Ready, '2026-12-09 10:00']], $onSite('2026-12-08 10:00'));
        $this->ticket('2026-12-07 09:00', [[ServiceTicketStatus::Ready, '2026-12-09 10:00']], $onSite(null));

        $result = $this->measure(KpiMeasure::OnSiteOnTime, $this->tech);
        $this->assertSame(2, $result['count']);
        $this->assertSame(1, $result['hits']);
        $this->assertSame(50.0, $result['fact']);
        $this->assertSame(['no_scheduled_time' => 1], $result['excluded']);
        $this->assertSame(1, $result['control']['reschedules']);
    }

    public function test_the_total_needs_t1_and_t2_scored_and_t3_planned_and_spreads_empty_weights(): void
    {
        $this->ticket('2026-12-07 08:00', [[ServiceTicketStatus::Diagnosing, '2026-12-07 09:00'], [ServiceTicketStatus::Ready, '2026-12-07 12:00']]);
        app(KpiPlans::class)->set($this->admin, $this->tech, KpiCode::ServiceRevenue, '2026-12', 1_000_000, 'Reja');
        $row = fn (string $period = '2026-12'): array => collect(app(KpiScoring::class)->compute($period)['people'])->firstWhere('user_id', $this->tech->id);

        // Information months: no total, T3 fact / plan / achievement only (no score, no weight).
        $info = $row();
        $this->assertNull($info['total']);
        $this->assertSame('plain', $info['kpis']['service_revenue']['mode']);
        $this->assertNull($info['kpis']['service_revenue']['weight']);
        $this->assertSame(0.0, $info['kpis']['service_revenue']['achievement']);

        // T1 / T2 still information only while the others are scored: still no total.
        $this->scoreAllFrom();
        config(['crm.kpi.measures.first_time_fix.first_month' => '2026-12']);
        $this->assertNull($row()['total']);
        $this->assertSame('plain', $row()['kpis']['service_revenue']['mode']);

        // Both scored: T1 (30), T3 (15) and T4 (10, the finished repair is clean) count; T2 / T5 / T6 have no items
        // and spread their weight.
        $this->scoreAllFrom();
        $scored = $row();
        $this->assertSame('scored', $scored['kpis']['service_revenue']['mode']);
        $this->assertEqualsWithDelta(30 * 100 / 55, $scored['measures']['repair_turnaround']['weight'], 0.0001);
        $this->assertSame('empty', $scored['measures']['first_time_fix']['mode']);
        $this->assertNull($scored['measures']['pre_sale_turnaround']['weight']);
        // T1 100 % of 85 → 117,6; T3 0 % of plan → 0 (below 70 %); T4 0 % → 100.
        $this->assertEqualsWithDelta((30 * (100 / 85 * 100) + 10 * 100) / 55, $scored['total'], 0.0001);

        // T3 without a plan cancels the total (an admin omission).
        app(KpiPlans::class)->set($this->admin, $this->tech, KpiCode::ServiceRevenue, '2026-12', null, 'Reja olib tashlandi');
        $this->assertNull($row()['total']);
    }

    public function test_the_total_starts_with_the_first_scored_month_of_t1_and_t2(): void
    {
        $this->scoreAllFrom();
        config(['crm.kpi.measures.repair_turnaround.first_month' => '2026-10', 'crm.kpi.measures.first_time_fix.first_month' => '2026-10']);
        $this->assertSame('2027-01', KpiMeasures::scoredFrom(KpiMeasure::RepairTurnaround));
        // QA: ru keeps the month nominative after a colon, lower-case ("начиная с месяца: январь 2027").
        app()->setLocale('ru');
        $this->assertSame('январь 2027', KpiScreens::monthInSentence('2027-01'));
        $this->assertStringContainsString('начиная с месяца: январь 2027', __('kpi_ui.tech_total_from', ['month' => KpiScreens::monthInSentence('2027-01')]));
        app()->setLocale('uz');
        $this->assertSame(KpiScreens::monthLabel('2027-01'), KpiScreens::monthInSentence('2027-01'));
        $this->ticket('2026-12-07 08:00', [[ServiceTicketStatus::Diagnosing, '2026-12-07 09:00'], [ServiceTicketStatus::Ready, '2026-12-07 12:00']]);
        $this->ticket('2027-01-04 08:00', [[ServiceTicketStatus::Diagnosing, '2027-01-04 09:00'], [ServiceTicketStatus::Ready, '2027-01-04 12:00']]);
        app(KpiPlans::class)->set($this->admin, $this->tech, KpiCode::ServiceRevenue, '2026-12', 1, 'Reja');
        app(KpiPlans::class)->set($this->admin, $this->tech, KpiCode::ServiceRevenue, '2027-01', 1, 'Reja');

        $this->assertNull(collect(app(KpiScoring::class)->compute('2026-12')['people'])->firstWhere('user_id', $this->tech->id)['total']);
        $this->actingAs($this->tech)->get(route('crm.kpi', ['month' => '2026-12']))->assertOk()
            ->assertSee('data-kpi-tech-total', false)->assertSee('data-kpi-total-from', false)->assertDontSee('data-kpi-total-value', false);

        $this->at('2027-01-20 10:00');
        $this->assertNotNull(collect(app(KpiScoring::class)->compute('2027-01')['people'])->firstWhere('user_id', $this->tech->id)['total']);
        $this->actingAs($this->tech)->get(route('crm.kpi', ['month' => '2027-01']))->assertOk()
            ->assertSee('data-kpi-total-value', false)->assertDontSee('data-kpi-tech-total', false);
    }

    public function test_the_close_freezes_the_measures_and_a_month_closed_before_part_3_still_renders(): void
    {
        KpiPeriods::setStartMonth('2026-10');
        $this->ticket('2026-11-02 08:00', [[ServiceTicketStatus::Diagnosing, '2026-11-02 09:00'], [ServiceTicketStatus::Ready, '2026-11-02 12:00']]);
        $this->at('2026-12-02 10:00');
        app(KpiMonthClose::class)->close('2026-10', $this->admin);
        $november = app(KpiMonthClose::class)->close('2026-11', $this->admin);

        $frozen = collect($november->snapshot['people'])->firstWhere('user_id', $this->tech->id)['measures']['repair_turnaround'];
        $this->assertSame(1, $frozen['count']);
        // A later ticket finished "in November" never changes the closed month.
        $this->ticket('2026-11-03 08:00', [[ServiceTicketStatus::Diagnosing, '2026-11-03 09:00'], [ServiceTicketStatus::Ready, '2026-11-03 12:00']]);
        $this->assertSame(1, collect(app(KpiScoring::class)->report('2026-11')['people'])->firstWhere('user_id', $this->tech->id)['measures']['repair_turnaround']['count']);

        // October as closed before part 3: the technician row has no measures and no show_total.
        $october = KpiMonth::query()->where('period', '2026-10')->sole();
        $snapshot = $october->snapshot;
        $snapshot['people'] = array_map(fn (array $person): array => array_diff_key($person, ['measures' => true]), $snapshot['people']);
        $october->forceFill(['snapshot' => $snapshot])->save();

        $this->actingAs($this->tech)->get(route('crm.kpi', ['month' => '2026-10']))->assertOk()
            ->assertSee('data-kpi-tech-total', false)->assertSee(__('kpi_ui.tech_total'))->assertDontSee('data-kpi-measure=', false);
        $this->actingAs($this->admin)->get(route('crm.kpi.team', ['month' => '2026-10']))->assertOk();
        $this->actingAs($this->admin)->get(route('crm.kpi.person', ['user' => $this->tech->id, 'month' => '2026-11', 'measure' => 'repair_turnaround']))->assertOk()
            ->assertSee('data-item-row', false)->assertSee('data-as-closed', false);
    }

    /**
     * QA: a ticket made ready in a month that was then closed, sent back to work and made ready again later counts
     * once, in the closed month; while that month is open it counts once, in the later month.
     */
    public function test_a_ticket_ready_again_after_its_month_closed_is_not_counted_twice(): void
    {
        KpiPeriods::setStartMonth('2026-11');
        $steps = [[ServiceTicketStatus::Diagnosing, '2026-11-26 09:00'], [ServiceTicketStatus::Ready, '2026-11-26 12:00'],
            [ServiceTicketStatus::InProgress, '2026-12-03 10:00'], [ServiceTicketStatus::Ready, '2026-12-03 12:00']];
        $this->ticket('2026-11-26 08:00', $steps);
        $this->ticket('2026-11-26 08:00', $steps, ['type' => ServiceTicketType::PreSale]);
        $this->ticket('2026-11-26 08:00', $steps, ['type' => ServiceTicketType::OnSite, 'scheduled_at' => self::moment('2026-12-03 10:00')]);
        $codes = [KpiMeasure::RepairTurnaround, KpiMeasure::BillingOverrides, KpiMeasure::PreSaleTurnaround, KpiMeasure::OnSiteOnTime];

        // November still open: the later ready row counts, once, in December.
        $this->assertSame([1, 2, 1, 1], array_map(fn (KpiMeasure $measure): int => $this->measure($measure, $this->tech)['count'], $codes));
        $this->assertSame([0, 0, 0, 0], array_map(fn (KpiMeasure $measure): int => $this->measure($measure, $this->tech, '2026-11')['count'], $codes));

        // November closed (with the tickets ready then, before the back-to-work rows): December leaves them out.
        DocumentStatusHistory::query()->where('created_at', '>=', self::moment('2026-12-01 00:00'))->delete();
        $this->at('2026-12-02 10:00');
        $november = app(KpiMonthClose::class)->close('2026-11', $this->admin);
        $this->assertSame([1, 2, 1, 1], array_map(fn (KpiMeasure $measure): int => collect($november->snapshot['people'])->firstWhere('user_id', $this->tech->id)['measures'][$measure->value]['count'], $codes));

        foreach (ServiceTicket::all() as $ticket) {
            $this->row($ticket, ServiceTicketStatus::Ready, ServiceTicketStatus::InProgress, '2026-12-03 10:00', $this->tech);
            $this->row($ticket, ServiceTicketStatus::InProgress, ServiceTicketStatus::Ready, '2026-12-03 12:00', $this->tech);
        }

        $this->at('2026-12-28 11:00');
        $this->assertSame([0, 0, 0, 0], array_map(fn (KpiMeasure $measure): int => $this->measure($measure, $this->tech)['count'], $codes));
    }

    public function test_a_technician_reads_only_own_rows_and_sales_or_operators_never_read_a_technician(): void
    {
        $ticket = $this->ticket('2026-12-07 08:00', [[ServiceTicketStatus::Diagnosing, '2026-12-07 09:00'], [ServiceTicketStatus::Ready, '2026-12-07 12:00']]);
        $measures = app(KpiMeasures::class);
        $items = collect($measures->forPerson($this->tech, '2026-12', $this->tech->id))->firstWhere('code', 'repair_turnaround')['items'];
        $this->assertSame(route('crm.service-tickets.show', $ticket), $items[0]['url']);
        $this->assertNotEmpty($measures->forPerson($this->admin, '2026-12', $this->tech->id));

        $sales = User::factory()->create()->assignRole('sales-manager');
        $operator = User::factory()->create()->assignRole('operator');

        foreach ([[$this->otherTech, $this->tech], [$sales, $this->tech], [$operator, $this->tech]] as [$viewer, $subject]) {
            try {
                $measures->forPerson($viewer, '2026-12', $subject->id);
                $this->fail("{$viewer->name} read {$subject->name}'s measures.");
            } catch (AuthorizationException) {
            }

            $this->actingAs($viewer)->get(route('crm.kpi.person', ['user' => $subject->id]))->assertForbidden();
        }

        $this->assertSame([], collect(app(KpiScoring::class)->reportFor($this->otherTech, '2026-12')['people'])->where('user_id', $this->tech->id)->all());
    }

    public function test_every_technician_measure_renders_its_list_for_the_person_and_for_admin(): void
    {
        $this->scoreAllFrom();
        app(KpiPlans::class)->set($this->admin, $this->tech, KpiCode::ServiceRevenue, '2026-12', 1, 'Reja');
        $done = [[ServiceTicketStatus::Diagnosing, '2026-12-07 09:00'], [ServiceTicketStatus::Ready, '2026-12-08 10:00']];
        $this->ticket('2026-12-07 08:00', $done);
        $switched = $this->ticket('2026-12-07 08:00', $done, ['billing' => ServiceBilling::Warranty]);
        $this->event($switched, DocumentHistoryEvent::BillingChanged, '2026-12-07 12:00', ['from' => 'paid', 'to' => 'warranty']);
        $this->ticket('2026-12-07 08:00', $done, ['type' => ServiceTicketType::PreSale]);
        $this->ticket('2026-12-07 08:00', [[ServiceTicketStatus::Ready, '2026-12-08 15:00']], ['type' => ServiceTicketType::OnSite, 'scheduled_at' => self::moment('2026-12-08 10:00')]);
        $this->ticket('2026-10-01 08:00', [[ServiceTicketStatus::Diagnosing, '2026-10-01 09:00'], [ServiceTicketStatus::Ready, '2026-10-02 10:00'], [ServiceTicketStatus::Closed, '2026-10-05 10:00', $this->admin]],
            ['closed_at' => self::moment('2026-10-05 10:00')]);

        foreach (['repair_turnaround', 'first_time_fix', 'billing_overrides', 'pre_sale_turnaround', 'on_site_on_time'] as $code) {
            foreach ([[$this->tech, route('crm.kpi', ['measure' => $code])], [$this->admin, route('crm.kpi.person', ['user' => $this->tech->id, 'measure' => $code])]] as [$viewer, $url]) {
                $response = $this->actingAs($viewer)->get($url);
                $this->assertSame(200, $response->getStatusCode(), "{$code} for {$viewer->name}: ".mb_substr((string) ($response->exception?->getMessage() ?? ''), 0, 200));
                $response->assertSee('data-item-row', false)->assertSee('data-kpi-items="'.$code.'"', false);
            }
        }

        $this->actingAs($this->tech)->get(route('crm.kpi'))->assertOk()
            ->assertSee('data-measure-parts', false)->assertSee('data-measure-base', false)->assertSee('data-kpi-total-value', false)
            ->assertDontSee('data-kpi-later', false);
        $this->actingAs($this->admin)->get(route('crm.kpi.team'))->assertOk()->assertSee('data-team-total="'.$this->tech->id.'"', false);
    }

    public function test_the_export_has_the_technician_columns_and_the_status_follows_the_rows_own_total(): void
    {
        $this->scoreAllFrom('2026-01');
        KpiPeriods::setStartMonth('2026-11');
        config(['crm.kpi.info_months' => 0]);
        $this->ticket('2026-11-02 08:00', [[ServiceTicketStatus::Diagnosing, '2026-11-02 09:00'], [ServiceTicketStatus::Ready, '2026-11-02 12:00']]);
        app(KpiPlans::class)->set($this->admin, $this->tech, KpiCode::ServiceRevenue, '2026-11', 1, 'Reja');
        $this->at('2026-12-02 10:00');
        app(KpiMonthClose::class)->close('2026-11', $this->admin);

        $summary = app(KpiExport::class)->summary('2026-11', $this->admin);
        $header = $summary[0];
        $this->assertContains(KpiMeasure::RepairTurnaround->label().' — '.__('kpi.export.fact'), $header);
        $this->assertContains(KpiMeasure::OnSiteOnTime->label().' — '.__('kpi.export.measure_status'), $header);
        $row = collect($summary)->first(fn (array $row): bool => $row[1] === $this->tech->name);
        $other = collect($summary)->first(fn (array $row): bool => $row[1] === $this->otherTech->name);
        $status = array_search(__('kpi.export.status'), $header, true);
        $this->assertSame(__('kpi.export.status_scored'), $row[$status]);
        $this->assertSame(__('kpi.export.status_no_plan'), $other[$status], 'T3 without a plan: no total.');
        $this->assertSame('100,0', (string) $row[array_search(KpiMeasure::RepairTurnaround->label().' — '.__('kpi.export.fact'), $header, true)]);
    }

    public function test_team_query_count_stays_flat_as_technicians_are_added(): void
    {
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
                $tech = User::factory()->create()->assignRole('technical-service');
                $this->ticket('2026-12-07 08:00', [[ServiceTicketStatus::Diagnosing, '2026-12-07 09:00'], [ServiceTicketStatus::Ready, '2026-12-08 10:00', $tech]], ['technician_id' => $tech->id]);
            }
        };

        $grow(2);
        // The first request warms the permission and settings caches.
        $count();
        $before = $count();
        $grow(4);
        $this->assertSame($before, $count());
    }
}
