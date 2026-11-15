<?php

namespace Tests\Feature\Crm;

use App\Livewire\Crm\Profile;
use App\Models\User;
use App\Services\Telegram\UpdateHandler;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

class TelegramWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'webhook-secret';

    private const CHAT_ID = 555000111;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        config([
            'services.telegram.bot_token' => 'test-token',
            'services.telegram.bot_username' => 'ResellerCrmBot',
            'services.telegram.webhook_secret' => self::SECRET,
        ]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function sendUpdate(array $message, string $secret = self::SECRET): TestResponse
    {
        return $this->postJson(route('telegram.webhook'), [
            'update_id' => random_int(1, 999999),
            'message' => array_merge([
                'chat' => ['id' => self::CHAT_ID],
                'from' => ['id' => self::CHAT_ID, 'username' => 'elena_k', 'language_code' => 'en'],
            ], $message),
        ], ['X-Telegram-Bot-Api-Secret-Token' => $secret]);
    }

    private function startTokenFor(User $user): string
    {
        return str(UpdateHandler::linkUrlFor($user))->after('?start=')->toString();
    }

    private function shareOwnContact(string $phone = '+996 555 123 456'): TestResponse
    {
        return $this->sendUpdate(['contact' => ['phone_number' => $phone, 'user_id' => self::CHAT_ID]]);
    }

    public function test_webhook_rejects_requests_without_the_secret(): void
    {
        $this->sendUpdate(['text' => '/start'], secret: 'wrong')->assertForbidden();
    }

    public function test_deep_link_plus_own_contact_links_the_account(): void
    {
        $user = User::factory()->create();
        $user->assignRole('operator');

        $this->sendUpdate(['text' => '/start '.$this->startTokenFor($user)])->assertOk();

        Http::assertSent(fn (Request $request) => isset($request['reply_markup']['keyboard'][0][0]['request_contact']));

        $this->shareOwnContact()->assertOk();

        $user->refresh();
        $this->assertSame('996555123456', $user->phone);
        $this->assertSame(self::CHAT_ID, (int) $user->telegram_chat_id);
        $this->assertSame('elena_k', $user->telegram_username);
        $this->assertNotNull($user->telegram_linked_at);
    }

    public function test_someone_elses_contact_is_not_accepted(): void
    {
        $user = User::factory()->create();

        $this->sendUpdate(['text' => '/start '.$this->startTokenFor($user)]);
        $this->sendUpdate(['contact' => ['phone_number' => '+996555999999', 'user_id' => 42]]);

        $this->assertNull($user->refresh()->telegram_chat_id);
    }

    public function test_link_token_works_only_once(): void
    {
        $user = User::factory()->create();
        $token = $this->startTokenFor($user);

        $this->sendUpdate(['text' => '/start '.$token]);
        $this->shareOwnContact();

        $intruder = User::factory()->create();
        $this->postJson(route('telegram.webhook'), [
            'message' => [
                'chat' => ['id' => 999],
                'from' => ['id' => 999],
                'text' => '/start '.$token,
            ],
        ], ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET]);

        // No language_code: the app default (uz), not the language left over from the previous update (en).
        Http::assertSent(fn (Request $request) => $request['chat_id'] === 999
            && $request['text'] === trans('telegram.link_expired', [], 'uz'));
        $this->assertNull($intruder->refresh()->telegram_chat_id);
    }

    public function test_phone_already_owned_by_another_user_is_refused(): void
    {
        User::factory()->create()->forceFill(['phone' => '996555123456'])->save();
        $user = User::factory()->create();

        $this->sendUpdate(['text' => '/start '.$this->startTokenFor($user)]);
        $this->shareOwnContact();

        $this->assertNull($user->refresh()->telegram_chat_id);
    }

    public function test_profile_connect_button_issues_a_bot_deep_link(): void
    {
        $user = User::factory()->create();
        $user->assignRole('operator');

        Livewire::actingAs($user)
            ->test(Profile::class)
            ->call('connectTelegram')
            ->assertSee('https://t.me/ResellerCrmBot?start=');
    }

    public function test_user_can_disconnect_telegram_from_their_profile(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['telegram_chat_id' => self::CHAT_ID, 'telegram_linked_at' => now()])->save();
        $user->assignRole('operator');

        Livewire::actingAs($user)->test(Profile::class)->call('disconnectTelegram');

        $this->assertNull($user->refresh()->telegram_chat_id);
    }
}
