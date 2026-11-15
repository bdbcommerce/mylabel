<?php

namespace Tests\Feature\Telegram;

use App\Enums\TelegramSource;
use App\Models\TelegramAccount;
use App\Models\TelegramConversation;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The assistant bot's onboarding chat (one bot setup: the login bot also acts as the assistant).
 */
class AssistantBotTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'webhook-secret';

    private const PERSON_ID = 610000777;

    private int $updateId = 1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        config([
            'services.telegram.bot_token' => 'test-token',
            'services.telegram.bot_username' => 'MyLabelBot',
            'services.telegram.webhook_secret' => self::SECRET,
            'services.telegram.mini_app_url' => 'https://example.test/mini-app',
        ]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function message(array $message): TestResponse
    {
        return $this->postJson(route('telegram.webhook'), [
            'update_id' => $this->updateId++,
            'message' => array_merge([
                'message_id' => $this->updateId,
                'date' => now()->getTimestamp(),
                'chat' => ['id' => self::PERSON_ID, 'type' => 'private'],
                'from' => ['id' => self::PERSON_ID, 'first_name' => 'Javlon', 'username' => 'javlon_s', 'language_code' => 'uz'],
            ], $message),
        ], ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET]);
    }

    private function shareContact(string $phone = '+998 90 123 45 67', int $contactUserId = self::PERSON_ID): TestResponse
    {
        return $this->message(['contact' => ['phone_number' => $phone, 'first_name' => 'Javlon', 'user_id' => $contactUserId]]);
    }

    private function assertRepliedWithContactButton(): void
    {
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
            && ($request['reply_markup']['keyboard'][0][0]['request_contact'] ?? false) === true);
    }

    private function assertRepliedWithMiniAppButton(): void
    {
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
            && ($request['reply_markup']['inline_keyboard'][0][0]['web_app']['url'] ?? null) === 'https://example.test/mini-app');
    }

    public function test_start_asks_for_the_contact_and_records_a_bot_conversation(): void
    {
        $this->message(['text' => '/start main'])->assertOk();

        $this->assertRepliedWithContactButton();
        $conversation = TelegramConversation::sole();
        $this->assertSame(TelegramSource::Bot, $conversation->source);
        $this->assertSame(1, $conversation->messages()->count());
    }

    public function test_a_typed_number_is_not_accepted(): void
    {
        $this->message(['text' => '+998901234567'])->assertOk();

        $this->assertRepliedWithContactButton();
        $this->assertNull(TelegramAccount::sole()->phone_verified_at);
        $this->assertDatabaseMissing('users', ['phone' => '998901234567']);
    }

    public function test_someone_elses_contact_is_refused(): void
    {
        $this->shareContact(contactUserId: 999)->assertOk();

        $this->assertDatabaseMissing('users', ['phone' => '998901234567']);
        $this->assertNull(TelegramAccount::sole()->user_id);
    }

    public function test_own_contact_creates_a_roleless_user_with_a_verified_linked_phone(): void
    {
        $this->shareContact()->assertOk();

        $user = User::where('phone', '998901234567')->sole();
        $this->assertSame(self::PERSON_ID, (int) $user->telegram_chat_id);
        $this->assertNull($user->email);
        $this->assertCount(0, $user->roles);
        $this->assertFalse($user->can('crm.access'));
        $this->assertNotNull($user->phone_verified_at);

        $account = TelegramAccount::sole();
        $this->assertSame($user->id, $account->user_id);
        $this->assertSame('998901234567', $account->phone);
        $this->assertNotNull($account->phone_verified_at);

        $this->assertRepliedWithMiniAppButton();
    }

    public function test_own_contact_links_an_existing_contact_with_that_phone_instead_of_duplicating_it(): void
    {
        $contact = User::factory()->create();
        $contact->forceFill(['phone' => '998901234567'])->save();

        $this->shareContact()->assertOk();

        $this->assertSame(1, User::where('phone', '998901234567')->count());
        $this->assertSame(self::PERSON_ID, (int) $contact->refresh()->telegram_chat_id);
        $this->assertSame($contact->id, TelegramAccount::sole()->user_id);
        // A number typed on the website (S4) is confirmed by sharing the own contact.
        $this->assertNotNull($contact->phone_verified_at);
    }

    public function test_a_staff_number_cannot_be_linked_through_the_assistant(): void
    {
        $operator = User::factory()->create();
        $operator->forceFill(['phone' => '998901234567'])->save();
        $operator->assignRole('operator');

        $this->shareContact()->assertOk();

        $this->assertNull($operator->refresh()->telegram_chat_id);
        $this->assertNull(TelegramAccount::sole()->user_id);
    }

    public function test_a_number_already_linked_to_another_telegram_account_is_refused(): void
    {
        $owner = User::factory()->create();
        $owner->forceFill(['phone' => '998901234567', 'telegram_chat_id' => 123123123])->save();

        $this->shareContact()->assertOk();

        $this->assertSame(123123123, (int) $owner->refresh()->telegram_chat_id);
        $this->assertNull(TelegramAccount::sole()->user_id);
    }

    public function test_a_linked_person_writing_again_gets_the_mini_app_button(): void
    {
        $this->shareContact()->assertOk();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $this->message(['text' => 'Salom'])->assertOk();

        $this->assertRepliedWithMiniAppButton();
    }
}
