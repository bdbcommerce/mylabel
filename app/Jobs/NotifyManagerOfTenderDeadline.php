<?php

namespace App\Jobs;

use App\Enums\TenderStatus;
use App\Models\Tender;
use App\Services\Telegram\BotApi;
use App\Services\Telegram\StaffNotice;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * One deadline reminder (S15 Q4, spec screen 15) to the tender's manager: title, lot no. · platform, client, deadline,
 * "Open tender". Never the amount. Ids only; re-read when the job runs: nothing is sent once the tender left preparing
 * or when the manager has no Telegram or no staff role (the marker was set anyway, TenderReminders).
 */
class NotifyManagerOfTenderDeadline implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300, 900];

    /**
     * @param  string  $threshold  3d | 1d | 3h
     */
    public function __construct(public int $tenderId, public string $threshold) {}

    public function handle(BotApi $bot): void
    {
        $tender = Tender::with(['company', 'manager'])->find($this->tenderId);
        $recipient = $tender?->manager;

        if ($tender === null || $tender->status !== TenderStatus::Preparing || ! StaffNotice::canReceive($recipient)) {
            return;
        }

        $locale = $recipient->preferredLocale();
        $lot = implode(' · ', array_filter([(string) $tender->external_ref, (string) $tender->platform], 'filled'));
        $lines = [
            e(__('tenders.telegram.reminder.'.$this->threshold, [], $locale)),
            '<b>'.e((string) $tender->title).'</b>',
        ];

        if ($lot !== '') {
            $lines[] = e(__('tenders.telegram.lot', ['lot' => $lot], $locale));
        }

        $lines[] = e(__('tenders.telegram.client', ['client' => $tender->company?->displayName() ?? '—'], $locale));
        $lines[] = e(__('tenders.telegram.deadline', ['deadline' => StaffNotice::dateTime($tender->deadline_at)], $locale));

        StaffNotice::send($bot, $recipient, implode("\n", $lines), self::url($tender), __('tenders.telegram.open', [], $locale));
    }

    public static function url(Tender $tender): string
    {
        return Route::has('crm.tenders.show') ? route('crm.tenders.show', $tender) : route('crm.tenders', ['tender' => $tender->id]);
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('Tender deadline reminder failed after retries.', ['tender_id' => $this->tenderId, 'error' => $exception?->getMessage()]);
    }
}
