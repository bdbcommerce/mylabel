<?php

namespace App\Services\Telegram;

use App\Models\User;
use DateTimeInterface;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * A login-bot notice to a staff member (S15 tender reminders and task notices): only to a user who still holds a staff
 * role and has Telegram linked, in their language (the caller renders the text with User::preferredLocale()), with one
 * inline URL button when the link is https (Telegram refuses other button URLs). A refused chat (bot blocked, chat
 * gone) is logged and dropped; anything else is rethrown so the queued job retries.
 */
class StaffNotice
{
    public static function canReceive(?User $user): bool
    {
        return $user !== null && $user->hasTelegram() && $user->isStaff();
    }

    public static function send(BotApi $bot, User $recipient, string $text, string $url, string $button): void
    {
        $markup = str_starts_with($url, 'https://') ? ['inline_keyboard' => [[['text' => $button, 'url' => $url]]]] : [];

        try {
            $bot->sendMessage((int) $recipient->telegram_chat_id, $text, $markup);
        } catch (RequestException $exception) {
            if (in_array($exception->response->status(), [400, 403], true)) {
                Log::warning('Staff notice not delivered: Telegram refused the chat.', ['user_id' => $recipient->id, 'status' => $exception->response->status()]);

                return;
            }

            throw $exception;
        }
    }

    /**
     * dd.mm.yyyy, HH:mm in Tashkent (spec screen 15).
     */
    public static function dateTime(DateTimeInterface $at): string
    {
        return Carbon::instance($at)->timezone(config('app.timezone'))->format('d.m.Y, H:i');
    }
}
