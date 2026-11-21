<?php

namespace App\Services\Telegram;

use App\Models\User;
use App\Services\SupplierInvoices\InvoiceIntake;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Entry point for bot updates. Routes by update type and by which bot received it (TelegramBots):
 *
 * - Business updates (business_connection, business_message, edited_business_message, deleted_business_messages)
 *   → BusinessUpdateHandler, on the bot that acts as the assistant.
 * - Staff account linking on the CRM login bot:
 *   1. In the CRM the user opens t.me/<bot>?start=<one-time token>.
 *   2. The bot gets "/start <token>", remembers which user this chat belongs to, and asks the user to tap
 *      "Share my phone number".
 *   3. Telegram sends the contact; if it's the sender's own number, the phone and chat id are saved on the user.
 *      That phone is what they log in with.
 * - Every other private message on the assistant → AssistantChatHandler (client onboarding).
 * - Group messages on the login bot: the supplier invoice intake group → InvoiceIntake (S13); other groups ignored.
 */
class UpdateHandler
{
    private const LINK_TOKEN_TTL_MINUTES = 15;

    /**
     * CRM link tokens are 32 random letters/digits; assistant deep-link payloads are short words ("main").
     */
    private const LINK_TOKEN_PATTERN = '/^\/start ([A-Za-z0-9]{32})$/';

    public function __construct(
        private BotApi $bot,
        private BusinessUpdateHandler $business,
        private AssistantChatHandler $assistant,
        private InvoiceIntake $intake,
    ) {}

    public static function linkUrlFor(User $user): string
    {
        $token = Str::random(32);

        Cache::put("telegram-link-token:{$token}", $user->id, now()->addMinutes(self::LINK_TOKEN_TTL_MINUTES));

        return 'https://t.me/'.config('services.telegram.bot_username').'?start='.$token;
    }

    /**
     * The update type, for logging ("message", "business_message", ...).
     *
     * @param  array<string, mixed>  $update
     */
    public static function typeOf(array $update): string
    {
        return (string) (collect(array_keys($update))->first(fn (string $key): bool => $key !== 'update_id') ?? 'unknown');
    }

    /**
     * @param  array<string, mixed>  $update
     */
    public function handle(array $update, string $bot = TelegramBots::MAIN): void
    {
        if (TelegramBots::handlesAssistant($bot) && $this->handleBusinessUpdate($update)) {
            return;
        }

        $message = $update['message'] ?? null;

        if (! is_array($message) || ! isset($message['chat']['id'], $message['from']['id'])) {
            return;
        }

        // Groups (S13): the login bot reads supplier invoices from the one intake group and ignores every other group.
        if (($message['chat']['type'] ?? 'private') !== 'private') {
            if (TelegramBots::handlesStaffLinking($bot)) {
                InvoiceIntake::isIntakeMessage($message) ? $this->intake->handle($message) : $this->intake->handleUnconfigured($message);
            }

            return;
        }

        if (TelegramBots::handlesStaffLinking($bot) && $this->isStaffLinking($message)) {
            $this->handleStaffLinking($message);

            return;
        }

        if (TelegramBots::handlesAssistant($bot)) {
            $this->assistant->handle($message);

            return;
        }

        $this->useTelegramLanguage($message);
        $this->bot->sendMessage((int) $message['chat']['id'], __('telegram.help'));
    }

    /**
     * @param  array<string, mixed>  $update
     */
    private function handleBusinessUpdate(array $update): bool
    {
        match (true) {
            isset($update['business_connection']) => $this->business->handleConnection((array) $update['business_connection']),
            isset($update['business_message']) => $this->business->handleMessage((array) $update['business_message']),
            isset($update['edited_business_message']) => $this->business->handleMessage((array) $update['edited_business_message'], isEdit: true),
            isset($update['deleted_business_messages']) => $this->business->handleDeleted((array) $update['deleted_business_messages']),
            default => null,
        };

        return isset($update['business_connection']) || isset($update['business_message'])
            || isset($update['edited_business_message']) || isset($update['deleted_business_messages']);
    }

    /**
     * "/start <CRM link token>", or a contact while a CRM link is waiting for it in this chat.
     *
     * @param  array<string, mixed>  $message
     */
    private function isStaffLinking(array $message): bool
    {
        if (isset($message['contact'])) {
            return Cache::has('telegram-link-pending:'.(int) $message['chat']['id']);
        }

        return preg_match(self::LINK_TOKEN_PATTERN, trim((string) ($message['text'] ?? ''))) === 1;
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function handleStaffLinking(array $message): void
    {
        $this->useTelegramLanguage($message);

        $chatId = (int) $message['chat']['id'];

        if (isset($message['contact'])) {
            $this->handleContact($chatId, $message);

            return;
        }

        preg_match(self::LINK_TOKEN_PATTERN, trim((string) $message['text']), $matches);

        $this->handleStartToken($chatId, $matches[1]);
    }

    /**
     * Until we know which CRM user this is, answer in Telegram's app language.
     *
     * @param  array<string, mixed>  $message
     */
    private function useTelegramLanguage(array $message): void
    {
        $telegramLanguage = $message['from']['language_code'] ?? null;
        App::setLocale(in_array($telegramLanguage, config('crm.locales'), true) ? $telegramLanguage : config('crm.default_locale'));
    }

    private function handleStartToken(int $chatId, string $token): void
    {
        $userId = Cache::pull("telegram-link-token:{$token}");
        $user = $userId ? User::find($userId) : null;

        if ($user === null) {
            $this->bot->sendMessage($chatId, __('telegram.link_expired'));

            return;
        }

        App::setLocale($user->preferredLocale());

        Cache::put("telegram-link-pending:{$chatId}", $user->id, now()->addMinutes(self::LINK_TOKEN_TTL_MINUTES));

        $this->bot->sendMessage($chatId, __('telegram.share_phone', ['name' => e($user->name)]), [
            'keyboard' => [[['text' => __('telegram.share_phone_button'), 'request_contact' => true]]],
            'resize_keyboard' => true,
            'one_time_keyboard' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function handleContact(int $chatId, array $message): void
    {
        $removeKeyboard = ['remove_keyboard' => true];

        if ((int) ($message['contact']['user_id'] ?? 0) !== (int) $message['from']['id']) {
            $this->bot->sendMessage($chatId, __('telegram.not_own_contact'));

            return;
        }

        $userId = Cache::get("telegram-link-pending:{$chatId}");
        $user = $userId ? User::find($userId) : null;

        if ($user === null) {
            $this->bot->sendMessage($chatId, __('telegram.link_expired'), $removeKeyboard);

            return;
        }

        App::setLocale($user->preferredLocale());

        $phone = User::normalizePhone((string) $message['contact']['phone_number']);

        $isTakenByAnotherUser = User::whereKeyNot($user->id)
            ->where(fn ($query) => $query->where('phone', $phone)->orWhere('telegram_chat_id', $chatId))
            ->exists();

        if ($isTakenByAnotherUser) {
            $this->bot->sendMessage($chatId, __('telegram.already_linked'), $removeKeyboard);

            return;
        }

        $user->forceFill([
            'phone' => $phone,
            'phone_verified_at' => now(),
            'telegram_chat_id' => $chatId,
            'telegram_username' => $message['from']['username'] ?? null,
            'telegram_linked_at' => now(),
        ])->save();

        Cache::forget("telegram-link-pending:{$chatId}");

        $this->bot->sendMessage($chatId, __('telegram.linked', ['name' => e($user->name)]), $removeKeyboard);
    }
}
