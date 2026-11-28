<?php

namespace App\Services\Tasks;

use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * A task's due moment (S15 review §3.1, spec D19): a date plus an optional HH:mm time in Asia/Tashkent; no time =
 * crm.tasks.default_time (18:00). It must be in the future on create, edit and reopen, so "today" with no time after
 * 18:00 is refused with its own message.
 */
class TaskDue
{
    /**
     * @throws TransitionNotAllowed
     */
    public static function parse(mixed $date, ?string $time = null, ?Carbon $now = null, bool $mustBeFuture = true): Carbon
    {
        $now ??= now();

        if ($date instanceof Carbon && blank($time)) {
            $due = $date->copy()->timezone(config('app.timezone'))->setSecond(0);
        } else {
            if (blank($date)) {
                throw TransitionNotAllowed::on('due_date', __('tasks.errors.due_required'));
            }

            $time = filled($time) ? trim((string) $time) : null;

            if ($time !== null && preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $time) !== 1) {
                throw TransitionNotAllowed::on('due_time', __('tasks.errors.time_invalid'));
            }

            try {
                $day = $date instanceof Carbon ? $date->copy()->timezone(config('app.timezone')) : Carbon::createFromFormat('!Y-m-d', (string) $date, config('app.timezone'));
            } catch (Throwable) {
                $day = false;
            }

            // An impossible day (2026-02-31) would roll over into March: refuse it instead.
            if ($day === false || $day === null || (! ($date instanceof Carbon) && $day->format('Y-m-d') !== (string) $date)) {
                throw TransitionNotAllowed::on('due_date', __('tasks.errors.date_invalid'));
            }

            [$hour, $minute] = array_map('intval', explode(':', $time ?? (string) config('crm.tasks.default_time', '18:00')));
            $due = $day->copy()->setTime($hour, $minute);
        }

        if ($mustBeFuture && ! $due->gt($now)) {
            $usedDefault = blank($time) && ! ($date instanceof Carbon) && $due->isSameDay($now);

            throw TransitionNotAllowed::on($usedDefault ? 'due_time' : 'due_date', __($usedDefault ? 'tasks.errors.today_past_default' : 'tasks.errors.due_past', [
                'time' => (string) config('crm.tasks.default_time', '18:00'),
            ]));
        }

        return $due;
    }
}
