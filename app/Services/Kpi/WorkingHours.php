<?php

namespace App\Services\Kpi;

use App\Models\Setting;
use App\Models\User;
use App\Services\Documents\TransitionNotAllowed;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Working-hours calendar for the time-based KPI measures (original review §5, S15a-2): working days and hours from
 * config/crm.php kpi.working_hours (Mon–Fri 09:00–18:00, Asia/Tashkent) minus the public holidays kept as a list of
 * Y-m-d dates in the Setting crm.kpi.holidays_setting (empty by default; written through the Setting model so the
 * lookup cache is forgotten).
 */
class WorkingHours
{
    /**
     * Working hours between two moments (0 when $to is not after $from), fractional.
     */
    public function between(CarbonInterface $from, CarbonInterface $to): float
    {
        $from = CarbonImmutable::instance($from)->setTimezone(config('app.timezone'));
        $to = CarbonImmutable::instance($to)->setTimezone(config('app.timezone'));

        if ($to->lte($from)) {
            return 0.0;
        }

        $seconds = 0;

        for ($day = $from->startOfDay(); $day->lte($to); $day = $day->addDay()) {
            if (! $this->isWorkingDay($day)) {
                continue;
            }

            [$open, $close] = $this->window($day);
            $start = $from->greaterThan($open) ? $from : $open;
            $end = $to->lessThan($close) ? $to : $close;

            if ($end->greaterThan($start)) {
                $seconds += $end->getTimestamp() - $start->getTimestamp();
            }
        }

        return $seconds / 3600;
    }

    /**
     * Whole working days between two moments (working hours ÷ the length of a working day).
     */
    public function daysBetween(CarbonInterface $from, CarbonInterface $to): float
    {
        return $this->between($from, $to) / $this->dayLength();
    }

    public function isWorkingDay(CarbonInterface $day): bool
    {
        $day = CarbonImmutable::instance($day)->setTimezone(config('app.timezone'));

        return in_array($day->isoWeekday(), (array) config('crm.kpi.working_hours.days', [1, 2, 3, 4, 5]), true)
            && ! in_array($day->toDateString(), self::holidays(), true);
    }

    /**
     * Hours in one working day (9 by default).
     */
    public function dayLength(): float
    {
        [$open, $close] = $this->window(CarbonImmutable::now(config('app.timezone')));

        return ($close->getTimestamp() - $open->getTimestamp()) / 3600;
    }

    /**
     * The public holidays (Y-m-d, sorted).
     *
     * @return list<string>
     */
    public static function holidays(): array
    {
        $value = Setting::lookup((string) config('crm.kpi.holidays_setting', 'kpi.holidays'), []);

        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }

    /**
     * Replace the holiday list (dates as Y-m-d; duplicates dropped; anything else refused).
     *
     * @param  list<string>  $dates
     *
     * @throws TransitionNotAllowed
     */
    public static function setHolidays(array $dates, ?User $by = null): void
    {
        $clean = [];

        foreach ($dates as $date) {
            $date = trim((string) $date);
            // Shape first: Carbon throws (not false) on another format such as 08.12.2026.
            $valid = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $parts) === 1 && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);

            if (! $valid) {
                throw new TransitionNotAllowed(__('kpi.errors.bad_holiday', ['date' => $date]));
            }

            $clean[$date] = $date;
        }

        ksort($clean);
        $setting = Setting::query()->firstOrNew(['key' => (string) config('crm.kpi.holidays_setting', 'kpi.holidays')]);
        $setting->forceFill(['value' => array_values($clean), 'updated_by' => $by?->id])->save();
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function window(CarbonImmutable $day): array
    {
        [$openH, $openM] = array_map('intval', explode(':', (string) config('crm.kpi.working_hours.start', '09:00')));
        [$closeH, $closeM] = array_map('intval', explode(':', (string) config('crm.kpi.working_hours.end', '18:00')));

        return [$day->setTime($openH, $openM), $day->setTime($closeH, $closeM)];
    }
}
