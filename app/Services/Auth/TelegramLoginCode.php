<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Telegram\BotApi;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

/**
 * One-time 6-digit login codes delivered through the Telegram bot. Codes
 * are stored hashed, expire after a few minutes, allow a handful of tries,
 * and can't be re-sent more than once per cooldown window.
 */
class TelegramLoginCode
{
    public const TTL_MINUTES = 5;

    public const MAX_ATTEMPTS = 5;

    public const RESEND_COOLDOWN_SECONDS = 60;

    public function __construct(private BotApi $bot) {}

    /**
     * Send a fresh code to the user's linked Telegram chat. Returns false
     * (and sends nothing) while the resend cooldown is still running.
     */
    public function send(User $user): bool
    {
        if (! $user->hasTelegram() || ! Cache::add($this->cooldownKey($user), true, self::RESEND_COOLDOWN_SECONDS)) {
            return false;
        }

        $code = (string) random_int(100000, 999999);

        Cache::put($this->codeKey($user), [
            'hash' => Hash::make($code),
            'attempts' => 0,
            'expires_at' => now()->addMinutes(self::TTL_MINUTES)->getTimestamp(),
        ], now()->addMinutes(self::TTL_MINUTES));

        $this->bot->sendMessage($user->telegram_chat_id, __('telegram.login_code', [
            'code' => $code,
            'minutes' => self::TTL_MINUTES,
        ], $user->preferredLocale()));

        return true;
    }

    /**
     * Check a submitted code. A correct code is consumed; too many wrong
     * tries burn the code so a new one has to be requested.
     */
    public function verify(User $user, string $code): bool
    {
        /** @var array{hash: string, attempts: int, expires_at: int}|null $entry */
        $entry = Cache::get($this->codeKey($user));

        if ($entry === null || $entry['attempts'] >= self::MAX_ATTEMPTS) {
            return false;
        }

        if (Hash::check($code, $entry['hash'])) {
            Cache::forget($this->codeKey($user));

            return true;
        }

        $entry['attempts']++;
        Cache::put($this->codeKey($user), $entry, now()->setTimestamp($entry['expires_at']));

        return false;
    }

    private function codeKey(User $user): string
    {
        return "telegram-login-code:{$user->id}";
    }

    private function cooldownKey(User $user): string
    {
        return "telegram-login-cooldown:{$user->id}";
    }
}
