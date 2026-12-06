<?php

namespace Tests\Feature\Kpi;

use App\Enums\KpiCode;
use App\Enums\KpiMeasure;
use App\Livewire\Crm\Kpi\Close;
use App\Livewire\Crm\Kpi\Export;
use App\Livewire\Crm\Kpi\Mine;
use App\Livewire\Crm\Kpi\Person;
use App\Livewire\Crm\Kpi\Plans;
use App\Livewire\Crm\Kpi\Team;
use App\Models\KpiEntry;
use App\Models\KpiExportLog;
use App\Models\KpiMonth;
use App\Models\KpiPlan;
use App\Models\KpiPlanChange;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\Kpi\KpiExport;
use App\Services\Kpi\KpiMonthClose;
use App\Services\Kpi\KpiPeriods;
use App\Services\Kpi\KpiPlans;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Payments\PaymentFixtures;
use Tests\Feature\ServiceTickets\ServiceFixtures;
use Tests\TestCase;

/**
 * S15a part 2 — independent QA probes of the KPI screens (qa-tester, 2026-12-02): rights per role on every route and
 * Livewire action, tampering, states and data, on ledger rows written by the real workflows. Today is 2 Dec 2026; the
 * KPI started in November; November has one paid order of each sales manager's kind and waits for a close.
 */
class KpiScreensQaTest extends TestCase
{
    use KpiFixtures, PaymentFixtures, RefreshDatabase, ServiceFixtures;

    private Order $novemberOrder;

    private Payment $novemberPayment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpService();
        $this->fakeQueueButKpi();
        KpiPeriods::setStartMonth('2026-11', $this->admin);
        $this->at('2026-11-12 10:00');
        $this->novemberOrder = $this->acceptedOrder($this->annualClient, [[$this->printer, 1]]);
        $this->novemberPayment = $this->pay($this->issuedInvoice($this->deliver($this->novemberOrder, $this->printer, 1)));
        $this->at('2026-12-02 10:00');
    }

    private function at(string $moment): void
    {
        $this->travelTo(CarbonImmutable::parse($moment, config('app.timezone')));
    }

    /**
     * @return array<string, User>
     */
    private function everyone(): array
    {
        return [
            'admin' => $this->admin, 'finance' => $this->finance, 'sales-manager' => $this->salesManager, 'operator' => $this->operator,
            'delivery' => $this->courier, 'technical-service' => $this->technician, 'purchase-manager' => $this->purchaser,
        ];
    }

    public function test_every_route_per_role_and_outsiders(): void
    {
        app(KpiMonthClose::class)->close('2026-11', $this->finance);
        $open = ['crm.kpi' => []];
        $closed = [
            'crm.kpi.team' => [], 'crm.kpi.unassigned' => [], 'crm.kpi.person' => ['user' => $this->salesManager->id], 'crm.kpi.plans' => [],
            'crm.kpi.close' => [], 'crm.kpi.export' => [], 'crm.kpi.export.download' => ['month' => '2026-11', 'file' => 'summary'],
        ];

        foreach ($this->everyone() as $role => $user) {
            $all = in_array($role, ['admin', 'finance'], true);

            foreach ($open as $route => $parameters) {
                $this->actingAs($user)->get(route($route, $parameters))->assertOk();
            }

            foreach ($closed as $route => $parameters) {
                $response = $this->actingAs($user)->get(route($route, $parameters));
                $all ? $response->assertOk() : $response->assertForbidden();
            }

            // Tampering with the drill-down and the month never opens someone else's figures.
            if (! $all) {
                $this->actingAs($user)->get(route('crm.kpi.person', ['user' => $user->id]))->assertForbidden();
                $this->actingAs($user)->get('/crm/kpi?month=2026-11&user='.$this->salesManager->id.'&subjectId='.$this->salesManager->id)
                    ->assertOk()->assertDontSee($role === 'sales-manager' ? 'never-there' : '6 900 000');
            }
        }

        $this->assertSame(2, KpiExportLog::count(), 'Only the admin and finance downloads were logged.');

        foreach ([User::factory()->create()->assignRole('customer'), User::factory()->create()] as $outsider) {
            foreach (array_merge($open, $closed) as $route => $parameters) {
                $this->assertContains($this->actingAs($outsider)->get(route($route, $parameters))->getStatusCode(), [302, 403], $route);
            }
        }

        auth()->logout();
        $this->get(route('crm.kpi'))->assertRedirect();
        $this->get(route('crm.kpi.export.download', ['month' => '2026-11', 'file' => 'summary']))->assertRedirect();
        $this->actingAs($this->admin)->get('/crm/kpi/export/2026-11/other')->assertNotFound();
        $this->actingAs($this->admin)->get('/crm/kpi/export/2026-13/summary')->assertNotFound();
        $this->actingAs($this->admin)->get('/crm/kpi/team/abc')->assertNotFound();
        $this->actingAs($this->admin)->get('/crm/kpi/team/999999')->assertNotFound();
        $this->assertSame(2, KpiExportLog::count());
    }

    public function test_livewire_components_and_actions_called_directly_per_role(): void
    {
        foreach ($this->everyone() as $role => $user) {
            $all = in_array($role, ['admin', 'finance'], true);
            $this->actingAs($user);

            foreach ([Team::class, Plans::class, Close::class, Export::class] as $component) {
                $test = Livewire::test($component);
                $all ? $test->assertOk() : $test->assertForbidden();
            }

            $person = Livewire::test(Person::class, ['user' => $this->salesManager]);
            $all ? $person->assertOk() : $person->assertForbidden();
            Livewire::test(Mine::class)->assertOk();
        }

        // Finance reads Plans but every writing action is refused.
        $plans = fn () => Livewire::actingAs($this->finance)->test(Plans::class)->assertOk();
        $key = Plans::key($this->salesManager->id, KpiCode::SalesRevenue, '2027-01');
        $started = Plans::key($this->salesManager->id, KpiCode::SalesRevenue, '2026-12');

        foreach ([
            fn () => $plans()->set("cells.{$key}", '5000000')->call('save'),
            fn () => $plans()->call('changePlan', $started, '5000000', 'Sabab'),
            fn () => $plans()->call('fillQuarter', $this->salesManager->id.'__sales_revenue', 'same', '5000000'),
            fn () => $plans()->call('copyPrevious', '2027-01', true),
            fn () => $plans()->call('copyChoices'),
        ] as $attempt) {
            $attempt()->assertForbidden();
        }

        $this->assertSame(0, KpiPlan::count());
        $this->assertSame(0, KpiPlanChange::count());

        // A role change mid-session: the component re-checks on every request.
        $team = Livewire::actingAs($this->finance)->test(Team::class);
        $this->finance->syncRoles(['operator']);
        $team->call('previousMonth')->assertForbidden();
    }

    public function test_locked_and_public_properties_can_not_be_tampered_into_other_peoples_data(): void
    {
        $person = Livewire::actingAs($this->admin)->test(Person::class, ['user' => $this->salesManager]);

        try {
            $person->set('subjectId', $this->otherManager->id);
            $this->fail('subjectId is not locked.');
        } catch (\Throwable $exception) {
            $this->assertStringContainsString('subjectId', $exception->getMessage());
        }

        $plans = Livewire::actingAs($this->admin)->test(Plans::class);

        try {
            $plans->set('original', ['0__company_revenue__202612' => '']);
            $this->fail('original is not locked.');
        } catch (\Throwable $exception) {
            $this->assertStringContainsString('original', $exception->getMessage());
        }

        // A cell key the grid never offered (a started month, a closed month, a customer) is ignored or refused by Save.
        $customer = User::factory()->create()->assignRole('customer');
        $plans->set('cells.'.Plans::key($this->salesManager->id, KpiCode::SalesRevenue, '2026-12'), '1000000')
            ->set('cells.'.Plans::key($this->salesManager->id, KpiCode::SalesRevenue, '2026-11'), '1000000')
            ->set('cells.'.Plans::key($customer->id, KpiCode::SalesRevenue, '2027-01'), '1000000')
            ->call('save');
        $this->assertSame(0, KpiPlan::count());

        // changePlan for someone who is not staff, for a future month and for a closed month.
        $this->assertNotNull($plans->call('changePlan', Plans::key($customer->id, KpiCode::SalesRevenue, '2026-12'), '1000000', 'x')->get('cells'));
        $this->assertSame(0, KpiPlan::count());
        app(KpiMonthClose::class)->close('2026-11', $this->finance);
        $plans->call('changePlan', Plans::key($this->salesManager->id, KpiCode::SalesRevenue, '2026-11'), '1000000', 'x');
        $plans->call('changePlan', Plans::key($this->salesManager->id, KpiCode::SalesRevenue, '2027-02'), '1000000', 'x');
        $plans->call('changePlan', Plans::key($this->salesManager->id, KpiCode::CompanyRevenue, '2026-12'), '1000000', 'x');
        $plans->call('changePlan', Plans::key(null, KpiCode::SalesRevenue, '2026-12'), '1000000', 'x');
        $this->assertSame(0, KpiPlan::count());

        // Month / quarter parameters with garbage never break a page.
        foreach ([Mine::class, Team::class] as $component) {
            Livewire::actingAs($this->admin)->test($component)->set('month', 'abc')->assertOk()->assertSet('month', '2026-12')
                ->set('month', '2031-01')->assertSet('month', '2026-12')->set('month', '2026-10')->assertSet('month', '2026-12');
        }

        Livewire::actingAs($this->admin)->test(Plans::class)->set('quarter', "x'; drop")->assertOk()->assertSet('quarter', '2026-4');
    }

    public function test_a_tampered_but_well_formed_month_on_the_close_page_closes_nothing(): void
    {
        $close = Livewire::actingAs($this->finance)->test(Close::class)->assertSet('month', '2026-11');

        foreach (['2026-12', '2031-01', '2026-10'] as $month) {
            $close->set('month', $month)->assertOk();
            $close->call('closeMonth', true)->assertOk();
        }

        $this->assertSame(0, KpiMonth::query()->whereNotNull('closed_at')->count());
    }

    public function test_close_needs_the_tick_respects_own_rows_and_reports_a_lost_race(): void
    {
        // The admin holds a November row (manager of an order): refused while finance can close too.
        $this->at('2026-11-20 10:00');
        $this->annualClient->update(['manager_id' => $this->admin->id]);
        $own = $this->acceptedOrder($this->annualClient, [[$this->printer, 1]]);
        $this->pay($this->issuedInvoice($this->deliver($own, $this->printer, 1)));
        $this->at('2026-12-02 10:00');

        $admin = Livewire::actingAs($this->admin)->test(Close::class)->assertSet('month', '2026-11')->assertSee(__('kpi_ui.close.own_title'));
        $this->assertIsString($admin->call('prepareClose')->get('month'));
        $admin->call('closeMonth', true);
        $this->assertFalse(KpiMonth::query()->where('period', '2026-11')->whereNotNull('closed_at')->exists(), 'A closer with own rows closed the month.');

        $finance = Livewire::actingAs($this->finance)->test(Close::class);
        $finance->call('closeMonth', false);
        $this->assertFalse(KpiMonth::query()->where('period', '2026-11')->whereNotNull('closed_at')->exists(), 'Closed without the tick.');

        // Someone else closes it meanwhile.
        $second = User::factory()->create(['name' => 'Ikkinchi Moliyachi'])->assignRole('finance');
        app(KpiMonthClose::class)->close('2026-11', $second);
        $finance->call('closeMonth', true)->assertSet('raced.name', 'Ikkinchi Moliyachi')->assertSet('justClosed', false);
        $this->assertSame($second->id, KpiMonth::query()->where('period', '2026-11')->sole()->closed_by);

        // Nothing left to close: December is the current month.
        Livewire::actingAs($this->finance)->test(Close::class)->assertSet('month', '')->assertSee(__('kpi_ui.close.nothing_title'));
    }

    public function test_the_sole_closer_may_close_own_rows_and_it_is_logged_and_shown(): void
    {
        $this->at('2026-11-20 10:00');
        $this->annualClient->update(['manager_id' => $this->admin->id]);
        $own = $this->acceptedOrder($this->annualClient, [[$this->printer, 1]]);
        $this->pay($this->issuedInvoice($this->deliver($own, $this->printer, 1)));
        $this->at('2026-12-02 10:00');
        $this->finance->removeRole('finance');

        $close = Livewire::actingAs($this->admin)->test(Close::class);
        $close->call('closeMonth', true)->assertSet('justClosed', true);

        $month = KpiMonth::query()->where('period', '2026-11')->sole();
        $this->assertTrue($month->self_closed);
        $this->assertSame($this->admin->id, $month->closed_by);
        $this->actingAs($this->admin)->get(route('crm.kpi.team', ['month' => '2026-11']))->assertOk()->assertSee(__('kpi_ui.close.self_closed_flag'));
    }

    public function test_a_closed_month_keeps_its_figures_after_a_role_change_and_a_rename(): void
    {
        app(KpiPlans::class)->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2026-11', 6_000_000, 'Reja');
        app(KpiPlans::class)->set($this->admin, $this->salesManager, KpiCode::NewPayingClients, '2026-11', 1, 'Reja');
        app(KpiMonthClose::class)->close('2026-11', $this->finance);
        $before = $this->actingAs($this->salesManager)->get(route('crm.kpi', ['month' => '2026-11']))->assertOk()
            ->assertSee('data-kpi-total-value')->assertSee('115,0');

        // Later: the manager becomes an operator and is renamed.
        $this->salesManager->syncRoles(['operator']);
        $this->salesManager->update(['name' => 'Yangi Ism']);

        $team = $this->actingAs($this->admin)->get(route('crm.kpi.team', ['month' => '2026-11']))->assertOk();
        $team->assertSee('Aziza Karimova')->assertSee('115,0');

        $mine = $this->actingAs($this->salesManager->fresh())->get(route('crm.kpi', ['month' => '2026-11']))->assertOk();
        $mine->assertSee('6 900 000');
        $mine->assertSee('115,0', false);
        $mine->assertSee('data-kpi-total-value');
    }

    public function test_defect_payment_numbers_are_shown_only_with_payments_view(): void
    {
        $number = $this->novemberPayment->number;
        $this->assertNotEmpty($number);

        $this->actingAs($this->finance)->get(route('crm.kpi.person', ['user' => $this->salesManager->id, 'month' => '2026-11']))
            ->assertOk()->assertSee($number)->assertSee(route('crm.payments.show', $this->novemberPayment->id));

        $this->assertFalse($this->salesManager->can('payments.view'));
        $this->actingAs($this->salesManager)->get(route('crm.kpi', ['month' => '2026-11']))
            ->assertOk()->assertSee('6 900 000')
            ->assertDontSee(route('crm.payments.show', $this->novemberPayment->id))
            ->assertDontSee($number);
    }

    public function test_record_links_only_where_the_viewer_may_open_them(): void
    {
        // The technician's own repair row: ticket link yes; a sales manager's order row seen by finance: order link yes.
        $this->at('2026-11-20 10:00');
        $ready = $this->service()->workDone($this->approvedRepair()->fresh(), $this->technician, ['resolution' => 'repaired']);
        $invoice = $this->workflow()->issue($this->workflow()->createForServiceTicket($ready->fresh(), $this->finance), $this->finance);
        $this->pay($invoice);
        $this->at('2026-12-02 10:00');

        $tech = $this->actingAs($this->technician)->get(route('crm.kpi', ['month' => '2026-11']))->assertOk();
        $tech->assertSee(route('crm.service-tickets.show', $ready->id))->assertSee($ready->number);
        $tech->assertDontSee('data-kpi-score');

        // The order's manager is moved out of scope: the operator-turned manager keeps the row, loses nothing; a
        // delivery courier credited by accident would see plain text. Here: the sales manager loses orders.view.
        $this->salesManager->syncRoles(['delivery']);
        $page = $this->actingAs($this->salesManager->fresh())->get(route('crm.kpi', ['month' => '2026-11']))->assertOk();
        $page->assertSee($this->novemberOrder->number)->assertSee('6 900 000');
        $page->assertDontSee(route('crm.orders.show', $this->novemberOrder->id));
        $page->assertDontSee(route('crm.clients.show', $this->annualClient->id));
    }

    public function test_download_of_an_open_month_is_refused_without_a_log_and_a_closed_one_is_logged_once_per_file(): void
    {
        $this->actingAs($this->finance)->get(route('crm.kpi.export.download', ['month' => '2026-11', 'file' => 'summary']))
            ->assertRedirect(route('crm.kpi.export', ['month' => '2026-11']));
        $this->actingAs($this->finance)->get(route('crm.kpi.export.download', ['month' => '2026-12', 'file' => 'entries']))->assertRedirect();
        $this->assertSame(0, KpiExportLog::count());

        app(KpiMonthClose::class)->close('2026-11', $this->finance);
        $summary = $this->actingAs($this->finance)->get(route('crm.kpi.export.download', ['month' => '2026-11', 'file' => 'summary']))->assertOk();
        $entries = $this->actingAs($this->admin)->get(route('crm.kpi.export.download', ['month' => '2026-11', 'file' => 'entries']))->assertOk();

        foreach ([$summary, $entries] as $response) {
            $body = $response->getContent();
            $this->assertStringStartsWith("\u{FEFF}", $body);
            $this->assertStringContainsString(';', strtok($body, "\r\n"));
            $this->assertStringContainsString('attachment; filename="kpi-2026-11-', $response->headers->get('Content-Disposition'));
            $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
            $this->assertDoesNotMatchRegularExpression('/\d\.\d/', preg_replace('/\d{2}\.\d{2}\.\d{4}|\d{4}-\d{2}-\d{2} \d{2}:\d{2}/', '', $body));
        }

        $this->assertStringContainsString('Aziza Karimova', $entries->getContent());
        $this->assertSame([['summary', $this->finance->id], ['ledger', $this->admin->id]], KpiExportLog::query()->orderBy('id')->get()->map(fn (KpiExportLog $log): array => [$log->file, $log->user_id])->all());
    }

    public function test_team_and_plans_query_counts_do_not_grow_with_the_number_of_people(): void
    {
        $count = function (string $route, array $parameters = []): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->admin)->get(route($route, $parameters))->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };
        $grow = function (int $people): void {
            foreach (range(1, $people) as $index) {
                $manager = User::factory()->create()->assignRole('sales-manager');
                app(KpiPlans::class)->set($this->admin, $manager, KpiCode::SalesRevenue, '2026-12', 1_000_000 * $index, 'Reja');
                app(KpiPlans::class)->set($this->admin, $manager, KpiCode::SalesRevenue, '2027-01', 1_000_000 * $index);
                KpiEntry::factory()->create(['user_id' => $manager->id, 'user_name' => $manager->name, 'period' => '2026-12', 'amount' => 500_000 * $index]);
            }
        };

        $grow(3);
        $before = ['team' => $count('crm.kpi.team'), 'plans' => $count('crm.kpi.plans', ['quarter' => '2027-1']), 'plans_started' => $count('crm.kpi.plans')];
        $grow(12);
        $after = ['team' => $count('crm.kpi.team'), 'plans' => $count('crm.kpi.plans', ['quarter' => '2027-1']), 'plans_started' => $count('crm.kpi.plans')];

        $this->assertSame([], array_filter(array_map(fn (string $page): ?string => $after[$page] > $before[$page] + 2 ? $page.': '.$before[$page].' queries with 5 people, '.$after[$page].' with 17' : null, array_keys($before))));
    }

    public function test_retest_the_whole_team_screen_and_the_export_status_column_for_every_row_kind(): void
    {
        // November: the sales manager (set up), an unassigned order, an operator-managed order, a paid repair.
        $this->at('2026-11-20 10:00');
        $unassigned = $this->acceptedOrder($this->annualClient, [[$this->printer, 1]]);
        $unassigned->forceFill(['manager_id' => null])->save();
        $this->pay($this->issuedInvoice($this->deliver($unassigned, $this->printer, 1)));
        $this->annualClient->update(['manager_id' => null]);
        $byOperator = $this->acceptedOrder($this->annualClient, [[$this->printer, 1]]);
        $this->assertSame($this->operator->id, $byOperator->manager_id);
        $this->pay($this->issuedInvoice($this->deliver($byOperator, $this->printer, 1)));
        $ready = $this->service()->workDone($this->approvedRepair()->fresh(), $this->technician, ['resolution' => 'repaired']);
        $ticketInvoice = $this->workflow()->issue($this->workflow()->createForServiceTicket($ready->fresh(), $this->finance), $this->finance);
        $this->pay($ticketInvoice);
        $plans = app(KpiPlans::class);
        $plans->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2026-11', 6_000_000, 'Reja');
        $plans->set($this->admin, $this->salesManager, KpiCode::NewPayingClients, '2026-11', 1, 'Reja');
        $plans->set($this->admin, $this->otherManager, KpiCode::SalesRevenue, '2026-11', 6_000_000, 'Reja');
        $plans->set($this->admin, $this->technician, KpiCode::ServiceRevenue, '2026-11', 1_000_000, 'Reja');
        $plans->set($this->admin, null, KpiCode::CompanyRevenue, '2026-11', 30_000_000, 'Reja');
        $this->at('2026-12-02 10:00');

        // S15a-2 part 2: operators, finance and couriers have their own groups (after the technicians).
        $people = [$this->salesManager->id, $this->otherManager->id, $this->technician->id, $this->otherTechnician->id, $this->operator->id, $this->finance->id, $this->courier->id,
            ...User::role('purchase-manager')->orderBy('name')->pluck('id')->all(), $this->admin->id];
        $companyFact = str_replace(' ', "\u{00A0}", number_format(20_700_000 + (float) $ticketInvoice->total, 0, ',', ' '));
        $screen = function (string $label) use ($people, $companyFact): string {
            $pages = [];

            foreach ([$this->admin, $this->finance] as $viewer) {
                $html = $this->actingAs($viewer)->get(route('crm.kpi.team', ['month' => '2026-11']))->assertOk()->getContent();
                preg_match_all('/data-person-link="(\d+)"/', $html, $links);
                $this->assertSame($people, array_map('intval', $links[1]), $label.': sales by name, technicians by name, then other staff.');
                preg_match_all('/data-team-card="(\d+)"/', $html, $cards);
                $this->assertSame($people, array_map('intval', $cards[1]), $label.': the phone cards list the same people.');
                $this->assertStringContainsString(e(route('crm.kpi.person', ['user' => $this->operator->id, 'month' => '2026-11'])), $html, $label);
                $this->assertStringContainsString(e(route('crm.kpi.unassigned', ['month' => '2026-11'])), $html, $label.': unassigned link');
                $this->assertSame(1, preg_match('/data-team-total="'.$this->salesManager->id.'">([^<]+)</', $html, $total), $label);
                $this->assertSame("112,7\u{00A0}%", trim($total[1]), $label.': (55 × 115 + 10 × 100) / 65.');

                foreach ([$this->otherManager, $this->technician, $this->operator] as $noTotal) {
                    $this->assertStringNotContainsString('data-team-total="'.$noTotal->id.'"', $html, $label.': '.$noTotal->name.' has no total.');
                }

                $this->assertStringContainsString($companyFact, $html, $label.': company fact');
                $this->assertSame(1, substr_count($html, 'data-mix-card'), $label.': one technician in the ticket mix');
                $this->assertStringNotContainsString('data-mix-empty', $html, $label);
                $this->assertStringNotContainsString('data-team-later', $html, $label.': S15a-2 part 4 removed the later-roles line.');
                $this->assertStringNotContainsString('kpi_ui.', $html, $label.': raw key');
                $pages[] = $html;
            }

            return $pages[0];
        };

        $open = $screen('open month');
        $this->assertStringContainsString('data-team-close', $open, 'An ended month offers the close.');
        app(KpiMonthClose::class)->close('2026-11', $this->finance);

        // After the close: renames and role changes do not move the frozen screen.
        $this->operator->update(['name' => 'Boshqa Ism']);
        $this->otherManager->syncRoles(['operator']);
        $closed = $screen('closed month');
        $this->assertStringContainsString('Olga Operator', $closed);
        $this->assertStringNotContainsString('Boshqa Ism', $closed);
        $this->assertStringContainsString('data-team-export', $closed);
        $this->assertStringNotContainsString('data-team-close', $closed);
        $this->actingAs($this->admin)->get(route('crm.kpi.person', ['user' => $this->operator->id, 'month' => '2026-11']))->assertOk()->assertSee('Olga Operator')->assertDontSee('Boshqa Ism');
        $this->actingAs($this->admin)->get(route('crm.kpi.unassigned', ['month' => '2026-11']))->assertOk()->assertSee($unassigned->number)->assertDontSee($byOperator->number);

        // Export: one status per row kind, every row the same width, the CSV parses back to equal-width lines.
        $summary = app(KpiExport::class)->summary('2026-11', $this->finance);
        $status = collect(array_slice($summary, 1))->mapWithKeys(fn (array $row): array => [$row[1] => $row[19]]);
        $this->assertSame(__('kpi.export.status_scored'), $status['Aziza Karimova']);
        $this->assertSame(__('kpi.export.status_no_plan'), $status['Sherzod Qosimov']);
        $this->assertSame(__('kpi.export.status_no_total'), $status['Bekzod Toʻrayev']);
        $this->assertSame(__('kpi.export.status_no_total'), $status['Olga Operator']);
        $this->assertSame(__('kpi.export.status_company_only'), $status[__('kpi.export.unassigned')]);
        $this->assertSame(__('kpi.export.status_info_only'), $status[__('kpi.code.company_revenue')]);
        $this->assertSame([20 + count(KpiMeasure::cases()) * 4 + 4], array_values(array_unique(array_map('count', $summary))), '20 v1 columns + 4 per measure + the D2 plan columns (S15a-2).');
        $operatorRow = collect($summary)->first(fn (array $row): bool => $row[1] === 'Olga Operator');
        $this->assertSame(['6900000', null, null, null], array_slice($operatorRow, 3, 4), 'Fact only: no plan, achievement or score.');
        $this->assertNull($operatorRow[15]);
        $this->assertNull(collect($summary)->first(fn (array $row): bool => $row[1] === 'Sherzod Qosimov')[15], 'No total without a plan.');
        $unassignedRow = collect($summary)->first(fn (array $row): bool => $row[1] === __('kpi.export.unassigned'));
        $this->assertSame(['6900000', null, null], array_slice($unassignedRow, 16, 3));
        $this->assertSame(array_fill(0, 13, null), array_slice($unassignedRow, 3, 13), 'No figure in the person columns of the company rows.');

        foreach (['summary', 'entries'] as $file) {
            $csv = $this->actingAs($this->finance)->get(route('crm.kpi.export.download', ['month' => '2026-11', 'file' => $file]))->assertOk()->getContent();
            $lines = array_values(array_filter(explode("\r\n", substr($csv, 3)), fn (string $line): bool => $line !== ''));
            $widths = array_unique(array_map(fn (string $line): int => count(str_getcsv($line, ';', '"', '')), $lines));
            $this->assertCount(1, $widths, $file.': every CSV line has the same number of cells.');
            $this->assertGreaterThan(2, count($lines), $file);
            $this->assertStringNotContainsString('kpi.export.', $csv);
        }
    }

    /**
     * DEFECT (low): a malformed ?month= sent as a Livewire update (not the first page load, which is normalised) makes
     * the close and export pages answer 500 (KpiPeriods::start() on an invalid period) instead of falling back.
     */
    public function test_defect_a_malformed_month_update_must_not_break_the_close_and_export_pages(): void
    {
        foreach ([Close::class, Export::class] as $component) {
            foreach (['abc', '2026-13', ''] as $month) {
                try {
                    Livewire::actingAs($this->finance)->test($component)->set('month', $month)->assertOk();
                } catch (\Throwable $exception) {
                    $this->fail(class_basename($component)." with month \"{$month}\": ".mb_substr($exception->getMessage(), 0, 120));
                }
            }
        }

        $this->assertSame(0, KpiMonth::query()->whereNotNull('closed_at')->count());
    }
}
