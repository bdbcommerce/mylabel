<?php

namespace Tests\Feature\Kpi;

use App\Livewire\Crm\Kpi\Mine;
use App\Livewire\Crm\Kpi\Person;
use App\Livewire\Crm\Kpi\Team;
use App\Models\KpiMonth;
use App\Models\Offer;
use App\Models\User;
use App\Services\Kpi\KpiPeriods;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S15a-2 part 1 screens (spec .claude/crm/kpi.html screen 9, §13, K31–K46): measure cards for both target types and
 * their states, card order, the control table, the items behind a measure (?measure=), Team rows, the drill-down,
 * the closed-month snapshot (figures as integers), K41 / K43 and the open month with live measures. Today is
 * 10 Dec 2026; the KPI started in October; November is closed with a hand-made snapshot.
 */
class KpiMeasureScreensTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $finance;

    private User $sales;

    private User $sales2;

    private User $tech;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        $this->seed(RolePermissionSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-10 11:00', 'Asia/Tashkent'));
        $this->admin = User::factory()->create(['name' => 'Akmal Dadajonov'])->assignRole('admin');
        $this->finance = User::factory()->create(['name' => 'Dilnoza Yusupova'])->assignRole('finance');
        $this->sales = User::factory()->create(['name' => 'Bobur Aliyev'])->assignRole('sales-manager');
        $this->sales2 = User::factory()->create(['name' => 'Jasur Ergashev'])->assignRole('sales-manager');
        $this->tech = User::factory()->create(['name' => 'Sardor Toshmatov'])->assignRole('technical-service');
        KpiPeriods::setStartMonth('2026-10', $this->admin);
    }

    /**
     * One snapshot measure row (KpiMeasures::result() shape); whole numbers stay integers, as JSON gives them back.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function measure(string $code, string $type, ?int $target, int|float|null $fact, array $overrides = []): array
    {
        $info = $overrides['info_only'] ?? false;

        return array_merge([
            'code' => $code, 'short' => null, 'type' => $type, 'target' => $target, 'unit' => 'pct', 'fact' => $fact,
            'numerator' => 0, 'denominator' => 0, 'count' => $fact === null ? 0 : 4, 'hits' => $fact === null ? 0 : 1,
            'gap' => $fact !== null && $target !== null ? $fact - $target : null, 'score' => null, 'info_only' => $info,
            'info_until' => $info ? '2027-02' : null, 'scored_from' => $info ? '2027-03' : '2026-10',
            'mode' => $fact === null ? 'empty' : ($info ? 'info' : 'scored'), 'counts' => ! $info && $fact !== null,
            'weight' => null, 'excluded' => [], 'control' => [], 'items' => [],
        ], $overrides);
    }

    /**
     * @param  array<string, array<string, mixed>>  $measures
     * @return array<string, mixed>
     */
    private function person(User $user, array $measures, ?float $total = null): array
    {
        return [
            'user_id' => $user->id, 'name' => $user->name, 'roles' => $user->getRoleNames()->all(),
            'kpis' => [
                'sales_revenue' => ['fact' => 100000000, 'plan' => 100000000, 'achievement' => 100, 'score' => 100, 'mode' => 'scored', 'rows' => 1, 'weight' => 61.1, 'plan_changes' => []],
                'new_paying_clients' => ['fact' => 2, 'plan' => 2, 'achievement' => 100, 'score' => 100, 'mode' => 'scored', 'rows' => 2, 'weight' => 11.1, 'plan_changes' => []],
            ],
            'measures' => $measures, 'total' => $total, 'new_client_ids' => [],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $people
     */
    private function closeNovember(array $people): void
    {
        KpiMonth::query()->create([
            'period' => '2026-11', 'closed_at' => now(), 'closed_by' => $this->finance->id, 'self_closed' => false,
            'snapshot' => [
                'period' => '2026-11', 'closed' => true, 'people' => $people,
                'company' => ['fact' => 0, 'sales' => 0, 'service' => 0, 'unassigned' => 0, 'unassigned_sales' => 0, 'unassigned_service' => 0, 'plan' => null, 'achievement' => null, 'mode' => 'info', 'plan_changes' => [], 'rows' => 0],
                'ticket_mix' => [], 'warnings' => [],
            ],
            'warnings' => [],
        ]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function salesMeasures(array $offerItems = []): array
    {
        return [
            'overdue_share' => $this->measure('overdue_share', 'not_more_than', 10, 14, ['score' => 60, 'weight' => 16.7]),
            'offer_win_rate' => $this->measure('offer_win_rate', 'at_least', 35, 40, ['score' => 114.3, 'weight' => 11.1, 'items' => $offerItems, 'count' => count($offerItems) ?: 4, 'excluded' => ['tender_offer' => 2]]),
            'price_discipline' => $this->measure('price_discipline', 'not_more_than', 5, 3, ['score' => 100, 'info_only' => true, 'scored_from' => null, 'info_until' => null]),
            'tender_win_rate' => $this->measure('tender_win_rate', 'info', null, 50, ['info_only' => true, 'scored_from' => null, 'info_until' => null, 'control' => [], 'count' => 2, 'hits' => 1]),
        ];
    }

    public function test_measure_cards_show_both_target_types_their_states_and_the_k36_order(): void
    {
        $measures = $this->salesMeasures();
        $measures['price_discipline']['control'] = ['tender_revenue' => 5000000, 'below_offer_lines' => 3, 'remainder_closed_orders' => 1, 'paid_revenue' => 9];
        $this->closeNovember([
            $this->person($this->sales, $measures, 98.5),
            $this->person($this->sales2, ['overdue_share' => $this->measure('overdue_share', 'not_more_than', 10, 25, ['score' => 0]),
                'offer_win_rate' => $this->measure('offer_win_rate', 'at_least', 35, null)]),
        ]);

        $html = Livewire::withQueryParams(['month' => '2026-11'])->actingAs($this->sales)->test(Mine::class)
            ->assertSee(__('kpi_ui.names.overdue_share'))
            ->assertSee('≤ 10,0'."\u{00A0}".'%')
            ->assertSee('+4,0 '.__('kpi_ui.measure.pp_short'))
            ->assertSee(__('kpi_ui.flags.over'))
            ->assertSee('≥ 35,0'."\u{00A0}".'%')
            ->assertSee('114,3')
            ->assertSee(__('kpi_ui.measure.not_scored'))
            ->assertSee(__('kpi_ui.measure.would_be', ['n' => '100,0']))
            ->assertSee(__('kpi_ui.control.title'))
            ->assertSee(__('kpi_ui.names.tender_win_rate'))
            ->assertSee(__('kpi.measure_control.below_offer_lines'))
            ->assertDontSee('data-control-row="paid_revenue"', false)
            ->assertSee(trans_choice('kpi_ui.total_over', 4, ['n' => 4]))
            ->assertSee('data-kpi-how-measures', false)
            ->assertDontSee('data-kpi-measure="tender_win_rate"', false)
            ->html();

        // K36: total → S1 (55) → S2 (15) → S3 (10) → S4 (10) → information-only S5 → control table.
        $positions = array_map(fn (string $needle): int => (int) strpos($html, $needle), [
            'data-kpi-total', 'data-kpi-card="sales_revenue"', 'data-kpi-measure="overdue_share"', 'data-kpi-card="new_paying_clients"',
            'data-kpi-measure="offer_win_rate"', 'data-kpi-measure="price_discipline"', 'data-kpi-control',
        ]);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions);

        Livewire::withQueryParams(['month' => '2026-11'])->actingAs($this->sales2)->test(Mine::class)
            ->assertSee(__('kpi_ui.flags.twice'))
            ->assertSee(__('kpi_ui.flags.no_items'))
            ->assertSee(__('kpi_ui.measure.empty'))
            ->assertDontSee('114,3');
    }

    public function test_items_behind_a_measure_link_only_what_the_viewer_may_open_and_count_the_excluded(): void
    {
        $own = Offer::factory()->create(['manager_id' => $this->sales->id, 'created_by' => $this->sales->id]);
        $other = Offer::factory()->create(['manager_id' => $this->sales2->id, 'created_by' => $this->sales2->id]);
        $item = fn (Offer $offer, bool $won, string $date) => [
            'type' => $offer->getMorphClass(), 'id' => (string) $offer->id, 'number' => $offer->number, 'client' => 'Mijoz '.$offer->number,
            'date' => $date, 'date2' => null, 'result' => $won ? 'accepted' : 'rejected', 'value' => 12000000, 'hit' => $won,
        ];
        $this->closeNovember([$this->person($this->sales, $this->salesMeasures([$item($own, true, '2026-11-20'), $item($other, false, '2026-11-02')]))]);

        $test = Livewire::withQueryParams(['month' => '2026-11', 'measure' => 'offer_win_rate'])->actingAs($this->sales)->test(Mine::class)
            ->assertSee('data-kpi-items="offer_win_rate"', false)
            ->assertDontSee('data-kpi-ledger', false)
            ->assertSee(route('crm.offers.show', $own))
            ->assertDontSee(route('crm.offers.show', $other))
            ->assertDontSee('Mijoz '.$other->number)
            ->assertSee('data-no-access-note', false)
            ->assertSee(trans_choice('kpi.measure_excluded.tender_offer', 2, ['count' => 2]))
            ->assertSee(__('kpi_ui.items.as_closed'));

        // Misses first (the rejected offer), then the filter chips.
        $html = $test->html();
        $this->assertLessThan(strpos($html, $own->number), strpos($html, $other->number));
        $test->call('setItemsFilter', 'hit')->assertDontSee($other->number)->assertSee($own->number)
            ->call('showMeasure', '')->assertSee('data-kpi-ledger', false)->assertSet('measure', '');

        // An admin on the drill-down opens both (finance has no offers.view: plain numbers).
        Livewire::withQueryParams(['month' => '2026-11', 'measure' => 'offer_win_rate'])->actingAs($this->admin)->test(Person::class, ['user' => $this->sales])
            ->assertSee(route('crm.offers.show', $own))->assertSee(route('crm.offers.show', $other));
    }

    public function test_an_invalid_measure_parameter_redirects_once_to_the_clean_url(): void
    {
        $this->closeNovember([$this->person($this->sales, $this->salesMeasures())]);

        $this->actingAs($this->sales)->get(route('crm.kpi', ['month' => '2026-11', 'measure' => 'bogus']))
            ->assertRedirect(route('crm.kpi', ['month' => '2026-11']));
        $this->actingAs($this->sales)->get(route('crm.kpi', ['month' => '2026-11', 'measure' => 'offer_win_rate']))->assertOk();
        $this->actingAs($this->sales)->get(route('crm.kpi', ['month' => '2026-11']))->assertOk();
        // A technician has no sales measures.
        $this->actingAs($this->tech)->get(route('crm.kpi', ['month' => '2026-11', 'measure' => 'offer_win_rate']))
            ->assertRedirect(route('crm.kpi', ['month' => '2026-11']));
        $this->actingAs($this->finance)->get(route('crm.kpi.person', ['user' => $this->sales->id, 'month' => '2026-11', 'measure' => 'x']))
            ->assertRedirect(route('crm.kpi.person', ['user' => $this->sales->id, 'month' => '2026-11']));
    }

    public function test_team_has_the_plan_target_column_measure_rows_and_info_rows_last(): void
    {
        $this->closeNovember([$this->person($this->sales, $this->salesMeasures(), 98.5)]);

        $html = Livewire::withQueryParams(['month' => '2026-11'])->actingAs($this->finance)->test(Team::class)
            ->assertSee(__('kpi_ui.terms.plan_target'))
            ->assertSee('data-team-measure="overdue_share"', false)
            ->assertSee('data-team-measure-line="offer_win_rate"', false)
            ->assertSee(trans_choice('kpi_ui.team.below_target', 1, ['n' => 1]))
            ->html();

        $this->assertLessThan(strpos($html, 'data-team-measure="price_discipline"'), strpos($html, 'data-team-measure="offer_win_rate"'));
        $this->assertMatchesRegularExpression('/text-ink-soft"[^>]*data-team-measure="price_discipline"/', $html);
    }

    public function test_k41_collapsed_list_k43_notice_and_own_figures_only(): void
    {
        $info = fn (string $code, string $type, int $target) => $this->measure($code, $type, $target, 12, ['info_only' => true, 'score' => 80]);
        $this->closeNovember([
            $this->person($this->sales, ['overdue_share' => $info('overdue_share', 'not_more_than', 10), 'offer_win_rate' => $info('offer_win_rate', 'at_least', 35)]),
            $this->person($this->sales2, ['overdue_share' => $this->measure('overdue_share', 'not_more_than', 10, 77)]),
        ]);

        Livewire::withQueryParams(['month' => '2026-11'])->actingAs($this->sales)->test(Mine::class)
            ->assertSee('data-kpi-all-info', false)
            ->assertSee('data-kpi-collapsed', false)
            ->assertSee('data-kpi-row="offer_win_rate"', false)
            ->assertSee(__('kpi_ui.flags.info_short'))
            ->assertDontSee('77,0');

        // A technician (one card) keeps stacked cards.
        Livewire::withQueryParams(['month' => '2026-11'])->actingAs($this->tech)->test(Mine::class)->assertDontSee('data-kpi-collapsed', false);
    }

    public function test_review_round_amounts_flags_footer_and_team_marks(): void
    {
        $measures = $this->salesMeasures();
        $measures['overdue_share'] = $this->measure('overdue_share', 'not_more_than', 10, 14, ['score' => 60, 'numerator' => 21700000, 'denominator' => 155000000, 'count' => 11, 'hits' => 3, 'basis' => 'amount',
            'items' => [['type' => 'client_invoice', 'id' => '01aaaaaaaaaaaaaaaaaaaaaaaa', 'number' => 'INV-1', 'client' => null, 'date' => '2026-11-10', 'date2' => null, 'result' => 'overdue', 'days' => 5, 'value' => 21700000, 'hit' => true]]]);
        $measures['offer_win_rate'] = $this->measure('offer_win_rate', 'at_least', 35, 60, ['score' => 150, 'weight' => 11.1]);
        $measures['tender_win_rate']['control'] = ['amount_rate' => 42.5];
        $measures['price_discipline']['weight'] = null;
        $measures['price_discipline']['control'] = ['below_offer_lines' => 3];
        $low = $this->measure('offer_win_rate', 'at_least', 35, 10, ['score' => 0]);
        $this->closeNovember([$this->person($this->sales, $measures, 90), $this->person($this->sales2, ['offer_win_rate' => $low])]);

        Livewire::withQueryParams(['month' => '2026-11'])->actingAs($this->sales)->test(Mine::class)
            ->assertSee('21'."\u{00A0}".'700'."\u{00A0}".'000 / 155'."\u{00A0}".'000'."\u{00A0}".'000')
            ->assertSee(__('kpi_ui.flags.cap'))
            ->assertSee(__('kpi_ui.control.by_amount', ['n' => '42,5'."\u{00A0}".'%']))
            ->assertSee(__('kpi_ui.control.basis.below_offer_lines'), false)
            ->assertSee('data-row-flag', false)
            ->assertDontSee('vazn 0', false)
            ->call('showMeasure', 'overdue_share')
            ->assertSee('data-items-totals', false)
            ->assertSee(__('kpi_ui.items.date_label.overdue_share'));

        Livewire::withQueryParams(['month' => '2026-11'])->actingAs($this->finance)->test(Team::class)->assertSee('data-team-low', false);
    }

    public function test_the_open_month_reads_live_measures_in_their_information_period(): void
    {
        $html = $this->actingAs($this->sales)->get(route('crm.kpi'))->assertOk()->getContent();
        $this->assertStringContainsString('data-kpi-measure="overdue_share"', $html);
        $this->assertStringContainsString('data-measure-mode="info"', $html);
        $this->assertStringContainsString(__('kpi_ui.flags.no_items'), $html);

        foreach (['uz', 'ru', 'en'] as $locale) {
            $this->sales->forceFill(['locale' => $locale])->save();
            $body = $this->actingAs($this->sales)->get(route('crm.kpi'))->assertOk()->getContent();
            $this->assertDoesNotMatchRegularExpression('/kpi_ui\.|kpi\.measure/', $body, $locale);
        }
    }
}
