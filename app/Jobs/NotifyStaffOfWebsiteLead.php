<?php

namespace App\Jobs;

use App\Models\Lead;
use App\Models\User;
use App\Services\Settings\CompanyDetails;
use App\Services\Telegram\BotApi;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tells staff in Telegram about a new shop form lead (S5, user 2026-11-04): every admin and sales manager with Telegram
 * linked (the lead stays unassigned until someone takes it). Carries the lead id only; everything is read when the
 * job runs. Each message is in the recipient's language and links to the lead page. A failed delivery to one person is
 * logged and never retried (the lead list is the record), so nobody gets the notice twice.
 */
class NotifyStaffOfWebsiteLead implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $leadId) {}

    public function handle(BotApi $bot): void
    {
        $lead = Lead::with('matchedCompany')->find($this->leadId);

        if ($lead === null || $lead->kind === null) {
            return;
        }

        foreach (self::recipients() as $recipient) {
            $locale = $recipient->preferredLocale();
            $summary = $lead->requestSummary();

            $text = __('forms.telegram.new_lead', [
                'kind' => $lead->kind->label($locale),
                'name' => e($lead->name),
                'phone' => e(CompanyDetails::formatPhone($lead->contact_phone) ?? '—'),
                'client' => $lead->matchedCompany !== null
                    ? __('forms.telegram.known_client', ['company' => e($lead->matchedCompany->displayName())], $locale)
                    : __('forms.telegram.new_contact', [], $locale),
                'text' => $summary !== null ? e(Str::limit($summary, 300)) : '—',
                'url' => e(route('crm.leads.show', $lead)),
            ], $locale);

            try {
                $bot->sendMessage((int) $recipient->telegram_chat_id, $text);
            } catch (Throwable $exception) {
                Log::warning('Website lead notice not delivered.', ['lead_id' => $lead->id, 'user_id' => $recipient->id, 'error' => $exception->getMessage()]);
            }
        }
    }

    /**
     * @return Collection<int, User>
     */
    public static function recipients(): Collection
    {
        return User::role(['admin', 'sales-manager'])->whereNotNull('telegram_chat_id')->orderBy('id')->get();
    }
}
