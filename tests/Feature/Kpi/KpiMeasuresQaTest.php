<?php

namespace Tests\Feature\Kpi;

use App\Enums\KpiCode;
use App\Enums\KpiMeasure;
use App\Enums\OneCSyncType;
use App\Enums\PriceAgreementStatus;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\KpiEntry;
use App\Models\KpiMonth;
use App\Models\Offer;
use App\Models\Order;
use App\Models\PriceAgreement;
use App\Models\ProductPrice;
use App\Models\User;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\OrderWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Kpi\KpiExport;
use App\Services\Kpi\KpiMeasures;
use App\Services\Kpi\KpiMonthClose;
use App\Services\Kpi\KpiPeriods;
use App\Services\Kpi\KpiPlans;
use App\Services\Kpi\KpiScoring;
use App\Services\Kpi\WorkingHours;
use App\Services\OneC\Handlers\DocumentPusher;
use App\Services\OneC\Handlers\OrdersPusher;
use App\Services\Tenders\TenderWorkflow;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Payments\PaymentFixtures;
use Tests\Feature\ServiceTickets\ServiceFixtures;
use Tests\TestCase;

/**
 * S15a-2 part 1 — independent QA probes (qa-tester, 2026-12-03): the information period boundary, target scoring,
 * the total with measures, the new-paying-client correction, list_unit_price on every pricing path, the 1C payloads,
 * frozen measures after later edits, item visibility and the working-hours calendar. Through the real workflows.
 */
class KpiMeasuresQaTest extends TestCase
{
    use KpiFixtures, PaymentFixtures, RefreshDatabase, ServiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpService();
        $this->fakeQueueButKpi();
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
    private function person(string $period, ?User $user = null): array
    {
        return collect(app(KpiScoring::class)->compute($period)['people'])->firstWhere('user_id', ($user ?? $this->salesManager)->id);
    }

    /**
     * @return list<int>
     */
    private function newClients(string $period, ?User $user = null): array
    {
        return app(KpiScoring::class)->newPayingClients($period)[($user ?? $this->salesManager)->id] ?? [];
    }

    private function sentOffer(int $printers = 1): Offer
    {
        $offer = app(OfferWorkflow::class)->create($this->salesManager, ['company_id' => $this->annualClient->id], [['product_id' => $this->printer->id, 'qty' => $printers]]);

        return app(OfferWorkflow::class)->send($offer, $this->salesManager)->fresh();
    }

    public function test_information_period_boundary_both_ways_and_with_a_later_kpi_start(): void
    {
        foreach ([KpiMeasure::OverdueShare, KpiMeasure::OfferWinRate] as $measure) {
            $this->assertSame('2027-03', KpiMeasures::scoredFrom($measure), 'December, January, February are information only.');
            $this->assertTrue(KpiMeasures::isInfoOnly($measure, '2026-12'));
            $this->assertTrue(KpiMeasures::isInfoOnly($measure, '2027-02'), 'The third month is still information only.');
            $this->assertFalse(KpiMeasures::isInfoOnly($measure, '2027-03'), 'Scored from the fourth month.');
            $this->assertSame('2027-02', KpiMeasures::result($measure, '2027-01', null)['info_until']);
            $this->assertNull(KpiMeasures::result($measure, '2027-03', null)['info_until']);
        }

        foreach ([KpiMeasure::PriceDiscipline, KpiMeasure::TenderWinRate] as $measure) {
            $this->assertNull(KpiMeasures::scoredFrom($measure));
            $this->assertTrue(KpiMeasures::isInfoOnly($measure, '2030-01'), 'Always information only.');
        }

        // An earlier KPI start changes nothing; a later one moves the three months.
        KpiPeriods::setStartMonth('2026-10');
        $this->assertSame('2027-03', KpiMeasures::scoredFrom(KpiMeasure::OverdueShare));
        KpiPeriods::setStartMonth('2027-02');
        $this->assertSame('2027-05', KpiMeasures::scoredFrom(KpiMeasure::OverdueShare));
        $this->assertTrue(KpiMeasures::isInfoOnly(KpiMeasure::OfferWinRate, '2027-04'));
        $this->assertFalse(KpiMeasures::isInfoOnly(KpiMeasure::OfferWinRate, '2027-05'));
    }

    public function test_target_scoring_at_the_edges(): void
    {
        $s2 = fn (?float $fact): ?float => KpiMeasures::score(KpiMeasure::OverdueShare, $fact);
        $this->assertSame([100.0, 100.0, 100.0, 50.0, 0.0, 0.0], [$s2(0.0), $s2(9.99), $s2(10.0), $s2(15.0), $s2(20.0), $s2(55.0)]);
        $this->assertEqualsWithDelta(99.9, $s2(10.01), 0.0001);
        $this->assertNull($s2(null));

        $s4 = fn (?float $fact): ?float => KpiMeasures::score(KpiMeasure::OfferWinRate, $fact);
        $this->assertSame(100.0, $s4(35.0));
        $this->assertSame(70.0, $s4(24.5), 'Exactly 70 % of the target.');
        $this->assertSame(0.0, $s4(24.49));
        $this->assertSame(150.0, $s4(52.5));
        $this->assertSame(150.0, $s4(100.0));
        $this->assertNull(KpiMeasures::score(KpiMeasure::TenderWinRate, 50.0), 'Information measures have no score.');
    }

    public function test_the_total_with_measures_in_an_information_month_and_in_a_scored_month(): void
    {
        $plans = app(KpiPlans::class);

        foreach (['2026-12', '2027-03'] as $period) {
            $this->at($period.'-05 10:00');
            $plans->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, $period, 6_900_000, 'Reja');
            $plans->set($this->admin, $this->salesManager, KpiCode::NewPayingClients, $period, 1, 'Reja');
            // One paid order (S1 100 %), one open invoice not yet due (S2 0 % overdue), one offer sent and waiting (S4 0 %).
            $this->pay($this->issuedInvoice($this->deliver($this->acceptedOrder($this->annualClient, [[$this->printer, 1]]), $this->printer, 1)));
            $openInvoices[$period] = $this->issuedInvoice($this->deliver($this->acceptedOrder($this->annualClient, [[$this->printer, 1]]), $this->printer, 1));
            $this->sentOffer();

            if ($period === '2026-12') {
                $december = $this->decemberFigures();
                $this->at('2026-12-12 10:00');
                $this->pay($openInvoices[$period]);
            }
        }

        // December: information only. The would-be scores are there but nothing joins the total.
        $this->assertSame(['overdue_share', 'offer_win_rate', 'price_discipline', 'tender_win_rate'], array_keys($december['measures']));
        $this->assertSame(100.0, $december['measures']['overdue_share']['score']);
        $this->assertSame(0.0, $december['measures']['offer_win_rate']['score']);
        $this->assertFalse($december['measures']['overdue_share']['counts']);
        $this->assertFalse($december['measures']['offer_win_rate']['counts']);
        $this->assertNull($december['measures']['overdue_share']['weight']);
        $this->assertEqualsWithDelta(100.0, $december['total'], 1e-9, 'S1 100 × 84,6 % + S3 100 × 15,4 %.');
        $this->assertEqualsWithDelta(55 * 100 / 65, $december['kpis']['sales_revenue']['weight'], 1e-9);

        // March: S2 and S4 are scored. 55 + 15 + 10 + 10 = 90; S5 stays information, the tender rate has no weight.
        $this->at('2027-03-20 10:00');
        $march = $this->person('2027-03');
        $this->assertTrue($march['measures']['overdue_share']['counts']);
        $this->assertTrue($march['measures']['offer_win_rate']['counts']);
        $this->assertFalse($march['measures']['price_discipline']['counts']);
        $this->assertFalse($march['measures']['tender_win_rate']['counts']);
        $this->assertEqualsWithDelta(1500 / 90, $march['measures']['overdue_share']['weight'], 1e-9);
        $this->assertNull($march['measures']['price_discipline']['weight']);
        $s1 = $march['kpis']['sales_revenue']['score'];
        $s3 = $march['kpis']['new_paying_clients']['score'];
        $s2 = $march['measures']['overdue_share']['score'];
        $s4 = $march['measures']['offer_win_rate']['score'];
        $this->assertNotNull($s2);
        $this->assertEqualsWithDelta((55 * $s1 + 15 * $s2 + 10 * $s3 + 10 * $s4) / 90, $march['total'], 1e-9);

        // A plan KPI without a plan still cancels the total, measures or not.
        $plans->set($this->admin, $this->salesManager, KpiCode::NewPayingClients, '2027-03', null, 'Olib tashlandi');
        $this->assertNull($this->person('2027-03')['total']);
        $this->assertTrue($this->person('2027-03')['measures']['overdue_share']['counts']);

        // The other manager: no items anywhere → every measure empty, no score, not in a total.
        $other = $this->person('2027-03', $this->otherManager);
        $this->assertSame(['empty', 'empty', 'empty', 'empty'], array_column($other['measures'], 'mode'));
        $this->assertSame([null, null, null, null], array_column($other['measures'], 'score'));

        // Measures are never ledger rows and other roles get none.
        $this->assertSame(['sales_revenue'], KpiEntry::query()->distinct()->pluck('kpi_code')->map(fn ($code) => $code->value)->all());
        $this->assertSame(['repair_turnaround', 'first_time_fix', 'billing_overrides', 'pre_sale_turnaround', 'on_site_on_time'], array_keys($this->person('2027-03', $this->technician)['measures']), 'Technicians got their own measures in S15a-2 part 3, never the sales ones.');
    }

    /**
     * @return array<string, mixed>
     */
    private function decemberFigures(): array
    {
        $this->at('2026-12-06 10:00');

        return $this->person('2026-12');
    }

    public function test_s3_first_order_reversed_and_repaid_in_an_open_month_counts_once(): void
    {
        $invoice = $this->issued();
        $payment = $this->pay($invoice);
        $this->assertSame([$this->annualClient->id], $this->newClients('2026-12'));

        $this->removeAllocations($payment);
        $this->assertSame([], $this->newClients('2026-12'), 'Nothing counted while the order has no money.');

        $this->pay($invoice);
        $this->assertSame([$this->annualClient->id], $this->newClients('2026-12'), 'The same order paid again: counted again, once.');
        $this->assertSame(1.0, $this->person('2026-12')['kpis']['new_paying_clients']['fact']);

        // Unposted and re-posted by 1C twice more, and another order of the client: still one.
        $this->removeAllocations($invoice->fresh()->allocations()->active()->first()->payment);
        $this->pay($invoice);
        $this->pay($this->issued());
        $this->assertSame([$this->annualClient->id], $this->newClients('2026-12'));
    }

    public function test_s3_reversed_before_the_close_and_repaid_after_it_counts_in_the_repayment_month(): void
    {
        KpiPeriods::setStartMonth('2026-11');
        $this->at('2026-11-10 10:00');
        $invoice = $this->issued();
        $payment = $this->pay($invoice);
        $this->at('2026-11-20 10:00');
        $this->removeAllocations($payment);
        $this->at('2026-12-02 10:00');
        app(KpiMonthClose::class)->close('2026-11', $this->finance);
        $frozen = KpiMonth::query()->where('period', '2026-11')->sole()->snapshot;
        $this->assertSame([], collect($frozen['people'])->firstWhere('user_id', $this->salesManager->id)['new_client_ids']);
        $this->assertSame([], $this->newClients('2026-12'));

        $this->at('2026-12-08 10:00');
        $this->pay($invoice);

        $this->assertSame([$this->annualClient->id], $this->newClients('2026-12'), 'Counted in the month of the re-payment.');
        $this->assertSame($frozen, KpiMonth::query()->where('period', '2026-11')->sole()->snapshot, 'The closed month does not change.');
        $this->assertSame([], collect(app(KpiScoring::class)->report('2026-11')['people'])->firstWhere('user_id', $this->salesManager->id)['new_client_ids']);

        // January: not counted a second time.
        $this->at('2027-01-10 10:00');
        $this->assertSame([], $this->newClients('2027-01'));
        $this->pay($this->issued());
        $this->assertSame([], $this->newClients('2027-01'), 'Another order never makes the client new again.');
    }

    public function test_s3_counted_in_a_closed_month_is_never_counted_again(): void
    {
        KpiPeriods::setStartMonth('2026-11');
        $this->at('2026-11-10 10:00');
        $invoice = $this->issued();
        $payment = $this->pay($invoice);
        $this->at('2026-12-02 10:00');
        app(KpiMonthClose::class)->close('2026-11', $this->finance);
        $this->assertSame([$this->annualClient->id], collect(app(KpiScoring::class)->report('2026-11')['people'])->firstWhere('user_id', $this->salesManager->id)['new_client_ids']);

        $this->at('2026-12-05 10:00');
        $this->removeAllocations($payment);
        $this->assertSame([], $this->newClients('2026-12'), 'No minus in a later month.');
        $this->pay($invoice);
        $this->assertSame([], $this->newClients('2026-12'), 'Counted in closed November already.');
        $this->assertSame([$this->annualClient->id], collect(app(KpiScoring::class)->report('2026-11')['people'])->firstWhere('user_id', $this->salesManager->id)['new_client_ids']);
    }

    public function test_s3_never_moves_to_another_manager_or_another_order(): void
    {
        $invoice = $this->issued();
        $payment = $this->pay($invoice);
        $this->removeAllocations($payment);

        // The client goes to another manager, whose own order is paid: nobody's new client through that order.
        $this->annualClient->update(['manager_id' => $this->otherManager->id]);
        $this->pay($this->issued());
        $this->assertSame([], $this->newClients('2026-12', $this->otherManager));
        $this->assertSame([], $this->newClients('2026-12'));

        // The first order is paid again: its own manager gets the one count.
        $this->pay($invoice);
        $this->assertSame([$this->annualClient->id], $this->newClients('2026-12'));
        $this->assertSame([], $this->newClients('2026-12', $this->otherManager));
    }

    public function test_list_unit_price_on_every_pricing_path(): void
    {
        $orders = app(OrderWorkflow::class);
        $list = fn ($document): array => $document->items()->orderBy('line_no')->get()->map(fn ($item): array => [(float) $item->unit_price, $item->list_unit_price === null ? null : (float) $item->list_unit_price, $item->price_source->value])->all();

        // Price type price; manual below and above list.
        $order = $this->newOrder($this->annualClient, [[$this->printer, 1]]);
        $orders->update($order, $this->operator, ['contact_user_id' => $order->contact_user_id], [
            ['product_id' => $this->printer->id, 'qty' => 1],
            ['product_id' => $this->toner->id, 'qty' => 1, 'unit_price' => 1_000_000],
            ['product_id' => $this->service->id, 'qty' => 1, 'unit_price' => 300_000],
        ]);
        $lines = $list($order);
        $this->assertSame([6_900_000.0, 6_900_000.0], array_slice($lines[0], 0, 2));
        $this->assertSame([1_000_000.0, 1_290_000.0, 'manual'], $lines[1]);
        $this->assertSame([300_000.0, 250_000.0, 'manual'], $lines[2]);

        // An active price agreement: the list price is the agreement price, also behind a manual price.
        $agreementClient = Company::factory()->managedBy($this->salesManager)->create(['price_type_id' => $this->priceType->id]);
        $agreement = PriceAgreement::factory()->active()->create(['company_id' => $agreementClient->id]);
        $agreement->items()->create(['line_no' => 1, 'product_id' => $this->printer->id, 'price' => 6_500_000]);
        $agreed = $this->newOrder($agreementClient, [[$this->printer, 1]]);
        $this->assertSame([6_500_000.0, 6_500_000.0], array_slice($list($agreed)[0], 0, 2));
        $orders->update($agreed, $this->operator, ['contact_user_id' => $agreed->contact_user_id], [['product_id' => $this->printer->id, 'qty' => 1, 'unit_price' => 6_400_000]]);
        $this->assertSame([6_400_000.0, 6_500_000.0, 'manual'], $list($agreed)[0]);
        $agreement->forceFill(['status' => PriceAgreementStatus::Cancelled])->save();

        // Offer → order: the snapshot is copied with the line.
        $offer = app(OfferWorkflow::class)->create($this->salesManager, ['company_id' => $this->annualClient->id], [
            ['product_id' => $this->printer->id, 'qty' => 1, 'unit_price' => 6_000_000],
            ['product_id' => $this->toner->id, 'qty' => 2],
        ]);
        $this->assertSame([[6_000_000.0, 6_900_000.0, 'manual'], [1_290_000.0, 1_290_000.0, $list($offer)[1][2]]], $list($offer));
        $fromOffer = app(OfferWorkflow::class)->accept(app(OfferWorkflow::class)->send($offer, $this->salesManager), $this->salesManager);
        $this->assertSame([[6_000_000.0, 6_900_000.0], [1_290_000.0, 1_290_000.0]], array_map(fn (array $line): array => array_slice($line, 0, 2), $list($fromOffer)));

        // Ticket lines: automatic and manual.
        $ticket = $this->diagnosing();
        $this->service()->saveWork($ticket, $this->technician, [
            ['product_id' => $this->printhead->id, 'qty' => 1],
            ['product_id' => $this->labour->id, 'qty' => 2, 'unit_price' => 300_000],
        ], 'Kallak', true);
        $ticketLines = $ticket->items()->orderBy('line_no')->get()->map(fn ($item): array => [(float) $item->unit_price, (float) $item->list_unit_price])->all();
        $this->assertSame([[1_500_000.0, 1_500_000.0], [300_000.0, 250_000.0]], $ticketLines);
    }

    public function test_nothing_new_goes_to_1c_in_the_document_payloads(): void
    {
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 1]]);
        $offer = $this->sentOffer();

        foreach ([$order->fresh(['items.product', 'company']), $offer->fresh(['items.product', 'company'])] as $document) {
            $payload = DocumentPusher::documentPayload($document, ['fields' => [], 'line_fields' => []]);
            $json = json_encode($payload);
            $this->assertStringNotContainsString('list_unit_price', $json, class_basename($document).': the KPI list-price snapshot is sent to 1C.');
            $this->assertStringNotContainsString('kpi', strtolower($json));
        }
    }

    public function test_retest_the_real_order_push_create_and_update_never_carries_the_list_price(): void
    {
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm', 'one_c.token' => 'secret', 'one_c.retries' => 0,
            'one_c.endpoints.orders.method' => 'POST', 'one_c.endpoints.orders.path' => '/orders', 'one_c.endpoints.orders.response_id_path' => 'guid',
            'one_c.endpoints.orders.update' => ['method' => 'PUT', 'path' => '/orders/{external_1c_id}'],
        ]);
        $bodies = [];
        Http::fake(['1c.test/*' => function (Request $request) use (&$bodies) {
            $bodies[] = [$request->method(), $request->body()];

            return Http::response(['guid' => 'ORD-1C']);
        }]);
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 3]]);
        $this->assertNotNull($order->items()->value('list_unit_price'));

        app(OrdersPusher::class)->run(OneCSyncType::Orders->endpoint(), null);
        $this->assertSame('ORD-1C', $order->fresh()->external_1c_id);
        $this->at('2026-12-10 11:10');
        app(OrderWorkflow::class)->reduceLines($order->fresh(), $this->operator, [$order->items()->value('id') => 2], 'Kamaytirildi');
        app(OrdersPusher::class)->run(OneCSyncType::Orders->endpoint(), null);

        $this->assertSame(['POST', 'PUT'], array_column($bodies, 0));

        foreach ($bodies as [$method, $body]) {
            $this->assertStringContainsString('"unit_price"', $body, $method);
            $this->assertStringNotContainsString('list_unit_price', $body, $method);
            $this->assertStringNotContainsString('kpi', strtolower($body), $method);
        }
    }

    public function test_retest_offer_priced_order_lines_keep_the_offers_list_snapshot(): void
    {
        $offers = app(OfferWorkflow::class);
        $orders = app(OrderWorkflow::class);
        $offer = $offers->create($this->salesManager, ['company_id' => $this->annualClient->id], [
            ['product_id' => $this->printer->id, 'qty' => 1, 'unit_price' => 6_000_000],
            ['product_id' => $this->toner->id, 'qty' => 2],
        ]);
        $order = $offers->accept($offers->send($offer, $this->salesManager), $this->salesManager)->fresh('items');
        $inputs = fn (Order $order, array $overrides = []): array => $order->items->map(fn ($item): array => ['item_id' => $item->id, 'product_id' => $item->product_id, 'qty' => (float) $item->qty, ...($overrides[$item->line_no] ?? [])])->values()->all();
        $save = fn (Order $order, array $lines): Order => app(OrderWorkflow::class)->update($order, $this->salesManager, ['contact_user_id' => $order->contact_user_id], $lines)->fresh('items');
        $pairs = fn (Order $order): array => $order->items->sortBy('line_no')->map(fn ($item): array => [(float) $item->unit_price, (float) $item->list_unit_price])->values()->all();
        $this->assertSame([[6_000_000.0, 6_900_000.0], [1_290_000.0, 1_290_000.0]], $pairs($order));

        // The list prices change in 1C; the order is saved again with a new quantity: offer price and offer list stay.
        ProductPrice::query()->where('product_id', $this->printer->id)->update(['price' => 7_500_000]);
        ProductPrice::query()->where('product_id', $this->toner->id)->update(['price' => 1_500_000]);
        $this->app->forgetScopedInstances();
        $order = $save($order, [...$inputs($order, [2 => ['qty' => 3]]), ['product_id' => $this->toner->id + 0, 'qty' => 1, 'unit_price' => 1_400_000]]);
        $this->assertSame([[6_000_000.0, 6_900_000.0], [1_290_000.0, 1_290_000.0], [1_400_000.0, 1_500_000.0]], $pairs($order), 'A line added by hand takes today’s list.');

        // A manual price on the copied toner line: today's list; cleared again: the offer price and the offer's list.
        $order = $save($order, $inputs($order, [2 => ['unit_price' => '1200000'], 3 => ['unit_price' => '1400000']]));
        $this->assertSame([1_200_000.0, 1_500_000.0], $pairs($order)[1]);
        $order = $save($order, $inputs($order, [3 => ['unit_price' => '1400000']]));
        $this->assertSame([[6_000_000.0, 6_900_000.0], [1_290_000.0, 1_290_000.0], [1_400_000.0, 1_500_000.0]], $pairs($order));
    }

    public function test_retest_s5_leaves_out_an_order_reversed_to_zero_and_keeps_a_partly_reversed_one(): void
    {
        $discount = function (): ClientInvoice {
            $order = $this->newOrder($this->annualClient, [[$this->printer, 1]]);
            app(OrderWorkflow::class)->update($order, $this->operator, ['contact_user_id' => $order->contact_user_id], [['product_id' => $this->printer->id, 'qty' => 1, 'discount_pct' => 10]]);

            return $this->issuedInvoice($this->deliver(app(OrderWorkflow::class)->accept($order->fresh(), $this->operator), $this->printer, 1));
        };
        $s5 = fn (): array => $this->person('2026-12')['measures']['price_discipline'];

        $first = $discount();
        $this->pay($first, 3_000_000);
        $rest = $this->pay($first);
        $second = $discount();
        $whole = $this->pay($second);
        $this->at('2026-12-10 11:05');
        $this->assertSame(2, $s5()['count']);
        $this->assertSame(100.0, $s5()['fact']);

        // Partly reversed: still counted. Fully reversed: left out. Paid again: back.
        $this->removeAllocations($rest);
        $this->removeAllocations($whole);
        $this->at('2026-12-10 11:10');
        $this->assertSame(1, $s5()['count'], 'Only the order that still has counted money.');
        $this->assertSame(1, $s5()['control']['orders']);
        $this->pay($second);
        $this->at('2026-12-10 11:15');
        $this->assertSame(2, $s5()['count']);
        $this->assertSame('info', $s5()['mode']);
        $this->assertFalse($s5()['counts']);
    }

    public function test_a_closed_month_keeps_its_measures_and_items_after_later_edits(): void
    {
        KpiPeriods::setStartMonth('2026-11');
        $this->at('2026-11-05 10:00');
        $open = $this->issuedInvoice($this->deliver($this->acceptedOrder($this->annualClient, [[$this->printer, 1]]), $this->printer, 1));
        $this->at('2026-11-25 10:00');
        $waiting = $this->sentOffer();
        $this->at('2026-11-25 10:05');
        $live = $this->person('2026-11');
        $this->assertSame(100.0, $live['measures']['overdue_share']['fact'], 'Due 19 November, unpaid on the 25th.');
        $this->assertSame(0.0, $live['measures']['offer_win_rate']['fact']);

        $this->at('2026-12-02 10:00');
        app(KpiMonthClose::class)->close('2026-11', $this->finance);
        $frozen = fn (): array => collect(app(KpiScoring::class)->report('2026-11')['people'])->firstWhere('user_id', $this->salesManager->id)['measures'];
        $before = $frozen();

        // Later: the invoice is paid, the offer accepted, the client renamed.
        $this->at('2026-12-04 10:00');
        $this->pay($open);
        app(OfferWorkflow::class)->accept($waiting->fresh(), $this->salesManager);
        $this->annualClient->update(['short_name' => 'Yangi nom']);

        $this->assertSame($before, $frozen());
        $this->assertEquals(100.0, $frozen()['overdue_share']['fact']);
        $this->assertSame('waiting', $frozen()['offer_win_rate']['items'][0]['result']);
        $this->assertSame('Samarqand Agro', $frozen()['overdue_share']['items'][0]['client']);

        // December (open) follows the documents: the same offer is in the rolling window and now won.
        $december = $this->person('2026-12')['measures'];
        $this->assertSame(100.0, $december['offer_win_rate']['fact']);
        $this->assertSame('empty', $december['overdue_share']['mode']);
    }

    public function test_item_visibility_own_figures_only_and_links_only_where_openable(): void
    {
        $invoice = $this->issuedInvoice($this->deliver($this->acceptedOrder($this->annualClient, [[$this->printer, 1]]), $this->printer, 1));
        $offer = $this->sentOffer();
        $this->at('2026-12-10 11:05');
        $measures = app(KpiMeasures::class);

        foreach ([$this->otherManager, $this->operator, $this->technician, $this->courier, $this->purchaser, User::factory()->create()->assignRole('customer')] as $viewer) {
            try {
                $measures->forPerson($viewer, '2026-12', $this->salesManager->id);
                $this->fail($viewer->name.' read another person’s measures.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }

        $own = collect($measures->forPerson($this->salesManager, '2026-12', $this->salesManager->id))->keyBy('code');
        $this->assertSame(route('crm.invoices.show', $invoice), $own['overdue_share']['items'][0]['url']);
        $this->assertSame(route('crm.offers.show', $offer), $own['offer_win_rate']['items'][0]['url']);
        $this->assertNotNull($own['offer_win_rate']['items'][0]['client']);

        // Finance reads everyone, opens invoices, but has no offers: number and value only.
        $finance = collect($measures->forPerson($this->finance, '2026-12', $this->salesManager->id))->keyBy('code');
        $this->assertNotNull($finance['overdue_share']['items'][0]['url']);
        $hidden = $finance['offer_win_rate']['items'][0];
        $this->assertFalse($this->finance->can('offers.view'));
        $this->assertNull($hidden['url']);
        $this->assertNull($hidden['client']);
        $this->assertSame($offer->number, $hidden['number']);
        $this->assertEquals(6_900_000, $hidden['value']);

        // The owner after losing the scope (now a courier): own figures stay, links and client names go.
        $this->salesManager->syncRoles(['delivery']);
        $after = collect($measures->forPerson($this->salesManager->fresh(), '2026-12', $this->salesManager->id))->keyBy('code');
        $this->assertSame([], $after->only(['overdue_share', 'offer_win_rate', 'price_discipline', 'tender_win_rate'])->all(), 'A courier has no sales measures in an open month (S15a-2 part 2: only the courier ones).');
    }

    public function test_s4_through_the_real_workflows_and_a_replaced_tender_bid(): void
    {
        $this->at('2026-10-05 10:00');
        $october = $this->sentOffer(2);
        $this->at('2026-10-06 10:00');
        app(OfferWorkflow::class)->accept($october->fresh(), $this->salesManager);
        $this->at('2026-09-29 10:00');
        $september = $this->sentOffer(5);
        $this->at('2026-12-01 10:00');
        $bid = $this->sentOffer(3);
        $replacement = $this->sentOffer(1);
        $tenders = app(TenderWorkflow::class);
        $tender = $tenders->create($this->salesManager, ['company_id' => $this->annualClient->id, 'title' => 'Printerlar', 'platform' => 'xarid.uz', 'deadline_at' => now()->addDays(10)->format('Y-m-d H:i')]);
        $tenders->linkOffer($tender, $bid, $this->salesManager);
        $tenders->linkOffer($tender->fresh(), $replacement, $this->salesManager, 'Narx yangilandi');
        $this->at('2026-12-10 11:00');

        $result = $this->person('2026-12')['measures']['offer_win_rate'];
        $this->assertSame(['tender_offer' => 2], $result['excluded'], 'The replaced bid and the current bid are both left out.');
        $this->assertSame([$october->number], array_column($result['items'], 'number'), 'September is outside the window.');
        $this->assertSame(100.0, $result['fact']);
        $this->assertNotContains($september->number, array_column($result['items'], 'number'));

        // In January the October offer has left the window.
        $this->at('2027-01-10 10:00');
        $this->assertSame('empty', $this->person('2027-01')['measures']['offer_win_rate']['mode']);
    }

    public function test_working_hours_calendar_edges(): void
    {
        $hours = app(WorkingHours::class);
        $t = fn (string $moment): CarbonImmutable => CarbonImmutable::parse($moment, 'Asia/Tashkent');

        $this->assertSame(2.0, $hours->between($t('2026-12-04 17:00'), $t('2026-12-07 10:00')), 'Friday 17:00 → Monday 10:00.');
        $this->assertSame(0.0, $hours->between($t('2026-12-05 08:00'), $t('2026-12-06 23:00')), 'A weekend.');
        $this->assertSame(9.0, $hours->between($t('2026-12-07 00:00'), $t('2026-12-08 00:00')));
        $this->assertSame(0.0, $hours->between($t('2026-12-07 18:00'), $t('2026-12-08 09:00')), 'Overnight.');
        $this->assertSame(0.5, $hours->between($t('2026-12-07 08:00'), $t('2026-12-07 09:30')));
        $this->assertSame(0.0, $hours->between($t('2026-12-08 12:00'), $t('2026-12-07 12:00')), 'Backwards.');
        $this->assertSame(45.0, $hours->between($t('2026-12-07 09:00'), $t('2026-12-14 09:00')));
        $this->assertSame(1.0, $hours->daysBetween($t('2026-12-07 09:00'), $t('2026-12-07 18:00')));
        // The same moments given in UTC count the same (09:00 Tashkent = 04:00 UTC).
        $this->assertSame(2.0, $hours->between(CarbonImmutable::parse('2026-12-04 12:00', 'UTC'), CarbonImmutable::parse('2026-12-07 05:00', 'UTC')));

        WorkingHours::setHolidays(['2026-12-08', '2026-12-08', '2027-01-01'], $this->admin);
        $this->assertSame(['2026-12-08', '2027-01-01'], WorkingHours::holidays());
        $this->assertFalse($hours->isWorkingDay($t('2026-12-08 12:00')));
        $this->assertSame(18.0, $hours->between($t('2026-12-07 09:00'), $t('2026-12-09 18:00')), 'Tuesday is a holiday.');

    }

    public function test_a_malformed_holiday_is_refused_not_a_crash(): void
    {
        WorkingHours::setHolidays(['2026-12-08'], $this->admin);

        foreach (['08.12.2026', '2026-02-30', 'tomorrow', ''] as $bad) {
            try {
                WorkingHours::setHolidays([$bad]);
                $this->fail("Accepted the holiday \"{$bad}\".");
            } catch (TransitionNotAllowed) {
                $this->assertSame(['2026-12-08'], WorkingHours::holidays());
            } catch (\Throwable $exception) {
                $this->fail("\"{$bad}\" threw ".class_basename($exception).' instead of a refusal.');
            }
        }
    }

    public function test_export_of_an_information_month_has_no_measure_score_and_every_row_the_same_width(): void
    {
        KpiPeriods::setStartMonth('2026-11');
        $this->at('2026-11-05 10:00');
        $this->issuedInvoice($this->deliver($this->acceptedOrder($this->annualClient, [[$this->printer, 1]]), $this->printer, 1));
        $this->sentOffer();
        $this->at('2026-12-02 10:00');
        app(KpiMonthClose::class)->close('2026-11', $this->finance);

        $summary = app(KpiExport::class)->summary('2026-11', $this->finance);
        $this->assertSame([20 + count(KpiMeasure::cases()) * 4 + 4], array_values(array_unique(array_map('count', $summary))));
        $row = collect($summary)->first(fn (array $row): bool => $row[1] === 'Aziza Karimova');
        // Columns 20..35: per measure target, fact, score, status (S2, S4, S5, tender).
        $this->assertSame(['≤ 10,0', '100,0', null, __('kpi.export.measure_status_info_only')], array_slice($row, 20, 4));
        $this->assertSame(['≥ 35,0', '0,0', null, __('kpi.export.measure_status_info_only')], array_slice($row, 24, 4));
        $this->assertSame([null, null, null, __('kpi.export.measure_status_no_items')], array_slice($row, 32, 4));
        $technician = collect($summary)->first(fn (array $row): bool => $row[1] === 'Bekzod Toʻrayev');
        $this->assertSame(array_fill(0, 16, null), array_slice($technician, 20, 16), 'No sales measures for a technician.');
        $csv = KpiExport::csv($summary);
        $this->assertDoesNotMatchRegularExpression('/\d\.\d/', $csv);
        $this->assertStringNotContainsString('kpi.', $csv);
    }
}
