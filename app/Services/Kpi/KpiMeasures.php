<?php

namespace App\Services\Kpi;

use App\Enums\KpiMeasure;
use App\Models\ClientInvoice;
use App\Models\Delivery;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\ServiceTicket;
use App\Models\SupplierInvoice;
use App\Models\Tender;
use App\Models\User;
use App\Services\Kpi\Measures\MeasureCalculator;
use App\Services\Kpi\Measures\OfferWinRate;
use App\Services\Kpi\Measures\OverdueShare;
use App\Services\Kpi\Measures\PriceDiscipline;
use App\Services\Kpi\Measures\TenderWinRate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * The computed KPI measures (S15a-2): the registry from config/crm.php kpi.measures, the scoring rules per target
 * type (U8), the information-only period, and the per-person results. Measures are reports over existing documents,
 * never ledger rows; KpiScoring::compute() puts them in each person's row (and so into the month-close snapshot,
 * items included); closed months are read from that snapshot.
 *
 * Per person × measure (KpiScoring report, key `measures`), see result():
 *   type (at_least / not_more_than / info), target, unit, fact (%), numerator, denominator, count, hits, gap, score
 *   (also during the information period: the would-be score, K33), counts (true = in the total), info_only, info_until
 *   (last information month), scored_from (first scored month, null = not yet planned), mode (scored / info / empty),
 *   weight (effective, only when it counts), excluded {reason => n}, control {code => value}, items (compact rows).
 */
class KpiMeasures
{
    /**
     * @var array<string, class-string<MeasureCalculator>>
     */
    private const CALCULATORS = [
        'overdue_share' => OverdueShare::class,
        'offer_win_rate' => OfferWinRate::class,
        'price_discipline' => PriceDiscipline::class,
        'tender_win_rate' => TenderWinRate::class,
        'order_processing' => Measures\OrderProcessing::class,
        'dispatch_time' => Measures\DispatchTime::class,
        'delivery_accuracy' => Measures\DeliveryAccuracy::class,
        'website_requests' => Measures\WebsiteRequests::class,
        'invoicing_speed' => Measures\InvoicingSpeed::class,
        'payment_backlog' => Measures\PaymentBacklog::class,
        'company_overdue' => Measures\CompanyOverdue::class,
        'refund_turnaround' => Measures\RefundTurnaround::class,
        'month_close' => Measures\MonthCloseOnTime::class,
        'supplier_invoice_approval' => Measures\SupplierInvoiceApproval::class,
        'on_time_delivery' => Measures\OnTimeDelivery::class,
        'paperwork' => Measures\Paperwork::class,
        'damage_rate' => Measures\DamageRate::class,
        'repair_turnaround' => Measures\RepairTurnaround::class,
        'first_time_fix' => Measures\FirstTimeFix::class,
        'billing_overrides' => Measures\BillingOverrides::class,
        'pre_sale_turnaround' => Measures\PreSaleTurnaround::class,
        'on_site_on_time' => Measures\OnSiteOnTime::class,
    ];

    /**
     * @return array<string, mixed>
     */
    public static function definition(KpiMeasure $measure): array
    {
        return (array) config("crm.kpi.measures.{$measure->value}", []);
    }

    /**
     * Every role that has at least one measure (the people listed on Team).
     *
     * @return list<string>
     */
    public static function measureRoles(): array
    {
        return collect(KpiMeasure::cases())->flatMap(fn (KpiMeasure $measure): array => (array) (self::definition($measure)['roles'] ?? []))
            ->unique()->values()->all();
    }

    /**
     * The measures a person with these roles has, in registry order.
     *
     * @param  list<string>  $roles
     * @return list<KpiMeasure>
     */
    public static function forRoles(array $roles): array
    {
        return array_values(array_filter(KpiMeasure::cases(), fn (KpiMeasure $measure): bool => array_intersect($roles, (array) (self::definition($measure)['roles'] ?? [])) !== []
            && isset(self::CALCULATORS[$measure->value])));
    }

    /**
     * The first scored month (pm default 2): info_months after the later of the KPI start month and the measure's
     * first month; null for a measure that stays information only (always_info, or the info target type).
     */
    public static function scoredFrom(KpiMeasure $measure): ?string
    {
        $definition = self::definition($measure);

        if (($definition['always_info'] ?? false) || ($definition['target_type'] ?? 'info') === 'info') {
            return null;
        }

        $base = max((string) ($definition['first_month'] ?? KpiPeriods::current()), KpiPeriods::startMonth() ?? '');

        return KpiPeriods::start($base)->addMonths((int) config('crm.kpi.info_months', 3))->format('Y-m');
    }

    public static function isInfoOnly(KpiMeasure $measure, string $period): bool
    {
        $from = self::scoredFrom($measure);

        return $from === null || $period < $from;
    }

    /**
     * U8 per target type: at_least = fact ÷ target with the plan rules (0 below the threshold, capped); not_more_than =
     * 100 at or under the target, linear to 0 at twice the target; info = none. Null without a fact.
     */
    public static function score(KpiMeasure $measure, ?float $fact): ?float
    {
        $definition = self::definition($measure);
        $target = isset($definition['target']) ? (float) $definition['target'] : null;

        if ($fact === null || $target === null) {
            return null;
        }

        return match ($definition['target_type'] ?? 'info') {
            'at_least' => KpiScoring::score(KpiScoring::achievement($fact, $target)),
            'not_more_than' => $target <= 0
                ? ($fact <= 0 ? 100.0 : 0.0)
                : max(0.0, min(100.0, (2 * $target - $fact) * 100 / $target)),
            default => null,
        };
    }

    /**
     * Every measure's raw results for the month: measure => user id => calculator row.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function compute(string $period): array
    {
        $results = [];

        foreach (self::CALCULATORS as $code => $class) {
            $results[$code] = app($class)->compute($period);
        }

        return $results;
    }

    /**
     * One person's figure for a measure (spec §13.6), from the calculator row (null = no items this month).
     *
     * @param  array<string, mixed>|null  $row
     * @return array<string, mixed>
     */
    public static function result(KpiMeasure $measure, string $period, ?array $row): array
    {
        $definition = self::definition($measure);
        $count = (int) ($row['count'] ?? 0);
        $denominator = (float) ($row['denominator'] ?? 0);
        $unit = (string) ($definition['unit'] ?? 'pct');
        // pct = numerator ÷ denominator; count = the numerator (with zero_is_result, no items is a result of 0); hours /
        // days = the median of the items (S15a-2 part 2).
        $fact = match ($unit) {
            'pct' => $count > 0 && $denominator > 0 ? (float) $row['numerator'] * 100 / $denominator : null,
            'count' => $count > 0 || ($definition['zero_is_result'] ?? false) ? (float) ($row['numerator'] ?? 0) : null,
            default => $count > 0 && isset($row['median']) ? (float) $row['median'] : null,
        };
        $score = self::score($measure, $fact);

        // F6 counterweight (addendum §3): too many approvals reopened in the month sets the score to 0.
        if ($score !== null && ($row['force_zero'] ?? false)) {
            $score = 0.0;
        }
        $infoOnly = self::isInfoOnly($measure, $period);
        $scoredFrom = self::scoredFrom($measure);
        $target = isset($definition['target']) ? (float) $definition['target'] : null;

        return [
            'code' => $measure->value,
            'short' => $measure->shortCode(),
            'type' => $definition['target_type'] ?? 'info',
            'target' => $target,
            'unit' => $unit,
            // Design review major: amount = numerator / denominator are money (shown before the count).
            'basis' => $definition['basis'] ?? 'count',
            'fact' => $fact,
            'numerator' => (float) ($row['numerator'] ?? 0),
            'denominator' => $denominator,
            'count' => $count,
            'hits' => (int) ($row['hits'] ?? 0),
            'median' => isset($row['median']) ? (float) $row['median'] : null,
            'team' => (bool) ($definition['team'] ?? false),
            'gap' => $fact !== null && $target !== null ? $fact - $target : null,
            'score' => $score,
            'info_only' => $infoOnly,
            'info_until' => $infoOnly && $scoredFrom !== null ? KpiPeriods::previous($scoredFrom) : null,
            'scored_from' => $scoredFrom,
            'mode' => $fact === null ? 'empty' : ($infoOnly ? 'info' : 'scored'),
            // Default 1 (designer 2026-12-03): a scored measure with no items is left out of the total.
            'counts' => ! $infoOnly && $score !== null,
            'weight' => null,
            'excluded' => (array) ($row['excluded'] ?? []),
            'control' => (array) ($row['control'] ?? []),
            // Part 3: a two-part measure's parts (T4, the worse one is the fact) and an earlier base month (T2).
            'parts' => (array) ($row['parts'] ?? []),
            'base_month' => $row['base_month'] ?? null,
            'items' => array_values((array) ($row['items'] ?? [])),
        ];
    }

    /**
     * A person's measures for $viewer (U6: own, or admin + finance), read from the month report (the snapshot of a
     * closed month), with each item's link decided now by the record's own policy (spec K20 / §13.3). A record the
     * viewer can't open shows its number and value only (no client name, no tender title).
     *
     * @return list<array<string, mixed>>
     *
     * @throws AuthorizationException
     */
    public function forPerson(User $viewer, string $period, int $userId): array
    {
        if (! KpiAccess::canView($viewer, $userId)) {
            throw new AuthorizationException;
        }

        $person = collect(app(KpiScoring::class)->report($period)['people'] ?? [])->firstWhere('user_id', $userId);

        return array_map(fn (array $measure): array => ['items' => $this->link($measure['items'] ?? [], $viewer)] + $measure, array_values($person['measures'] ?? []));
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public function link(array $items, User $viewer): array
    {
        $gate = Gate::forUser($viewer);
        $classes = [
            (new Offer)->getMorphClass() => [Offer::class, 'crm.offers.show'],
            (new Order)->getMorphClass() => [Order::class, 'crm.orders.show'],
            (new ClientInvoice)->getMorphClass() => [ClientInvoice::class, 'crm.invoices.show'],
            (new Tender)->getMorphClass() => [Tender::class, 'crm.tenders.show'],
            (new Delivery)->getMorphClass() => [Delivery::class, 'crm.deliveries.show'],
            (new Payment)->getMorphClass() => [Payment::class, 'crm.payments.show'],
            (new Refund)->getMorphClass() => [Refund::class, 'crm.refunds.show'],
            (new SupplierInvoice)->getMorphClass() => [SupplierInvoice::class, 'crm.supplier-invoices.show'],
            (new ServiceTicket)->getMorphClass() => [ServiceTicket::class, 'crm.service-tickets.show'],
        ];
        $models = [];

        foreach (collect($items)->groupBy('type') as $type => $rows) {
            if (isset($classes[$type])) {
                $class = $classes[$type][0];
                $query = in_array('Illuminate\Database\Eloquent\SoftDeletes', class_uses_recursive($class), true) ? $class::withTrashed() : $class::query();
                $models[$type] = $query->whereKey($rows->pluck('id')->unique()->all())->get()->keyBy(fn ($model): string => (string) $model->getKey());
            }
        }

        return array_map(function (array $item) use ($gate, $classes, $models): array {
            $model = $models[$item['type']][(string) $item['id']] ?? null;
            [$class, $route] = $classes[$item['type']] ?? [null, null];
            $open = $model !== null && ! (method_exists($model, 'trashed') && $model->trashed())
                && $gate->allows('viewAny', $class) && $gate->allows('view', $model);

            return ['url' => $open ? route($route, $model) : null]
                + ($open ? $item : array_merge($item, ['client' => null, 'title' => null]));
        }, $items);
    }
}
