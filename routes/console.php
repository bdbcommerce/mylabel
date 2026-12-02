<?php

use App\Enums\OneCSyncType;
use App\Jobs\RunEDocumentSync;
use App\Jobs\RunOneCSync;
use App\Jobs\SendPriceAgreementReminders;
use App\Services\EDocuments\EDocumentDrivers;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/**
 * Business dates follow the app timezone (Asia/Tashkent): just after midnight, sent offers
 * whose valid-until day has passed become expired.
 */
Schedule::command('offers:expire')->dailyAt('00:05')->withoutOverlapping();

/**
 * Price agreements (S8): active ones past their end date become expired (00:10, history as system). The 14-day
 * Telegram reminder to the manager goes in working hours (09:00), once per agreement.
 */
Schedule::command('price-agreements:expire')->dailyAt('00:10')->withoutOverlapping();

/**
 * Investment agreements (S12b): active ones whose ends_on has passed become ended (pool frozen, settlement due).
 */
Schedule::command('investments:end-agreements')->dailyAt('00:20')->withoutOverlapping();

/**
 * Run-off agreements with nothing left open get their final settlement due today (§8.4; also checked at once when an
 * invoice becomes paid or a write-off is approved).
 */
Schedule::command('investments:run-off-due')->dailyAt('00:25')->withoutOverlapping();
Schedule::job(new SendPriceAgreementReminders)->dailyAt('09:00');

/**
 * Tenders and tasks (S15): tender deadline reminders (3 days / 1 day / 3 hours, preparing only) and the task 1-hour
 * reminder every 5 minutes; the task overdue notice once at 09:00 Tashkent the morning after. Telegram only to staff
 * with Telegram linked; the markers make each one idempotent.
 */
Schedule::command('tenders:remind')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('tasks:remind')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('tasks:notify-overdue')->dailyAt((string) config('crm.tasks.overdue_notice_at', '09:00'))->withoutOverlapping();

/**
 * Employee KPI (S15a review §5.2): every source still marked dirty (a lost or failed evaluation job) is evaluated;
 * the same run is forced before a month close.
 */
Schedule::command('kpi:reconcile')->everyFifteenMinutes()->withoutOverlapping();

/**
 * Then old drafts: untouched for offers.draft_archive_days (30) → archived; archived and untouched for
 * offers.draft_delete_days (60) → soft-deleted. Sent and later offers are never touched.
 */
Schedule::command('offers:prune-drafts')->dailyAt('00:15')->withoutOverlapping();

/**
 * Document number counters for next year, created ahead of time (idempotent), so the first document of a year
 * never creates its counter row under concurrency (DB performance review P11).
 */
Schedule::command('documents:prepare-sequences')->monthlyOn(1, '03:00')->when(fn (): bool => now()->month === 12);

/**
 * Sessions live ~10 years (SESSION_LIFETIME), so the framework's GC never removes anything. Guest sessions (no
 * user) idle for 30 days are pruned daily; signed-in sessions are only ended by an admin (Users → sessions).
 */
Schedule::command('sessions:prune-guests')->dailyAt('03:30')->withoutOverlapping();

/**
 * 1C sync (CRM → Integrations → 1C sync). Each data type runs on its own cron (OneCSyncType::schedule()), only once
 * its endpoint and the connection are configured (config/one_c.php, .env). Runs are queued, so a queue worker is needed.
 */
foreach (OneCSyncType::cases() as $oneCType) {
    if ($oneCType->schedule() === null) {
        continue;
    }

    Schedule::job(new RunOneCSync($oneCType))
        ->cron($oneCType->schedule())
        ->name("1c-sync:{$oneCType->value}")
        ->when(fn (): bool => $oneCType->isConfigured() && $oneCType->hasWork());
}

/**
 * E-documents (S13b, read only): every 15 minutes, only while an operator is configured (E_DOCUMENTS_OPERATORS +
 * its base URL and token). Discovers our outgoing e-faktura / e-act / e-TTN and re-reads the ones still waiting.
 */
Schedule::job(new RunEDocumentSync)
    ->everyFifteenMinutes()
    ->name('e-documents-sync')
    ->when(fn (): bool => app(EDocumentDrivers::class)->withCredentials() !== []);
