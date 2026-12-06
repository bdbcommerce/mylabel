<?php

namespace App\Services\System;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * "Cron last ran at" (S16, cron-only server): every schedule:run writes it (one cache write), so /crm/sync-1c can say
 * whether the server's cron line is alive. A gap of more than crm one_c.monitoring.cron_down_minutes between two
 * beats is remembered as a downtime, which the 1C monitor reports once cron runs again (it cannot report while cron
 * is down). An optional outside watcher URL (CRON_HEARTBEAT_URL) is pinged with a short timeout; a failed ping never
 * fails the run.
 */
class CronHeartbeat
{
    public const LAST_RAN = 'cron:last_ran_at';

    public const DOWNTIME = 'cron:downtime';

    /** Since when beats come without a gap (reset after a downtime). */
    public const RUNNING_SINCE = 'cron:running_since';

    /** Written by one-c:monitor, a Schedule::command (a separate process): stale while beats come = proc_open is off. */
    public const COMMANDS_RAN = 'cron:commands_ran_at';

    /**
     * Beats come (Schedule::call runs in the scheduler's own process) but the scheduled artisan commands, which run as
     * separate processes, haven't run for 15 minutes: most likely PHP proc_open is disabled on the server (QA fix).
     */
    public static function commandsStale(): bool
    {
        $since = Cache::get(self::RUNNING_SINCE);
        $last = self::lastRanAt();

        if (! is_string($since) || $last === null || $last->lt(now()->subMinutes((int) config('one_c.monitoring.cron_warn_minutes', 3)))) {
            return false;
        }

        $limit = now()->subMinutes(15);
        $commands = Cache::get(self::COMMANDS_RAN);

        return CarbonImmutable::parse($since)->lt($limit) && (! is_string($commands) || CarbonImmutable::parse($commands)->lt($limit));
    }

    public function beat(): void
    {
        $now = CarbonImmutable::now();
        $previous = self::lastRanAt();

        if ($previous !== null && $previous->diffInMinutes($now) >= (int) config('one_c.monitoring.cron_down_minutes', 10)) {
            Cache::forever(self::DOWNTIME, ['from' => $previous->toIso8601String(), 'to' => $now->toIso8601String()]);
            Cache::forever(self::RUNNING_SINCE, $now->toIso8601String());
        }

        Cache::add(self::RUNNING_SINCE, $now->toIso8601String());

        Cache::forever(self::LAST_RAN, $now->toIso8601String());
        $this->ping();
    }

    public static function lastRanAt(): ?CarbonImmutable
    {
        $value = Cache::get(self::LAST_RAN);

        return is_string($value) ? CarbonImmutable::parse($value)->setTimezone(config('app.timezone')) : null;
    }

    private function ping(): void
    {
        $url = (string) config('one_c.monitoring.heartbeat_url');

        if ($url === '') {
            return;
        }

        try {
            Http::timeout(3)->connectTimeout(2)->get($url);
        } catch (Throwable) {
            // An outside watcher that is down must never stop the schedule.
        }
    }
}
