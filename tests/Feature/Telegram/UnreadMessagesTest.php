<?php

namespace Tests\Feature\Telegram;

use App\Livewire\Crm\Telegram\ConversationLog;
use App\Models\CompanyRegistration;
use App\Models\TelegramConversation;
use App\Models\TelegramConversationRead;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Services\Telegram\UnreadMessages;
use Database\Seeders\DevStaffSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SampleDataSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Per staff user unread Telegram messages (user, 2026-10-23): markers, the divider, list counts and the sidebar badge.
 */
class UnreadMessagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
    }

    private function staff(string $role = 'admin'): User
    {
        return tap(User::factory()->create())->assignRole($role);
    }

    private function message(TelegramConversation $conversation, string $text, bool $incoming = true, ?int $minutesAgo = null): TelegramMessage
    {
        $factory = TelegramMessage::factory()->for($conversation, 'conversation');

        return ($incoming ? $factory : $factory->outgoing())->create(['text' => $text, 'sent_at' => now()->subMinutes($minutesAgo ?? 1)]);
    }

    public function test_incoming_messages_keep_the_conversations_last_inbound_id_current(): void
    {
        $conversation = TelegramConversation::factory()->create();
        $incoming = $this->message($conversation, 'Salom');
        $this->message($conversation, 'Javob', incoming: false);

        $this->assertSame($incoming->id, $conversation->refresh()->last_inbound_message_id);
    }

    public function test_opening_a_conversation_marks_it_read_for_that_user_only(): void
    {
        $conversation = TelegramConversation::factory()->create();
        $this->message($conversation, 'Salom');
        $reader = $this->staff();
        $colleague = $this->staff('sales-manager');
        $unread = app(UnreadMessages::class);

        $this->assertSame(1, $unread->conversationCount($reader));

        $this->actingAs($reader)->get(route('crm.telegram.show', $conversation))->assertOk();

        $this->assertSame(0, $unread->conversationCount($reader));
        $this->assertSame(1, $unread->conversationCount($colleague));

        $this->message($conversation, 'Yana bir savol');
        $this->assertSame(1, $unread->conversationCount($reader));
    }

    public function test_the_new_messages_divider_sits_before_the_first_unread_incoming_message(): void
    {
        $conversation = TelegramConversation::factory()->create();
        $reader = $this->staff();
        $this->message($conversation, 'Eski xabar', minutesAgo: 30);
        $this->actingAs($reader)->get(route('crm.telegram.show', $conversation));
        $this->message($conversation, 'Bizning javob', incoming: false, minutesAgo: 20);
        $this->message($conversation, 'Yangi savol', minutesAgo: 10);

        $this->actingAs($reader)->get(route('crm.telegram.show', $conversation))
            ->assertSeeInOrder(['Eski xabar', 'Bizning javob', 'wire:key="new-divider"', __('telegram.crm.conversations.new_messages'), 'Yangi savol'], false);

        // Read now: the next visit has no divider.
        $this->actingAs($reader)->get(route('crm.telegram.show', $conversation))->assertDontSee('wire:key="new-divider"', false);
    }

    public function test_the_divider_stays_put_while_the_page_polls(): void
    {
        $conversation = TelegramConversation::factory()->create();
        $this->message($conversation, 'Birinchi');
        $reader = $this->staff();

        $component = Livewire::actingAs($reader)->test(ConversationLog::class, ['conversationIds' => [$conversation->id]])
            ->assertSee('wire:key="new-divider"', false);

        $this->message($conversation, 'Ikkinchi');
        $component->call('refreshLog')->assertSee('Ikkinchi')->assertSee('wire:key="new-divider"', false);

        $this->assertSame(0, app(UnreadMessages::class)->conversationCount($reader));
    }

    public function test_the_list_shows_unread_counts_and_filters_unread(): void
    {
        $reader = $this->staff();
        $unreadChat = TelegramConversation::factory()->create();
        $this->message($unreadChat, 'Bir');
        $this->message($unreadChat, 'Ikki');
        $readChat = TelegramConversation::factory()->create();
        $this->message($readChat, 'Oʻqilgan xabar');
        app(UnreadMessages::class)->markRead($reader, [$readChat->id]);

        $this->actingAs($reader)->get(route('crm.telegram'))
            ->assertOk()
            ->assertSee('data-unread-count="2"', false)
            ->assertSee('data-nav-badge="telegram"', false);

        $this->actingAs($reader)->get(route('crm.telegram', ['unread' => 1]))
            ->assertSee(route('crm.telegram.show', $unreadChat), false)
            ->assertDontSee(route('crm.telegram.show', $readChat), false);
    }

    public function test_the_sidebar_badges_count_unread_chats_and_pending_registrations_for_permitted_roles(): void
    {
        $chat = TelegramConversation::factory()->create();
        $this->message($chat, 'Salom');
        CompanyRegistration::factory()->create();

        $html = $this->actingAs($this->staff('sales-manager'))->get(route('crm.dashboard'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-nav-badge="telegram">\s*1/', $html);
        $this->assertMatchesRegularExpression('/data-nav-badge="registrations">\s*1/', $html);

        // Operators see the registrations queue (S4) but not Telegram conversations.
        $operatorHtml = $this->actingAs($this->staff('operator'))->get(route('crm.dashboard'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-nav-badge="registrations">\s*1/', $operatorHtml);
        $this->assertStringNotContainsString('data-nav-badge="telegram"', $operatorHtml);

        $this->actingAs($this->staff('finance'))->get(route('crm.dashboard'))->assertDontSee('data-nav-badge', false);
    }

    public function test_the_badge_is_one_query_however_many_chats_there_are(): void
    {
        $reader = $this->staff();
        foreach (range(1, 12) as $index) {
            $this->message(TelegramConversation::factory()->create(), "Xabar {$index}");
        }

        DB::enableQueryLog();
        $count = app(UnreadMessages::class)->conversationCount($reader);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(12, $count);
        $this->assertSame(1, $queries);
    }

    public function test_demo_data_seeded_without_model_events_still_has_unread_and_read_chats(): void
    {
        // The seeder's read markers belong to the first admin, i.e. this one.
        $admin = $this->staff();
        $this->seed(DevStaffSeeder::class);
        Model::withoutEvents(fn () => $this->seed(SampleDataSeeder::class));

        $total = TelegramConversation::whereNotNull('last_inbound_message_id')->count();
        $unread = app(UnreadMessages::class)->conversationCount($admin);

        $this->assertGreaterThan(0, $total);
        $this->assertGreaterThan(0, $unread);
        $this->assertLessThan($total, $unread, 'The admin has read the older chats.');
        $this->assertSame($total, app(UnreadMessages::class)->conversationCount($this->staff('sales-manager')));
    }

    public function test_read_markers_never_move_backwards(): void
    {
        $conversation = TelegramConversation::factory()->create();
        $reader = $this->staff();
        $latest = $this->message($conversation, 'Oxirgi');
        TelegramConversationRead::factory()->create(['user_id' => $reader->id, 'telegram_conversation_id' => $conversation->id, 'last_read_message_id' => $latest->id + 100]);

        app(UnreadMessages::class)->markRead($reader, [$conversation->id]);

        $this->assertSame($latest->id + 100, TelegramConversationRead::sole()->last_read_message_id);
    }
}
