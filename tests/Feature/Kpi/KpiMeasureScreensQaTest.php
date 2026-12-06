<?php

namespace Tests\Feature\Kpi;

use App\Enums\KpiCode;
use App\Livewire\Crm\Kpi\Mine;
use App\Livewire\Crm\Kpi\Person;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\KpiEntry;
use App\Models\Offer;
use App\Models\User;
use App\Services\Documents\OfferWorkflow;
use App\Services\Kpi\KpiMonthClose;
use App\Services\Kpi\KpiPeriods;
use App\Services\Kpi\KpiPlans;
use App\Services\Tenders\TenderWorkflow;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Feature\Payments\PaymentFixtures;
use Tests\Feature\ServiceTickets\ServiceFixtures;
use Tests\TestCase;

/**
 * S15a-2 part 1 screens — independent QA probes (qa-tester, 2026-12-04): the measure cards, the ?measure= list and
 * the Team column per role, with data written by the real workflows. Today is 10 Dec 2026 unless a test travels.
 */
class KpiMeasureScreensQaTest extends TestCase
{
    use KpiFixtures, PaymentFixtures, RefreshDatabase, ServiceFixtures;

    private ClientInvoice $openInvoice;

    private Offer $offer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpService();
        $this->fakeQueueButKpi();
        $this->at('2026-12-10 11:00');
        // The sales manager: one paid order, one open invoice (not due yet), one offer sent and waiting.
        $this->pay($this->issued());
        $this->openInvoice = $this->issued();
        $this->offer = $this->sentOffer();
        $this->at('2026-12-10 11:05');
    }

    private function at(string $moment): void
    {
        $this->travelTo(CarbonImmutable::parse($moment, config('app.timezone')));
    }

    private function sentOffer(int $printers = 1): Offer
    {
        $offer = app(OfferWorkflow::class)->create($this->salesManager, ['company_id' => $this->annualClient->id], [['product_id' => $this->printer->id, 'qty' => $printers]]);

        return app(OfferWorkflow::class)->send($offer, $this->salesManager)->fresh();
    }

    /**
     * @return list<string>
     */
    private static function hooks(TestResponse|string $page, string $attribute): array
    {
        preg_match_all('/'.$attribute.'="([^"]*)"/', $page instanceof TestResponse ? $page->getContent() : $page, $matches);

        return $matches[1];
    }

    private function followed(User $user, string $url): array
    {
        $hops = 0;
        $response = $this->actingAs($user)->get($url);

        while ($response->isRedirect() && $hops < 6) {
            $hops++;
            $url = $response->headers->get('Location');
            $response = $this->actingAs($user)->get($url);
        }

        return [$hops, $url, $response];
    }

    public function test_cards_per_role_in_an_information_month(): void
    {
        app(KpiPlans::class)->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2026-12', 6_900_000, 'Reja');
        app(KpiPlans::class)->set($this->admin, $this->salesManager, KpiCode::NewPayingClients, '2026-12', 1, 'Reja');
        $page = $this->actingAs($this->salesManager)->get(route('crm.kpi'))->assertOk();
        $html = $page->getContent();
        $this->assertSame(['overdue_share', 'offer_win_rate', 'price_discipline'], array_values(array_unique(self::hooks($html, 'data-kpi-measure'))), 'Three cards; the tender rate is a control row.');
        $this->assertContains('tender_win_rate', self::hooks($html, 'data-control-row'));
        $this->assertSame(['info'], array_values(array_unique(self::hooks($html, 'data-measure-mode'))), 'December: every measure is information only.');
        $page->assertSee('data-kpi-all-info', false)->assertSee('data-would-be', false)->assertSee('data-scored-from', false);
        $this->assertStringNotContainsString('kpi_ui.', $html);
        $this->assertStringNotContainsString('kpi.measure', $html);
        // The total stays S1 + S3 while the measures are information only.
        $this->assertSame(1, preg_match('/data-kpi-formula[^>]*>([^<]+)</', $html, $formula));
        $this->assertSame(2, substr_count($formula[1], '×'), $formula[1]);

        // Another manager: own page, nothing of the first one's records.
        $other = $this->actingAs($this->otherManager)->get(route('crm.kpi'))->assertOk();
        $other->assertDontSee($this->openInvoice->number)->assertDontSee($this->offer->number);
        $this->assertContains('no-items', self::hooks($other, 'data-flag'));

        // Roles without sales measures: no measure card; the technician keeps the T3 page.
        foreach ([$this->operator, $this->courier, $this->purchaser, $this->technician] as $viewer) {
            $response = $this->actingAs($viewer)->get(route('crm.kpi', ['measure' => 'overdue_share']));
            [$hops, , $response] = $this->followed($viewer, route('crm.kpi', ['measure' => 'overdue_share']));
            $response->assertOk();
            // S15a-2 part 2: operators and couriers have their own measures now, never the sales ones.
            $this->assertSame([], array_intersect(self::hooks($response, 'data-kpi-measure'), ['overdue_share', 'offer_win_rate', 'price_discipline']), $viewer->name);
            $this->assertSame([], self::hooks($response, 'data-item-row'), $viewer->name);
            $this->assertLessThanOrEqual(1, $hops, $viewer->name);
        }

        $this->actingAs($this->technician)->get(route('crm.kpi'))->assertOk()->assertSee('data-kpi-tech-total', false)->assertSee('data-kpi-card="service_revenue"', false);
        $this->actingAs($this->purchaser)->get(route('crm.kpi'))->assertOk()->assertDontSee('data-kpi-later-empty', false)->assertSee('data-kpi-measure="backorder_cover"', false)->assertDontSee('data-kpi-total-value', false);
        $this->assertSame(['order_processing', 'dispatch_time', 'delivery_accuracy', 'website_requests'], array_values(array_unique(self::hooks($this->actingAs($this->operator)->get(route('crm.kpi'))->assertOk(), 'data-kpi-measure'))));

        // Admin and finance drill down; everyone else is refused.
        foreach ([$this->admin, $this->finance] as $viewer) {
            $person = $this->actingAs($viewer)->get(route('crm.kpi.person', ['user' => $this->salesManager->id]))->assertOk();
            $this->assertSame(['overdue_share', 'offer_win_rate', 'price_discipline'], array_values(array_unique(self::hooks($person, 'data-kpi-measure'))));
        }

        foreach ([$this->otherManager, $this->operator, $this->technician, $this->courier, $this->purchaser] as $viewer) {
            $this->actingAs($viewer)->get(route('crm.kpi.person', ['user' => $this->salesManager->id, 'measure' => 'offer_win_rate']))->assertForbidden();
        }
    }

    public function test_the_measure_list_links_only_what_the_viewer_may_open(): void
    {
        // Own list: links and client names.
        $own = $this->actingAs($this->salesManager)->get(route('crm.kpi', ['measure' => 'offer_win_rate']))->assertOk();
        $own->assertSee('data-kpi-items', false)->assertSee(route('crm.offers.show', $this->offer))->assertSee('Samarqand Agro')->assertSee('data-back-to-ledger', false);
        $own->assertDontSee('data-as-closed', false)->assertDontSee('data-no-access-note', false);
        $this->assertSame([], self::hooks($own, 'data-ledger-row'), 'The list replaces the ledger.');

        $overdue = $this->actingAs($this->salesManager)->get(route('crm.kpi', ['measure' => 'overdue_share']))->assertOk();
        $overdue->assertSee(route('crm.invoices.show', $this->openInvoice))->assertSee($this->openInvoice->number);

        // Finance: reads everyone, opens invoices, has no offers → plain number, no client, a note.
        $this->assertFalse($this->finance->can('offers.view'));
        $finance = $this->actingAs($this->finance)->get(route('crm.kpi.person', ['user' => $this->salesManager->id, 'measure' => 'offer_win_rate']))->assertOk();
        $finance->assertSee($this->offer->number)->assertDontSee(route('crm.offers.show', $this->offer))->assertSee('data-plain-number', false)->assertSee('data-no-access-note', false);
        $items = substr($finance->getContent(), strpos($finance->getContent(), 'data-kpi-items'));
        $this->assertStringNotContainsString('Samarqand Agro', $items, 'No client name for a record the viewer can’t open.');
        $this->actingAs($this->finance)->get(route('crm.kpi.person', ['user' => $this->salesManager->id, 'measure' => 'overdue_share']))->assertOk()
            ->assertSee(route('crm.invoices.show', $this->openInvoice));

        // Admin opens everything.
        $this->actingAs($this->admin)->get(route('crm.kpi.person', ['user' => $this->salesManager->id, 'measure' => 'offer_win_rate']))->assertOk()
            ->assertSee(route('crm.offers.show', $this->offer))->assertDontSee('data-no-access-note', false);

        // Payment numbers on the ledger are still hidden without payments.view.
        $ledger = $this->actingAs($this->salesManager)->get(route('crm.kpi'))->assertOk();
        $this->assertNotSame([], self::hooks($ledger, 'data-ledger-row'));
        $ledger->assertDontSee('PAY-');
    }

    public function test_invalid_measure_parameters_redirect_cleanly_without_a_loop(): void
    {
        $cases = [
            [$this->salesManager, route('crm.kpi', ['measure' => 'bogus']), '/crm/kpi'],
            [$this->salesManager, route('crm.kpi', ['measure' => 'bogus', 'month' => 'abc']), '/crm/kpi?month=2026-12'],
            [$this->salesManager, route('crm.kpi', ['measure' => 'overdue_share', 'month' => '2031-01']), '/crm/kpi?month=2026-12&measure=overdue_share'],
            [$this->technician, route('crm.kpi', ['measure' => 'overdue_share']), '/crm/kpi'],
            [$this->admin, route('crm.kpi.person', ['user' => $this->technician->id, 'measure' => 'offer_win_rate']), '/crm/kpi/team/'.$this->technician->id],
            [$this->admin, route('crm.kpi.person', ['user' => $this->salesManager->id, 'measure' => 'bogus', 'month' => 'x']), '/crm/kpi/team/'.$this->salesManager->id.'?month=2026-12'],
            [$this->admin, route('crm.kpi.unassigned', ['measure' => 'overdue_share']), '/crm/kpi/team/unassigned'],
        ];

        foreach ($cases as [$user, $url, $expected]) {
            [$hops, $final, $response] = $this->followed($user, $url);
            $response->assertOk();
            $this->assertGreaterThanOrEqual(1, $hops, $url);
            $this->assertLessThanOrEqual(2, $hops, $url.' looped');
            $path = parse_url($final, PHP_URL_PATH).(parse_url($final, PHP_URL_QUERY) ? '?'.parse_url($final, PHP_URL_QUERY) : '');
            parse_str((string) parse_url($expected, PHP_URL_QUERY), $want);
            parse_str((string) parse_url($final, PHP_URL_QUERY), $got);
            $this->assertSame(parse_url($expected, PHP_URL_PATH), parse_url($final, PHP_URL_PATH), $url);
            $this->assertEquals($want, $got, $url.' → '.$path);
        }

        // Valid ones never redirect.
        $this->actingAs($this->salesManager)->get(route('crm.kpi', ['measure' => 'overdue_share', 'items' => 'miss']))->assertOk();
        $this->actingAs($this->salesManager)->get(route('crm.kpi', ['measure' => 'price_discipline', 'items' => 'junk']))->assertOk();
    }

    public function test_livewire_tampering_never_reaches_another_persons_items(): void
    {
        $mine = Livewire::actingAs($this->otherManager)->test(Mine::class)->assertOk();
        $mine->call('showMeasure', 'offer_win_rate')->assertOk()->assertDontSee($this->offer->number)->assertDontSee($this->openInvoice->number);
        $mine->set('measure', 'overdue_share')->assertOk()->assertDontSee($this->openInvoice->number);
        $mine->set('measure', 'bogus')->assertSet('measure', '');
        $mine->set('itemsPage', 99)->set('itemsFilter', 'junk')->assertOk();

        try {
            $mine->set('subjectId', $this->salesManager->id);
        } catch (\Throwable) {
        }

        $mine->assertDontSee($this->offer->number);

        // A technician asking for a sales measure gets the ledger, not a list.
        $tech = Livewire::actingAs($this->technician)->test(Mine::class)->call('showMeasure', 'overdue_share')->assertOk();
        $this->assertStringNotContainsString('data-kpi-items', $tech->html());

        // The drill-down: refused for a manager; the subject is locked for those who may open it.
        Livewire::actingAs($this->otherManager)->test(Person::class, ['user' => $this->salesManager])->assertForbidden();
        $person = Livewire::actingAs($this->finance)->test(Person::class, ['user' => $this->otherManager])->assertOk();

        try {
            $person->set('subjectId', $this->salesManager->id);
            $this->fail('subjectId is not locked.');
        } catch (\Throwable $exception) {
            $this->assertStringContainsString('subjectId', $exception->getMessage());
        }

        // A role change mid-session is re-checked.
        $finance = Livewire::actingAs($this->finance)->test(Person::class, ['user' => $this->salesManager])->assertOk();
        $this->finance->syncRoles(['operator']);
        $finance->call('showMeasure', 'offer_win_rate')->assertForbidden();
    }

    public function test_the_list_pages_by_25_misses_first_with_chips_and_the_excluded_footer(): void
    {
        // 26 more offers sent in December; two accepted (hits), one linked to a tender (excluded).
        $offers = collect(range(1, 26))->map(fn (): Offer => $this->sentOffer());
        app(OfferWorkflow::class)->accept($offers[0]->fresh(), $this->salesManager);
        app(OfferWorkflow::class)->accept($offers[1]->fresh(), $this->salesManager);
        $tender = app(TenderWorkflow::class)->create($this->salesManager, ['company_id' => $this->annualClient->id, 'title' => 'Lot', 'deadline_at' => now()->addDays(5)->format('Y-m-d H:i')]);
        app(TenderWorkflow::class)->linkOffer($tender, $offers[2]->fresh(), $this->salesManager);
        $this->at('2026-12-10 12:00');

        $list = Livewire::actingAs($this->salesManager)->test(Mine::class)->call('showMeasure', 'offer_win_rate')->assertOk();
        $html = $list->html();
        $table = substr($html, strpos($html, 'data-items-table'));
        $rows = self::hooks($table, 'data-item-miss');
        $this->assertCount(25, $rows, '26 counted offers (27 sent, one excluded): 25 on the first page.');
        $this->assertSame(array_fill(0, 24, '1'), array_slice($rows, 0, 24), 'Misses (not won) first.');
        $this->assertStringContainsString('data-items-excluded', $html);

        $list->call('nextItems');
        $this->assertCount(1, self::hooks(substr($list->html(), strpos($list->html(), 'data-items-table')), 'data-item-miss'));
        $list->call('nextItems')->assertSet('itemsPage', 2);

        $list->call('setItemsFilter', 'hit')->assertSet('itemsPage', 1);
        $this->assertSame(['0', '0'], self::hooks(substr($list->html(), strpos($list->html(), 'data-items-table')), 'data-item-miss'));
        $list->call('setItemsFilter', 'miss');
        $this->assertCount(24, self::hooks(substr($list->html(), strpos($list->html(), 'data-items-table')), 'data-item-miss'));

        // Back to the ledger.
        $list->call('showMeasure', '')->assertSet('measure', '');
        $this->assertStringNotContainsString('data-kpi-items', $list->html());
        $this->assertStringContainsString('data-ledger-row', $list->html());
    }

    public function test_a_scored_month_shows_scores_flags_and_the_four_part_total(): void
    {
        $this->at('2027-03-05 10:00');
        $plans = app(KpiPlans::class);
        $plans->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2027-03', 6_900_000, 'Reja');
        $plans->set($this->admin, $this->salesManager, KpiCode::NewPayingClients, '2027-03', 1, 'Reja');
        // December's open invoice is long overdue: S2 = 100 % overdue (twice the limit and more). One offer waiting: S4 0 %.
        $this->sentOffer();
        // A paid March order of another client of this manager (the first client is credit-blocked by the overdue invoice).
        $second = Company::factory()->managedBy($this->salesManager)->create(['price_type_id' => $this->priceType->id]);
        $this->pay($this->issued($second));
        $this->at('2027-03-05 10:05');

        $page = $this->actingAs($this->salesManager)->get(route('crm.kpi'))->assertOk();
        $html = $page->getContent();
        $modes = array_combine(self::hooks($html, 'data-kpi-measure'), self::hooks($html, 'data-measure-mode'));
        $this->assertSame('scored', $modes['overdue_share']);
        $this->assertSame('scored', $modes['offer_win_rate']);
        $this->assertSame('info', $modes['price_discipline'] ?? 'info');
        $flags = self::hooks($html, 'data-flag');
        $this->assertContains('twice', $flags, 'Overdue share at twice the limit or more.');
        $this->assertContains('low', $flags, 'Win rate below 70 % of the target.');
        $page->assertSee('data-measure-score', false)->assertDontSee('data-kpi-all-info', false);

        // The formula has four parts (S1, S2, S3, S4).
        $this->assertSame(1, preg_match('/data-kpi-formula[^>]*>([^<]+)</', $html, $formula));
        $this->assertSame(4, substr_count($formula[1], '×'), $formula[1]);

        // Pay the invoice: nothing open → S2 has no items; the total has three parts.
        $this->pay($this->openInvoice);
        $this->at('2027-03-05 10:10');
        $html = $this->actingAs($this->salesManager)->get(route('crm.kpi'))->assertOk()->getContent();
        $modes = array_combine(self::hooks($html, 'data-kpi-measure'), self::hooks($html, 'data-measure-mode'));
        $this->assertSame('empty', $modes['overdue_share']);
        $this->assertContains('no-items', self::hooks($html, 'data-flag'));
        $this->assertSame(1, preg_match('/data-kpi-formula[^>]*>([^<]+)</', $html, $formula));
        $this->assertSame(3, substr_count($formula[1], '×'), $formula[1]);
    }

    public function test_a_closed_month_shows_the_frozen_cards_and_list_after_later_edits(): void
    {
        KpiPeriods::setStartMonth('2026-12');
        $this->at('2027-01-04 10:00');
        app(KpiMonthClose::class)->close('2026-12', $this->finance);

        // Later: the invoice is paid, the offer accepted, the client renamed.
        $this->at('2027-01-05 10:00');
        $this->pay($this->openInvoice);
        $this->annualClient->update(['short_name' => 'Yangi nom']);
        DB::table('offers')->where('id', $this->offer->id)->update(['status' => 'rejected']);

        foreach ([[$this->salesManager, route('crm.kpi', ['month' => '2026-12', 'measure' => 'overdue_share'])], [$this->admin, route('crm.kpi.person', ['user' => $this->salesManager->id, 'month' => '2026-12', 'measure' => 'overdue_share'])]] as [$viewer, $url]) {
            $page = $this->actingAs($viewer)->get($url)->assertOk();
            $page->assertSee('data-as-closed', false)->assertSee($this->openInvoice->number);
            $items = substr($page->getContent(), strpos($page->getContent(), 'data-kpi-items'));
            $this->assertStringContainsString('Samarqand Agro', $items);
            $this->assertStringNotContainsString('Yangi nom', $items);
        }

        $waiting = $this->actingAs($this->salesManager)->get(route('crm.kpi', ['month' => '2026-12', 'measure' => 'offer_win_rate']))->assertOk();
        $waiting->assertSee($this->offer->number)->assertSee(__('kpi.measure_result.waiting'))->assertDontSee(__('kpi.measure_result.rejected'));

        // January (open) follows the documents.
        $live = $this->actingAs($this->salesManager)->get(route('crm.kpi', ['month' => '2027-01', 'measure' => 'offer_win_rate']))->assertOk();
        $live->assertDontSee('data-as-closed', false)->assertSee(__('kpi.measure_result.rejected'));
    }

    public function test_retest_months_closed_before_this_change_still_render(): void
    {
        KpiPeriods::setStartMonth('2026-12');
        app(KpiPlans::class)->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2026-12', 6_900_000, 'Reja');
        app(KpiPlans::class)->set($this->admin, $this->salesManager, KpiCode::NewPayingClients, '2026-12', 1, 'Reja');
        $this->at('2027-01-04 10:00');
        app(KpiMonthClose::class)->close('2026-12', $this->finance);
        $pages = [
            [$this->salesManager, route('crm.kpi', ['month' => '2026-12'])],
            [$this->salesManager, route('crm.kpi', ['month' => '2026-12', 'measure' => 'overdue_share'])],
            [$this->admin, route('crm.kpi.team', ['month' => '2026-12'])],
            [$this->admin, route('crm.kpi.person', ['user' => $this->salesManager->id, 'month' => '2026-12', 'measure' => 'offer_win_rate'])],
            [$this->finance, route('crm.kpi.export', ['month' => '2026-12'])],
            [$this->finance, route('crm.kpi.export.download', ['month' => '2026-12', 'file' => 'summary'])],
        ];
        $rewrite = function (callable $change): void {
            $snapshot = json_decode((string) DB::table('kpi_months')->where('period', '2026-12')->value('snapshot'), true);
            $snapshot['people'] = array_map($change, $snapshot['people']);
            DB::table('kpi_months')->where('period', '2026-12')->update(['snapshot' => json_encode($snapshot)]);
        };

        // 1. A snapshot written by part 1's backend: measures without `basis`.
        $rewrite(function (array $person): array {
            foreach ($person['measures'] ?? [] as $code => $measure) {
                unset($person['measures'][$code]['basis']);
            }

            return $person;
        });

        foreach ($pages as [$viewer, $url]) {
            $page = $this->actingAs($viewer)->get($url)->assertOk();
            $this->assertStringNotContainsString('kpi_ui.', strip_tags($page->getContent()), $url);
        }

        $own = $this->actingAs($this->salesManager)->get(route('crm.kpi', ['month' => '2026-12']))->assertOk();
        $this->assertSame(['overdue_share', 'offer_win_rate', 'price_discipline'], array_values(array_unique(self::hooks($own, 'data-kpi-measure'))));
        $own->assertSee('data-kpi-formula', false);

        // 2. A snapshot from the first version (S15a): no `measures` key at all.
        $rewrite(function (array $person): array {
            unset($person['measures']);

            return $person;
        });

        foreach ($pages as [$viewer, $url]) {
            $this->actingAs($viewer)->get($url)->assertOk();
        }

        $old = $this->actingAs($this->salesManager)->get(route('crm.kpi', ['month' => '2026-12']))->assertOk();
        $this->assertSame([], self::hooks($old, 'data-kpi-measure'), 'No measure cards for a month closed before measures existed.');
        $old->assertSee('data-kpi-total', false)->assertSee('data-kpi-card="sales_revenue"', false);
        // ?measure= on such a month falls back to the ledger.
        $ledger = $this->actingAs($this->salesManager)->get(route('crm.kpi', ['month' => '2026-12', 'measure' => 'overdue_share']))->assertOk();
        $this->assertStringNotContainsString('data-kpi-items', $ledger->getContent());
        $this->assertNotSame([], self::hooks($ledger, 'data-ledger-row'));
    }

    public function test_retest_technician_page_and_phone_link_markup(): void
    {
        $ready = $this->service()->workDone($this->approvedRepair()->fresh(), $this->technician, ['resolution' => 'repaired']);
        $invoice = $this->workflow()->issue($this->workflow()->createForServiceTicket($ready->fresh(), $this->finance), $this->finance);
        $this->pay($invoice);
        app(KpiPlans::class)->set($this->admin, $this->technician, KpiCode::ServiceRevenue, '2026-12', 1_000_000, 'Reja');
        $this->at('2026-12-10 11:30');

        $page = $this->actingAs($this->technician)->get(route('crm.kpi'))->assertOk();
        $html = $page->getContent();
        $page->assertSee('data-kpi-tech-total', false)->assertSee('data-kpi-card="service_revenue"', false)->assertDontSee('data-kpi-score', false);
        $this->assertSame(['repair_turnaround', 'first_time_fix', 'billing_overrides', 'pre_sale_turnaround', 'on_site_on_time'], array_values(array_unique(self::hooks($html, 'data-kpi-measure'))), 'S15a-2 part 3: the technician page carries the T measure cards, still no score in an information month.');
        $this->assertStringNotContainsString('0 %', strip_tags(substr($html, (int) strpos($html, 'data-kpi-tech-total'), 1500)), 'Never "vazn 0 %".');
        $this->assertNotSame([], self::hooks($html, 'data-ledger-row'));

        // Admin drill-down of the technician: the invoice and payment links of the ledger carry the phone height class.
        $admin = $this->actingAs($this->admin)->get(route('crm.kpi.person', ['user' => $this->technician->id]))->assertOk()->getContent();
        preg_match_all('/<a href="[^"]*\/crm\/(invoices|payments)\/[^"]*" class="([^"]*)"/', substr($admin, (int) strpos($admin, 'data-ledger-cards'), (int) strpos($admin, '</ul>', (int) strpos($admin, 'data-ledger-cards')) - (int) strpos($admin, 'data-ledger-cards')), $links);
        $this->assertNotSame([], $links[2]);

        foreach ($links[2] as $class) {
            $this->assertStringContainsString('min-h-11', $class);
        }
    }

    public function test_team_shows_measures_for_admin_and_finance_and_its_queries_do_not_grow_with_people(): void
    {
        foreach ([$this->admin, $this->finance] as $viewer) {
            $page = $this->actingAs($viewer)->get(route('crm.kpi.team'))->assertOk();
            $lines = self::hooks($page, 'data-team-measure-line');
            $this->assertContains('overdue_share', $lines);
            $this->assertContains('offer_win_rate', $lines);
            $this->assertStringNotContainsString('kpi_ui.', $page->getContent());
        }

        foreach ([$this->salesManager, $this->operator, $this->technician, $this->courier, $this->purchaser] as $viewer) {
            $this->actingAs($viewer)->get(route('crm.kpi.team'))->assertForbidden();
        }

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
                $manager = User::factory()->create()->assignRole('sales-manager');
                KpiEntry::factory()->create(['user_id' => $manager->id, 'user_name' => $manager->name, 'period' => '2026-12', 'amount' => 500_000 * $index]);
                Offer::factory()->sent()->create(['company_id' => $this->annualClient->id, 'manager_id' => $manager->id, 'total' => 1_000_000]);
            }
        };

        $grow(3);
        $before = $count();
        $grow(12);
        $after = $count();
        $this->assertLessThanOrEqual($before + 2, $after, "Team: {$before} queries with 5 managers, {$after} with 17.");
    }

    public function test_every_language_renders_the_measure_screens_without_raw_keys(): void
    {
        foreach (['uz', 'ru', 'en'] as $locale) {
            $this->salesManager->forceFill(['locale' => $locale])->save();
            $this->admin->forceFill(['locale' => $locale])->save();

            foreach ([
                [$this->salesManager, route('crm.kpi')],
                [$this->salesManager, route('crm.kpi', ['measure' => 'overdue_share'])],
                [$this->salesManager, route('crm.kpi', ['measure' => 'offer_win_rate'])],
                [$this->salesManager, route('crm.kpi', ['measure' => 'price_discipline'])],
                [$this->admin, route('crm.kpi.team')],
                [$this->admin, route('crm.kpi.person', ['user' => $this->salesManager->id, 'measure' => 'offer_win_rate'])],
            ] as [$viewer, $url]) {
                $html = $this->actingAs($viewer->fresh())->get($url)->assertOk()->getContent();
                $this->assertSame(0, preg_match('/\b(kpi_ui|kpi|crm)\.[a-z_]+(\.[a-z_0-9]+)+/', strip_tags($html), $raw), "{$locale} {$url}: ".($raw[0] ?? ''));
                $this->assertStringContainsString('lang="'.$locale.'"', $html);
            }
        }
    }

    public function test_phone_structure_collapsed_list_and_item_cards(): void
    {
        $html = $this->actingAs($this->salesManager)->get(route('crm.kpi', ['measure' => 'offer_win_rate']))->assertOk()->getContent();
        $this->assertStringContainsString('data-kpi-collapsed', $html);
        $rows = self::hooks($html, 'data-kpi-row');
        $this->assertSame(['sales_revenue', 'new_paying_clients', 'overdue_share', 'offer_win_rate', 'price_discipline'], $rows, 'K36 order in the collapsed list: scored first by weight, then information-only by weight.');
        $this->assertStringContainsString('data-items-cards', $html);
        $this->assertStringContainsString('data-items-table', $html);
    }
}
