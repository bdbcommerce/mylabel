<?php

namespace Tests\Feature\Telegram;

use App\Enums\TelegramMessageType;
use App\Enums\TelegramSource;
use App\Livewire\Crm\Telegram\ConversationLog;
use App\Models\CompanyRegistration;
use App\Models\Lead;
use App\Models\TelegramAccount;
use App\Models\TelegramBusinessConnection;
use App\Models\TelegramConversation;
use App\Models\TelegramMessage;
use App\Models\User;
use Database\Seeders\DevStaffSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SampleDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TelegramConversationsPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
    }

    private function staff(string $role): User
    {
        return tap(User::factory()->create())->assignRole($role);
    }

    private function mainProfileConversation(TelegramAccount $account): TelegramConversation
    {
        $connection = TelegramBusinessConnection::factory()->create();

        return TelegramConversation::factory()->create([
            'source' => TelegramSource::MainProfile,
            'telegram_account_id' => $account->id,
            'telegram_business_connection_id' => $connection->id,
            'chat_id' => $account->telegram_user_id,
            'chat_key' => TelegramConversation::keyFor(TelegramSource::MainProfile, $account->telegram_user_id, $connection),
        ]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function allowedRoles(): array
    {
        return ['admin' => ['admin'], 'sales-manager' => ['sales-manager']];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusedRoles(): array
    {
        return ['operator' => ['operator'], 'finance' => ['finance'], 'delivery' => ['delivery'], 'technical-service' => ['technical-service'], 'purchase-manager' => ['purchase-manager']];
    }

    #[DataProvider('allowedRoles')]
    public function test_admin_and_sales_manager_see_the_list_and_the_nav_item(string $role): void
    {
        $account = TelegramAccount::factory()->create(['first_name' => 'Farhod', 'last_name' => 'Toshmatov']);
        $conversation = $this->mainProfileConversation($account);
        TelegramMessage::factory()->for($conversation, 'conversation')->create(['text' => 'HP LaserJet bormi?', 'source' => TelegramSource::MainProfile]);

        $this->actingAs($this->staff($role))->get(route('crm.telegram'))
            ->assertOk()
            ->assertSee('Farhod Toshmatov')
            ->assertSee('HP LaserJet bormi?')
            ->assertSee(route('crm.telegram.show', $conversation), false);
    }

    #[DataProvider('refusedRoles')]
    public function test_other_roles_cannot_open_conversations(string $role): void
    {
        $conversation = TelegramConversation::factory()->create();
        $user = $this->staff($role);

        $this->actingAs($user)->get(route('crm.telegram'))->assertForbidden();
        $this->actingAs($user)->get(route('crm.telegram.show', $conversation))->assertForbidden();
        $this->actingAs($user)->get(route('crm.dashboard'))->assertDontSee(route('crm.telegram'), false);
    }

    public function test_the_list_filters_by_channel_and_searches_from_three_characters(): void
    {
        $this->mainProfileConversation(TelegramAccount::factory()->create(['first_name' => 'Olga', 'last_name' => 'Ivanova', 'username' => 'olga_iv']));
        TelegramConversation::factory()->create(['telegram_account_id' => TelegramAccount::factory()->create(['first_name' => 'Sherzod', 'last_name' => 'Qodirov', 'username' => 'sherzod_q'])->id]);
        $admin = $this->staff('admin');

        $this->actingAs($admin)->get(route('crm.telegram', ['source' => 'bot']))->assertSee('Sherzod Qodirov')->assertDontSee('Olga Ivanova');
        $this->actingAs($admin)->get(route('crm.telegram', ['q' => 'olg']))->assertSee('Olga Ivanova')->assertDontSee('Sherzod Qodirov');
        $this->actingAs($admin)->get(route('crm.telegram', ['q' => 'ol']))->assertSee('Olga Ivanova')->assertSee('Sherzod Qodirov');
    }

    public function test_search_matches_message_text_crm_user_name_cyrillic_case_and_phone_and_escapes_wildcards(): void
    {
        $olga = TelegramAccount::factory()->create(['first_name' => 'Ольга', 'last_name' => 'Ким', 'username' => 'olga_k', 'phone' => '998971234567']);
        $this->mainProfileConversation($olga);

        $client = User::factory()->create(['name' => 'Rustam Aliyev']);
        $linked = TelegramAccount::factory()->create(['first_name' => 'R', 'last_name' => null, 'username' => 'r_a', 'user_id' => $client->id]);
        $this->mainProfileConversation($linked);

        $writer = TelegramAccount::factory()->create(['first_name' => 'Jasur', 'last_name' => 'Abdullayev', 'username' => 'jasur_a']);
        $chat = $this->mainProfileConversation($writer);
        TelegramMessage::factory()->for($chat, 'conversation')->create(['text' => 'Bizga Canon 737 kartrijlari kerak (20% chegirma)', 'source' => TelegramSource::MainProfile]);

        $admin = $this->staff('admin');
        $see = fn (string $term) => $this->actingAs($admin)->get(route('crm.telegram', ['q' => $term]))->assertOk();

        $see('ольга')->assertSee('Ольга Ким')->assertDontSee('Jasur Abdullayev');
        $see('rustam')->assertSee(route('crm.telegram.show', $linked->conversations()->sole()), false)->assertDontSee('Ольга Ким');
        $see('kartrij')->assertSee('Jasur Abdullayev')->assertDontSee('Ольга Ким');
        $see('97 123')->assertSee('Ольга Ким')->assertDontSee('Jasur Abdullayev');
        $see('@olga_k')->assertSee('Ольга Ким');
        $see('20%')->assertSee('Jasur Abdullayev')->assertDontSee('Ольга Ким');
        $see('%%%')->assertSee(__('telegram.crm.conversations.no_match'));
        $see('___')->assertSee(__('telegram.crm.conversations.no_match'));
    }

    public function test_the_conversation_shows_messages_oldest_first_with_sender_kinds_and_a_read_only_footer(): void
    {
        $lead = Lead::factory()->create(['name' => 'Farhod Toshmatov']);
        $account = TelegramAccount::factory()->create(['first_name' => 'Farhod', 'last_name' => 'Toshmatov', 'username' => 'farhod_t', 'lead_id' => $lead->id]);
        $conversation = $this->mainProfileConversation($account);
        $factory = TelegramMessage::factory()->for($conversation, 'conversation')->state(['source' => TelegramSource::MainProfile]);
        $factory->create(['text' => 'Birinchi xabar', 'sent_at' => now()->subHours(3)]);
        $factory->outgoing()->create(['text' => 'Avtomatik salom', 'sent_by_bot' => true, 'sent_at' => now()->subHours(2)]);
        $factory->outgoing()->create(['text' => 'Menejer javobi', 'sent_at' => now()->subHour()]);
        $factory->create(['text' => 'Oʻchirilgan xabar', 'deleted_in_telegram_at' => now(), 'sent_at' => now()->subMinutes(30)]);

        $this->actingAs($this->staff('sales-manager'))->get(route('crm.telegram.show', $conversation))
            ->assertOk()
            ->assertSeeInOrder(['Birinchi xabar', 'Avtomatik salom', 'Menejer javobi', 'Oʻchirilgan xabar'])
            ->assertSee(__('telegram.crm.conversations.sent_automatically'))
            ->assertSee(__('telegram.crm.conversations.sent_by_company'))
            ->assertSee(__('telegram.crm.conversations.deleted'))
            ->assertSee(__('telegram.crm.conversations.read_only'))
            ->assertSee('https://t.me/farhod_t', false);
    }

    public function test_files_open_through_the_status_check_too_big_files_link_to_telegram_and_stickers_have_no_button(): void
    {
        $account = TelegramAccount::factory()->create(['username' => 'shahlo_s']);
        $conversation = TelegramConversation::factory()->create(['telegram_account_id' => $account->id, 'chat_id' => $account->telegram_user_id, 'chat_key' => 'bot:'.$account->telegram_user_id]);
        $sticker = TelegramMessage::factory()->for($conversation, 'conversation')->create(['type' => TelegramMessageType::Sticker, 'text' => null, 'file_id' => 'CAACAgIAAxkB-sticker', 'meta' => ['emoji' => '👍']]);
        $small = TelegramMessage::factory()->for($conversation, 'conversation')->document('zayavka.xlsx', 'application/vnd.ms-excel', 21_876)->create();
        $huge = TelegramMessage::factory()->for($conversation, 'conversation')->document('video.mp4', 'video/mp4', 50 * 1024 * 1024)->create();

        $response = $this->actingAs($this->staff('admin'))->get(route('crm.telegram.show', $conversation));

        $response->assertOk()
            ->assertSee('zayavka.xlsx')
            ->assertSee(str_replace('/', '\/', route('crm.telegram.files.status', $small)), false)
            ->assertDontSee(str_replace('/', '\/', route('crm.telegram.files.status', $huge)), false)
            ->assertDontSee(str_replace('/', '\/', route('crm.telegram.files.status', $sticker)), false)
            ->assertSee(__('telegram.crm.conversations.file_too_big'))
            ->assertSee('data-open-in-telegram-file', false)
            ->assertSee(__('telegram.crm.conversations.opening'));

        $this->assertSame(1, substr_count($response->getContent(), 'data-open-file'), 'Only the small document gets an Open file button.');
    }

    public function test_location_contact_and_unsupported_messages_render(): void
    {
        $conversation = TelegramConversation::factory()->create();
        $factory = TelegramMessage::factory()->for($conversation, 'conversation')->state(['text' => null]);
        $factory->create(['type' => TelegramMessageType::Location, 'meta' => ['latitude' => 41.3385, 'longitude' => 69.3346]]);
        $factory->create(['type' => TelegramMessageType::Contact, 'meta' => ['first_name' => 'Aziz', 'phone_number' => '+998901112233']]);
        $factory->create(['type' => TelegramMessageType::Other, 'meta' => ['kind' => 'poll']]);

        $this->actingAs($this->staff('admin'))->get(route('crm.telegram.show', $conversation))
            ->assertOk()
            ->assertSee('openstreetmap.org/?mlat=41.3385', false)
            ->assertSee('+998901112233')
            ->assertSee(__('telegram.crm.conversations.unsupported', ['kind' => 'poll']));
    }

    public function test_only_the_latest_page_loads_and_earlier_messages_load_on_demand(): void
    {
        $conversation = TelegramConversation::factory()->create();
        TelegramMessage::factory()->for($conversation, 'conversation')->create(['text' => 'Eng birinchi xabar', 'sent_at' => now()->subDays(2)]);
        TelegramMessage::factory()->for($conversation, 'conversation')->count(ConversationLog::PAGE_SIZE)->sequence(fn ($sequence) => ['text' => "Xabar {$sequence->index}", 'sent_at' => now()->subMinutes(100 - $sequence->index)])->create();

        Livewire::actingAs($this->staff('admin'))
            ->test(ConversationLog::class, ['conversationIds' => [$conversation->id], 'accountId' => $conversation->telegram_account_id])
            ->assertDontSee('Eng birinchi xabar')
            ->assertSee(__('telegram.crm.conversations.show_earlier'))
            ->call('showEarlier')
            ->assertSee('Eng birinchi xabar')
            ->assertDontSee(__('telegram.crm.conversations.show_earlier'));
    }

    public function test_the_phone_link_is_a_44px_tap_target_on_phones(): void
    {
        $account = TelegramAccount::factory()->create(['phone' => '998901234567', 'phone_verified_at' => now()]);
        $conversation = TelegramConversation::factory()->create(['telegram_account_id' => $account->id, 'chat_id' => $account->telegram_user_id, 'chat_key' => 'bot:'.$account->telegram_user_id]);

        $html = $this->actingAs($this->staff('admin'))->get(route('crm.telegram.show', $conversation))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<a href="tel:\+998901234567" class="[^"]*\bmin-h-11\b[^"]*"/', $html);
    }

    public function test_every_seeded_demo_conversation_renders(): void
    {
        $this->seed([DevStaffSeeder::class, SampleDataSeeder::class]);
        $admin = $this->staff('admin');

        $this->actingAs($admin)->get(route('crm.telegram'))->assertOk();

        TelegramConversation::all()->each(fn (TelegramConversation $conversation) => $this->actingAs($admin)
            ->get(route('crm.telegram.show', $conversation))
            ->assertOk());

        Lead::all()->each(fn (Lead $lead) => $this->actingAs($admin)->get(route('crm.leads.show', $lead))->assertOk());
        $this->actingAs($admin)->get(route('crm.registrations', ['status' => '']))->assertOk();
        CompanyRegistration::all()->each(fn ($registration) => $this->actingAs($admin)
            ->get(route('crm.registrations', ['registration' => $registration->id]))
            ->assertOk()
            ->assertSee('data-quick-view', false));
    }

    public function test_the_page_renders_in_every_language(): void
    {
        $conversation = TelegramConversation::factory()->create();
        TelegramMessage::factory()->for($conversation, 'conversation')->create();
        $admin = $this->staff('admin');

        foreach (config('crm.locales') as $locale) {
            $admin->forceFill(['locale' => $locale])->save();

            $this->actingAs($admin)->get(route('crm.telegram'))->assertOk()->assertSee(__('telegram.crm.conversations.title', [], $locale));
            $this->actingAs($admin)->get(route('crm.telegram.show', $conversation))->assertOk()->assertSee(__('telegram.crm.conversations.read_only', [], $locale));
        }
    }
}
