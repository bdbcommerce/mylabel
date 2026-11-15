<?php

namespace Tests\Feature\Telegram;

use App\Enums\LeadSource;
use App\Enums\TelegramMessageDirection;
use App\Enums\TelegramMessageType;
use App\Enums\TelegramSource;
use App\Jobs\SendTelegramGreeting;
use App\Models\Lead;
use App\Models\TelegramAccount;
use App\Models\TelegramBusinessConnection;
use App\Models\TelegramMessage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BusinessWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'webhook-secret';

    private const OWNER_ID = 700000001;

    private const PERSON_ID = 610000555;

    private TelegramBusinessConnection $connection;

    private int $updateId = 1;

    private int $messageId = 1;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.telegram.bot_token' => 'test-token',
            'services.telegram.bot_username' => 'MyLabelBot',
            'services.telegram.webhook_secret' => self::SECRET,
            'services.telegram.business_account_ids' => [(string) self::OWNER_ID],
        ]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        Queue::fake();

        $this->connection = TelegramBusinessConnection::factory()->create(['telegram_user_id' => self::OWNER_ID]);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function businessMessage(array $message = [], string $secret = self::SECRET, ?string $connectionId = null): TestResponse
    {
        return $this->postJson(route('telegram.webhook'), [
            'update_id' => $this->updateId++,
            'business_message' => array_merge([
                'message_id' => $this->messageId++,
                'business_connection_id' => $connectionId ?? $this->connection->connection_id,
                'date' => now()->getTimestamp(),
                'chat' => ['id' => self::PERSON_ID, 'type' => 'private', 'first_name' => 'Farhod'],
                'from' => ['id' => self::PERSON_ID, 'first_name' => 'Farhod', 'username' => 'farhod_t', 'language_code' => 'uz'],
                'text' => 'Assalomu alaykum, printer bormi?',
            ], $message),
        ], ['X-Telegram-Bot-Api-Secret-Token' => $secret]);
    }

    public function test_an_update_without_the_right_secret_is_refused_and_not_stored(): void
    {
        $this->businessMessage(secret: 'wrong')->assertForbidden();

        $this->assertDatabaseCount('telegram_messages', 0);
        $this->assertDatabaseCount('leads', 0);
    }

    public function test_an_unknown_sender_becomes_a_lead_and_is_greeted_once(): void
    {
        $this->businessMessage()->assertOk();
        $this->businessMessage(['text' => 'Narxini ayting'])->assertOk();

        $lead = Lead::sole();
        $this->assertSame(LeadSource::TelegramMainProfile, $lead->source);

        $account = TelegramAccount::where('telegram_user_id', self::PERSON_ID)->sole();
        $this->assertSame($lead->id, $account->lead_id);
        $this->assertNull($account->user_id);
        $this->assertNotNull($account->greeted_at);

        Queue::assertPushed(SendTelegramGreeting::class, 1);
        Queue::assertPushed(SendTelegramGreeting::class, fn (SendTelegramGreeting $job): bool => $job->accountId === $account->id);

        $this->assertSame(2, TelegramMessage::where('source', TelegramSource::MainProfile)->where('direction', TelegramMessageDirection::In)->count());
    }

    public function test_a_known_client_is_saved_with_its_source_but_gets_no_reply_and_no_lead(): void
    {
        $client = User::factory()->create();
        $client->forceFill(['telegram_chat_id' => self::PERSON_ID])->save();

        $this->businessMessage()->assertOk();

        $message = TelegramMessage::sole();
        $this->assertSame(TelegramSource::MainProfile, $message->source);
        $this->assertSame(TelegramMessageDirection::In, $message->direction);
        $this->assertSame('Assalomu alaykum, printer bormi?', $message->text);
        $this->assertSame($client->id, TelegramAccount::where('telegram_user_id', self::PERSON_ID)->value('user_id'));

        $this->assertDatabaseCount('leads', 0);
        Queue::assertNotPushed(SendTelegramGreeting::class);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'sendMessage'));
    }

    public function test_a_connection_that_cannot_reply_still_creates_the_lead_but_greets_nobody(): void
    {
        $this->connection->update(['can_reply' => false]);

        $this->businessMessage()->assertOk();

        $this->assertDatabaseCount('leads', 1);
        Queue::assertNotPushed(SendTelegramGreeting::class);
    }

    public function test_messages_through_an_untrusted_connection_are_ignored(): void
    {
        $stranger = TelegramBusinessConnection::factory()->create(['telegram_user_id' => 123456789]);

        $this->businessMessage(connectionId: $stranger->connection_id)->assertOk();

        $this->assertDatabaseCount('telegram_messages', 0);
        $this->assertDatabaseCount('leads', 0);
    }

    public function test_a_message_typed_on_the_main_account_is_stored_as_outgoing_without_a_lead(): void
    {
        $this->businessMessage([
            'from' => ['id' => self::OWNER_ID, 'first_name' => 'MyLabel'],
            'text' => 'Ha, bor. Narxini yuboraman.',
        ])->assertOk();

        $this->assertSame(TelegramMessageDirection::Out, TelegramMessage::sole()->direction);
        $this->assertDatabaseCount('leads', 0);
        Queue::assertNotPushed(SendTelegramGreeting::class);
    }

    public function test_a_redelivered_update_is_stored_once(): void
    {
        $payload = [
            'update_id' => 42,
            'business_message' => [
                'message_id' => 7, 'business_connection_id' => $this->connection->connection_id, 'date' => now()->getTimestamp(),
                'chat' => ['id' => self::PERSON_ID, 'type' => 'private'], 'from' => ['id' => self::PERSON_ID, 'first_name' => 'Farhod'], 'text' => 'Salom',
            ],
        ];

        $this->postJson(route('telegram.webhook'), $payload, ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertOk();
        $this->postJson(route('telegram.webhook'), $payload, ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertOk();

        $this->assertDatabaseCount('telegram_messages', 1);
    }

    /**
     * @return array<string, array{array<string, mixed>, TelegramMessageType, string}>
     */
    public static function fileMessages(): array
    {
        return [
            'photo keeps the largest size' => [
                ['photo' => [
                    ['file_id' => 'small-photo', 'file_unique_id' => 's1', 'width' => 90, 'height' => 90, 'file_size' => 1200],
                    ['file_id' => 'large-photo', 'file_unique_id' => 'l1', 'width' => 1280, 'height' => 960, 'file_size' => 184512],
                ], 'caption' => 'Mana shu model'],
                TelegramMessageType::Photo,
                'large-photo',
            ],
            'document' => [
                ['document' => ['file_id' => 'doc-file', 'file_unique_id' => 'd1', 'file_name' => 'zayavka.xlsx', 'mime_type' => 'application/vnd.ms-excel', 'file_size' => 21876]],
                TelegramMessageType::Document,
                'doc-file',
            ],
            'voice' => [
                ['voice' => ['file_id' => 'voice-file', 'file_unique_id' => 'v1', 'duration' => 14, 'mime_type' => 'audio/ogg', 'file_size' => 38211]],
                TelegramMessageType::Voice,
                'voice-file',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $content
     */
    #[DataProvider('fileMessages')]
    public function test_file_messages_store_the_type_and_the_telegram_file_id_only(array $content, TelegramMessageType $type, string $fileId): void
    {
        $this->businessMessage(array_merge(['text' => null], $content))->assertOk();

        $message = TelegramMessage::sole();
        $this->assertSame($type, $message->type);
        $this->assertSame($fileId, $message->file_id);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'getFile') || str_contains($request->url(), '/file/bot'));
    }

    public function test_telegram_unix_times_are_stored_in_tashkent_time_and_grouped_by_the_local_day(): void
    {
        $this->assertSame('Asia/Tashkent', config('app.timezone'));
        // 2026-10-21 20:30:00 UTC = 2026-10-22 01:30:00 in Tashkent (UTC+5): a different calendar day.
        $sentAt = CarbonImmutable::parse('2026-10-21 20:30:00', 'UTC')->getTimestamp();

        $this->businessMessage(['message_id' => 900, 'date' => $sentAt])->assertOk();
        $this->postJson(route('telegram.webhook'), [
            'update_id' => $this->updateId++,
            'edited_business_message' => [
                'message_id' => 900, 'business_connection_id' => $this->connection->connection_id, 'date' => $sentAt, 'edit_date' => $sentAt + 600,
                'chat' => ['id' => self::PERSON_ID, 'type' => 'private'], 'from' => ['id' => self::PERSON_ID, 'first_name' => 'Farhod'], 'text' => 'Tuzatilgan matn',
            ],
        ], ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertOk();

        $message = TelegramMessage::sole();
        $this->assertSame('2026-10-22 01:30:00', $message->getRawOriginal('sent_at'));
        $this->assertSame('2026-10-22 01:40:00', $message->getRawOriginal('edited_at'));
        $this->assertSame('2026-10-22 01:30:00', $message->conversation->getRawOriginal('last_message_at'));

        $this->seed(RolePermissionSeeder::class);
        $admin = tap(User::factory()->create())->assignRole('admin');

        $this->withoutVite()->actingAs($admin)->get(route('crm.telegram.show', $message->conversation))
            ->assertOk()
            ->assertSee(CarbonImmutable::parse('2026-10-22')->translatedFormat('j F Y'))
            ->assertDontSee(CarbonImmutable::parse('2026-10-21')->translatedFormat('j F Y'))
            ->assertSee('01:30');
    }

    public function test_a_text_message_is_stored_as_text(): void
    {
        $this->businessMessage()->assertOk();

        $message = TelegramMessage::sole();
        $this->assertSame(TelegramMessageType::Text, $message->type);
        $this->assertNull($message->file_id);
    }
}
