<?php

namespace App\Jobs;

use App\Models\Offer;
use App\Models\Order;
use App\Models\User;
use App\Services\Settings\CompanyDetails;
use App\Services\Telegram\BotApi;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells the offer's manager in Telegram that the client accepted it through the customer link (addendum A3).
 * Dispatched after the acceptance commits; carries ids only, never the link code. The recipient is read when
 * the job runs: the current manager, else the offer's author, if they have Telegram linked; otherwise nobody
 * (the CRM history is the record). A failure here never touches the offer or the order.
 */
class NotifyManagerOfOfferAccepted implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300, 900];

    public function __construct(public string $offerId, public string $orderId) {}

    public function handle(BotApi $bot): void
    {
        $offer = Offer::withTrashed()->with(['company', 'manager', 'creator'])->find($this->offerId);
        $order = Order::withTrashed()->find($this->orderId);

        if ($offer === null || $order === null) {
            return;
        }

        $recipient = self::recipientFor($offer);

        if ($recipient === null) {
            return;
        }

        $acceptance = $offer->statusHistory()->where('to_status', 'accepted')->latest('id')->first();
        $locale = $recipient->preferredLocale();

        $text = __('telegram.offer_accepted', [
            'offer' => e($offer->number),
            'company' => e($offer->company?->displayName() ?? '—'),
            'total' => number_format((float) $offer->total, 0, ',', ' ').' '.__('crm.documents.currency', [], $locale),
            'name' => e((string) ($acceptance?->meta['customer_name'] ?? '—')),
            'phone' => e(CompanyDetails::formatPhone($acceptance?->meta['customer_phone'] ?? null) ?? '—'),
            'order' => e($order->number),
            // The order page (user, 2026-10-21): accepting it there reserves the stock.
            'url' => e(route('crm.orders.show', $order)),
        ], $locale);

        try {
            $bot->sendMessage((int) $recipient->telegram_chat_id, $text);
        } catch (RequestException $exception) {
            // Bot blocked (403) or chat gone (400): retrying cannot help.
            if (in_array($exception->response->status(), [400, 403], true)) {
                Log::warning('Offer acceptance notice not delivered: Telegram refused the chat.', ['user_id' => $recipient->id, 'status' => $exception->response->status()]);

                return;
            }

            throw $exception;
        }
    }

    public static function recipientFor(Offer $offer): ?User
    {
        if ($offer->manager?->hasTelegram()) {
            return $offer->manager;
        }

        return $offer->creator?->hasTelegram() ? $offer->creator : null;
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('Offer acceptance notice failed after retries.', ['offer_id' => $this->offerId, 'error' => $exception?->getMessage()]);
    }
}
