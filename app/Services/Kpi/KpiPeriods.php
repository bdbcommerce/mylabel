<?php

namespace App\Services\Kpi;

use App\Models\KpiMonth;
use App\Models\Setting;
use App\Models\User;
use App\Services\Documents\TransitionNotAllowed;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * KPI months (S15a review §3): a period is "YYYY-MM" in the app timezone (Asia/Tashkent). A month is open when it is
 * not before the KPI start month and its kpi_months row is not closed. Ledger rows are written only under a lock on
 * their month row (lockOpen), so a close and a write never interleave.
 */
class KpiPeriods
{
    public const PATTERN = '/^\d{4}-(0[1-9]|1[0-2])$/';

    public static function of(CarbonInterface $at): string
    {
        return $at->copy()->setTimezone(config('app.timezone'))->format('Y-m');
    }

    public static function current(): string
    {
        return self::of(now());
    }

    public static function isValid(?string $period): bool
    {
        return is_string($period) && preg_match(self::PATTERN, $period) === 1;
    }

    public static function next(string $period): string
    {
        return self::start($period)->addMonth()->format('Y-m');
    }

    public static function previous(string $period): string
    {
        return self::start($period)->subMonth()->format('Y-m');
    }

    /**
     * First moment of the month (app timezone).
     */
    public static function start(string $period): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m', $period, config('app.timezone'));
    }

    /**
     * First moment of the next month (exclusive end; range queries, never whereDate()).
     */
    public static function end(string $period): CarbonImmutable
    {
        return self::start($period)->addMonth();
    }

    /**
     * U1: finance closes a month by working day 5 of the next month (Mon–Fri; no holiday list yet).
     */
    public static function closeDeadline(string $period): CarbonImmutable
    {
        $day = self::end($period);
        $working = 0;

        while (true) {
            if (! $day->isWeekend() && ++$working === 5) {
                return $day;
            }

            $day = $day->addDay();
        }
    }

    /**
     * The month is over (only then may it be closed).
     */
    public static function hasEnded(string $period): bool
    {
        return $period < self::current();
    }

    /**
     * The KPI start month set at go-live (Setting crm.kpi.start_month_setting), or null = no start (every month counts).
     */
    public static function startMonth(): ?string
    {
        $value = Setting::lookup((string) config('crm.kpi.start_month_setting'));

        return self::isValid(is_string($value) ? $value : null) ? $value : null;
    }

    /**
     * Set the KPI start month (go-live). Refused once any month is closed: the backfill would change meaning.
     *
     * @throws TransitionNotAllowed
     */
    public static function setStartMonth(string $period, ?User $by = null): void
    {
        if (! self::isValid($period)) {
            throw new TransitionNotAllowed(__('kpi.errors.bad_period'));
        }

        if (KpiMonth::query()->whereNotNull('closed_at')->exists() && self::startMonth() !== $period) {
            throw new TransitionNotAllowed(__('kpi.errors.start_after_close'));
        }

        $setting = Setting::query()->firstOrNew(['key' => (string) config('crm.kpi.start_month_setting')]);
        $setting->forceFill(['value' => $period, 'updated_by' => $by?->id])->save();
    }

    public static function isBeforeStart(string $period): bool
    {
        $start = self::startMonth();

        return $start !== null && $period < $start;
    }

    /**
     * Open = not before the start month and not closed (no lock: for display and early checks).
     */
    public static function isOpen(string $period): bool
    {
        if (self::isBeforeStart($period)) {
            return false;
        }

        return ! KpiMonth::query()->where('period', $period)->whereNotNull('closed_at')->exists();
    }

    public static function isClosed(string $period): bool
    {
        return ! self::isOpen($period);
    }

    /**
     * The month row, created when missing (idempotent, safe under concurrency).
     */
    public static function ensure(string $period): KpiMonth
    {
        $now = now();
        DB::table('kpi_months')->insertOrIgnore(['period' => $period, 'self_closed' => false, 'created_at' => $now, 'updated_at' => $now]);

        return KpiMonth::query()->where('period', $period)->firstOrFail();
    }

    /**
     * Lock the month row (created when missing) and tell whether a row may be written into it now.
     */
    public static function lockOpen(string $period): bool
    {
        if (self::isBeforeStart($period)) {
            return false;
        }

        self::ensure($period);
        $month = KpiMonth::query()->where('period', $period)->lockForUpdate()->first();

        return $month !== null && ! $month->isClosed();
    }

    /**
     * The first month a closing run would close: the start month, else the earliest month with a row or ledger entry.
     */
    public static function firstPeriod(): ?string
    {
        $start = self::startMonth();

        if ($start !== null) {
            return $start;
        }

        $earliest = collect([
            KpiMonth::query()->min('period'),
            DB::table('kpi_entries')->whereNotNull('period')->min('period'),
        ])->filter()->min();

        return $earliest !== null ? (string) $earliest : null;
    }

    /**
     * Every period from $from to $to, both included.
     *
     * @return list<string>
     */
    public static function range(string $from, string $to): array
    {
        $periods = [];

        for ($period = $from; $period <= $to && count($periods) < 1200; $period = self::next($period)) {
            $periods[] = $period;
        }

        return $periods;
    }
}
