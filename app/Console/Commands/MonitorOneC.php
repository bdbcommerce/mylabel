<?php

namespace App\Console\Commands;

use App\Services\OneC\CompanyConflicts;
use App\Services\OneC\ExchangeAlerts;
use App\Services\System\CronHeartbeat;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * The 1C exchange monitor (S16 Part B), every 5 minutes from the schedule: Telegram alerts to admins when a problem
 * opens or recovers, the daily reminder and the "cron was down" message (App\Services\OneC\ExchangeAlerts). Silent
 * while 1C is not configured.
 */
#[Signature('one-c:monitor')]
#[Description('Check the 1C exchange health and send the admins\' Telegram alerts')]
class MonitorOneC extends Command
{
    public function handle(ExchangeAlerts $alerts): int
    {
        // Proof that scheduled commands run as processes (CronHeartbeat::commandsStale()).
        Cache::forever(CronHeartbeat::COMMANDS_RAN, now()->toIso8601String());
        $sent = $alerts->run();
        // A 1C company conflict notice a chat refused last time is retried for that person only.
        app(CompanyConflicts::class)->deliver();
        Cache::forget('one_c:health_badge');
        $this->line(count($sent).' alert(s) sent.');

        return self::SUCCESS;
    }
}
