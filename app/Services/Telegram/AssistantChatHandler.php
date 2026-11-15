<?php

namespace App\Services\Telegram;

use App\Enums\TelegramMessageDirection;
use App\Enums\TelegramSource;
use App\Models\TelegramAccount;
use App\Models\TelegramConversation;
use App\Models\User;
use App\Services\MiniApp\MiniAppAccess;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Private chats with the assistant bot (user, 2026-10-21):
 *
 * 1. /start (also the t.me/<bot>?start=main deep link from the main account's greeting) asks the person to share
 *    their contact with the request_contact button. A typed number is not accepted; the contact must be the
 *    sender's own (contact.user_id = from.id), so the phone is verified by Telegram.
 * 2. The verified phone is linked to the Telegram id: an existing CRM contact with that phone is linked (staff numbers
 *    are refused here, staff link from their CRM profile), otherwise a new user is created with no role (a pending
 *    participant without CRM access).
 * 3. The bot then shows a Web App button that opens the Mini App registration form (or its current state).
 *
 * Every message in the chat, ours included, is stored as a "bot" conversation.
 */
class AssistantChatHandler
{
    /**
     * Replies per person per minute; beyond it messages are still stored but not answered.
     */
    private const REPLIES_PER_MINUTE = 20;

    private TelegramConversation $conversation;

    public function __construct(private ConversationRecorder $recorder, private MiniAppAccess $access) {}

    /**
     * @param  array<string, mixed>  $message
     */
    public function handle(array $message): void
    {
        if (($message['chat']['type'] ?? 'private') !== 'private' || ! isset($message['from']['id'], $message['chat']['id']) || ($message['from']['is_bot'] ?? false)) {
            return;
        }

        $account = TelegramAccount::remember($message['from']);
        $this->conversation = $this->recorder->conversation(TelegramSource::Bot, (int) $message['chat']['id'], $account);
        $this->recorder->record($this->conversation, $message, TelegramMessageDirection::In);

        $user = $this->linkedUser($account);
        App::setLocale($user?->locale !== null ? $user->preferredLocale() : TelegramLocale::fromLanguageCode($account->language_code));

        if (! RateLimiter::attempt('telegram-assistant:'.$account->telegram_user_id, self::REPLIES_PER_MINUTE, fn (): bool => true)) {
            return;
        }

        if ($user?->isStaff()) {
            $this->reply(__('telegram.help'));

            return;
        }

        if (isset($message['contact'])) {
            $this->handleContact($account, $message);

            return;
        }

        if ($user !== null && filled($user->phone)) {
            $this->showMiniApp($user);

            return;
        }

        $text = trim((string) ($message['text'] ?? ''));

        $this->askForContact(str_starts_with($text, '/start') || $text === '' ? 'telegram.assistant.ask_contact' : 'telegram.assistant.use_button_for_phone');
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function handleContact(TelegramAccount $account, array $message): void
    {
        if ((int) ($message['contact']['user_id'] ?? 0) !== $account->telegram_user_id) {
            $this->askForContact('telegram.not_own_contact');

            return;
        }

        $phone = User::normalizePhone((string) ($message['contact']['phone_number'] ?? ''));

        if (strlen($phone) < 9) {
            $this->askForContact('telegram.assistant.use_button_for_phone');

            return;
        }

        $outcome = DB::transaction(function () use ($account, $phone, $message): User|string {
            $owner = User::findByPhone($phone);

            if ($owner !== null && $owner->telegram_chat_id !== null && (int) $owner->telegram_chat_id !== $account->telegram_user_id) {
                return 'telegram.already_linked';
            }

            if ($owner?->isStaff() && (int) $owner->telegram_chat_id !== $account->telegram_user_id) {
                return 'telegram.assistant.staff_number';
            }

            $linked = User::where('telegram_chat_id', $account->telegram_user_id)->first();

            if ($linked !== null && $owner !== null && ! $linked->is($owner)) {
                return 'telegram.already_linked';
            }

            $user = $owner ?? $linked ?? new User;

            if (! $user->exists) {
                $user->forceFill([
                    'name' => mb_substr($account->displayName(), 0, 255),
                    'email' => null,
                    'password' => Hash::make(Str::password(40)),
                    'locale' => TelegramLocale::fromLanguageCode($account->language_code),
                ]);
            }

            $user->forceFill([
                'phone' => $user->phone ?? $phone,
                // The person shared their own contact: a typed (website) number of theirs is now confirmed.
                'phone_verified_at' => ($user->phone ?? $phone) === $phone ? ($user->phone_verified_at ?? now()) : $user->phone_verified_at,
                'telegram_chat_id' => $account->telegram_user_id,
                'telegram_username' => $message['from']['username'] ?? $user->telegram_username,
                'telegram_linked_at' => $user->telegram_linked_at ?? now(),
            ])->save();

            $account->forceFill(['user_id' => $user->id, 'phone' => $phone, 'phone_verified_at' => now()])->save();

            return $user;
        });

        if (is_string($outcome)) {
            $this->reply(__($outcome), ['remove_keyboard' => true]);

            return;
        }

        $this->reply(__('telegram.assistant.phone_verified', ['name' => e($outcome->name)]), ['remove_keyboard' => true]);
        $this->showMiniApp($outcome);
    }

    private function showMiniApp(User $user): void
    {
        $text = match ($this->access->stateFor($user)) {
            MiniAppAccess::STATE_APPROVED => 'telegram.assistant.welcome_back',
            MiniAppAccess::STATE_PENDING => 'telegram.assistant.registration_pending',
            MiniAppAccess::STATE_REJECTED => 'telegram.assistant.registration_rejected_retry',
            default => 'telegram.assistant.open_registration',
        };

        $this->reply(__($text, ['name' => e($user->name)]), TelegramBots::miniAppKeyboard(__('telegram.assistant.open_mini_app_button')));
    }

    private function askForContact(string $textKey): void
    {
        $this->reply(__($textKey), [
            'keyboard' => [[['text' => __('telegram.share_phone_button'), 'request_contact' => true]]],
            'resize_keyboard' => true,
            'one_time_keyboard' => true,
        ]);
    }

    /**
     * The CRM user behind this Telegram id (the account link, else users.telegram_chat_id), linking them if needed.
     */
    private function linkedUser(TelegramAccount $account): ?User
    {
        $user = $account->user ?? User::where('telegram_chat_id', $account->telegram_user_id)->first();

        if ($user !== null && $account->user_id !== $user->id) {
            $account->forceFill(['user_id' => $user->id])->save();
        }

        return $user;
    }

    /**
     * @param  array<string, mixed>  $replyMarkup
     */
    private function reply(string $text, array $replyMarkup = []): void
    {
        $sent = TelegramBots::assistant()->sendMessage($this->conversation->chat_id, $text, $replyMarkup);

        if ($sent !== null) {
            $this->recorder->record($this->conversation, $sent, TelegramMessageDirection::Out, sentByBot: true);
        }
    }
}
