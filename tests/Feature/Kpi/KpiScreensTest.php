<?php

namespace Tests\Feature\Kpi;

use App\Enums\KpiCause;
use App\Enums\KpiCode;
use App\Enums\KpiEntryKind;
use App\Enums\KpiPeriodReason;
use App\Livewire\Crm\Kpi\Close;
use App\Livewire\Crm\Kpi\Export;
use App\Livewire\Crm\Kpi\Mine;
use App\Livewire\Crm\Kpi\Person;
use App\Livewire\Crm\Kpi\Plans;
use App\Livewire\Crm\Kpi\Team;
use App\Models\KpiEntry;
use App\Models\KpiExportLog;
use App\Models\KpiPlan;
use App\Models\KpiPlanChange;
use App\Models\KpiSource;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\Kpi\KpiExport;
use App\Services\Kpi\KpiMonthClose;
use App\Services\Kpi\KpiPeriods;
use App\Services\Kpi\KpiPlans;
use App\Services\Kpi\KpiScreens;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S15a Part B screens (spec .claude/crm/kpi.html): My KPI per role, Team + drill-down, Plans, Month close, Export,
 * the sidebar item / badge, the courier layout and the phone markup. Today is Wed 2 Dec 2026 (Tashkent); the KPI
 * started in October; November ended and waits for a close.
 */
class KpiScreensTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $finance;

    private User $sales;

    private User $sales2;

    private User $tech;

    private User $operator;

    private User $buyer;

    private User $courier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        $this->seed(RolePermissionSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'Asia/Tashkent'));

        $this->admin = $this->staff('admin', 'Akmal Dadajonov');
        $this->finance = $this->staff('finance', 'Dilnoza Yusupova');
        $this->sales = $this->staff('sales-manager', 'Bobur Aliyev');
        $this->sales2 = $this->staff('sales-manager', 'Jasur Ergashev');
        $this->tech = $this->staff('technical-service', 'Sardor Toshmatov');
        $this->operator = $this->staff('operator', 'Malika Yusupova');
        $this->buyer = $this->staff('purchase-manager', 'Rustam Karimov');
        $this->courier = $this->staff('delivery', 'Marat Kuryer');

        KpiPeriods::setStartMonth('2026-10', $this->admin);
    }

    private function staff(string $role, string $name): User
    {
        return User::factory()->create(['name' => $name])->assignRole($role);
    }

    /**
     * A counted ledger row for $user (null = unassigned) on a fresh order.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function entry(?User $user, float $amount, string $period = '2026-11', array $attributes = []): KpiEntry
    {
        $source = KpiSource::factory()->create($attributes['source'] ?? []);
        unset($attributes['source']);

        return KpiEntry::factory()->create([
            'kpi_source_id' => $source->id,
            'user_id' => $user?->id,
            'user_name' => $user?->name,
            'amount' => $amount,
            'amount_net' => round($amount / 1.12),
            'period' => $period,
            'kind' => $amount > 0 ? KpiEntryKind::FullyPaid : KpiEntryKind::Reversal,
            'cause' => $amount > 0 ? KpiCause::OrderPaid : KpiCause::OneCCancelled,
            'event_at' => KpiPeriods::start($period)->addDays(5),
            'bank_date' => $amount > 0 ? KpiPeriods::start($period)->addDays(5)->toDateString() : null,
            ...$attributes,
        ]);
    }

    private function plan(?User $user, KpiCode $code, string $period, int $target): KpiPlan
    {
        return KpiPlan::query()->create(['user_id' => $user?->id, 'kpi_code' => $code, 'period' => $period, 'target' => $target]);
    }

    private function closeMonth(string $period, ?User $by = null): void
    {
        app(KpiMonthClose::class)->close($period, $by ?? $this->admin);
    }

    // ── Access per role (spec §1) ───────────────────────────────────────────────────────────────────────────────

    public function test_my_kpi_opens_for_every_staff_role_and_admin_finance_screens_are_403_for_the_others(): void
    {
        foreach ([$this->admin, $this->finance, $this->sales, $this->tech, $this->operator, $this->buyer, $this->courier] as $user) {
            $this->actingAs($user)->get(route('crm.kpi'))->assertOk();
        }

        foreach ([$this->admin, $this->finance] as $user) {
            $this->actingAs($user)->get(route('crm.kpi.team'))->assertOk();
            $this->actingAs($user)->get(route('crm.kpi.plans'))->assertOk();
            $this->actingAs($user)->get(route('crm.kpi.close'))->assertOk();
            $this->actingAs($user)->get(route('crm.kpi.export'))->assertOk();
            $this->actingAs($user)->get(route('crm.kpi.person', $this->sales))->assertOk();
            $this->actingAs($user)->get(route('crm.kpi.unassigned'))->assertOk();
        }

        foreach ([$this->sales, $this->tech, $this->operator, $this->buyer, $this->courier] as $user) {
            foreach (['crm.kpi.team', 'crm.kpi.plans', 'crm.kpi.close', 'crm.kpi.export', 'crm.kpi.unassigned'] as $route) {
                $this->actingAs($user)->get(route($route))->assertForbidden();
            }

            $this->actingAs($user)->get(route('crm.kpi.person', $this->sales2))->assertForbidden();
            $this->actingAs($user)->get(route('crm.kpi.export.download', ['month' => '2026-11', 'file' => 'summary']))->assertForbidden();
        }

        $customer = User::factory()->create()->assignRole('customer');
        $this->actingAs($customer)->get(route('crm.kpi'))->assertForbidden();
    }

    public function test_a_user_never_reads_another_persons_figures_through_url_parameters(): void
    {
        $this->entry($this->sales2, 77_700_000);
        $mine = $this->entry($this->sales, 12_300_000);

        Livewire::withQueryParams(['month' => '2026-11', 'kind' => 'plus', 'user' => $this->sales2->id])->actingAs($this->sales)->test(Mine::class)
            ->assertSee('12'."\u{00A0}".'300'."\u{00A0}".'000')
            ->assertDontSee('77'."\u{00A0}".'700'."\u{00A0}".'000')
            ->assertSee('data-ledger-row="'.$mine->id.'"', false);

        // Livewire actions of admin-only pages are refused too.
        Livewire::withQueryParams([])->actingAs($this->sales)->test(Mine::class)->assertOk();
        $this->actingAs($this->sales)->get(route('crm.kpi.person', ['user' => $this->sales2->id, 'month' => '2026-11']))->assertForbidden();
    }

    // ── My KPI ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_sales_manager_sees_total_cards_formula_and_own_ledger_with_one_decimal_numbers(): void
    {
        $this->plan($this->sales, KpiCode::SalesRevenue, '2026-11', 380_000_000);
        $this->plan($this->sales, KpiCode::NewPayingClients, '2026-11', 4);
        $this->entry($this->sales, 412_500_000, attributes: ['new_client' => true]);

        Livewire::withQueryParams(['month' => '2026-11'])->actingAs($this->sales)->test(Mine::class)
            ->assertSet('month', '2026-11')
            ->assertSee(__('kpi_ui.terms.total'))
            ->assertSee('108,6'."\u{00A0}".'%')
            ->assertSee('84,6'."\u{00A0}".'% × 108,6')
            ->assertSee('412'."\u{00A0}".'500'."\u{00A0}".'000')
            ->assertSee(__('kpi_ui.flags.new_client'))
            ->assertSee(__('kpi_ui.how.title'))
            ->assertSee(__('kpi_ui.bonus'))
            ->assertDontSee('data-kpi-sections', false);
    }

    public function test_below_70_cap_and_no_plan_states(): void
    {
        $this->plan($this->sales, KpiCode::SalesRevenue, '2026-11', 380_000_000);
        $this->plan($this->sales, KpiCode::NewPayingClients, '2026-11', 4);
        $this->entry($this->sales, 243_200_000);

        Livewire::withQueryParams(['month' => '2026-11'])->actingAs($this->sales)->test(Mine::class)
            ->assertSee(__('kpi_ui.flags.low'))
            ->assertSee('64,0'."\u{00A0}".'%')
            ->assertSee('data-kpi-missing', false)
            ->assertSee('266'."\u{00A0}".'000'."\u{00A0}".'000');

        $this->entry($this->sales2, 619_400_000);
        $this->plan($this->sales2, KpiCode::SalesRevenue, '2026-11', 380_000_000);

        Livewire::withQueryParams(['month' => '2026-11'])->actingAs($this->sales2)->test(Mine::class)
            ->assertSee(__('kpi_ui.flags.cap'))
            ->assertSee('163,0'."\u{00A0}".'%')
            ->assertSee('data-kpi-no-plan', false)
            ->assertSee(__('kpi_ui.flags.no_plan'));
    }

    public function test_bad_or_future_month_falls_back_to_the_current_month_and_the_picker_starts_at_the_kpi_start(): void
    {
        foreach (['2027-03', 'abc', '2026-02'] as $value) {
            Livewire::withQueryParams(['month' => $value])->actingAs($this->sales)->test(Mine::class)->assertRedirect();
        }

        Livewire::withQueryParams(['month' => '2026-11'])->actingAs($this->sales)->test(Mine::class)
            ->call('nextMonth')->assertSet('month', '2026-12')
            ->call('nextMonth')->assertSet('month', '2026-12')
            ->call('previousMonth')->call('previousMonth')->assertSet('month', '2026-10')
            ->call('previousMonth')->assertSet('month', '2026-10');

        $this->assertSame(['2026-12', '2026-11', '2026-10'], KpiScreens::months());
    }

    public function test_technician_sees_plan_and_achievement_without_score_or_total(): void
    {
        $this->plan($this->tech, KpiCode::ServiceRevenue, '2026-11', 16_000_000);
        $this->entry($this->tech, 18_650_000, attributes: ['kpi_code' => KpiCode::ServiceRevenue]);

        Livewire::withQueryParams(['month' => '2026-11'])->actingAs($this->tech)->test(Mine::class)
            ->assertSee(__('kpi_ui.names.service_revenue'))
            ->assertSee('116,6'."\u{00A0}".'%')
            ->assertSee(__('kpi_ui.badges.not_yet'))
            // S15a-2 part 3: the "not yet" card names the month T1 and T2 are scored from.
            ->assertSee('data-kpi-total-from', false)
            ->assertSee('data-kpi-measure="repair_turnaround"', false)
            ->assertDontSee('data-kpi-score', false)
            ->assertDontSee(__('kpi_ui.how.title'));
    }

    public function test_roles_without_measures_get_the_empty_state_without_a_month_picker_and_a_manager_operator_gets_fact_only(): void
    {
        // S15a-2 part 2: operators, couriers and finance now have measures; the purchase manager still has none.
        Livewire::withQueryParams([])->actingAs($this->buyer)->test(Mine::class)
            ->assertSee(__('kpi_ui.later_empty.title'))
            ->assertDontSee('data-month-picker', false);

        foreach ([[$this->operator, 'order_processing'], [$this->courier, 'on_time_delivery'], [$this->finance, 'invoicing_speed']] as [$user, $code]) {
            Livewire::withQueryParams([])->actingAs($user)->test(Mine::class)
                ->assertDontSee(__('kpi_ui.later_empty.title'))
                ->assertSee(__("kpi_ui.names.{$code}"));
        }

        $this->entry($this->operator, 19_200_000);

        Livewire::withQueryParams(['month' => '2026-11'])->actingAs($this->operator)->test(Mine::class)
            ->assertDontSee(__('kpi_ui.later_empty.title'))
            ->assertSee('data-month-picker', false)
            ->assertSee(__('kpi_ui.fact_only.card'))
            ->assertSee('19'."\u{00A0}".'200'."\u{00A0}".'000');
    }

    public function test_admin_my_kpi_is_the_company_card_information_only_with_section_links(): void
    {
        $this->plan(null, KpiCode::CompanyRevenue, '2026-11', 1_250_000_000);
        $this->entry($this->sales, 1_000_000_000);
        $this->entry(null, 318_400_000);

        Livewire::withQueryParams(['month' => '2026-11'])->actingAs($this->admin)->test(Mine::class)
            ->assertSee(__('kpi_ui.badges.info_only'))
            ->assertSee('1'."\u{00A0}".'318'."\u{00A0}".'400'."\u{00A0}".'000')
            ->assertSee('105,5'."\u{00A0}".'%')
            ->assertSee('data-kpi-sections', false)
            ->assertSee('aria-current="page"', false)
            ->assertDontSee('data-kpi-ledger', false);
    }

    public function test_opening_rows_are_never_listed_or_counted(): void
    {
        $this->entry($this->sales, 5_000_000);
        $opening = $this->entry($this->sales, 999_000_000, attributes: ['kind' => KpiEntryKind::Opening, 'period' => null, 'reason' => KpiPeriodReason::BeforeStart]);

        Livewire::withQueryParams(['month' => '2026-11'])->actingAs($this->sales)->test(Mine::class)
            ->assertDontSee('data-ledger-row="'.$opening->id.'"', false)
            ->assertDontSee('999'."\u{00A0}".'000'."\u{00A0}".'000');
    }

    public function test_ledger_links_follow_the_viewers_rights_and_minus_rows_explain_themselves(): void
    {
        $payment = Payment::factory()->confirmed()->create();
        $plus = $this->entry($this->sales, 54_200_000, '2026-10', ['payment_id' => $payment->id, 'payment_number' => $payment->number]);
        $foreign = Order::factory()->create(['manager_id' => $this->sales2->id]);
        $minus = $this->entry($this->sales, -54_200_000, attributes: [
            'source' => ['source_id' => $foreign->id, 'company_id' => $foreign->company_id],
            'reverses_entry_id' => $plus->id, 'reason' => KpiPeriodReason::EventMonth, 'payment_id' => $payment->id, 'payment_number' => $payment->number,
        ]);

        $sales = Livewire::withQueryParams(['month' => '2026-11'])->actingAs($this->sales)->test(Mine::class)
            ->assertSee('data-ledger-row="'.$minus->id.'"', false)
            ->assertSee(__('kpi_ui.flags.minus'))
            ->assertSee(__('kpi_ui.cause.onec_cancelled'))
            ->assertSee(__('kpi_ui.why.reversal_day'))
            ->assertSee(__('kpi_ui.ledger.plus_in', ['month' => 'Oktabr']))
            ->assertSee('data-no-access-note', false);
        $this->assertStringNotContainsString(route('crm.payments.show', $payment->id), $sales->html());
        $this->assertStringNotContainsString(route('crm.orders.show', $foreign), $sales->html());

        $finance = Livewire::withQueryParams(['month' => '2026-11'])->actingAs($this->finance)->test(Person::class, ['user' => $this->sales]);
        $this->assertStringContainsString(route('crm.payments.show', $payment->id), $finance->html());
        $this->assertStringContainsString(route('crm.orders.show', $foreign), $finance->html());
        $finance->assertSee(__('kpi_ui.viewing', ['name' => $this->sales->name]));
    }

    public function test_ledger_chips_filter_plus_and_minus_and_footer_totals(): void
    {
        $this->entry($this->sales, 100_000_000);
        $minus = $this->entry($this->sales, -10_000_000, attributes: ['reason' => KpiPeriodReason::EventMonth]);

        Livewire::withQueryParams(['month' => '2026-11'])->actingAs($this->sales)->test(Mine::class)
            ->assertSee('data-ledger-totals', false)
            ->assertSee('90'."\u{00A0}".'000'."\u{00A0}".'000')
            ->call('setKind', 'plus')->assertSet('kind', 'plus')->assertDontSee('data-ledger-row="'.$minus->id.'"', false)
            ->call('setKind', 'minus')->assertSee('data-ledger-row="'.$minus->id.'"', false)
            ->call('setKind', 'bogus')->assertSet('kind', '');
    }

    public function test_plan_changed_after_start_shows_old_new_and_reason_on_the_employees_card(): void
    {
        $this->plan($this->sales, KpiCode::SalesRevenue, '2026-12', 400_000_000);
        app(KpiPlans::class)->set($this->admin, $this->sales, KpiCode::SalesRevenue, '2026-12', 420_000_000, 'Yangi yirik mijoz biriktirildi');

        Livewire::withQueryParams([])->actingAs($this->sales)->test(Mine::class)
            ->assertSee('data-plan-change', false)
            ->assertSee('400'."\u{00A0}".'000'."\u{00A0}".'000 → 420'."\u{00A0}".'000'."\u{00A0}".'000')
            ->assertSee('Yangi yirik mijoz biriktirildi');
    }

    // ── Team ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_team_groups_people_by_role_then_name_with_split_and_other_staff(): void
    {
        $this->entry($this->sales2, 50_000_000);
        $this->entry($this->sales, 40_000_000);
        $this->entry($this->operator, 19_200_000);
        $this->entry(null, 72_400_000);
        $this->entry($this->tech, 7_450_000, attributes: ['kpi_code' => KpiCode::ServiceRevenue]);

        $html = Livewire::withQueryParams(['month' => '2026-11'])->actingAs($this->finance)->test(Team::class)
            ->assertSee(__('kpi_ui.team.sales'))
            ->assertSee(__('kpi_ui.team.tech'))
            ->assertSee(__('kpi_ui.team.operator'))
            ->assertSee(__('kpi_ui.team.later_roles'))
            ->assertSee('data-unassigned-link', false)
            ->assertSee('189'."\u{00A0}".'050'."\u{00A0}".'000')
            ->assertSee(__('kpi_ui.mix.title'))
            ->assertDontSee('data-team-close', false)
            ->html();

        // Only the oldest ended unclosed month offers "Oyni yopish…" (months close in order).
        Livewire::withQueryParams(['month' => '2026-10'])->actingAs($this->finance)->test(Team::class)->assertSee('data-team-close', false);

        $this->assertLessThan(strpos($html, 'Jasur Ergashev'), strpos($html, 'Bobur Aliyev'), 'role, then name: no ranking by figures');
        $this->assertLessThan(strpos($html, 'Malika Yusupova'), strpos($html, 'Sardor Toshmatov'));

        Livewire::withQueryParams(['month' => '2026-11'])->actingAs($this->finance)->test(Person::class)
            ->assertSee(__('kpi_ui.team.unassigned_note'))
            ->assertSee('72'."\u{00A0}".'400'."\u{00A0}".'000')
            ->assertDontSee('40'."\u{00A0}".'000'."\u{00A0}".'000');
    }

    public function test_team_of_a_closed_month_offers_export_and_reads_the_snapshot(): void
    {
        $this->entry($this->sales, 30_000_000, '2026-10');
        $this->closeMonth('2026-10');

        Livewire::withQueryParams(['month' => '2026-10'])->actingAs($this->admin)->test(Team::class)
            ->assertSee(__('kpi_ui.state.closed'))
            ->assertSee('data-team-export', false)
            ->assertDontSee('data-team-close', false);

        Livewire::withQueryParams([])->actingAs($this->admin)->test(Team::class)
            ->assertDontSee('data-team-export', false)
            ->assertDontSee('data-team-close', false);
    }

    // ── Plans ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_admin_saves_future_cells_with_the_whole_sum_rules(): void
    {
        $key = Plans::key($this->sales->id, 'sales_revenue', '2027-01');
        $count = Plans::key($this->sales->id, 'new_paying_clients', '2027-01');
        $company = Plans::key(null, 'company_revenue', '2027-02');

        Livewire::withQueryParams(['quarter' => '2027-1'])->actingAs($this->admin)->test(Plans::class)
            ->assertSet('quarter', '2027-1')
            ->set("cells.{$key}", '420 000 000,5')
            ->set("cells.{$count}", '0')
            ->set("cells.{$company}", '1 400 000 000')
            ->call('save')->assertReturned(2)
            ->assertSet("cellErrors.{$key}", __('kpi_ui.plans.errors.whole'))
            ->assertSet("cellErrors.{$count}", __('kpi_ui.plans.errors.zero'))
            ->set("cells.{$key}", '420 000 000')
            ->set("cells.{$count}", '1000')
            ->call('save')->assertReturned(1)
            ->set("cells.{$count}", '4')
            ->call('save')->assertReturned(0);

        $this->assertSame(420_000_000.0, (float) KpiPlan::query()->where('user_id', $this->sales->id)->where('period', '2027-01')->where('kpi_code', 'sales_revenue')->value('target'));
        $this->assertSame(1_400_000_000.0, (float) KpiPlan::query()->whereNull('user_id')->where('period', '2027-02')->value('target'));
        $this->assertSame(0, KpiPlanChange::query()->where('after_start', true)->count());
    }

    public function test_save_refuses_a_cell_another_admin_changed_meanwhile(): void
    {
        $key = Plans::key($this->sales->id, 'sales_revenue', '2027-01');
        $component = Livewire::withQueryParams(['quarter' => '2027-1'])->actingAs($this->admin)->test(Plans::class);
        $other = $this->staff('admin', 'Ikkinchi Admin');
        app(KpiPlans::class)->set($other, $this->sales, KpiCode::SalesRevenue, '2027-01', 300_000_000);

        $component->set("cells.{$key}", '420 000 000')->call('save')->assertReturned(1)
            ->assertSet("cellErrors.{$key}", __('kpi_ui.plans.errors.conflict', ['name' => 'Ikkinchi Admin']));
        $this->assertSame(300_000_000.0, (float) KpiPlan::query()->where('period', '2027-01')->value('target'));
    }

    public function test_started_month_changes_need_a_reason_and_are_logged_closed_months_are_read_only(): void
    {
        $this->plan($this->sales, KpiCode::SalesRevenue, '2026-12', 400_000_000);
        $this->entry($this->sales, 1_000_000, '2026-10');
        $this->closeMonth('2026-10');
        $key = Plans::key($this->sales->id, 'sales_revenue', '2026-12');

        $component = Livewire::withQueryParams([])->actingAs($this->admin)->test(Plans::class)
            ->assertSet('quarter', '2026-4')
            ->assertSee('data-plan-change="'.$key.'"', false)
            ->assertDontSee('data-plan-change="'.Plans::key($this->sales->id, 'sales_revenue', '2026-10').'"', false)
            ->assertDontSee('data-cell="'.$key.'"', false);

        $component->call('changePlan', $key, '420 000 000', '')->assertReturned(__('kpi_ui.plans.errors.reason'));
        $component->call('changePlan', $key, '420 000 000', 'Yangi mijoz')->assertReturned(null);
        $component->call('changePlan', Plans::key($this->sales->id, 'sales_revenue', '2026-10'), '1', 'x')->assertReturned(__('kpi_ui.plans.errors.not_started'));

        $change = KpiPlanChange::query()->where('after_start', true)->sole();
        $this->assertSame('Yangi mijoz', $change->reason);
        $component->assertSee(__('kpi_ui.plans.changes_title'))->assertSee('Yangi mijoz');
    }

    public function test_quarter_fill_and_copy_only_fill_inputs(): void
    {
        $row = $this->sales->id.'__sales_revenue';
        $this->plan($this->sales, KpiCode::SalesRevenue, '2026-12', 380_000_000);

        $component = Livewire::withQueryParams(['quarter' => '2027-1'])->actingAs($this->admin)->test(Plans::class)
            ->call('fillQuarter', $row, 'split', '1 000 000 001')->assertReturned(null)
            ->assertSet('cells.'.Plans::key($this->sales->id, 'sales_revenue', '2027-01'), '333'."\u{00A0}".'333'."\u{00A0}".'333')
            ->assertSet('cells.'.Plans::key($this->sales->id, 'sales_revenue', '2027-03'), '333'."\u{00A0}".'333'."\u{00A0}".'335')
            ->call('fillQuarter', $row, 'same', '0')->assertReturned(__('kpi_ui.plans.errors.zero'));
        $this->assertSame(0, KpiPlan::query()->where('period', '>=', '2027-01')->count(), 'nothing stored before Save');

        $choices = $component->instance()->copyChoices();
        $this->assertSame('2027-01', $choices[0]['value']);
        $this->assertSame(0, $choices[0]['fill']);
        $this->assertSame(1, $choices[0]['overwrite']);

        $component->call('copyPrevious', '2027-01', true)->assertReturned(null)
            ->assertSet('cells.'.Plans::key($this->sales->id, 'sales_revenue', '2027-01'), '380'."\u{00A0}".'000'."\u{00A0}".'000')
            ->call('save')->assertReturned(0);
        $this->assertSame(3, KpiPlan::query()->where('period', '>=', '2027-01')->count());
    }

    public function test_finance_reads_plans_without_inputs_and_cannot_save(): void
    {
        $this->plan($this->sales, KpiCode::SalesRevenue, '2026-12', 400_000_000);

        Livewire::withQueryParams([])->actingAs($this->finance)->test(Plans::class)
            ->assertSee(__('kpi_ui.plans.view_only'))
            ->assertDontSee('data-plan-input data-month', false)
            ->assertDontSee('data-plan-change=', false)
            ->assertDontSee('data-plans-savebar', false)
            ->call('save')->assertForbidden();

        Livewire::withQueryParams([])->actingAs($this->finance)->test(Plans::class)
            ->call('changePlan', Plans::key($this->sales->id, 'sales_revenue', '2026-12'), '1', 'x')->assertForbidden();
    }

    // ── Month close ─────────────────────────────────────────────────────────────────────────────────────────────

    public function test_close_flow_in_order_with_tick_and_frozen_state(): void
    {
        $this->entry($this->sales, 10_000_000, '2026-10');
        $this->entry($this->sales, 20_000_000);

        $component = Livewire::withQueryParams([])->actingAs($this->finance)->test(Close::class)
            ->assertSet('month', '2026-10')
            ->assertSee(__('kpi_ui.close.checks'))
            ->assertSee('data-deadline', false)
            ->assertSee(__('kpi_ui.deadline.overdue_badge'));

        $config = $component->instance()->prepareClose();
        $this->assertIsArray($config);
        $this->assertSame('danger', $config['tone']);
        $this->assertArrayHasKey('tick', $config);

        $component->call('closeMonth', false)->assertReturned(__('kpi_ui.close.tick_error'));
        $this->assertFalse(KpiPeriods::isClosed('2026-10'));

        $component->call('closeMonth', true)->assertReturned(null)
            ->assertSet('justClosed', true)
            ->assertSee(__('kpi_ui.close.done_title', ['month' => 'Oktabr 2026']))
            ->assertSee('data-close-export', false);
        $this->assertTrue(KpiPeriods::isClosed('2026-10'));

        Livewire::withQueryParams(['month' => '2026-11'])->actingAs($this->finance)->test(Close::class)->assertSee('data-close-button', false);

        // November first needs October closed: a fresh page on a later month shows "close … first".
        $this->travelTo(CarbonImmutable::parse('2027-01-05 10:00', 'Asia/Tashkent'));
        Livewire::withQueryParams(['month' => '2026-12'])->actingAs($this->finance)->test(Close::class)
            ->assertSee(__('kpi_ui.close.earlier_first', ['month' => 'Noyabr 2026']));
    }

    public function test_closer_with_own_rows_is_refused_unless_sole_and_a_race_shows_who_closed(): void
    {
        $this->entry($this->finance, 5_000_000, '2026-10');

        Livewire::withQueryParams([])->actingAs($this->finance)->test(Close::class)
            ->assertSee('data-close-own', false)
            ->assertSee(__('kpi_ui.close.own_title'))
            ->call('closeMonth', true)->assertReturned(__('kpi.errors.own_rows'));

        $component = Livewire::withQueryParams([])->actingAs($this->admin)->test(Close::class)->assertDontSee('data-close-own', false);
        $this->closeMonth('2026-10', $this->admin);
        $component->call('closeMonth', true)->assertReturned(null)
            ->assertSet('raced.name', 'Akmal Dadajonov')
            ->assertSee('data-close-raced', false);
    }

    public function test_nothing_to_close_when_every_ended_month_is_closed(): void
    {
        $this->closeMonth('2026-10');
        $this->closeMonth('2026-11');

        Livewire::withQueryParams([])->actingAs($this->finance)->test(Close::class)
            ->assertSet('month', '')
            ->assertSee(__('kpi_ui.close.nothing_title'));
    }

    // ── Export ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_export_of_a_closed_month_downloads_two_logged_csv_files_and_an_open_month_is_refused(): void
    {
        $this->entry($this->sales, 30_000_000, '2026-10');

        Livewire::withQueryParams(['month' => '2026-11'])->actingAs($this->finance)->test(Export::class)
            ->assertSee('data-export-refused', false);
        $this->actingAs($this->finance)->get(route('crm.kpi.export.download', ['month' => '2026-11', 'file' => 'summary']))
            ->assertRedirect(route('crm.kpi.export', ['month' => '2026-11']));

        $this->closeMonth('2026-10');

        Livewire::withQueryParams([])->actingAs($this->finance)->test(Export::class)
            ->assertSet('month', '2026-10')
            ->assertSee('data-export-download="summary"', false)
            ->assertSee('data-export-download="entries"', false)
            ->assertSee('Bobur Aliyev')
            ->assertSee(__('kpi_ui.export.never'));

        $response = $this->actingAs($this->finance)->get(route('crm.kpi.export.download', ['month' => '2026-10', 'file' => 'entries']))->assertOk();
        $this->assertStringStartsWith("\u{FEFF}", $response->getContent());
        $this->assertStringContainsString('kpi-2026-10-yozuvlar.csv', (string) $response->headers->get('Content-Disposition'));
        $this->actingAs($this->finance)->get(route('crm.kpi.export.download', ['month' => '2026-10', 'file' => 'summary']))->assertOk();

        $this->assertSame(['ledger', 'summary'], KpiExportLog::query()->orderBy('id')->pluck('file')->all());
        Livewire::withQueryParams([])->actingAs($this->admin)->test(Export::class)->assertSee('Dilnoza Yusupova');
    }

    // ── Sidebar, badge, courier, phones ─────────────────────────────────────────────────────────────────────────

    public function test_sidebar_item_badge_and_landing(): void
    {
        $html = $this->actingAs($this->finance)->get(route('crm.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('data-nav-badge="kpi"', $html);
        $this->assertStringContainsString('href="'.route('crm.kpi.close').'"', $html);
        $this->assertMatchesRegularExpression('/data-nav-badge-warn\s+data-nav-badge="kpi"/', $html, 'past working day 5 of November, October is late');

        $html = $this->actingAs($this->sales)->get(route('crm.dashboard'))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-nav-badge="kpi"', $html);
        $this->assertStringContainsString('href="'.route('crm.kpi').'"', $html);

        $this->closeMonth('2026-10');
        $this->closeMonth('2026-11');
        $html = $this->actingAs($this->admin)->get(route('crm.dashboard'))->getContent();
        $this->assertStringNotContainsString('data-nav-badge="kpi"', $html);
        $this->assertStringContainsString('href="'.route('crm.kpi.team').'"', $html);
    }

    public function test_badge_is_indigo_until_working_day_5(): void
    {
        $this->closeMonth('2026-10');
        $html = $this->actingAs($this->finance)->get(route('crm.dashboard'))->getContent();
        $this->assertStringContainsString('data-nav-badge="kpi"', $html);
        $this->assertDoesNotMatchRegularExpression('/data-nav-badge-warn\s+data-nav-badge="kpi"/', $html);
    }

    public function test_courier_layout_has_a_kpi_link_and_the_page_shows_the_courier_measures(): void
    {
        // S15a-2 K42 (replaces K4): the courier layout gets its KPI link under Tasks.
        $html = $this->actingAs($this->courier)->get(route('crm.deliveries'))->assertOk()->getContent();
        $this->assertStringContainsString('data-courier-nav', $html);
        $this->assertStringContainsString('data-courier-kpi-nav', $html);
        $this->assertStringContainsString('href="'.route('crm.kpi').'"', $html);

        $this->actingAs($this->courier)->get(route('crm.kpi'))->assertOk()->assertDontSee(__('kpi_ui.later_empty.title'))
            ->assertSee(__('kpi_ui.names.on_time_delivery'))->assertSee('data-courier-nav', false);
    }

    public function test_every_screen_renders_in_uz_ru_and_en_without_raw_translation_keys(): void
    {
        $this->plan($this->sales, KpiCode::SalesRevenue, '2026-11', 100_000_000);
        $this->entry($this->sales, 21_000_000, '2026-10');
        $this->entry($this->sales, 50_000_000);
        $this->entry($this->sales, -5_000_000, attributes: ['reason' => KpiPeriodReason::EventMonth]);
        $this->entry($this->tech, 3_000_000, attributes: ['kpi_code' => KpiCode::ServiceRevenue]);
        $this->closeMonth('2026-10');

        foreach (['uz', 'ru', 'en'] as $locale) {
            $this->admin->forceFill(['locale' => $locale])->save();
            $this->sales->forceFill(['locale' => $locale])->save();
            $pages = [
                [$this->sales, route('crm.kpi', ['month' => '2026-11'])],
                [$this->admin, route('crm.kpi', ['month' => '2026-11'])],
                [$this->admin, route('crm.kpi.team', ['month' => '2026-11'])],
                [$this->admin, route('crm.kpi.person', ['user' => $this->sales->id, 'month' => '2026-11'])],
                [$this->admin, route('crm.kpi.unassigned')],
                [$this->admin, route('crm.kpi.plans')],
                [$this->admin, route('crm.kpi.plans', ['quarter' => '2027-1'])],
                [$this->admin, route('crm.kpi.close')],
                [$this->admin, route('crm.kpi.close', ['month' => '2026-10'])],
                [$this->admin, route('crm.kpi.export', ['month' => '2026-10'])],
            ];

            foreach ($pages as [$user, $url]) {
                $html = $this->actingAs($user)->get($url)->assertOk()->getContent();
                $this->assertDoesNotMatchRegularExpression('/kpi_ui\.|kpi\.(code|errors|export)\./', $html, "{$locale} {$url}");
            }
        }
    }

    public function test_review_round_fixes(): void
    {
        // Cap and new-client flags are green; Team phone cards keep the score flags.
        $this->plan($this->sales, KpiCode::SalesRevenue, '2026-11', 10_000_000);
        $this->plan($this->sales2, KpiCode::SalesRevenue, '2026-11', 100_000_000);
        $this->entry($this->sales, 20_000_000, attributes: ['new_client' => true]);
        $this->entry($this->sales2, 10_000_000);
        $mine = Livewire::withQueryParams(['month' => '2026-11'])->actingAs($this->sales)->test(Mine::class)->html();
        $this->assertMatchesRegularExpression('/bg-ok-bg text-ok-fg[^"]*" data-flag="cap"/', $mine);
        $this->assertMatchesRegularExpression('/bg-ok-bg text-ok-fg[^"]*">\s*'.preg_quote(__('kpi_ui.flags.new_client'), '/').'/', $mine);
        $this->assertStringContainsString(__('kpi_ui.bar.plan'), $mine);
        $team = Livewire::withQueryParams(['month' => '2026-11'])->actingAs($this->finance)->test(Team::class)->html();
        $this->assertMatchesRegularExpression('/data-team-card="'.$this->sales2->id.'".*?data-flag="low"/s', $team);

        // The Export section link shows once a month is closed.
        $this->assertArrayNotHasKey('export', KpiScreens::sections($this->finance));
        $this->closeMonth('2026-10');
        $this->assertArrayHasKey('export', KpiScreens::sections($this->finance));

        // Plans inputs carry their saved value for the live change count.
        $html = Livewire::withQueryParams(['quarter' => '2027-1'])->actingAs($this->admin)->test(Plans::class)->html();
        $this->assertStringContainsString('data-initial=""', $html);
        $this->assertStringContainsString('data-live-changed', $html);

        // The stale-import threshold is a config value (3 h by default).
        $this->assertSame(3, config('crm.kpi.import_stale_hours'));
    }

    public function test_export_summary_has_month_status_and_a_company_block(): void
    {
        $this->plan($this->sales, KpiCode::SalesRevenue, '2026-10', 10_000_000);
        $this->plan($this->sales, KpiCode::NewPayingClients, '2026-10', 1);
        $this->plan($this->tech, KpiCode::ServiceRevenue, '2026-10', 1_000_000);
        $this->entry($this->sales, 12_000_000, '2026-10', ['new_client' => true]);
        $this->entry($this->tech, 2_000_000, '2026-10', ['kpi_code' => KpiCode::ServiceRevenue]);
        $this->entry(null, 3_000_000, '2026-10');
        $this->closeMonth('2026-10');

        $rows = app(KpiExport::class)->summary('2026-10', $this->finance);
        $header = $rows[0];
        $this->assertSame(__('kpi.export.month'), $header[0]);
        $this->assertSame(__('kpi.export.status'), $header[19], 'The v1 Status column; S15a-2 measure columns follow it.');
        $byName = collect($rows)->slice(1)->keyBy(1);
        $this->assertSame('2026-10', $byName['Bobur Aliyev'][0]);
        $this->assertSame(__('kpi.export.status_scored'), $byName['Bobur Aliyev'][19]);
        $this->assertNull($byName['Sardor Toshmatov'][14], 'No technician score.');
        $this->assertSame(__('kpi.export.status_no_total'), $byName['Sardor Toshmatov'][19]);
        $this->assertSame(['3000000', null, null, __('kpi.export.status_company_only')], array_slice($byName[__('kpi.export.unassigned')], 16, 4));
        $this->assertNull($byName[__('kpi.export.unassigned')][3], 'The unassigned amount is not in the paid-revenue columns.');
        $this->assertSame('17000000', $byName[__('kpi.code.company_revenue')][16]);
        $this->assertSame(__('kpi.export.status_info_only'), $byName[__('kpi.code.company_revenue')][19]);
    }

    public function test_an_invalid_month_or_quarter_redirects_to_the_clean_url_once(): void
    {
        $this->entry($this->sales, 1_000_000, '2026-10');
        $this->closeMonth('2026-10');
        $cases = [
            [$this->sales, 'crm.kpi', [], 'month', 'abc', '2026-12', '2026-11'],
            [$this->finance, 'crm.kpi.team', [], 'month', '2031-01', '2026-12', '2026-11'],
            [$this->finance, 'crm.kpi.person', ['user' => $this->sales->id], 'month', '2026-13', '2026-12', '2026-10'],
            [$this->admin, 'crm.kpi.plans', [], 'quarter', "x'1", '2026-4', '2027-1'],
            [$this->finance, 'crm.kpi.close', [], 'month', '2026-12', '2026-11', '2026-11'],
            [$this->finance, 'crm.kpi.export', [], 'month', 'zzz', '2026-10', '2026-10'],
        ];

        foreach ($cases as [$user, $route, $parameters, $name, $bad, $clean, $valid]) {
            $this->actingAs($user)->get(route($route, $parameters + [$name => $bad]))
                ->assertRedirect(route($route, $parameters + [$name => $clean]));
            $this->actingAs($user)->get(route($route, $parameters + [$name => $valid]))->assertOk();
            $this->actingAs($user)->get(route($route, $parameters))->assertOk();
            $this->actingAs($user)->get(route($route, $parameters + [$name => $clean]))->assertOk();
        }

        // Nothing to close any more: a bad month is dropped from the URL.
        $this->closeMonth('2026-11');
        $this->actingAs($this->finance)->get(route('crm.kpi.close', ['month' => 'abc']))->assertRedirect(route('crm.kpi.close'));
    }

    public function test_phone_markup_selects_cards_and_44px_targets(): void
    {
        $this->entry($this->sales, 10_000_000);
        $mine = $this->actingAs($this->sales)->get(route('crm.kpi', ['month' => '2026-11']))->assertOk()->getContent();
        $this->assertStringContainsString('data-ledger-cards', $mine);
        $this->assertMatchesRegularExpression('/class="[^"]*@4xl:hidden[^"]*" data-ledger-cards/', $mine);
        $this->assertMatchesRegularExpression('/class="[^"]*size-11[^"]*" aria-label="'.preg_quote(__('kpi_ui.picker.previous_month'), '/').'"/', $mine);

        $team = $this->actingAs($this->finance)->get(route('crm.kpi.team', ['month' => '2026-11']))->assertOk()->getContent();
        $this->assertStringContainsString('data-kpi-section-select', $team);
        $this->assertMatchesRegularExpression('/<div class="mb-4 sm:hidden">\s*<label for="kpi-section-select"/', $team);
        $this->assertStringContainsString('data-team-card', $team);

        $plans = $this->actingAs($this->admin)->get(route('crm.kpi.plans'))->assertOk()->getContent();
        $this->assertStringContainsString('data-plans-phone', $plans);
        $this->assertMatchesRegularExpression('/class="hidden overflow-x-auto[^"]*sm:block" data-plans-grid/', $plans);
    }
}
