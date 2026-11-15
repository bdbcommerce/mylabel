<?php

namespace App\Http\Middleware;

use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\Telegram\InitData;
use App\Services\Telegram\InvalidInitData;
use App\Services\Telegram\TelegramBots;
use App\Services\Telegram\TelegramLocale;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every Mini App API request must carry Telegram's signed initData, in "Authorization: tma <initData>" or
 * "X-Telegram-Init-Data". It is checked against the assistant bot's token and its auth_date age; the client's own
 * "user" claims are never trusted otherwise. Sets on the request:
 * - telegram_user: the verified Telegram user object;
 * - telegram_account: the TelegramAccount row (created/refreshed);
 * - mini_app_user: the linked CRM user, or null before the share-contact step;
 * - telegram_start_param: the signed start_param (e.g. "dealer" from the shop's t.me/<bot>?startapp=dealer), or null.
 * Texts follow the user's language, else Telegram's language_code (uz/ru/en, default uz).
 */
class VerifyTelegramInitData
{
    public function handle(Request $request, Closure $next): Response
    {
        $raw = (string) ($request->header('X-Telegram-Init-Data') ?? '');
        $authorization = (string) $request->header('Authorization', '');

        if ($raw === '' && str_starts_with($authorization, 'tma ')) {
            $raw = substr($authorization, 4);
        }

        try {
            $initData = InitData::validate($raw, TelegramBots::assistantToken(), (int) config('services.telegram.init_data_ttl', 86400));
        } catch (InvalidInitData) {
            return response()->json(['message' => __('telegram.mini_app.invalid_init_data')], 401);
        }

        $account = TelegramAccount::remember($initData['user']);
        $user = $account->user ?? User::where('telegram_chat_id', $account->telegram_user_id)->first();

        App::setLocale($user?->locale !== null ? $user->preferredLocale() : TelegramLocale::fromLanguageCode($account->language_code));

        $request->attributes->add([
            'telegram_user' => $initData['user'],
            'telegram_account' => $account,
            'mini_app_user' => $user,
            'telegram_start_param' => $initData['fields']['start_param'] ?? null,
        ]);

        return $next($request);
    }
}
