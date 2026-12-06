<?php

namespace Tests\Feature\Kpi;

use App\Enums\KpiCode;
use App\Enums\KpiMeasure;
use App\Livewire\Crm\Kpi\Mine;
use App\Livewire\Crm\Kpi\Person;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\KpiMonth;
use App\Models\Order;
use App\Models\User;
use App\Services\Documents\DeliveryWorkflow;
use App\Services\Documents\OrderWorkflow;
use App\Services\Kpi\KpiExport;
use App\Services\Kpi\KpiMeasures;
use App\Services\Kpi\KpiMonthClose;
use App\Services\Kpi\KpiPeriods;
use App\Services\Kpi\KpiPlans;
use App\Services\Kpi\KpiScoring;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Payments\PaymentFixtures;
use Tests\Feature\ServiceTickets\ServiceFixtures;
use Tests\TestCase;

/**
 * S15a-2 part 2 — independent QA probes (qa-tester, 2026-12-05): operator, finance and courier measures through the
 * real order, delivery, invoice and payment workflows: visibility, totals, frozen months, export, queries.
 */
class KpiMeasuresPart2QaTest extends TestCase
{
    use KpiFixtures, PaymentFixtures, RefreshDatabase, ServiceFixtures;

    private User $otherCourier;

    private User $otherOperator;

    private User $otherFinance;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpService();
        $this->fakeQueueButKpi();
        Storage::fake('local');
        Storage::fake('private');
        $this->otherCourier = User::factory()->create(['name' => 'Boshqa Kuryer'])->assignRole('delivery');
        $this->otherOperator = User::factory()->create(['name' => 'Boshqa Operator'])->assignRole('operator');
        $this->otherFinance = User::factory()->create(['name' => 'Boshqa Moliya'])->assignRole('finance');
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

    /**
     * An order accepted by $operator and delivered by $courier through the real workflows.
     */
    private function courierDelivery(User $courier, ?string $planned, ?User $operator = null, bool $photo = true, ?string $reason = null): Delivery
    {
        $operator ??= $this->operator;
        $qty = $reason === null ? 1 : 2;
        $order = $this->newOrder($this->annualClient, [[$this->printer, $qty]], $operator);
        $order = app(OrderWorkflow::class)->accept($order, $operator)->fresh();
        $deliveries = app(DeliveryWorkflow::class);
        $delivery = $deliveries->create($order, $operator, ['lines' => [['order_item_id' => $order->items()->value('id'), 'qty' => $qty]], 'method' => 'courier', 'assigned_user_id' => $courier->id, 'planned_at' => $planned])['delivery'];
        $item = $delivery->items->sole();

        return $deliveries->complete($delivery, $courier, ['recipient_name' => 'Dilshod', 'accepted' => [$item->id => 1]]
            + ($reason !== null ? ['reason_code' => $reason] : [])
            + ($photo ? ['photos' => [UploadedFile::fake()->image('note.jpg', 600, 800)]] : []))->fresh();
    }

    public function test_each_role_gets_its_own_measures_and_only_admin_and_finance_read_others(): void
    {
        $this->courierDelivery($this->courier, '2026-12-07');
        $this->at('2026-12-07 09:30');

        $this->assertSame(['order_processing', 'dispatch_time', 'delivery_accuracy', 'website_requests'], array_keys($this->person($this->operator)['measures']));
        $this->assertSame(['invoicing_speed', 'payment_backlog', 'company_overdue', 'refund_turnaround', 'month_close', 'supplier_invoice_approval'], array_keys($this->person($this->finance)['measures']));
        $this->assertSame(['on_time_delivery', 'paperwork', 'damage_rate'], array_keys($this->person($this->courier)['measures']));
        $this->assertSame(['completed_deliveries'], array_keys($this->person($this->courier)['kpis']));
        $this->assertSame(['backorder_cover', 'supplier_on_time', 'receipt_first_pass', 'purchase_price_change', 'supplier_invoice_review', 'supplier_invoice_first_pass'], array_keys($this->person($this->purchaser)['measures'] ?? []), 'S15a-2 part 4: the purchase manager has P1–P5b.');
        $this->assertSame(['overdue_share', 'offer_win_rate', 'price_discipline', 'tender_win_rate'], array_keys($this->person($this->salesManager)['measures']), 'Sales measures unchanged.');

        $measures = app(KpiMeasures::class);
        $subjects = [$this->operator, $this->finance, $this->courier];
        $viewers = [$this->otherOperator, $this->otherCourier, $this->salesManager, $this->technician, $this->purchaser, $this->operator, $this->courier];

        foreach ($subjects as $subject) {
            foreach ($viewers as $viewer) {
                if ($viewer->is($subject)) {
                    $this->assertNotSame([], $measures->forPerson($viewer, '2026-12', $subject->id));

                    continue;
                }

                try {
                    $measures->forPerson($viewer, '2026-12', $subject->id);
                    $this->fail("{$viewer->name} read {$subject->name}'s measures.");
                } catch (AuthorizationException) {
                    $this->addToAssertionCount(1);
                }

                $this->actingAs($viewer)->get(route('crm.kpi.person', ['user' => $subject->id]))->assertForbidden();
            }

            foreach ([$this->admin, $this->finance, $this->otherFinance] as $all) {
                $this->assertNotSame([], $measures->forPerson($all, '2026-12', $subject->id));
            }
        }

        // The other operator's / courier's own page shows nothing of the first one's records.
        $delivery = Delivery::query()->sole();
        $this->actingAs($this->otherCourier)->get(route('crm.kpi', ['measure' => 'on_time_delivery']))->assertOk()->assertDontSee($delivery->number);
        $this->actingAs($this->otherOperator)->get(route('crm.kpi', ['measure' => 'order_processing']))->assertOk()->assertDontSee($delivery->order->number);
        Livewire::actingAs($this->otherCourier)->test(Mine::class)->call('showMeasure', 'payment_backlog')->assertOk()->assertDontSee('data-kpi-items', false);
        Livewire::actingAs($this->otherOperator)->test(Person::class, ['user' => $this->finance])->assertForbidden();
    }

    public function test_a_couriers_items_show_no_money_and_link_only_to_deliveries_in_their_scope(): void
    {
        $recent = $this->courierDelivery($this->courier, '2026-12-07');
        $late = $this->courierDelivery($this->courier, '2026-12-04', reason: 'damaged', photo: false);
        $this->courierDelivery($this->otherCourier, '2026-12-07');
        $this->at('2026-12-07 10:00');

        $own = collect(app(KpiMeasures::class)->forPerson($this->courier, '2026-12', $this->courier->id))->keyBy('code');
        $this->assertSame(2, $own['on_time_delivery']['count']);
        $this->assertSame(1, $own['on_time_delivery']['hits']);
        $this->assertSame(1, $own['paperwork']['hits'], 'One delivery has no photo.');
        $this->assertSame(1, $own['damage_rate']['hits']);
        $this->assertEquals(2.0, $this->person($this->courier)['kpis']['completed_deliveries']['fact']);

        foreach ($own as $measure) {
            foreach ($measure['items'] as $item) {
                $this->assertSame(route('crm.deliveries.show', $item['id']), $item['url']);
                $this->assertNull($item['value'], 'No amount on a courier row.');
                $this->assertEmpty(array_intersect(array_keys($item), ['amount', 'total', 'price', 'cancel_reason', 'reason_text', 'notes']));
                $this->assertContains($item['number'], [$recent->number, $late->number]);
            }
        }

        $page = $this->actingAs($this->courier)->get(route('crm.kpi', ['measure' => 'damage_rate']))->assertOk();
        $page->assertSee('data-courier-nav', false)->assertSee($late->number);
        $html = $page->getContent();
        $main = strip_tags(substr($html, (int) strpos($html, '<main'), (int) strpos($html, '</main>') - (int) strpos($html, '<main')));
        $this->assertStringNotContainsString("6\u{00A0}900\u{00A0}000", $main);
        // The item list itself carries no currency (the D2 card's unit is the defect probe below).
        $from = (int) strpos($html, 'data-kpi-items');
        $list = strip_tags(substr($html, $from, (int) strpos($html, '</section>', $from) - $from));
        $this->assertStringContainsString($late->number, $list);
        $this->assertSame(0, preg_match('/\d[\d\x{00A0} ]*\s*soʻm/u', $list), 'No amount in the courier item list.');
        $this->assertStringNotContainsString('kpi_ui.', strip_tags($page->getContent()));

        // A completed delivery older than 30 days leaves the courier's scope: the row stays, the link and client go.
        $this->at('2027-01-20 10:00');
        $old = collect(app(KpiMeasures::class)->forPerson($this->courier, '2026-12', $this->courier->id))->keyBy('code');
        $this->assertSame(2, $old['on_time_delivery']['count']);

        foreach ($old['on_time_delivery']['items'] as $item) {
            $this->assertNull($item['url']);
            $this->assertNull($item['client']);
        }

        // The admin still opens them.
        $this->assertNotNull(app(KpiMeasures::class)->forPerson($this->admin, '2026-12', $this->courier->id)[0]['items'][0]['url']);
    }

    /**
     * DEFECT: the D2 "completed deliveries" plan card and the Plans grid print the count with the currency unit
     * ("2 soʻm"): x-crm.kpi-card and plans.blade.php treat only new_paying_clients as a count.
     */
    public function test_defect_the_completed_deliveries_count_is_not_shown_as_money(): void
    {
        $this->courierDelivery($this->courier, '2026-12-07');
        $this->courierDelivery($this->courier, '2026-12-07');
        $this->at('2026-12-07 10:00');

        foreach ([[$this->courier, route('crm.kpi')], [$this->admin, route('crm.kpi.person', ['user' => $this->courier->id])]] as [$viewer, $url]) {
            $html = $this->actingAs($viewer)->get($url)->assertOk()->getContent();
            $start = (int) strpos($html, 'data-kpi-card="completed_deliveries"');
            $this->assertGreaterThan(0, $start);
            $card = preg_replace('/\s+/', ' ', strip_tags(substr($html, $start, (int) strpos($html, '</section>', $start) - $start)));
            $this->assertStringNotContainsString('soʻm', $card, $viewer->name.' sees: '.mb_substr($card, 0, 160));
        }

        // The courier's item list has an "Amount, soʻm" column although no courier row carries an amount.
        $html = $this->actingAs($this->courier)->get(route('crm.kpi', ['measure' => 'on_time_delivery']))->assertOk()->getContent();
        $from = (int) strpos($html, 'data-kpi-items');
        $this->assertStringNotContainsString('soʻm', strip_tags(substr($html, $from, (int) strpos($html, '</section>', $from) - $from)), 'A money column on the courier list.');

        $plans = $this->actingAs($this->admin)->get(route('crm.kpi.plans'))->assertOk()->getContent();
        $start = (int) strpos($plans, 'data-plan-row="'.$this->courier->id.'__completed_deliveries"');
        $this->assertGreaterThan(0, $start, 'The courier has a D2 row on the Plans grid.');
        $row = preg_replace('/\s+/', ' ', strip_tags(substr($plans, $start, (int) strpos($plans, '</tr>', $start) - $start)));
        $this->assertStringNotContainsString('soʻm', $row, 'Plans row: '.mb_substr($row, 0, 160));
    }

    /**
     * DEFECT (high): the item list of every time-based measure (hours / days) answers 500 "Call to undefined function
     * hit()": in partials/measure-items.blade.php the chip loop's `$value` overwrites the `$value` closure (l. 21 / 32).
     */
    public function test_defect_the_item_list_of_a_time_based_measure_opens(): void
    {
        $order = $this->newOrder($this->annualClient, [[$this->printer, 1]], $this->operator);
        $this->at('2026-12-07 12:00');
        $order = app(OrderWorkflow::class)->accept($order, $this->operator)->fresh();
        $delivery = $this->deliver($order, $this->printer, 1);
        $this->at('2026-12-07 15:00');
        $this->issuedInvoice($delivery);
        $this->at('2026-12-07 16:00');

        foreach ([[$this->operator, 'order_processing'], [$this->operator, 'dispatch_time'], [$this->finance, 'invoicing_speed']] as [$viewer, $measure]) {
            $response = $this->actingAs($viewer)->get(route('crm.kpi', ['measure' => $measure]));
            $this->assertSame(200, $response->getStatusCode(), "{$measure}: ".mb_substr((string) ($response->exception?->getMessage() ?? ''), 0, 120));
            $response->assertSee('data-item-row', false)->assertSee($order->number);
        }

        $this->actingAs($this->admin)->get(route('crm.kpi.person', ['user' => $this->operator->id, 'measure' => 'order_processing']))->assertOk();
    }

    public function test_operator_measures_credit_the_user_who_did_the_step(): void
    {
        // Monday 09:00 created; accepted 12:00 by the other operator (3 h, hit); the delivery created Tuesday 15:00 by
        // the first operator (12 working hours after the accept: late).
        $order = $this->newOrder($this->annualClient, [[$this->printer, 1]], $this->operator);
        $this->at('2026-12-07 12:00');
        $order = app(OrderWorkflow::class)->accept($order, $this->otherOperator)->fresh();
        $this->at('2026-12-08 15:00');
        $deliveries = app(DeliveryWorkflow::class);
        $delivery = $deliveries->create($order, $this->operator, ['lines' => [['order_item_id' => $order->items()->value('id'), 'qty' => 1]], 'method' => 'pickup'])['delivery'];
        $deliveries->complete($delivery, $this->operator, ['recipient_name' => 'Dilshod', 'accepted' => [$delivery->items->sole()->id => 1]]);
        $this->at('2026-12-08 16:00');

        $accepting = $this->person($this->otherOperator)['measures'];
        $shipping = $this->person($this->operator)['measures'];
        $this->assertSame([1, 1], [$accepting['order_processing']['count'], $accepting['order_processing']['hits']]);
        $this->assertEqualsWithDelta(3.0, $accepting['order_processing']['median'], 0.001);
        $this->assertSame(0, $accepting['dispatch_time']['count']);
        $this->assertSame(0, $shipping['order_processing']['count']);
        $this->assertSame([1, 0], [$shipping['dispatch_time']['count'], $shipping['dispatch_time']['hits']]);
        $this->assertEqualsWithDelta(12.0, $shipping['dispatch_time']['median'], 0.001);
        $this->assertSame([1, 1], [$shipping['delivery_accuracy']['count'], $shipping['delivery_accuracy']['hits']]);
        $this->assertSame('empty', $shipping['website_requests']['mode']);
        // Operator rows carry hours, never money.
        $this->assertSame('hours', $shipping['dispatch_time']['items'][0]['value_unit']);
        $this->assertNull($shipping['delivery_accuracy']['items'][0]['value']);
    }

    public function test_totals_information_period_empty_measures_and_the_courier_plan(): void
    {
        // December (information only): nobody of the new roles has a total from measures.
        $this->courierDelivery($this->courier, '2026-12-07');
        $this->at('2026-12-07 10:00');
        $this->assertNull($this->person($this->operator)['total']);
        $this->assertNull($this->person($this->finance)['total']);
        $this->assertNull($this->person($this->courier)['total'], 'No D2 plan: no total.');
        $this->assertFalse($this->person($this->courier)['measures']['on_time_delivery']['counts']);
        $this->assertNotNull($this->person($this->courier)['measures']['on_time_delivery']['score'], 'The would-be score is there.');

        // March 2027 (scored): operator with O1 + O2 + O3 items and no website request → O4's 15 is spread.
        $this->at('2027-03-08 09:00');
        $this->courierDelivery($this->courier, '2027-03-08');
        $this->at('2027-03-08 10:00');
        $operator = $this->person($this->operator, '2027-03');
        $this->assertSame('empty', $operator['measures']['website_requests']['mode']);
        $this->assertNull($operator['measures']['website_requests']['weight']);
        $this->assertEqualsWithDelta(3000 / 85, $operator['measures']['order_processing']['weight'], 1e-9);
        $scores = array_map(fn (string $code): float => $operator['measures'][$code]['score'], ['order_processing', 'dispatch_time', 'delivery_accuracy']);
        $this->assertEqualsWithDelta((30 * $scores[0] + 30 * $scores[1] + 25 * $scores[2]) / 85, $operator['total'], 1e-9);

        // The courier: no D2 plan → no total even with scored measures; with a plan → 40 / 25 / 20 / 15.
        $courier = $this->person($this->courier, '2027-03');
        $this->assertTrue($courier['measures']['on_time_delivery']['counts']);
        $this->assertNull($courier['total']);
        app(KpiPlans::class)->set($this->admin, $this->courier, KpiCode::CompletedDeliveries, '2027-03', 1, 'Reja');
        $courier = $this->person($this->courier, '2027-03');
        $this->assertEqualsWithDelta(100.0, $courier['kpis']['completed_deliveries']['score'], 1e-9);
        $d = fn (string $code): float => (float) $courier['measures'][$code]['score'];
        $this->assertEqualsWithDelta(100 * 100 / 95, $d('on_time_delivery'), 1e-9, '100 % against a 95 % target.');
        $this->assertSame(100.0, $d('damage_rate'));
        $this->assertEqualsWithDelta((40 * $d('on_time_delivery') + 25 * 100 + 20 * $d('paperwork') + 15 * $d('damage_rate')) / 100, $courier['total'], 1e-9);
        $this->assertEqualsWithDelta(25.0, $courier['kpis']['completed_deliveries']['weight'], 1e-9);

        // Finance in March with nothing but the team measures.
        $finance = $this->person($this->finance, '2027-03');
        $this->assertSame(0.0, $finance['measures']['payment_backlog']['fact'], 'No payment waiting is a result of 0.');
        $this->assertTrue($finance['measures']['payment_backlog']['counts']);
        $this->assertSame('empty', $finance['measures']['refund_turnaround']['mode']);
        $this->assertNotNull($finance['total']);
        $this->assertEquals($finance['total'], $this->person($this->otherFinance, '2027-03')['total'], 'Team measures give every finance user the same figure.');
    }

    /**
     * Rule set by the main session after QA's question (2026-12-05): operator, finance and courier get no total while
     * any measure of the role is information only; D2's fact / plan / achievement still show; sales managers unchanged.
     */
    public function test_no_total_for_the_new_roles_in_the_information_months_and_sales_managers_unchanged(): void
    {
        $this->courierDelivery($this->courier, '2026-12-07');
        $plans = app(KpiPlans::class);
        $plans->set($this->admin, $this->courier, KpiCode::CompletedDeliveries, '2026-12', 1, 'Reja');
        $plans->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2026-12', 6_900_000, 'Reja');
        $plans->set($this->admin, $this->salesManager, KpiCode::NewPayingClients, '2026-12', 1, 'Reja');
        $this->pay($this->issued());
        $this->at('2026-12-07 10:00');

        foreach (['2026-12', '2027-02'] as $period) {
            $this->assertNull($this->person($this->operator, $period)['total'] ?? null, $period);
            $this->assertNull($this->person($this->finance, $period)['total'] ?? null, $period);
        }

        $courier = $this->person($this->courier);
        $this->assertNull($courier['total'], 'A D2 plan alone gives no total before March.');
        $d2 = $courier['kpis']['completed_deliveries'];
        $this->assertEquals([1.0, 1.0, 100.0], [$d2['fact'], $d2['plan'], $d2['achievement']]);

        $sales = $this->person($this->salesManager);
        $this->assertEqualsWithDelta(100.0, $sales['total'], 1e-9, 'Sales managers keep their S1 + S3 total.');
        $this->assertTrue($sales['measures']['price_discipline']['info_only']);

        // The screens say so: no total value on the courier's page, D2 in "ta", no money.
        $html = $this->actingAs($this->courier)->get(route('crm.kpi'))->assertOk()->getContent();
        $start = (int) strpos($html, 'data-kpi-card="completed_deliveries"');
        $card = preg_replace('/\s+/', ' ', strip_tags(substr($html, $start, (int) strpos($html, '</section>', $start) - $start)));
        $this->assertStringContainsString('1 ta', $card);
        $this->assertStringNotContainsString('soʻm', $card);
        $this->assertStringNotContainsString('data-kpi-formula', $html);
    }

    public function test_a_closed_month_is_frozen_and_older_snapshots_still_render(): void
    {
        KpiPeriods::setStartMonth('2026-12');
        $delivery = $this->courierDelivery($this->courier, '2026-12-07');
        $this->at('2027-01-04 10:00');
        app(KpiMonthClose::class)->close('2026-12', $this->finance);
        $frozen = fn (User $user): array => collect(app(KpiScoring::class)->report('2026-12')['people'])->firstWhere('user_id', $user->id);
        $before = [$frozen($this->courier), $frozen($this->operator), $frozen($this->finance)];
        $this->assertSame(1, $before[0]['measures']['on_time_delivery']['count']);

        // Later edits: the delivery's planned date and recipient change, the client is renamed.
        DB::table('deliveries')->where('id', $delivery->id)->update(['planned_at' => '2026-12-01 10:00:00', 'recipient_name' => null]);
        $this->annualClient->update(['short_name' => 'Yangi nom']);
        $this->assertSame($before, [$frozen($this->courier), $frozen($this->operator), $frozen($this->finance)]);
        $page = $this->actingAs($this->courier)->get(route('crm.kpi', ['month' => '2026-12', 'measure' => 'on_time_delivery']))->assertOk();
        $page->assertSee('data-as-closed', false)->assertSee($delivery->number);

        // A snapshot written before part 2: no rows for operator / finance / courier, sales rows without the new keys.
        $snapshot = json_decode((string) DB::table('kpi_months')->where('period', '2026-12')->value('snapshot'), true);
        $snapshot['people'] = array_values(array_filter($snapshot['people'], fn (array $person): bool => ! array_intersect($person['roles'], ['operator', 'finance', 'delivery'])));
        DB::table('kpi_months')->where('period', '2026-12')->update(['snapshot' => json_encode($snapshot)]);

        foreach ([$this->courier, $this->operator, $this->finance, $this->salesManager] as $viewer) {
            $this->actingAs($viewer)->get(route('crm.kpi', ['month' => '2026-12']))->assertOk();
            $this->assertContains($this->actingAs($viewer)->get(route('crm.kpi', ['month' => '2026-12', 'measure' => 'on_time_delivery']))->getStatusCode(), [200, 302]);
        }

        foreach ([route('crm.kpi.team', ['month' => '2026-12']), route('crm.kpi.person', ['user' => $this->courier->id, 'month' => '2026-12']), route('crm.kpi.person', ['user' => $this->finance->id, 'month' => '2026-12']),
            route('crm.kpi.export', ['month' => '2026-12']), route('crm.kpi.export.download', ['month' => '2026-12', 'file' => 'summary']), route('crm.kpi.plans', ['quarter' => '2026-4'])] as $url) {
            $this->actingAs($this->admin)->get($url)->assertOk();
        }

        $this->assertSame(1, KpiMonth::query()->whereNotNull('closed_at')->count());
    }

    public function test_export_columns_status_and_roles(): void
    {
        KpiPeriods::setStartMonth('2026-12');
        $this->courierDelivery($this->courier, '2026-12-07');
        app(KpiPlans::class)->set($this->admin, $this->courier, KpiCode::CompletedDeliveries, '2026-12', 1, 'Reja');
        $this->at('2027-01-04 10:00');
        app(KpiMonthClose::class)->close('2026-12', $this->finance);

        $summary = app(KpiExport::class)->summary('2026-12', $this->finance);
        $this->assertCount(30, KpiMeasure::cases());
        $this->assertSame([20 + 4 + 30 * 4], array_values(array_unique(array_map('count', $summary))), 'Every row has the same 144 cells.');
        $this->assertSame(count($summary[0]), count(array_unique($summary[0])), 'Column headers are unique.');
        $names = array_column($summary, 1);

        foreach ([$this->operator, $this->finance, $this->courier, $this->otherCourier] as $user) {
            $this->assertContains($user->name, $names);
        }

        $csv = KpiExport::csv($summary);
        $this->assertStringNotContainsString('kpi.', $csv);
        $this->assertDoesNotMatchRegularExpression('/\d\.\d/', $csv);
        $lines = array_values(array_filter(explode("\r\n", substr($csv, 3))));
        $this->assertCount(1, array_unique(array_map(fn (string $line): int => count(str_getcsv($line, ';', '"', '')), $lines)));

    }

    public function test_export_status_follows_the_rows_own_total_for_every_scored_role(): void
    {
        // December 2026 (information months): the courier has a D2 plan but no total yet.
        KpiPeriods::setStartMonth('2026-12');
        $this->courierDelivery($this->courier, '2026-12-07');
        app(KpiPlans::class)->set($this->admin, $this->courier, KpiCode::CompletedDeliveries, '2026-12', 1, 'Reja');
        $this->at('2027-01-04 10:00');
        app(KpiMonthClose::class)->close('2026-12', $this->finance);
        $december = collect(app(KpiExport::class)->summary('2026-12', $this->finance))->keyBy(fn (array $row): string => (string) $row[1]);
        $this->assertNull($december[$this->courier->name][15]);
        $this->assertNotSame(__('kpi.export.status_scored'), $december[$this->courier->name][19], 'No total: not "scored".');
        $this->assertNull($december[$this->operator->name][15]);
        $this->assertNotSame(__('kpi.export.status_scored'), $december[$this->operator->name][19]);

        // March 2027 (scored): courier with a plan and a delivery, the operator who shipped it, finance with team measures.
        foreach (['2027-01', '2027-02'] as $period) {
            $this->at(KpiPeriods::next($period).'-03 10:00');
            app(KpiMonthClose::class)->close($period, $this->finance);
        }

        $this->at('2027-03-08 09:00');
        $this->courierDelivery($this->courier, '2027-03-08');
        app(KpiPlans::class)->set($this->admin, $this->courier, KpiCode::CompletedDeliveries, '2027-03', 1, 'Reja');
        $this->at('2027-04-02 10:00');
        app(KpiMonthClose::class)->close('2027-03', $this->otherFinance);
        $march = collect(app(KpiExport::class)->summary('2027-03', $this->finance))->keyBy(fn (array $row): string => (string) $row[1]);

        foreach ([$this->courier, $this->operator, $this->finance] as $user) {
            $row = $march[$user->name];
            $this->assertNotNull($row[15], $user->name.' has a total in March.');
            $this->assertSame(__('kpi.export.status_scored'), $row[19], $user->name.': total '.$row[15]);
        }

        $this->assertNull($march[$this->otherCourier->name][15]);
        $this->assertSame(__('kpi.export.status_no_plan'), $march[$this->otherCourier->name][19], 'A courier without a D2 plan.');
        $this->assertSame([144], array_values(array_unique(array_map('count', $march->all()))));
    }

    public function test_team_groups_and_query_count_stay_flat_as_people_are_added(): void
    {
        $this->courierDelivery($this->courier, '2026-12-07');
        $this->at('2026-12-07 10:00');

        foreach ([$this->admin, $this->finance] as $viewer) {
            $html = $this->actingAs($viewer)->get(route('crm.kpi.team'))->assertOk()->getContent();
            preg_match_all('/data-person-link="(\d+)"/', $html, $links);

            foreach ([$this->operator, $this->otherOperator, $this->finance, $this->otherFinance, $this->courier, $this->otherCourier] as $user) {
                $this->assertContains((string) $user->id, $links[1], $user->name);
            }

            $this->assertStringNotContainsString('kpi_ui.', strip_tags($html));
        }

        foreach ([$this->operator, $this->courier, $this->salesManager] as $viewer) {
            $this->actingAs($viewer)->get(route('crm.kpi.team'))->assertForbidden();
        }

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
                foreach (['operator', 'finance', 'delivery'] as $role) {
                    $user = User::factory()->create()->assignRole($role);

                    if ($role === 'delivery') {
                        $delivery = Delivery::factory()->delivered()->create(['assigned_user_id' => $user->id, 'planned_at' => now(), 'delivered_at' => now(), 'created_by' => $this->operator->id]);
                        DeliveryItem::factory()->create(['delivery_id' => $delivery->id, 'qty_accepted' => 1]);
                    }
                }
            }
        };

        $grow(2);
        $before = ['team' => $count('crm.kpi.team'), 'plans' => $count('crm.kpi.plans')];
        $grow(8);
        $after = ['team' => $count('crm.kpi.team'), 'plans' => $count('crm.kpi.plans')];
        $this->assertSame([], array_filter(array_map(fn (string $page): ?string => $after[$page] > $before[$page] + 2 ? $page.': '.$before[$page].' queries with 6 more people, '.$after[$page].' with 30' : null, array_keys($before))));
    }

    /**
     * Rule after QA's question (2026-12-05): an item invoiced after its billable month was closed counts in the month
     * the invoice was issued (late_month), once; closed months never change; not-invoiced items are a control figure.
     */
    public function test_f1_counts_a_delivery_invoiced_after_its_month_was_closed_in_the_issue_month_once(): void
    {
        KpiPeriods::setStartMonth('2026-11');
        $this->at('2026-11-27 10:00');
        $delivery = $this->deliver($this->acceptedOrder($this->annualClient, [[$this->printer, 1]]), $this->printer, 1);
        $this->at('2026-12-02 10:00');
        $november = $this->person($this->finance, '2026-11')['measures']['invoicing_speed'];
        $this->assertSame(0, $november['count'], 'Not invoiced yet: nobody to credit.');
        $this->assertEquals(1, $november['control']['not_invoiced']);
        $this->assertEquals(1, $this->person($this->otherFinance, '2026-11')['measures']['invoicing_speed']['control']['not_invoiced'], 'A team control figure.');
        app(KpiMonthClose::class)->close('2026-11', $this->otherFinance);
        $frozen = KpiMonth::query()->where('period', '2026-11')->sole()->snapshot;

        // Invoiced on 10 December, nine working days late.
        $this->at('2026-12-10 10:00');
        $invoice = $this->issuedInvoice($delivery);
        $this->at('2026-12-10 10:05');

        $december = $this->person($this->finance, '2026-12')['measures']['invoicing_speed'];
        $this->assertSame([1, 0], [$december['count'], $december['hits']], 'Counted in December, as late.');
        $this->assertSame([$invoice->number, '2026-11', 'late'], [$december['items'][0]['number'], $december['items'][0]['late_month'], $december['items'][0]['result']]);
        $this->assertStringContainsString($delivery->number, $december['items'][0]['title'], 'The billed document under the invoice number.');
        $this->assertSame($frozen, KpiMonth::query()->where('period', '2026-11')->sole()->snapshot, 'Closed November is unchanged.');
        $this->assertSame(0, collect(app(KpiScoring::class)->report('2026-11')['people'])->firstWhere('user_id', $this->finance->id)['measures']['invoicing_speed']['count']);
        $this->assertSame(0, $this->person($this->finance, '2027-01')['measures']['invoicing_speed']['count'], 'Never a second time.');

        // The list opens and says which month the late item belongs to.
        $this->actingAs($this->finance)->get(route('crm.kpi', ['month' => '2026-12', 'measure' => 'invoicing_speed']))->assertOk()->assertSee($invoice->number)->assertSee($delivery->number);
    }

    /**
     * DEFECT (F1, item 8 only half fixed): a delivery completed in the last days of a month and invoiced in the first
     * days of the next one, BEFORE the first month is closed, is counted in neither month: the billable month skips
     * it (issued after the month end) and the issue month takes only items whose month was closed before the invoice.
     */
    public function test_defect_f1_counts_a_month_end_delivery_invoiced_early_next_month_before_the_close(): void
    {
        KpiPeriods::setStartMonth('2026-12');
        $this->at('2026-12-30 10:00');
        $delivery = $this->deliver($this->acceptedOrder($this->annualClient, [[$this->printer, 1]]), $this->printer, 1);
        // Invoiced on Monday 4 January, December still open (it is closed the day after).
        $this->at('2027-01-04 10:00');
        $invoice = $this->issuedInvoice($delivery);
        $this->at('2027-01-05 10:00');
        app(KpiMonthClose::class)->close('2026-12', $this->otherFinance);
        $this->at('2027-01-20 10:00');

        $december = collect(app(KpiScoring::class)->report('2026-12')['people'])->firstWhere('user_id', $this->finance->id)['measures']['invoicing_speed'];
        $january = $this->person($this->finance, '2027-01')['measures']['invoicing_speed'];
        $this->assertSame(1, $december['count'] + $january['count'], "Invoice {$invoice->number} (delivered 30 December, issued 4 January) is counted in December: {$december['count']}, in January: {$january['count']}.");
    }

    /**
     * Retest 2: every invoiced item counts in exactly one month: its billable month while that month was open at the
     * issue (same month, or the next month before the close), else the issue month (also when a whole month lies between).
     */
    public function test_f1_counts_every_item_in_exactly_one_month(): void
    {
        KpiPeriods::setStartMonth('2026-11');
        $this->at('2026-11-27 10:00');
        $orders = [];

        foreach (['a', 'b', 'c', 'd', 'e'] as $key) {
            $orders[$key] = $this->acceptedOrder($this->annualClient, [[$this->printer, 1]]);
        }

        $deliveries = ['a' => $this->deliver($orders['a'], $this->printer, 1)];
        $invoices = ['a' => $this->issuedInvoice($deliveries['a'])];
        $this->at('2026-11-30 10:00');

        foreach (['b', 'c', 'd', 'e'] as $key) {
            $deliveries[$key] = $this->deliver($orders[$key], $this->printer, 1);
        }

        $this->at('2026-12-01 10:00');
        $invoices['b'] = $this->issuedInvoice($deliveries['b']);
        $this->at('2026-12-02 10:00');
        $f1 = fn (string $period): array => $this->person($this->finance, $period)['measures']['invoicing_speed'];
        $numbers = fn (array $measure): array => collect($measure['items'])->pluck('number')->sort()->values()->all();
        $this->assertSame([$invoices['a']->number, $invoices['b']->number], $numbers($f1('2026-11')), 'Same month + next month before the close.');
        $this->assertEquals(3, $f1('2026-11')['control']['not_invoiced']);
        $this->assertSame(0, $f1('2026-12')['count']);
        app(KpiMonthClose::class)->close('2026-11', $this->otherFinance);
        $frozen = KpiMonth::query()->where('period', '2026-11')->sole()->snapshot;

        $this->at('2026-12-10 10:00');
        $invoices['c'] = $this->issuedInvoice($deliveries['c']);
        $this->at('2027-01-05 10:00');
        $this->assertSame([$invoices['c']->number], $numbers($f1('2026-12')));
        $this->assertSame('2026-11', $f1('2026-12')['items'][0]['late_month']);
        app(KpiMonthClose::class)->close('2026-12', $this->otherFinance);

        // A whole closed month between the billable month and the invoice.
        $this->at('2027-01-12 10:00');
        $invoices['d'] = $this->issuedInvoice($deliveries['d']);
        $this->at('2027-02-03 10:00');
        app(KpiMonthClose::class)->close('2027-01', $this->otherFinance);
        $this->at('2027-02-10 10:00');
        $invoices['e'] = $this->issuedInvoice($deliveries['e']);
        $this->at('2027-03-20 10:00');

        $seen = [];

        foreach (['2026-11', '2026-12', '2027-01', '2027-02', '2027-03'] as $period) {
            foreach ($numbers($f1($period)) as $number) {
                $seen[$number][] = $period;
            }
        }

        $this->assertSame([
            $invoices['a']->number => ['2026-11'], $invoices['b']->number => ['2026-11'], $invoices['c']->number => ['2026-12'],
            $invoices['d']->number => ['2027-01'], $invoices['e']->number => ['2027-02'],
        ], $seen);
        $this->assertSame($frozen, KpiMonth::query()->where('period', '2026-11')->sole()->snapshot);
        $this->assertEquals(0, $f1('2027-02')['control']['not_invoiced']);
    }

    public function test_retest_2_copy_and_the_d2_weight(): void
    {
        foreach (['ru' => ['В срок', '1 доставка|2 доставки|5 доставок|21 доставка'], 'en' => ['On time', '1 delivery|2 deliveries|5 deliveries|21 deliveries'], 'uz' => ['Muddatida', null]] as $locale => [$onTime, $units]) {
            app()->setLocale($locale);
            $this->assertSame($onTime, __('kpi.measure_result.on_time'));
            $said = implode('|', array_map(fn (int $n): string => $n.' '.KpiCode::CompletedDeliveries->unitLabel($n), [1, 2, 5, 21]));

            if ($units !== null) {
                $this->assertSame($units, $said);
            } else {
                $this->assertSame(1, count(array_unique(array_map(fn (int $n): string => KpiCode::CompletedDeliveries->unitLabel($n), [1, 2, 5, 21]))), $said);
            }
        }

        app()->setLocale('uz');
        $this->courierDelivery($this->courier, '2026-12-07');
        app(KpiPlans::class)->set($this->admin, $this->courier, KpiCode::CompletedDeliveries, '2026-12', 1, 'Reja');
        $this->at('2026-12-07 10:00');
        $this->assertNull($this->person($this->courier)['kpis']['completed_deliveries']['weight'] ?? null);
        $html = $this->actingAs($this->courier)->get(route('crm.kpi'))->assertOk()->getContent();
        $start = (int) strpos($html, 'data-kpi-card="completed_deliveries"');
        $this->assertStringNotContainsString('vazn', substr($html, $start, (int) strpos($html, '</section>', $start) - $start));

        // The Plans grid shows the D2 plan as a count, never as money.
        $plans = $this->actingAs($this->admin)->get(route('crm.kpi.plans'))->assertOk()->getContent();
        preg_match_all('/<[^>]*data-plan-row[^>]*>.*?<\/tr>|<[^>]*data-plan-row[^>]*>.*?(?=<[^>]*data-plan-row)/s', $plans, $rows);
        $courierRows = array_filter($rows[0], fn (string $row): bool => str_contains($row, $this->courier->name) || str_contains($row, 'completed_deliveries'));
        $this->assertNotEmpty($courierRows, 'A D2 plan row for the courier.');

        // From March the courier has a total and D2 carries its real weight.
        $this->at('2027-03-08 09:00');
        $this->courierDelivery($this->courier, '2027-03-08');
        app(KpiPlans::class)->set($this->admin, $this->courier, KpiCode::CompletedDeliveries, '2027-03', 1, 'Reja');
        $this->at('2027-03-08 12:00');
        $march = $this->person($this->courier, '2027-03');
        $this->assertNotNull($march['total']);
        $this->assertEqualsWithDelta(25.0, $march['kpis']['completed_deliveries']['weight'], 1e-9);
    }
}
