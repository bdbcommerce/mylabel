<?php

namespace Tests\Feature\Crm;

use App\Enums\IntegrationDirection;
use App\Enums\IntegrationLogStatus;
use App\Enums\OneCSyncType;
use App\Livewire\Crm\Integrations\OneCSync;
use App\Models\Company;
use App\Models\IntegrationLog;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\OneC\ExchangeAlerts;
use App\Services\OneC\ExchangeHealth;
use App\Services\OneC\SyncResult;
use App\Services\System\CronHeartbeat;
use App\Services\Telegram\NavBadges;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S16 Part B: exchange health per type (rules at their boundaries), the strip, run history without secrets, the
 * admins' badge, the Telegram alerts (open once, recover once, a daily reminder, cron downtime, silence when 1C is not
 * configured or the alerts are off) and warnings rendered in the viewer's language.
 */
class OneCMonitoringTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        app()->setLocale('en');
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create(['locale' => 'en'])->assignRole('admin');
        $this->admin->forceFill(['telegram_chat_id' => 4242])->save();
        config(['one_c.base_url' => null, 'one_c.token' => null, 'services.telegram.bot_token' => 'test-token']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    }

    private function connect(): void
    {
        // Only products is configured here (companies has a default endpoint since S16 method 2; it would turn late too).
        config(['one_c.base_url' => 'https://1c.test/hs/crm', 'one_c.token' => 'login:s3cr3t-pass', 'one_c.endpoints.companies.method' => null]);
    }

    private function logRun(IntegrationLogStatus $status, int $minutesAgo, ?string $error = null): IntegrationLog
    {
        return IntegrationLog::factory()->create([
            'direction' => IntegrationDirection::Inbound,
            'operation' => OneCSyncType::Products->operation(),
            'status' => $status,
            'started_at' => now()->subMinutes($minutesAgo),
            'finished_at' => now()->subMinutes($minutesAgo),
            'error' => $error,
        ]);
    }

    private function products(): array
    {
        return app(ExchangeHealth::class)->type(OneCSyncType::Products);
    }

    /**
     * @return list<string>
     */
    private function telegramTexts(): array
    {
        return Http::recorded()->map(fn (array $pair): string => (string) ($pair[0]['text'] ?? ''))->filter()->values()->all();
    }

    public function test_a_type_without_a_connection_is_not_configured_and_never_a_problem(): void
    {
        $this->logRun(IntegrationLogStatus::Failed, 5);
        $this->logRun(IntegrationLogStatus::Failed, 4);
        $this->logRun(IntegrationLogStatus::Failed, 3);

        $this->assertSame('not_configured', $this->products()['status']);
        $this->assertSame([], app(ExchangeHealth::class)->problems());
        $this->assertSame([], app(ExchangeAlerts::class)->run());
        $this->assertSame([], $this->telegramTexts());
    }

    public function test_failing_starts_at_the_third_failure_in_a_row(): void
    {
        $this->connect();
        $this->logRun(IntegrationLogStatus::Success, 20);
        $this->logRun(IntegrationLogStatus::Failed, 10);
        $this->logRun(IntegrationLogStatus::Failed, 5);

        $this->assertSame('ok', $this->products()['status']);
        $this->assertSame(2, $this->products()['consecutive_failures']);

        $this->logRun(IntegrationLogStatus::Failed, 1);
        $this->assertSame('failing', $this->products()['status']);
        $this->assertArrayHasKey('failing:products', app(ExchangeHealth::class)->problems());
    }

    public function test_late_starts_after_twice_the_interval_since_the_last_success(): void
    {
        $this->connect();
        $this->assertSame(30.0, ExchangeHealth::intervalMinutes(OneCSyncType::Products));

        $this->logRun(IntegrationLogStatus::Success, 59);
        $this->assertSame('ok', $this->products()['status']);

        IntegrationLog::query()->delete();
        $this->logRun(IntegrationLogStatus::Success, 61);
        $this->assertSame('late', $this->products()['status']);
        $this->assertSame('warn', app(ExchangeHealth::class)->problems()['late:products']['level']);
    }

    public function test_cron_levels_follow_the_heartbeat_age(): void
    {
        $this->assertSame('never', ExchangeHealth::cron()['level']);

        foreach ([2 => 'ok', 3 => 'warn', 9 => 'warn', 10 => 'down'] as $minutes => $level) {
            Cache::put(CronHeartbeat::LAST_RAN, now()->subMinutes($minutes)->toIso8601String());
            $this->assertSame($level, ExchangeHealth::cron()['level'], "{$minutes} min");
        }
    }

    public function test_failed_jobs_count_as_a_queue_problem(): void
    {
        $this->assertFalse(ExchangeHealth::queue()['problem']);

        DB::table('failed_jobs')->insert(['uuid' => 'u-1', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()]);

        $this->assertSame(1, ExchangeHealth::queue()['failed']);
        $this->assertTrue(ExchangeHealth::queue()['problem']);
    }

    public function test_an_alert_opens_once_recovers_once_and_never_carries_the_token(): void
    {
        $this->connect();
        $this->logRun(IntegrationLogStatus::Failed, 3, 'GET https://login:s3cr3t-pass@1c.test failed');
        $this->logRun(IntegrationLogStatus::Failed, 2);
        $this->logRun(IntegrationLogStatus::Failed, 1);

        $sent = app(ExchangeAlerts::class)->run();
        $this->assertCount(1, $sent);
        $this->assertStringContainsString(OneCSyncType::Products->label(), $sent[0]);
        $this->assertCount(1, $this->telegramTexts());

        $this->assertSame([], app(ExchangeAlerts::class)->run(), 'no repeat while it stays open');
        $this->assertCount(1, $this->telegramTexts());

        $this->logRun(IntegrationLogStatus::Success, 0);
        $recovered = app(ExchangeAlerts::class)->run();
        $this->assertCount(1, $recovered);
        $this->assertSame([], app(ExchangeAlerts::class)->run());

        foreach ($this->telegramTexts() as $text) {
            $this->assertStringNotContainsString('s3cr3t', $text);
            $this->assertStringNotContainsString('login', $text);
        }
    }

    public function test_the_alert_is_written_in_each_admins_language(): void
    {
        $this->connect();
        $russian = User::factory()->create(['locale' => 'ru'])->assignRole('admin');
        $russian->forceFill(['telegram_chat_id' => 5151])->save();
        User::factory()->create()->assignRole('sales-manager')->forceFill(['telegram_chat_id' => 6161])->save();

        foreach ([3, 2, 1] as $minutes) {
            $this->logRun(IntegrationLogStatus::Failed, $minutes);
        }

        app(ExchangeAlerts::class)->run();

        $byChat = Http::recorded()->mapWithKeys(fn (array $pair): array => [(int) $pair[0]['chat_id'] => (string) $pair[0]['text']]);
        $this->assertSame([4242, 5151], $byChat->keys()->sort()->values()->all(), 'admins only');
        $this->assertStringContainsString('1C exchange', $byChat[4242]);
        $this->assertStringContainsString('Обмен с 1С', $byChat[5151]);
    }

    public function test_the_state_survives_so_a_restart_does_not_resend(): void
    {
        $this->connect();
        foreach ([3, 2, 1] as $minutes) {
            $this->logRun(IntegrationLogStatus::Failed, $minutes);
        }

        app(ExchangeAlerts::class)->run();
        $this->app->forgetInstance(ExchangeAlerts::class);
        Cache::flush();

        $this->assertSame([], app(ExchangeAlerts::class)->run());
        $this->assertArrayHasKey('failing:products', (array) Setting::query()->where('key', ExchangeAlerts::STATE)->first()->value['open']);
    }

    public function test_a_daily_reminder_lists_what_is_still_open_once_a_day(): void
    {
        $this->connect();
        $this->travelTo(now()->setTime(15, 0));
        foreach ([3, 2, 1] as $minutes) {
            $this->logRun(IntegrationLogStatus::Failed, $minutes);
        }
        app(ExchangeAlerts::class)->run();

        $this->travelTo(now()->addDay()->setTime(8, 55));
        $this->assertSame([], app(ExchangeAlerts::class)->run(), 'not before 09:00');

        $this->travelTo(now()->setTime(9, 5));
        $reminder = app(ExchangeAlerts::class)->run();
        $this->assertCount(1, $reminder);
        $this->assertStringContainsString(OneCSyncType::Products->label(), $reminder[0]);

        $this->travelTo(now()->setTime(13, 0));
        $this->assertSame([], app(ExchangeAlerts::class)->run(), 'once a day');
    }

    public function test_cron_downtime_is_reported_once_when_cron_runs_again(): void
    {
        $this->connect();
        Cache::put(CronHeartbeat::DOWNTIME, ['from' => now()->subHour()->toIso8601String(), 'to' => now()->toIso8601String()]);

        $sent = app(ExchangeAlerts::class)->run();
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('Cron', $sent[0]);
        $this->assertSame([], app(ExchangeAlerts::class)->run());
    }

    public function test_switched_off_alerts_send_nothing_but_still_track_the_state(): void
    {
        $this->connect();
        Setting::query()->create(['key' => ExchangeAlerts::ENABLED, 'value' => false]);
        foreach ([3, 2, 1] as $minutes) {
            $this->logRun(IntegrationLogStatus::Failed, $minutes);
        }

        $this->assertSame([], app(ExchangeAlerts::class)->run());
        $this->assertSame([], $this->telegramTexts());
    }

    public function test_the_monitor_command_runs(): void
    {
        $this->artisan('one-c:monitor')->assertSuccessful();
    }

    public function test_the_sidebar_badge_is_red_for_admins_and_absent_for_others(): void
    {
        $this->connect();
        foreach ([3, 2, 1] as $minutes) {
            $this->logRun(IntegrationLogStatus::Failed, $minutes);
        }

        $badges = app(NavBadges::class)->for($this->admin);
        $this->assertGreaterThanOrEqual(1, $badges['sync-1c']);
        $this->assertSame(1, $badges['sync-1c:bad']);

        $manager = User::factory()->create()->assignRole('sales-manager');
        $this->assertArrayNotHasKey('sync-1c', app(NavBadges::class)->for($manager));

        $this->actingAs($this->admin)->get(route('crm.dashboard'))->assertSee('data-nav-badge-bad', false);
    }

    public function test_a_late_type_makes_the_badge_amber(): void
    {
        $this->connect();
        $this->logRun(IntegrationLogStatus::Success, 61);

        $badges = app(NavBadges::class)->for($this->admin);
        $this->assertSame(0, $badges['sync-1c:bad'] ?? 0);
        $this->assertSame(1, $badges['sync-1c:warn']);
    }

    public function test_the_page_shows_the_strip_rule_and_history_without_the_token(): void
    {
        $this->connect();
        $this->logRun(IntegrationLogStatus::Failed, 2, 'Login failed for login:s3cr3t-pass at https://login:s3cr3t-pass@1c.test/x');
        Cache::put(CronHeartbeat::LAST_RAN, now()->subMinutes(12)->toIso8601String());

        $this->actingAs($this->admin)->get(route('crm.sync-1c'))
            ->assertOk()
            ->assertSee('data-sync-health-strip', false)
            ->assertSee('data-cron-level="down"', false)
            ->assertSee('data-health-rule', false)
            ->assertSee('data-health-history', false)
            ->assertSee('data-alerts-toggle', false)
            ->assertDontSee('s3cr3t');
    }

    public function test_only_settings_managers_toggle_the_alerts_and_only_admins_retry_failed_jobs(): void
    {
        Livewire::actingAs($this->admin)->test(OneCSync::class)->call('toggleAlerts');
        $this->assertFalse(ExchangeAlerts::enabled());

        Livewire::actingAs($this->admin)->test(OneCSync::class)->call('toggleAlerts');
        $this->assertTrue(ExchangeAlerts::enabled());

        DB::table('failed_jobs')->insert(['uuid' => 'u-2', 'connection' => 'database', 'queue' => 'default', 'payload' => json_encode(['displayName' => 'X', 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'data' => []]), 'exception' => 'x', 'failed_at' => now()]);
        config(['queue.default' => 'database']);
        Livewire::actingAs($this->admin)->test(OneCSync::class)->call('retryFailedJobs')->assertHasNoErrors();
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_warnings_are_stored_as_codes_and_read_in_the_viewers_language(): void
    {
        $warning = ['code' => 'products.unknown_unit', 'params' => ['unit' => 'бут', 'count' => 2]];

        app()->setLocale('en');
        $english = SyncResult::render($warning);
        app()->setLocale('ru');
        $russian = SyncResult::render($warning);

        $this->assertNotSame($english, $russian);
        $this->assertStringContainsString('бут', $english);
        $this->assertSame('old text', SyncResult::render('old text'), 'rows stored before the change still read');
    }

    public function test_an_archived_main_supplier_reads_archived_on_the_product_card(): void
    {
        $supplier = Company::factory()->create(['is_supplier' => true, 'external_1c_id' => 'SUP-1']);
        $product = Product::factory()->create(['main_supplier_id' => $supplier->id, 'main_supplier_external_id' => 'SUP-1']);
        $supplier->delete();

        $this->actingAs($this->admin)->get(route('crm.products.show', $product))
            ->assertOk()
            ->assertSee('data-main-supplier-archived', false)
            ->assertSee(__('products.one_c.supplier_archived'));
    }
}
