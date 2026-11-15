<?php

namespace App\Jobs;

use App\Models\PriceAgreement;
use App\Models\User;
use App\Services\Telegram\BotApi;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells an agreement's creator in Telegram that it was activated or returned with a comment (S8 Q6), in their
 * language, with a link to the agreement page. Ids only; nobody is told when the creator has no Telegram (the CRM
 * history is the record). A failure never touches the agreement.
 */
class NotifyPriceAgreementDecision implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300, 900];

    /**
     * @param  string  $decision  activated | returned
     */
    public function __construct(public string $agreementId, public string $decision, public ?string $comment = null) {}

    public function handle(BotApi $bot): void
    {
        $agreement = PriceAgreement::with(['company', 'creator', 'approver'])->find($this->agreementId);
        $recipient = $agreement?->creator;

        if ($agreement === null || $recipient === null || ! $recipient->hasTelegram()) {
            return;
        }

        $locale = $recipient->preferredLocale();
        $text = __('agreements.telegram.'.$this->decision, [
            'number' => e($agreement->number),
            'company' => e($agreement->company?->displayName() ?? '—'),
            'from' => $agreement->valid_from->locale(config('crm.date_locales.'.$locale, $locale))->translatedFormat('j F Y'),
            'to' => $agreement->valid_to->locale(config('crm.date_locales.'.$locale, $locale))->translatedFormat('j F Y'),
            'comment' => e((string) $this->comment),
            'url' => e(route('crm.price-agreements.show', $agreement)),
        ], $locale);

        self::send($bot, $recipient, $text, route('crm.price-agreements.show', $agreement), __('agreements.telegram.open', [], $locale));
    }

    /**
     * Send with an "Open agreement" button when the link is https (Telegram refuses other button URLs).
     */
    public static function send(BotApi $bot, User $recipient, string $text, string $url, string $button): void
    {
        $markup = str_starts_with($url, 'https://') ? ['inline_keyboard' => [[['text' => $button, 'url' => $url]]]] : [];

        try {
            $bot->sendMessage((int) $recipient->telegram_chat_id, $text, $markup);
        } catch (RequestException $exception) {
            if (in_array($exception->response->status(), [400, 403], true)) {
                Log::warning('Price agreement notice not delivered: Telegram refused the chat.', ['user_id' => $recipient->id, 'status' => $exception->response->status()]);

                return;
            }

            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('Price agreement notice failed after retries.', ['price_agreement_id' => $this->agreementId, 'error' => $exception?->getMessage()]);
    }
}
