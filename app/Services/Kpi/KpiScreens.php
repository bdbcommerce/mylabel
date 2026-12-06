<?php

namespace App\Services\Kpi;

use App\Models\KpiMonth;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Presentation helpers for the KPI screens (S15a spec §2, §6, §7, K5–K8): which sections a user sees, where the sidebar
 * item lands, the months the pickers offer, month labels in the interface language, the one-decimal percent format and
 * the working-day deadline card. No figures are computed here (KpiScoring, KpiLedger).
 */
class KpiScreens
{
    /**
     * Section links in order (K3): key => route name. Only those the user may use (spec §1).
     *
     * @return array<string, string>
     */
    public static function sections(User $user): array
    {
        $sections = [];

        if ($user->can('kpi.view')) {
            $sections['mine'] = 'crm.kpi';
        }

        if (KpiAccess::seesAll($user)) {
            $sections['team'] = 'crm.kpi.team';
            $sections['plans'] = 'crm.kpi.plans';
        }

        if ($user->can('kpi.close')) {
            $sections['close'] = 'crm.kpi.close';
        }

        // Review nit 1: Export appears once there is a closed month to export.
        if ($user->can('kpi.close') && KpiAccess::seesAll($user) && KpiMonth::query()->whereNotNull('closed_at')->where('period', '>=', self::firstMonth())->exists()) {
            $sections['export'] = 'crm.kpi.export';
        }

        return $sections;
    }

    /**
     * K5: admin + finance land on the close page while a month waits, else on Team; everyone else on My KPI.
     */
    public static function landingUrl(User $user): string
    {
        if (KpiAccess::seesAll($user) && $user->can('kpi.close')) {
            return app(KpiMonthClose::class)->pending($user)['count'] > 0 ? route('crm.kpi.close') : route('crm.kpi.team');
        }

        return route('crm.kpi');
    }

    /**
     * The first month the pickers offer: the KPI start month, else the earliest month with data, never after now.
     */
    public static function firstMonth(): string
    {
        $first = KpiPeriods::firstPeriod() ?? KpiPeriods::current();

        return min($first, KpiPeriods::current());
    }

    /**
     * Picker months, newest first (K6): from the current month back to the first KPI month.
     *
     * @return list<string>
     */
    public static function months(): array
    {
        return array_reverse(KpiPeriods::range(self::firstMonth(), KpiPeriods::current()));
    }

    /**
     * A valid month in the picker range, else the current month (spec §2: bad / future / too early values fall back).
     */
    public static function normalizeMonth(?string $period): string
    {
        return KpiPeriods::isValid($period) && $period <= KpiPeriods::current() && $period >= self::firstMonth()
            ? (string) $period
            : KpiPeriods::current();
    }

    /**
     * The periods closed so far (one query, for picker suffixes).
     *
     * @return list<string>
     */
    public static function closedPeriods(): array
    {
        return KpiMonth::query()->whereNotNull('closed_at')->pluck('period')->all();
    }

    /**
     * "Noyabr 2026" / "Ноябрь 2026" / "November 2026": the standalone month name in the interface language.
     */
    public static function monthLabel(string $period): string
    {
        return self::ucfirst(self::localized(KpiPeriods::start($period))->isoFormat('MMMM YYYY'));
    }

    /**
     * The month inside a sentence after a preposition or a colon: Russian keeps the nominative after a colon and is
     * lower-case there ("начиная с месяца: март 2027"); uz / en as monthLabel().
     */
    public static function monthInSentence(string $period): string
    {
        $label = self::monthLabel($period);

        return app()->getLocale() === 'ru' ? mb_strtolower($label) : $label;
    }

    /**
     * The month name alone ("Noyabr").
     */
    public static function monthName(string $period): string
    {
        return self::ucfirst(self::localized(KpiPeriods::start($period))->isoFormat('MMMM'));
    }

    public static function weekday(CarbonInterface $date): string
    {
        return mb_strtolower(self::localized(CarbonImmutable::instance($date))->isoFormat('dddd'));
    }

    /**
     * Achievement / score / weight with one decimal, half up, decimal comma in uz / ru and a point in en (K8). Snapshots
     * come back from JSON as int or float, so everything goes through here.
     */
    public static function decimal(int|float|string|null $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        $rounded = round((float) $value, 1, PHP_ROUND_HALF_UP);

        // QA nit: a negative value carries the typographic minus (as the gap does), not a hyphen.
        return str_replace('-', '−', number_format($rounded, 1, app()->getLocale() === 'en' ? '.' : ',', "\u{00A0}"));
    }

    public static function percent(int|float|string|null $value): string
    {
        return $value === null || $value === '' ? '—' : self::decimal($value)."\u{00A0}%";
    }

    /**
     * A measure's fact / target in its unit (S15a-2 part 2): pct = "12,5 %"; count = "3 ta"; hours / days = "6,5 ish
     * soati" / "2,0 ish kuni".
     */
    public static function measureValue(int|float|string|null $value, ?string $unit): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return match ($unit ?? 'pct') {
            'count' => self::whole($value)."\u{00A0}".__('kpi_ui.units.count_short'),
            'hours' => self::decimal($value)."\u{00A0}".__('kpi_ui.units.hours'),
            'days' => self::decimal($value)."\u{00A0}".__('kpi_ui.units.days'),
            default => self::percent($value),
        };
    }

    /**
     * The unit word a screen reader hears after a target or a gap (QA: "percent" only for percentage measures).
     */
    public static function srUnit(?string $unit, bool $gap = false): string
    {
        return match ($unit ?? 'pct') {
            'count' => __('kpi_ui.measure.sr_units.count'),
            'hours' => __('kpi_ui.measure.sr_units.hours'),
            'days' => __('kpi_ui.measure.sr_units.days'),
            default => $gap ? __('kpi_ui.measure.pp') : __('kpi_ui.measure.sr_units.pct'),
        };
    }

    /**
     * Where a ceiling measure's score reaches 0: twice the limit, or crm.kpi.measures.*.zero_score_at when set (P4,
     * whose limit is 0 %).
     *
     * @param  array<string, mixed>  $measure
     */
    public static function zeroPoint(array $measure): ?float
    {
        if (isset($measure['zero_at'])) {
            return (float) $measure['zero_at'];
        }

        return isset($measure['target']) ? 2 * (float) $measure['target'] : null;
    }

    /**
     * The short unit after a measure's gap: percentage points, or the measure's own unit.
     */
    public static function gapUnit(?string $unit): string
    {
        return match ($unit ?? 'pct') {
            'count' => __('kpi_ui.units.count_short'),
            'hours' => __('kpi_ui.units.hours'),
            'days' => __('kpi_ui.units.days'),
            default => __('kpi_ui.measure.pp_short'),
        };
    }

    /**
     * Whole numbers (money without currency, counts) with non-breaking thousands spaces.
     */
    public static function whole(int|float|string|null $value): string
    {
        return $value === null || $value === '' ? '—' : str_replace('-', '−', number_format((float) $value, 0, ',', "\u{00A0}"));
    }

    /**
     * The deadline card (K27): working day 5 of the next month, its weekday, working days left or late, and today's
     * working-day number of that next month (null before it starts).
     *
     * @return array{date: CarbonImmutable, weekday: string, left: int, late: int, today_number: ?int, on_time: bool}
     */
    public static function deadline(string $period): array
    {
        $deadline = KpiPeriods::closeDeadline($period);
        $today = CarbonImmutable::today(config('app.timezone'));

        return [
            'date' => $deadline,
            'weekday' => self::weekday($deadline),
            'left' => $today->lte($deadline) ? self::workingDaysBetween($today, $deadline) : 0,
            'late' => $today->gt($deadline) ? self::workingDaysBetween($deadline, $today) : 0,
            'today_number' => $today->gte(KpiPeriods::end($period)) && ! $today->isWeekend()
                ? self::workingDaysBetween(KpiPeriods::end($period)->subDay(), $today)
                : null,
            'on_time' => $today->lte($deadline),
        ];
    }

    /**
     * Working days (Mon–Fri) after $from up to and including $to.
     */
    public static function workingDaysBetween(CarbonInterface $from, CarbonInterface $to): int
    {
        $count = 0;

        for ($day = CarbonImmutable::instance($from)->startOfDay()->addDay(); $day->lte($to) && $count < 400; $day = $day->addDay()) {
            if (! $day->isWeekend()) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * The month state under the picker (spec §0.1, K7): employees see only open / closed; admin + finance also "to
     * close" with the deadline sentence.
     *
     * @return array{state: string, tone: string, label: string, sentence: string, self_closed: bool}
     */
    public static function monthState(string $period, User $viewer): array
    {
        $month = KpiMonth::query()->with('closer:id,name')->where('period', $period)->first();
        $state = KpiMonthClose::state($period);

        if ($state === 'closed') {
            return [
                'state' => 'closed', 'tone' => 'ok', 'label' => __('kpi_ui.state.closed'),
                'sentence' => $month?->closed_at !== null
                    ? __('kpi_ui.state.closed_sentence', ['date' => $month->closed_at->timezone(config('app.timezone'))->format('d.m.Y H:i'), 'name' => $month->closer?->name ?? '—'])
                    : __('kpi_ui.state.closed_before_start'),
                'self_closed' => (bool) $month?->self_closed,
            ];
        }

        if ($state === 'ended' && KpiAccess::seesAll($viewer)) {
            $deadline = self::deadline($period);

            return [
                'state' => 'ended', 'tone' => 'warn', 'label' => __('kpi_ui.state.ended'),
                'sentence' => __('kpi_ui.state.ended_sentence', ['date' => $deadline['date']->format('d.m.Y')]).' · '
                    .($deadline['on_time'] ? trans_choice('kpi_ui.deadline.left', $deadline['left'], ['n' => $deadline['left']]) : trans_choice('kpi_ui.deadline.late', $deadline['late'], ['n' => $deadline['late']])),
                'self_closed' => false,
            ];
        }

        return [
            'state' => 'open', 'tone' => 'info', 'label' => __('kpi_ui.state.open'),
            'sentence' => $period === KpiPeriods::current() ? __('kpi_ui.state.current_sentence') : __('kpi_ui.state.open_sentence'),
            'self_closed' => false,
        ];
    }

    /**
     * Picker options: period => "Noyabr 2026" with "· yopilgan" (and, for admin + finance, "· yopilishi kerak").
     *
     * @return array<string, string>
     */
    public static function monthOptions(User $viewer): array
    {
        $closed = self::closedPeriods();
        $seesAll = KpiAccess::seesAll($viewer);
        $options = [];

        foreach (self::months() as $period) {
            $suffix = match (true) {
                in_array($period, $closed, true) || KpiPeriods::isBeforeStart($period) => ' · '.__('kpi_ui.state.closed_suffix'),
                $seesAll && KpiPeriods::hasEnded($period) => ' · '.__('kpi_ui.state.ended_suffix'),
                default => '',
            };
            $options[$period] = self::monthLabel($period).$suffix;
        }

        return $options;
    }

    /**
     * Quarter key "2026-4" of a period.
     */
    public static function quarterOf(string $period): string
    {
        $start = KpiPeriods::start($period);

        return $start->year.'-'.$start->quarter;
    }

    /**
     * The three periods of a quarter key ("2027-1" → 2027-01, 2027-02, 2027-03).
     *
     * @return list<string>
     */
    public static function quarterMonths(string $quarter): array
    {
        [$year, $number] = array_map('intval', explode('-', $quarter));
        $first = sprintf('%04d-%02d', $year, ($number - 1) * 3 + 1);

        return KpiPeriods::range($first, KpiPeriods::next(KpiPeriods::next($first)));
    }

    /**
     * Quarters the plans picker offers, newest first: the first KPI month's quarter up to four quarters ahead.
     *
     * @return list<string>
     */
    public static function quarters(): array
    {
        $quarters = [];
        $last = KpiPeriods::start(KpiPeriods::current())->addMonths(12)->format('Y-m');

        foreach (KpiPeriods::range(self::firstMonth(), $last) as $period) {
            $quarters[self::quarterOf($period)] = true;
        }

        return array_reverse(array_keys($quarters));
    }

    public static function normalizeQuarter(?string $quarter): string
    {
        return is_string($quarter) && in_array($quarter, self::quarters(), true) ? $quarter : self::quarterOf(KpiPeriods::current());
    }

    public static function quarterLabel(string $quarter): string
    {
        [$year, $number] = explode('-', $quarter);

        return __('kpi_ui.plans.quarter_label', ['year' => $year, 'n' => $number]);
    }

    private static function localized(CarbonImmutable $date): CarbonImmutable
    {
        $locale = app()->getLocale();

        return $date->locale(config("crm.date_locales.{$locale}", $locale));
    }

    private static function ucfirst(string $text): string
    {
        return mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1);
    }
}
