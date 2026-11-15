<?php

namespace App\Jobs;

use App\Enums\RegistrationStatus;
use App\Enums\TelegramMessageDirection;
use App\Enums\TelegramSource;
use App\Models\CompanyRegistration;
use App\Services\Registrations\RegistrationNotice;
use App\Services\Telegram\ConversationRecorder;
use App\Services\Telegram\TelegramBots;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;

/**
 * Tells the person in the assistant bot, in their language, that their registration was approved (with the Mini
 * App button) or rejected (a polite message, with the reason when the reviewer gave one). Queued after the review
 * commits; a delivery failure never touches the review itself.
 */
class NotifyRegistrationReviewed implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300, 900];

    public function __construct(public int $registrationId) {}

    public function handle(ConversationRecorder $recorder): void
    {
        $registration = CompanyRegistration::with(['user.telegramAccount', 'company'])->find($this->registrationId);
        $user = $registration?->user;

        if ($registration === null || $user === null || ! $user->hasTelegram() || $registration->isPending()) {
            return;
        }

        $locale = RegistrationNotice::localeFor($registration);

        [$text, $markup] = $registration->status === RegistrationStatus::Approved
            ? [RegistrationNotice::approvedHtml($registration), TelegramBots::miniAppKeyboard(__('telegram.assistant.open_mini_app_button', [], $locale))]
            : [RegistrationNotice::rejectedHtml($registration), []];

        try {
            $sent = TelegramBots::assistant()->sendMessage((int) $user->telegram_chat_id, $text, $markup);
        } catch (RequestException $exception) {
            // The person blocked the bot or the chat is gone: retrying cannot help.
            if (in_array($exception->response->status(), [400, 403], true)) {
                Log::warning('Registration review notice not delivered.', ['registration' => $registration->id, 'status' => $exception->response->status()]);

                return;
            }

            throw $exception;
        }

        if ($sent !== null) {
            $conversation = $recorder->conversation(TelegramSource::Bot, (int) $user->telegram_chat_id, $user->telegramAccount);
            $recorder->record($conversation, $sent, TelegramMessageDirection::Out, sentByBot: true);
        }
    }
}
