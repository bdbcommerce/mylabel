<?php

namespace Tests\Feature\Telegram;

use App\Enums\TelegramSource;
use App\Models\TelegramBusinessConnection;
use App\Models\TelegramConversation;
use App\Models\TelegramMessage;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * QA coverage added 2026-10-22 for paths the developer's Telegram tests didn't reach: guests on the new CRM pages,
 * the business_connection update itself, edits and deletions arriving through the real webhook, and the assistant
 * webhook while no separate assistant bot is configured.
 */
class TelegramQaCoverageTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'qa-webhook-secret';

    private const OWNER_ID = 700000009;

    private const PERSON_ID = 610000777;

    private int $updateId = 100;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        config([
            'services.telegram.bot_token' => 'test-token',
            'services.telegram.bot_username' => 'MyLabelBot',
            'services.telegram.webhook_secret' => self::SECRET,
            'services.telegram.business_account_ids' => [(string) self::OWNER_ID],
        ]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        Queue::fake();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function update(string $type, array $payload): TestResponse
    {
        return $this->postJson(route('telegram.webhook'), ['update_id' => $this->updateId++, $type => $payload], ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET]);
    }

    /**
     * @return array<string, mixed>
     */
    private function personMessage(string $connectionId, int $messageId, array $extra = []): array
    {
        return array_merge([
            'message_id' => $messageId,
            'business_connection_id' => $connectionId,
            'date' => now()->getTimestamp(),
            'chat' => ['id' => self::PERSON_ID, 'type' => 'private', 'first_name' => 'Ulugbek'],
            'from' => ['id' => self::PERSON_ID, 'first_name' => 'Ulugbek', 'language_code' => 'uz'],
            'text' => 'Salom',
        ], $extra);
    }

    public function test_guests_are_sent_to_the_login_from_the_new_crm_pages(): void
    {
        $conversation = TelegramConversation::factory()->create();

        $this->get(route('crm.telegram'))->assertRedirect(route('crm.login'));
        $this->get(route('crm.telegram.show', $conversation))->assertRedirect(route('crm.login'));
        $this->get(route('crm.registrations'))->assertRedirect(route('crm.login'));
    }

    public function test_a_business_connection_update_is_stored_and_trusted_only_for_the_configured_account(): void
    {
        $this->update('business_connection', [
            'id' => 'conn-main',
            'user' => ['id' => self::OWNER_ID, 'first_name' => 'MyLabel', 'username' => 'mylabel_main'],
            'user_chat_id' => self::OWNER_ID,
            'date' => now()->getTimestamp(),
            'rights' => ['can_reply' => true],
            'is_enabled' => true,
        ])->assertOk();

        $this->update('business_connection', [
            'id' => 'conn-other',
            'user' => ['id' => 123456, 'first_name' => 'Someone'],
            'user_chat_id' => 123456,
            'date' => now()->getTimestamp(),
            'rights' => ['can_reply' => true],
            'is_enabled' => true,
        ])->assertOk();

        $main = TelegramBusinessConnection::where('connection_id', 'conn-main')->sole();
        $this->assertTrue($main->can_reply);
        $this->assertTrue($main->isTrusted());
        $this->assertFalse(TelegramBusinessConnection::where('connection_id', 'conn-other')->sole()->isTrusted());

        $this->update('business_message', $this->personMessage('conn-other', 1))->assertOk();
        $this->assertSame(0, TelegramMessage::count());

        $this->update('business_message', $this->personMessage('conn-main', 2))->assertOk();
        $this->assertSame(1, TelegramMessage::count());
    }

    public function test_edits_and_deletions_through_the_webhook_update_the_stored_message(): void
    {
        $connection = TelegramBusinessConnection::factory()->create(['telegram_user_id' => self::OWNER_ID]);

        $this->update('business_message', $this->personMessage($connection->connection_id, 41, ['text' => 'HP 107a bormi?']))->assertOk();
        $this->update('edited_business_message', $this->personMessage($connection->connection_id, 41, ['text' => 'HP 107w bormi?', 'edit_date' => now()->getTimestamp()]))->assertOk();
        $this->update('deleted_business_messages', [
            'business_connection_id' => $connection->connection_id,
            'chat' => ['id' => self::PERSON_ID, 'type' => 'private'],
            'message_ids' => [41],
        ])->assertOk();

        $message = TelegramMessage::sole();
        $this->assertSame('HP 107w bormi?', $message->text);
        $this->assertNotNull($message->edited_at);
        $this->assertNotNull($message->deleted_in_telegram_at);
        $this->assertSame(TelegramSource::MainProfile, $message->conversation->source);
        $this->assertSame(1, $message->conversation->messages_count);
    }

    public function test_the_assistant_webhook_is_closed_without_a_separate_assistant_bot(): void
    {
        $this->postJson(route('telegram.assistant.webhook'), ['update_id' => 1], ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])
            ->assertForbidden();

        config(['services.telegram.assistant.webhook_secret' => 'assistant-secret']);

        $this->postJson(route('telegram.assistant.webhook'), ['update_id' => 2], ['X-Telegram-Bot-Api-Secret-Token' => 'assistant-secret'])
            ->assertNotFound();
    }
}
