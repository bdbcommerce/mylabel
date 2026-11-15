<?php

namespace App\Jobs;

use App\Models\Offer;
use App\Models\User;
use App\Services\Settings\CompanyDetails;
use App\Services\Telegram\BotApi;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells staff in Telegram about a new website request (S4, user 2026-10-31). Carries the offer id only; everything is
 * read when the job runs. Recipient: the offer's manager if they have Telegram linked; otherwise (no manager, or a
 * manager without Telegram) every admin and operator with Telegram linked. Each message is in the recipient's
 * language and links to the offer page. A failed delivery to one person is logged and never retried (the offer and
 * the "From website" queue are the record), so nobody gets the notice twice.
 */
class NotifyStaffOfWebsiteRequest implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $offerId) {}

    public function handle(BotApi $bot): void
    {
        $offer = Offer::with(['company', 'manager', 'requester'])->withCount('items')->find($this->offerId);

        if ($offer === null) {
            return;
        }

        foreach (self::recipientsFor($offer) as $recipient) {
            $locale = $recipient->preferredLocale();
            $text = __('website.telegram.new_request', [
                'offer' => e($offer->number),
                'company' => e($offer->company?->displayName() ?? '—'),
                'status' => $offer->awaitsClientVerification() ? __('website.telegram.unverified', [], $locale) : __('website.telegram.known_client', [], $locale),
                'name' => e($offer->requester?->name ?? '—'),
                'phone' => e(CompanyDetails::formatPhone($offer->requester?->phone) ?? '—'),
                'contact' => $offer->contact_preference?->label($locale) ?? '—',
                'delivery' => $offer->delivery_choice?->label($locale) ?? '—',
                'lines' => $offer->items_count,
                'total' => number_format((float) $offer->total, 0, ',', ' ').' '.__('crm.documents.currency', [], $locale),
                'url' => e(route('crm.offers.show', $offer)),
            ], $locale);

            try {
                $bot->sendMessage((int) $recipient->telegram_chat_id, $text);
            } catch (Throwable $exception) {
                Log::warning('Website request notice not delivered.', ['offer_id' => $offer->id, 'user_id' => $recipient->id, 'error' => $exception->getMessage()]);
            }
        }
    }

    /**
     * @return Collection<int, User>
     */
    public static function recipientsFor(Offer $offer): Collection
    {
        if ($offer->manager?->hasTelegram()) {
            return collect([$offer->manager]);
        }

        return User::role(['admin', 'operator'])->whereNotNull('telegram_chat_id')->orderBy('id')->get();
    }
}
