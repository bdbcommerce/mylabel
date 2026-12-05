<?php

namespace Tests\Feature\Kpi;

use App\Enums\DocumentHistoryEvent;
use App\Enums\KpiCode;
use App\Enums\KpiMeasure;
use App\Enums\OfferStatus;
use App\Enums\TenderStatus;
use App\Models\KpiMonth;
use App\Models\Offer;
use App\Models\Order;
use App\Models\ProductPrice;
use App\Models\Tender;
use App\Models\User;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\OrderWorkflow;
use App\Services\Documents\StatusRecorder;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Kpi\KpiExport;
use App\Services\Kpi\KpiMeasures;
use App\Services\Kpi\KpiMonthClose;
use App\Services\Kpi\KpiPeriods;
use App\Services\Kpi\KpiPlans;
use App\Services\Kpi\KpiScoring;
use App\Services\Kpi\WorkingHours;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Payments\PaymentFixtures;
use Tests\Feature\ServiceTickets\ServiceFixtures;
use Tests\TestCase;

/**
 * S15a-2 part 1: the measure framework (registry, target types, information-only period, total with measures,
 * snapshot, export), the working-hours calendar, the list-price snapshot on lines, and the sales measures S2, S4,
 * S5 (information form) and the tender win rate, each with its items and visibility.
 */
class KpiMeasuresTest extends TestCase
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
    private function measure(KpiMeasure $measure, string $period = '2026-12', ?User $user = null): array
    {
        $person = collect(app(KpiScoring::class)->compute($period)['people'])->firstWhere('user_id', ($user ?? $this->salesManager)->id);

        return $person['measures'][$measure->value];
    }

    private function sentOffer(float $total, OfferStatus $status, string $sentAt, ?User $manager = null): Offer
    {
        $offer = Offer::factory()->create([
            'company_id' => $this->annualClient->id, 'manager_id' => ($manager ?? $this->salesManager)->id,
            'created_by' => ($manager ?? $this->salesManager)->id, 'status' => $status, 'total' => $total,
        ]);
        $this->travelTo(CarbonImmutable::parse($sentAt, config('app.timezone')));
        app(StatusRecorder::class)->record($offer, OfferStatus::Draft, OfferStatus::Sent, $this->salesManager);
        $this->at('2026-12-10 11:00');

        return $offer;
    }

    public function test_working_hours_count_mon_to_fri_09_to_18_minus_holidays(): void
    {
        $hours = app(WorkingHours::class);
        // Friday 2026-12-04 16:00 → Monday 2026-12-07 10:00: 2 h Friday + 1 h Monday.
        $this->assertEqualsWithDelta(3.0, $hours->between(CarbonImmutable::parse('2026-12-04 16:00'), CarbonImmutable::parse('2026-12-07 10:00')), 0.001);
        $this->assertSame(0.0, $hours->between(CarbonImmutable::parse('2026-12-05 10:00'), CarbonImmutable::parse('2026-12-06 17:00')), 'Weekend.');
        $this->assertSame(9.0, $hours->dayLength());

        WorkingHours::setHolidays(['2026-12-07', '2026-12-07'], $this->admin);
        $this->assertSame(['2026-12-07'], WorkingHours::holidays());
        $this->assertEqualsWithDelta(2.0, $hours->between(CarbonImmutable::parse('2026-12-04 16:00'), CarbonImmutable::parse('2026-12-07 10:00')), 0.001);
        $this->assertEqualsWithDelta(1.0, $hours->daysBetween(CarbonImmutable::parse('2026-12-08 09:00'), CarbonImmutable::parse('2026-12-08 18:00')), 0.001);

        $this->expectException(TransitionNotAllowed::class);
        WorkingHours::setHolidays(['2026-13-01']);
    }

    public function test_every_priced_line_snapshots_its_list_price_also_behind_a_manual_price(): void
    {
        $offer = app(OfferWorkflow::class)->create($this->operator, ['company_id' => $this->annualClient->id], [
            ['product_id' => $this->printer->id, 'qty' => 1],
            ['product_id' => $this->toner->id, 'qty' => 2, 'unit_price' => 1_000_000],
        ]);
        $this->assertSame([6_900_000.0, 1_290_000.0], $offer->items()->orderBy('line_no')->pluck('list_unit_price')->map(fn ($price): float => (float) $price)->all());

        $order = $this->newOrder($this->annualClient, [[$this->printer, 1]]);
        app(OrderWorkflow::class)->update($order, $this->operator, ['contact_user_id' => $order->contact_user_id], [['product_id' => $this->printer->id, 'qty' => 1, 'unit_price' => 6_000_000]]);
        $line = $order->items()->sole();
        $this->assertSame([6_000_000.0, 6_900_000.0], [(float) $line->unit_price, (float) $line->list_unit_price]);

        $ticket = $this->diagnosing();
        $this->service()->saveWork($ticket, $this->technician, [['product_id' => $this->labour->id, 'qty' => 1, 'unit_price' => 200_000]], 'Tozalash', true);
        $this->assertSame(250_000.0, (float) $ticket->items()->sole()->list_unit_price);
    }

    public function test_an_offer_priced_order_line_keeps_the_offers_list_snapshot_also_after_restore(): void
    {
        $offers = app(OfferWorkflow::class);
        $offer = $offers->create($this->salesManager, ['company_id' => $this->annualClient->id], [['product_id' => $this->printer->id, 'qty' => 2], ['product_id' => $this->toner->id, 'qty' => 1]]);
        $offers->send($offer, $this->salesManager);
        $order = $offers->accept($offer->fresh(), $this->salesManager)->fresh('items');
        $this->assertSame([6_900_000.0, 1_290_000.0], $order->items->sortBy('line_no')->map(fn ($item): float => (float) $item->list_unit_price)->values()->all());

        ProductPrice::query()->where('product_id', $this->printer->id)->update(['price' => 7_500_000]);
        $this->app->forgetScopedInstances();
        // Lines are rebuilt on a change, so every save sends the current line ids.
        $save = function (array $printer) use ($order): Order {
            $current = $order->fresh('items');

            return app(OrderWorkflow::class)->update($current, $this->salesManager, ['contact_user_id' => $order->contact_user_id], [
                ['item_id' => $current->items->firstWhere('line_no', 1)->id, 'product_id' => $this->printer->id, ...$printer],
                ['item_id' => $current->items->firstWhere('line_no', 2)->id, 'product_id' => $this->toner->id, 'qty' => 2],
            ])->fresh('items');
        };

        // A quantity change keeps the offer price and its list snapshot (not today's 7 500 000).
        $this->assertSame(6_900_000.0, (float) $save(['qty' => 3])->items->firstWhere('line_no', 1)->list_unit_price);
        // A manual price re-snapshots today's list; restoring the offer price restores the offer's snapshot.
        $this->assertSame(7_500_000.0, (float) $save(['qty' => 3, 'unit_price' => 6_000_000])->items->firstWhere('line_no', 1)->list_unit_price);
        $restored = $save(['qty' => 3])->items->firstWhere('line_no', 1);
        $this->assertSame([6_900_000.0, 6_900_000.0], [(float) $restored->unit_price, (float) $restored->list_unit_price]);
    }

    public function test_s5_leaves_out_an_order_whose_streak_is_back_at_zero(): void
    {
        $order = $this->newOrder($this->annualClient, [[$this->printer, 1]]);
        app(OrderWorkflow::class)->update($order, $this->operator, ['contact_user_id' => $order->contact_user_id], [['product_id' => $this->printer->id, 'qty' => 1, 'discount_pct' => 10]]);
        $order = app(OrderWorkflow::class)->accept($order->fresh(), $this->operator);
        $payment = $this->pay($this->issuedInvoice($this->deliver($order, $this->printer, 1)));
        $this->assertSame(1, $this->measure(KpiMeasure::PriceDiscipline)['count']);

        $this->removeAllocations($payment);

        $this->assertSame('empty', $this->measure(KpiMeasure::PriceDiscipline)['mode']);
    }

    public function test_target_types_and_the_information_period(): void
    {
        $this->assertSame(100.0, KpiMeasures::score(KpiMeasure::OverdueShare, 10.0), 'At the limit.');
        $this->assertSame(50.0, KpiMeasures::score(KpiMeasure::OverdueShare, 15.0));
        $this->assertSame(0.0, KpiMeasures::score(KpiMeasure::OverdueShare, 20.0), 'Twice the limit.');
        $this->assertSame(100.0, KpiMeasures::score(KpiMeasure::OverdueShare, 0.0));
        $this->assertSame(0.0, KpiMeasures::score(KpiMeasure::OfferWinRate, 24.0), '24 ÷ 35 is below 70 %.');
        $this->assertEqualsWithDelta(100.0, KpiMeasures::score(KpiMeasure::OfferWinRate, 35.0), 0.0001);
        $this->assertSame(150.0, KpiMeasures::score(KpiMeasure::OfferWinRate, 80.0), 'Capped.');
        $this->assertNull(KpiMeasures::score(KpiMeasure::TenderWinRate, 50.0));
        $this->assertNull(KpiMeasures::score(KpiMeasure::OfferWinRate, null));

        // 3 months from the later of the start month and the measure's first month (2026-12).
        $this->assertSame('2027-03', KpiMeasures::scoredFrom(KpiMeasure::OverdueShare));
        KpiPeriods::setStartMonth('2027-01');
        $this->assertSame('2027-04', KpiMeasures::scoredFrom(KpiMeasure::OverdueShare));
        $this->assertTrue(KpiMeasures::isInfoOnly(KpiMeasure::OverdueShare, '2027-03'));
        $this->assertFalse(KpiMeasures::isInfoOnly(KpiMeasure::OverdueShare, '2027-04'));
        $this->assertNull(KpiMeasures::scoredFrom(KpiMeasure::PriceDiscipline), 'Information only until Part D.');
        $this->assertNull(KpiMeasures::scoredFrom(KpiMeasure::TenderWinRate));
    }

    public function test_s2_overdue_share_at_month_end_follows_the_dates_and_leaves_ticket_invoices_out(): void
    {
        $this->at('2026-11-05 10:00');
        $later = $this->acceptedOrder($this->annualClient, [[$this->printer, 1]]);
        $overdue = $this->issuedInvoice($this->deliver($this->acceptedOrder($this->annualClient, [[$this->printer, 1]]), $this->printer, 1));
        $this->at('2026-11-25 10:00');
        $notDue = $this->issuedInvoice($this->deliver($later, $this->printer, 1));
        // A repair invoice of the same manager: left out, counted in the footer.
        $ready = $this->service()->workDone($this->approvedRepair()->fresh(), $this->technician, ['resolution' => 'repaired']);
        $ticketInvoice = $this->workflow()->issue($this->workflow()->createForServiceTicket($ready->fresh(), $this->finance), $this->finance);
        $ticketInvoice->forceFill(['manager_id' => $this->salesManager->id])->save();

        // Paid in December: still open at the end of November.
        $this->at('2026-12-03 10:00');
        $this->pay($overdue);

        $november = $this->measure(KpiMeasure::OverdueShare, '2026-11');
        $this->assertSame(2, $november['count']);
        $this->assertSame(1, $november['hits'], '14-day terms: issued 5 Nov is overdue on 30 Nov, issued 25 Nov is not.');
        $this->assertEqualsWithDelta(50.0, $november['fact'], 0.001);
        $this->assertSame(['service_ticket_invoice' => 1], $november['excluded']);
        $this->assertSame('info', $november['mode']);
        $this->assertSame(0.0, $november['score'], 'Would-be score shown (K33): 50 % is over twice the 10 % limit.');
        $this->assertFalse($november['counts']);
        $this->assertSame('2027-02', $november['info_until']);
        $this->assertSame(['overdue', 'on_time'], array_column($november['items'], 'result'));
        $this->assertSame([$overdue->number, $notDue->number], array_column($november['items'], 'number'));

        // Now (10 December): the paid one is gone; the other is overdue since 9 December.
        $this->at('2026-12-10 11:00');
        $december = $this->measure(KpiMeasure::OverdueShare);
        $this->assertSame([$notDue->number], array_column($december['items'], 'number'));
        $this->assertEqualsWithDelta(100.0, $december['fact'], 0.001);
    }

    public function test_s4_offer_win_rate_over_three_months_by_value_without_tender_offers(): void
    {
        $won = $this->sentOffer(30_000_000, OfferStatus::Accepted, '2026-10-02 10:00');
        $this->sentOffer(50_000_000, OfferStatus::Rejected, '2026-12-01 10:00');
        $this->sentOffer(20_000_000, OfferStatus::Sent, '2026-11-15 10:00');
        $this->sentOffer(99_000_000, OfferStatus::Accepted, '2026-09-30 10:00');
        // Linked to a tender once (replaced since): never counted.
        $bid = $this->sentOffer(40_000_000, OfferStatus::Accepted, '2026-11-20 10:00');
        $tender = Tender::factory()->create(['company_id' => $this->annualClient->id, 'manager_id' => $this->salesManager->id]);
        app(StatusRecorder::class)->event($tender, TenderStatus::Preparing, DocumentHistoryEvent::OfferLinked, $this->salesManager, null, null, ['offer_id' => $bid->id]);

        $result = $this->measure(KpiMeasure::OfferWinRate);
        $this->assertSame(3, $result['count'], 'September is outside October–December.');
        $this->assertEqualsWithDelta(30.0, $result['fact'], 0.001);
        $this->assertSame(['tender_offer' => 1], $result['excluded']);
        $this->assertSame('at_least', $result['type']);
        $this->assertSame(35.0, $result['target']);
        $this->assertEqualsWithDelta(-5.0, $result['gap'], 0.001);
        $this->assertContains($won->number, array_column($result['items'], 'number'));
        $this->assertSame(['accepted', 'waiting', 'rejected'], collect($result['items'])->sortBy('date')->pluck('result')->values()->all());
    }

    public function test_s5_price_discipline_counts_lines_below_list_and_leaves_won_tender_orders_out(): void
    {
        $discounted = $this->newOrder($this->annualClient, [[$this->printer, 1]]);
        app(OrderWorkflow::class)->update($discounted, $this->operator, ['contact_user_id' => $discounted->contact_user_id], [
            ['product_id' => $this->printer->id, 'qty' => 1, 'discount_pct' => 10],
            ['product_id' => $this->service->id, 'qty' => 1],
        ]);
        $discounted = app(OrderWorkflow::class)->accept($discounted->fresh(), $this->operator);
        $this->pay($this->issuedInvoice($this->deliver($discounted, $this->printer, 1)));

        // A won tender's order (lot no. set): out of the measure, its revenue a control figure.
        $offer = Offer::factory()->accepted()->create(['company_id' => $this->annualClient->id, 'manager_id' => $this->salesManager->id]);
        Tender::factory()->forOffer($offer)->won()->create(['external_ref' => 'LOT-77', 'manager_id' => $this->salesManager->id]);
        $tenderOrder = $this->acceptedOrder($this->annualClient, [[$this->printer, 1]]);
        $tenderOrder->forceFill(['offer_id' => $offer->id])->save();
        $this->pay($this->issuedInvoice($this->deliver($tenderOrder->fresh(), $this->printer, 1)));

        $result = $this->measure(KpiMeasure::PriceDiscipline);
        $printerLine = 6_210_000.0;
        $this->assertSame(2, $result['count']);
        $this->assertSame(1, $result['hits']);
        $this->assertEqualsWithDelta($printerLine * 100 / ($printerLine + 250_000), $result['fact'], 0.001);
        $this->assertSame(['won_tender_order' => 1], $result['excluded']);
        $this->assertEquals(6_900_000, $result['control']['tender_revenue']);
        $this->assertSame('info', $result['mode']);
        $this->assertNull($result['scored_from']);
        $this->assertFalse($result['counts']);
    }

    public function test_tender_win_rate_is_information_by_count_and_amount(): void
    {
        foreach ([[TenderStatus::Won, 100_000_000], [TenderStatus::Lost, 50_000_000], [TenderStatus::Lost, 50_000_000], [TenderStatus::Cancelled, 10]] as [$status, $amount]) {
            $tender = Tender::factory()->status($status)->create(['company_id' => $this->annualClient->id, 'manager_id' => $this->salesManager->id, 'amount' => $amount]);
            app(StatusRecorder::class)->record($tender, TenderStatus::Submitted, $status, $this->salesManager);
        }

        $result = $this->measure(KpiMeasure::TenderWinRate);
        $this->assertSame(3, $result['count']);
        $this->assertEqualsWithDelta(100 / 3, $result['fact'], 0.001);
        $this->assertEqualsWithDelta(50.0, $result['control']['amount_rate'], 0.001);
        $this->assertNull($result['score']);
        $this->assertSame('info', $result['type']);
    }

    public function test_scored_measures_join_the_total_and_an_empty_one_spreads_its_weight(): void
    {
        config(['crm.kpi.measures.offer_win_rate.first_month' => '2026-08', 'crm.kpi.measures.overdue_share.first_month' => '2026-08']);
        app(KpiPlans::class)->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2026-12', 6_900_000, 'Reja');
        app(KpiPlans::class)->set($this->admin, $this->salesManager, KpiCode::NewPayingClients, '2026-12', 1, 'Reja');
        $this->pay($this->issuedInvoice($this->deliver($this->acceptedOrder($this->annualClient, [[$this->printer, 1]]), $this->printer, 1)));
        $this->sentOffer(10_000_000, OfferStatus::Accepted, '2026-12-01 10:00');

        $person = collect(app(KpiScoring::class)->compute('2026-12')['people'])->firstWhere('user_id', $this->salesManager->id);
        $winRate = $person['measures']['offer_win_rate'];
        $this->assertTrue($winRate['counts']);
        $this->assertSame(150.0, $winRate['score']);
        $this->assertSame('empty', $person['measures']['overdue_share']['mode'], 'No open invoice: no items.');
        $this->assertFalse($person['measures']['overdue_share']['counts']);
        $this->assertNull($person['measures']['overdue_share']['weight']);
        // S1 55 + S3 10 + S4 10 (S2 empty, S5 information): 75.
        $this->assertEqualsWithDelta(1000 / 75, $winRate['weight'], 0.0001);
        $this->assertEqualsWithDelta((55 * 100 + 10 * 100 + 10 * 150) / 75, $person['total'], 0.0001);
    }

    public function test_the_close_freezes_measures_with_their_items_and_viewers_get_links_by_policy(): void
    {
        KpiPeriods::setStartMonth('2026-11');
        $this->at('2026-11-05 10:00');
        $invoice = $this->issuedInvoice($this->deliver($this->acceptedOrder($this->annualClient, [[$this->printer, 1]]), $this->printer, 1));
        $this->at('2026-12-02 10:00');
        app(KpiMonthClose::class)->close('2026-11', $this->finance);

        // Paid after the close: the closed month still shows the frozen figure and list.
        $this->pay($invoice);
        $frozen = app(KpiMeasures::class)->forPerson($this->salesManager, '2026-11', $this->salesManager->id);
        $overdue = collect($frozen)->firstWhere('code', 'overdue_share');
        $this->assertSame(1, $overdue['count']);
        $this->assertSame($invoice->number, $overdue['items'][0]['number']);
        $this->assertSame(route('crm.invoices.show', $invoice), $overdue['items'][0]['url']);
        $this->assertNotNull($overdue['items'][0]['client']);
        $this->assertLessThan(100_000, strlen(json_encode(KpiMonth::query()->where('period', '2026-11')->value('snapshot'))));

        // The other manager may not read it; a technician (no client-invoices scope issue) reads only own.
        try {
            app(KpiMeasures::class)->forPerson($this->otherManager, '2026-11', $this->salesManager->id);
            $this->fail('Another manager read the measures.');
        } catch (AuthorizationException) {
        }

        // Admin opens the invoice; a record the viewer can't open loses its link and client name.
        $this->assertNotNull(app(KpiMeasures::class)->link($overdue['items'], $this->admin)[0]['url']);
        $hidden = app(KpiMeasures::class)->link($overdue['items'], $this->courier)[0];
        $this->assertNull($hidden['url']);
        $this->assertNull($hidden['client']);
        $this->assertSame($invoice->number, $hidden['number']);
    }

    public function test_the_export_summary_carries_the_measure_columns(): void
    {
        KpiPeriods::setStartMonth('2026-11');
        $this->at('2026-11-05 10:00');
        $this->issuedInvoice($this->deliver($this->acceptedOrder($this->annualClient, [[$this->printer, 1]]), $this->printer, 1));
        $this->at('2026-12-02 10:00');
        app(KpiMonthClose::class)->close('2026-11', $this->finance);

        $summary = app(KpiExport::class)->summary('2026-11', $this->finance);
        $header = $summary[0];
        $this->assertCount(20 + count(KpiMeasure::cases()) * 4 + 4, $header);
        $this->assertSame(KpiMeasure::OverdueShare->label().' — '.__('kpi.export.target'), $header[20]);
        $row = collect($summary)->first(fn (array $row): bool => $row[1] === 'Aziza Karimova');
        $this->assertSame(['≤ 10,0', '100,0', null, __('kpi.export.measure_status_info_only')], array_slice($row, 20, 4));
        $this->assertSame(['≥ 35,0', null, null, __('kpi.export.measure_status_no_items')], array_slice($row, 24, 4), 'No offers sent.');
        $this->assertSame([20 + count(KpiMeasure::cases()) * 4 + 4], array_values(array_unique(array_map('count', $summary))));
    }
}
