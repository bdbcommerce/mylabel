<?php

namespace App\Services\Kpi\Measures;

use App\Enums\DocumentHistoryEvent;
use App\Enums\KpiCode;
use App\Enums\KpiEntryKind;
use App\Enums\KpiMeasure;
use App\Enums\PriceSource;
use App\Enums\TenderStatus;
use App\Models\DocumentStatusHistory;
use App\Models\KpiEntry;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Tender;
use App\Services\Documents\DocumentTotals;
use App\Services\Kpi\KpiPeriods;
use Carbon\CarbonImmutable;

/**
 * S5 — price discipline, information form (original review §2.1, addendum §6 / §7): over the order lines of the
 * manager's orders that became fully paid this month (their sales_revenue fully_paid rows), Σ line totals priced
 * below list ÷ Σ all line totals. Below list = a discount on the line, or a manual price under the snapshotted list
 * price (list_unit_price; lines priced before the snapshot existed only count by their discount). Orders of a won
 * tender with a lot no. are left out (counted as excluded, their revenue a control figure). Control figures: lines
 * below the accepted offer price, orders whose remainder was closed or reduced. Information only until Part D.
 */
class PriceDiscipline implements MeasureCalculator
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::PriceDiscipline;
    }

    public function compute(string $period): array
    {
        $rows = KpiEntry::query()->where('kpi_code', KpiCode::SalesRevenue)->where('kind', KpiEntryKind::FullyPaid)
            ->where('period', $period)->whereNotNull('user_id')
            ->where('source_type', (new Order)->getMorphClass())
            ->get(['user_id', 'source_id', 'amount', 'kpi_source_id', 'streak']);

        // QA 2026-12-03: an order whose streak is back at 0 by the month end (or now) is not counted.
        $asOf = min(KpiPeriods::end($period), CarbonImmutable::now(config('app.timezone')));
        $nets = KpiEntry::query()->whereIn('kpi_source_id', $rows->pluck('kpi_source_id')->unique()->all())->where('created_at', '<=', $asOf)
            ->selectRaw('kpi_source_id, streak, sum(amount) as net')->groupBy('kpi_source_id', 'streak')->get()
            ->mapWithKeys(fn ($net): array => [$net->kpi_source_id.'|'.$net->streak => (float) $net->net]);
        $rows = $rows->filter(fn (KpiEntry $row): bool => ($nets[$row->kpi_source_id.'|'.$row->streak] ?? 0.0) > 0)->values();

        if ($rows->isEmpty()) {
            return [];
        }

        $orders = Order::query()->whereKey($rows->pluck('source_id')->unique()->all())
            ->with(['company:id,legal_name,short_name', 'items'])->get(['id', 'number', 'company_id', 'offer_id'])->keyBy('id');
        $wonTenderOffers = Tender::query()->where('status', TenderStatus::Won)->whereNotNull('external_ref')->whereNotNull('offer_id')
            ->pluck('offer_id')->map(fn ($id): string => (string) $id)->flip();
        $reduced = DocumentStatusHistory::query()->where('documentable_type', (new Order)->getMorphClass())
            ->whereIn('documentable_id', $orders->keys()->all())->where('event', DocumentHistoryEvent::LinesChanged->value)
            ->distinct()->pluck('documentable_id')->flip();
        $result = [];

        foreach ($rows->groupBy('user_id') as $userId => $userRows) {
            $entry = ['numerator' => 0.0, 'denominator' => 0.0, 'count' => 0, 'hits' => 0, 'items' => [], 'excluded' => [],
                'control' => ['tender_revenue' => 0.0, 'paid_revenue' => 0.0, 'below_offer_lines' => 0, 'below_offer_amount' => 0.0, 'orders' => 0, 'remainder_closed_orders' => 0]];

            foreach ($userRows->unique('source_id') as $row) {
                $order = $orders->get($row->source_id);
                $entry['control']['paid_revenue'] += (float) $row->amount;

                if ($order === null) {
                    continue;
                }

                if ($order->offer_id !== null && isset($wonTenderOffers[(string) $order->offer_id])) {
                    $entry['excluded']['won_tender_order'] = ($entry['excluded']['won_tender_order'] ?? 0) + 1;
                    $entry['control']['tender_revenue'] += (float) $row->amount;

                    continue;
                }

                $entry['control']['orders']++;
                $entry['control']['remainder_closed_orders'] += isset($reduced[$order->id]) ? 1 : 0;

                foreach ($order->items as $item) {
                    $lineTotal = (float) $item->line_total;
                    $below = $this->belowList($item);
                    $belowOffer = $item->offer_unit_price !== null && (float) $item->unit_price < (float) $item->offer_unit_price;

                    $entry['denominator'] += $lineTotal;
                    $entry['count']++;

                    if ($belowOffer) {
                        $entry['control']['below_offer_lines']++;
                        $entry['control']['below_offer_amount'] += $lineTotal;
                    }

                    if ($below) {
                        $entry['numerator'] += $lineTotal;
                        $entry['hits']++;
                    }

                    $entry['items'][] = [
                        'type' => $order->getMorphClass(), 'id' => (string) $order->id, 'number' => $order->number.' / '.$item->line_no,
                        'client' => $order->company?->short_name ?: $order->company?->legal_name,
                        'date' => null, 'date2' => null,
                        'result' => $below ? 'below_list' : ($belowOffer ? 'below_offer' : 'at_list'),
                        'value' => $lineTotal, 'hit' => $below,
                        'product' => $item->name, 'unit_price' => (float) $item->unit_price,
                        'list_unit_price' => $item->list_unit_price !== null ? (float) $item->list_unit_price : null,
                        'discount_pct' => (float) $item->discount_pct,
                    ];
                }
            }

            $entry['control']['tender_revenue'] = DocumentTotals::wholeSum($entry['control']['tender_revenue']);
            $result[(int) $userId] = $entry;
        }

        return $result;
    }

    private function belowList(OrderItem $item): bool
    {
        if ((float) $item->discount_pct > 0) {
            return true;
        }

        return $item->price_source === PriceSource::Manual
            && $item->list_unit_price !== null
            && (float) $item->unit_price < (float) $item->list_unit_price;
    }
}
