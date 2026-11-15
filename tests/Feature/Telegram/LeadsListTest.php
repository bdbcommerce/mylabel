<?php

namespace Tests\Feature\Telegram;

use App\Enums\LeadSource;
use App\Enums\LeadStatus;
use App\Enums\TelegramSource;
use App\Livewire\Crm\Leads\Index;
use App\Models\Lead;
use App\Models\TelegramAccount;
use App\Models\TelegramConversation;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Services\Leads\LeadQuery;
use App\Services\Leads\LeadWorkflow;
use App\Services\Telegram\UnreadMessages;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The Leads list (telegram-intake mockup screen 1).
 */
class LeadsListTest extends TestCase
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

    /**
     * A Telegram lead with one incoming message.
     */
    private function telegramLead(string $name, ?User $manager = null, string $message = 'Salom, printer kerak', array $account = [], LeadStatus $status = LeadStatus::New): Lead
    {
        $lead = Lead::factory()->create(['name' => $name, 'manager_id' => $manager?->id, 'status' => $status, 'source' => LeadSource::TelegramMainProfile, 'company_name' => null, 'contact_phone' => null]);
        $person = TelegramAccount::factory()->create(array_merge(['lead_id' => $lead->id, 'language_code' => 'ru'], $account));
        $conversation = TelegramConversation::factory()->create([
            'source' => TelegramSource::MainProfile, 'telegram_account_id' => $person->id, 'chat_id' => $person->telegram_user_id,
            'chat_key' => 'main:1:'.$person->telegram_user_id, 'last_message_at' => now()->subMinutes(5),
        ]);
        TelegramMessage::factory()->for($conversation, 'conversation')->create(['text' => $message, 'source' => TelegramSource::MainProfile, 'sent_at' => now()->subMinutes(5)]);

        return $lead;
    }

    public function test_a_sales_manager_sees_own_and_unassigned_leads_and_an_admin_sees_all(): void
    {
        $me = $this->staff('sales-manager');
        $other = $this->staff('sales-manager');
        $this->telegramLead('Mening Lidim', $me);
        $this->telegramLead('Biriktirilmagan Lid');
        $this->telegramLead('Boshqaning Lidi', $other);

        $this->actingAs($me)->get(route('crm.leads'))->assertOk()
            ->assertSee(['Mening Lidim', 'Biriktirilmagan Lid'])
            ->assertDontSee('Boshqaning Lidi');

        $this->actingAs($this->staff('admin'))->get(route('crm.leads'))->assertSee(['Mening Lidim', 'Biriktirilmagan Lid', 'Boshqaning Lidi']);
        $this->actingAs($this->staff('operator'))->get(route('crm.leads'))->assertForbidden();
    }

    public function test_rows_show_the_last_message_channel_unread_count_language_and_unassigned(): void
    {
        $lead = $this->telegramLead('Olga Kim', message: 'Нужны картриджи Canon 737');
        $admin = $this->staff('admin');

        $this->actingAs($admin)->get(route('crm.leads'))
            ->assertSee('Нужны картриджи Canon 737')
            ->assertSee(TelegramSource::MainProfile->label())
            ->assertSee('data-unread-count="1"', false)
            ->assertSee('data-unassigned', false)
            ->assertSee(route('crm.leads.show', $lead), false)
            ->assertSee('· RU ·', false);

        app(UnreadMessages::class)->markRead($admin, $lead->telegramAccount->conversations()->pluck('id')->all());

        $this->actingAs($admin)->get(route('crm.leads'))->assertDontSee('data-unread-count=', false);
    }

    public function test_filters_status_unassigned_mine_and_unread(): void
    {
        $me = $this->staff('sales-manager');
        $this->telegramLead('Mine Read', $me);
        $this->telegramLead('Free New');
        $this->telegramLead('Mine Lost', $me, status: LeadStatus::Lost);
        app(UnreadMessages::class)->markRead($me, Lead::where('name', 'Mine Read')->sole()->telegramAccount->conversations()->pluck('id')->all());

        $component = Livewire::actingAs($me)->test(Index::class);
        $component->call('filterByStatus', 'lost')->assertSee('Mine Lost')->assertDontSee('Free New');
        $component->call('filterByStatus', '')->call('toggleFilter', 'unassigned')->assertSee('Free New')->assertDontSee('Mine Read');
        $component->call('toggleFilter', 'unassigned')->call('toggleFilter', 'mine')->assertSee(['Mine Read', 'Mine Lost'])->assertDontSee('Free New');
        $component->call('toggleFilter', 'mine')->call('toggleFilter', 'unread')->assertSee(['Free New', 'Mine Lost'])->assertDontSee('Mine Read');
    }

    public function test_search_from_three_characters_matches_name_phone_username_company_and_message_text(): void
    {
        $this->telegramLead('Farhod Nazarov', account: ['username' => 'farhod_n', 'phone' => '998901112233']);
        $this->telegramLead('Sherzod Qodirov', message: 'Bizga rangli printer kerak', account: ['username' => 'sherzod_q', 'phone' => '998977776655']);
        Lead::factory()->create(['name' => 'Saytdan Lid', 'company_name' => 'Alfa Print MChJ', 'manager_id' => null]);
        $admin = $this->staff('admin');

        $see = fn (string $term) => Livewire::actingAs($admin)->test(Index::class)->set('search', $term);

        $see('farhod')->assertSee('Farhod Nazarov')->assertDontSee('Sherzod Qodirov');
        $see('@sherzod_q')->assertSee('Sherzod Qodirov')->assertDontSee('Farhod Nazarov');
        $see('90 111')->assertSee('Farhod Nazarov')->assertDontSee('Sherzod Qodirov');
        $see('rangli')->assertSee('Sherzod Qodirov')->assertDontSee('Farhod Nazarov');
        $see('alfa print')->assertSee('Saytdan Lid')->assertDontSee('Farhod Nazarov');
        $see('fa')->assertSee(['Farhod Nazarov', 'Sherzod Qodirov', 'Saytdan Lid']);
    }

    public function test_take_from_the_list_assigns_me_and_the_loser_is_told_who_won(): void
    {
        $lead = $this->telegramLead('Ahmed Trade');
        $me = $this->staff('sales-manager');
        $winner = $this->staff('sales-manager');

        $component = Livewire::actingAs($me)->test(Index::class)->assertSee('data-action="take-lead"', false);
        app(LeadWorkflow::class)->take($lead, $winner);

        $component->call('take', $lead->id)->assertSet('error', __('leads.errors.already_taken', ['name' => $winner->name]));
        $this->assertSame($winner->id, $lead->refresh()->manager_id);

        $other = $this->telegramLead('Yangi Lid');
        Livewire::actingAs($me)->test(Index::class)->call('take', $other->id)->assertSet('error', null)->assertSee(__('leads.notices.taken_named', ['name' => 'Yangi Lid']));
        $this->assertSame($me->id, $other->refresh()->manager_id);
    }

    public function test_the_leads_badge_counts_new_unassigned_telegram_leads_and_my_unread_leads_in_one_query(): void
    {
        $me = $this->staff('sales-manager');
        $this->telegramLead('Free 1');
        $this->telegramLead('Free 2');
        $this->telegramLead('Free but in progress', status: LeadStatus::InProgress);
        $this->telegramLead('Mine unread', $me);
        $mineRead = $this->telegramLead('Mine read', $me);
        $this->telegramLead('Someone else unread', $this->staff('sales-manager'));
        Lead::factory()->create(['name' => 'Website lead', 'manager_id' => null, 'status' => LeadStatus::New, 'source' => LeadSource::Site]);
        app(UnreadMessages::class)->markRead($me, $mineRead->telegramAccount->conversations()->pluck('id')->all());

        app(LeadQuery::class)->badgeCount($me); // warms the permission cache
        DB::enableQueryLog();
        $count = app(LeadQuery::class)->badgeCount($me);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(3, $count);
        $this->assertSame(1, $queries);

        $html = $this->actingAs($me)->get(route('crm.dashboard'))->getContent();
        $this->assertMatchesRegularExpression('/data-nav-badge="leads">\s*3/', $html);
    }

    public function test_the_list_does_not_query_per_row(): void
    {
        $admin = $this->staff('admin');
        $count = function () use ($admin): int {
            Livewire::actingAs($admin)->test(Index::class); // warms the permission cache
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::actingAs($admin)->test(Index::class);
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        foreach (range(1, 3) as $index) {
            $this->telegramLead("Lid {$index}", $this->staff('sales-manager'));
        }
        $few = $count();

        foreach (range(4, 15) as $index) {
            $this->telegramLead("Lid {$index}", $this->staff('sales-manager'));
        }

        $this->assertSame($few, $count());
    }

    /**
     * The page scrolled sideways at desktop widths: the screen-reader text in the cells is absolutely positioned and
     * escaped the table's scroller. Checked in headless Chrome (0 px overflow, no inner scroll at 1024/1280/1440 in
     * en/ru/uz); this keeps the containment and the six-column layout in place.
     */
    public function test_the_table_contains_its_screen_reader_text_and_keeps_six_columns(): void
    {
        $this->telegramLead('Olga Kim');

        $html = $this->actingAs($this->staff('admin'))->get(route('crm.leads'))->getContent();

        $this->assertStringContainsString('class="relative hidden overflow-x-auto @4xl:block"', $html);
        $this->assertSame(6, substr_count($html, 'wire:key="col-'));
    }

    public function test_the_list_renders_in_every_language(): void
    {
        $this->telegramLead('Olga Kim');
        $admin = $this->staff('admin');

        foreach (config('crm.locales') as $locale) {
            $admin->forceFill(['locale' => $locale])->save();
            $this->actingAs($admin)->get(route('crm.leads'))->assertOk()->assertSee(__('leads.list.unassigned', [], $locale));
        }
    }
}
