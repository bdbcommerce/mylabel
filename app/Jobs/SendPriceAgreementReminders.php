<?php

namespace App\Jobs;

use App\Enums\DocumentHistoryEvent;
use App\Enums\PriceAgreementStatus;
use App\Enums\StatusChangeSource;
use App\Models\PriceAgreement;
use App\Services\Documents\StatusRecorder;
use App\Services\Telegram\BotApi;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * The 14-day reminder (S8 decision 12, spec §9.4): once per agreement, to its manager (else its creator) in
 * Telegram, in their language, for active agreements ending within 14 days. Skipped (and marked) when a replacement
 * is already active and starts by the day after this one ends; when only a draft copy exists the message names it.
 * A history row "Reminder sent" (system, with the recipient) records it; nobody with Telegram = recorded as
 * skipped, never retried.
 */
class SendPriceAgreementReminders implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public function handle(BotApi $bot, StatusRecorder $history): void
    {
        $due = PriceAgreement::query()
            ->with(['company', 'manager', 'creator'])
            ->where('status', PriceAgreementStatus::Active)
            ->whereNull('reminder_sent_at')
            ->where('valid_to', '>=', today()->toDateString())
            ->where('valid_to', '<', today()->addDays(PriceAgreement::REMINDER_DAYS + 1)->toDateString())
            ->orderBy('valid_to')
            ->get();

        foreach ($due as $agreement) {
            $this->remind($agreement, $bot, $history);
        }
    }

    private function remind(PriceAgreement $agreement, BotApi $bot, StatusRecorder $history): void
    {
        $claimed = DB::transaction(function () use ($agreement): bool {
            return PriceAgreement::whereKey($agreement->id)->whereNull('reminder_sent_at')->update(['reminder_sent_at' => now()]) === 1;
        });

        if (! $claimed) {
            return;
        }

        $replacement = PriceAgreement::query()
            ->where('company_id', $agreement->company_id)
            ->whereKeyNot($agreement->id)
            ->where('status', PriceAgreementStatus::Active)
            ->where('valid_from', '<', $agreement->valid_to->copy()->addDays(2)->toDateString())
            ->where('valid_to', '>', $agreement->valid_to->toDateString())
            ->exists();

        if ($replacement) {
            $history->event($agreement, PriceAgreementStatus::Active, DocumentHistoryEvent::ReminderSent, null, source: StatusChangeSource::System, meta: ['skipped' => 'replacement']);

            return;
        }

        $recipient = $agreement->manager?->hasTelegram() ? $agreement->manager : ($agreement->creator?->hasTelegram() ? $agreement->creator : null);

        if ($recipient === null) {
            $history->event($agreement, PriceAgreementStatus::Active, DocumentHistoryEvent::ReminderSent, null, source: StatusChangeSource::System, meta: ['skipped' => 'no_telegram']);

            return;
        }

        $draftCopy = $agreement->copies()->where('status', PriceAgreementStatus::Draft)->latest()->first();
        $locale = $recipient->preferredLocale();
        $dateLocale = config('crm.date_locales.'.$locale, $locale);
        $days = (int) today()->diffInDays($agreement->valid_to->copy()->startOfDay());

        $text = __('agreements.telegram.reminder', [
            'number' => e($agreement->number),
            'company' => e($agreement->company?->displayName() ?? '—'),
            'date' => $agreement->valid_to->locale($dateLocale)->translatedFormat('j F Y'),
            'days' => $days,
        ], $locale);

        if ($draftCopy !== null) {
            $text .= "\n\n".__('agreements.telegram.draft_copy', ['number' => e($draftCopy->number)], $locale);
        }

        $url = route('crm.price-agreements.show', $agreement);
        $text .= "\n".e($url);

        NotifyPriceAgreementDecision::send($bot, $recipient, $text, $url, __('agreements.telegram.open', [], $locale));

        $history->event($agreement, PriceAgreementStatus::Active, DocumentHistoryEvent::ReminderSent, null, source: StatusChangeSource::System, meta: ['recipient' => $recipient->name]);
    }
}
