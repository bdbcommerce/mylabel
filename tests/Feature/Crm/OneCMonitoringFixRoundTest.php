<?php

namespace Tests\Feature\Crm;

use App\Enums\IntegrationDirection;
use App\Enums\IntegrationLogStatus;
use App\Enums\OneCSyncType;
use App\Enums\OrderStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SyncState;
use App\Livewire\Crm\Integrations\OneCSync;
use App\Livewire\Crm\Orders\Index;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptExpense;
use App\Models\IntegrationLog;
use App\Models\Order;
use App\Models\PurchaseOrder;
use App\Models\ServiceTicket;
use App\Models\User;
use App\Services\OneC\DocumentSyncStatus;
use App\Services\OneC\ExchangeAlerts;
use App\Services\OneC\ExchangeHealth;
use App\Services\OneC\OneCException;
use App\Services\System\CronHeartbeat;
use App\Services\System\SecretScrubber;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\DevCommands;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S16 QA fix round (2026-12-06): credentials scrubbed at the source and on the page, alerts tracked per admin, health
 * links equal the lists, receipts' worst state everywhere, cancelled documents out of "problem", no N+1 on cancelled
 * receipts, the badge's screen-reader text, the dev runner on both queues, queue running vs waiting, never-run = late,
 * stalled scheduled commands named, discard failed jobs.
 */
class OneCMonitoringFixRoundTest extends TestCase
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
    }

    private function connect(string ...$types): void
    {
        config(['one_c.base_url' => 'https://1c.test/hs/crm', 'one_c.token' => 'qalogin:s3cr3t-pass']);

        foreach ($types as $type) {
            config(["one_c.endpoints.{$type}.method" => 'POST', "one_c.endpoints.{$type}.path" => "/{$type}"]);
        }
    }

    // 1. Credentials.

    public function test_every_credential_form_is_masked(): void
    {
        $this->connect();
        $basic = base64_encode('qalogin:s3cr3t-pass');

        $cases = [
            'raw token qalogin:s3cr3t-pass' => 'qalogin:s3cr3t-pass',
            "Authorization: Basic {$basic}" => $basic,
            'header "Authorization":"Bearer abcdef123456"' => 'abcdef123456',
            'Bearer eyJhbGciOiJIUzI1NiJ9.payload' => 'eyJhbGciOiJIUzI1NiJ9',
            'dsn postgres://onec:qapass99@db.local/x' => 'qapass99',
            'url https://user:pw123@1c.test/x' => 'pw123',
            'just the password s3cr3t-pass here' => 's3cr3t-pass',
            'base64 of the password '.base64_encode('s3cr3t-pass') => base64_encode('s3cr3t-pass'),
        ];

        foreach ($cases as $text => $secret) {
            $scrubbed = (string) SecretScrubber::text($text);
            $this->assertStringNotContainsString($secret, $scrubbed, $text);
            $this->assertStringContainsString('***', $scrubbed, $text);
        }

        $this->assertSame('No secret here.', SecretScrubber::text('No secret here.'));
    }

    public function test_a_short_login_never_masks_ordinary_paths_but_every_credential_form_is_masked(): void
    {
        config(['one_c.token' => 'crm:Pa55word']);
        $basic = base64_encode('crm:Pa55word');

        $this->assertSame('GET https://1c.test/hs/crm/item failed', SecretScrubber::text('GET https://1c.test/hs/crm/item failed'));

        foreach ([
            'raw crm:Pa55word' => 'crm:Pa55word',
            'password Pa55word' => 'Pa55word',
            'password base64 '.base64_encode('Pa55word') => base64_encode('Pa55word'),
            "Authorization: Basic {$basic}" => $basic,
            "payload {$basic}" => $basic,
            'url https://crm:Pa55word@1c.test/hs/crm/item' => 'crm:Pa55word@',
        ] as $text => $secret) {
            $scrubbed = (string) SecretScrubber::text($text);
            $this->assertStringNotContainsString($secret, $scrubbed, $text);
        }

        $this->assertStringContainsString('/hs/crm/item', (string) SecretScrubber::text('url https://crm:Pa55word@1c.test/hs/crm/item'));
    }

    public function test_the_discard_confirm_names_the_jobs(): void
    {
        foreach (['App\Jobs\RunOneCSync', 'App\Jobs\RunOneCSync', 'App\Jobs\PushOfferToOneC'] as $i => $class) {
            DB::table('failed_jobs')->insert(['uuid' => "u-{$i}", 'connection' => 'database', 'queue' => 'long', 'payload' => json_encode(['displayName' => $class]), 'exception' => 'x', 'failed_at' => now()]);
        }

        $this->assertSame('RunOneCSync × 2, PushOfferToOneC × 1', OneCSync::failedJobSummary());
        $this->actingAs($this->admin)->get(route('crm.sync-1c'))->assertSee('RunOneCSync × 2', false);
    }

    public function test_the_1c_badge_sits_in_the_status_cell_with_no_column_of_its_own(): void
    {
        $this->connect('purchase_orders');
        $po = PurchaseOrder::factory()->approved()->create();
        PurchaseOrder::query()->whereKey($po->id)->update(['sync_state' => SyncState::Failed->value]);

        $this->actingAs($this->admin)->get(route('crm.purchase-orders'))->assertOk()
            ->assertSee('data-sync-cell', false)
            ->assertDontSee('data-sync-column', false);

        config(['one_c.base_url' => null]);
        $this->actingAs($this->admin)->get(route('crm.purchase-orders'))->assertSee('data-sync-not-connected', false)->assertDontSee('data-sync-cell><span', false);
    }

    public function test_nothing_secret_is_stored_in_integration_logs(): void
    {
        $this->connect();
        $basic = base64_encode('qalogin:s3cr3t-pass');

        $log = IntegrationLog::factory()->create([
            'error' => "HTTP 500: Authorization: Basic {$basic}",
            'request' => ['headers' => ['Authorization' => "Basic {$basic}"], 'url' => 'postgres://onec:qapass99@db/x'],
            'response' => ['echo' => 's3cr3t-pass'],
        ]);

        $stored = json_encode(DB::table('integration_logs')->where('id', $log->id)->first());
        foreach (['s3cr3t-pass', $basic, 'qapass99'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }

        $exception = new OneCException("Bad gateway for Bearer {$basic}");
        $this->assertStringNotContainsString($basic, $exception->getMessage());
    }

    public function test_the_page_scrubs_rows_stored_before(): void
    {
        $this->connect('stock');
        config(['one_c.endpoints.stock.method' => 'GET']);
        $basic = base64_encode('qalogin:s3cr3t-pass');
        $id = IntegrationLog::factory()->create(['operation' => OneCSyncType::Stock->operation(), 'direction' => IntegrationDirection::Inbound, 'status' => IntegrationLogStatus::Failed, 'started_at' => now()])->id;
        DB::table('integration_logs')->where('id', $id)->update(['error' => "Authorization: Basic {$basic} postgres://onec:qapass99@db"]);

        $page = $this->actingAs($this->admin)->get(route('crm.sync-1c'))->assertOk()->getContent();

        $this->assertStringNotContainsString($basic, $page);
        $this->assertStringNotContainsString('qapass99', $page);
    }

    // 2. Alerts per admin.

    public function test_a_failing_chat_never_makes_the_others_hear_it_twice(): void
    {
        $this->connect();
        $second = User::factory()->create(['locale' => 'ru'])->assignRole('admin');
        $second->forceFill(['telegram_chat_id' => 5151])->save();
        $failing = true;
        Http::fake(function (Request $request) use (&$failing) {
            return $request['chat_id'] == 5151 && $failing ? Http::response(['ok' => false], 502) : Http::response(['ok' => true]);
        });

        foreach ([3, 2, 1] as $minutes) {
            IntegrationLog::factory()->create(['operation' => OneCSyncType::Products->operation(), 'direction' => IntegrationDirection::Inbound, 'status' => IntegrationLogStatus::Failed, 'started_at' => now()->subMinutes($minutes)]);
        }
        config(['one_c.endpoints.products.method' => 'GET', 'one_c.endpoints.products.path' => 'crm/item']);

        app(ExchangeAlerts::class)->run();
        app(ExchangeAlerts::class)->run();

        $to = fn (int $chat): int => Http::recorded()->filter(fn (array $pair): bool => (int) $pair[0]['chat_id'] === $chat && $pair[1]->successful())->count();
        $this->assertSame(1, $to(4242), 'the working chat hears it exactly once');
        $this->assertSame(0, $to(5151));

        $failing = false;
        app(ExchangeAlerts::class)->run();
        app(ExchangeAlerts::class)->run();
        $this->assertSame(1, $to(5151), 'the failed chat gets it on the next pass, once');
        $this->assertSame(1, $to(4242));
    }

    // 3. / 4. / 5. Links, receipts, cancelled documents.

    public function test_each_health_count_equals_what_its_link_lists(): void
    {
        $this->connect('orders', 'purchase_orders', 'goods_receipts', 'service_parts', 'offers');

        $orders = ['failed' => Order::factory()->create(['status' => OrderStatus::Accepted]), 'pending' => Order::factory()->create(['status' => OrderStatus::Accepted]), 'cancelled' => Order::factory()->create(['status' => OrderStatus::Cancelled])];
        Order::query()->whereKey($orders['failed']->id)->update(['sync_state' => SyncState::Failed->value]);
        Order::query()->whereKey($orders['pending']->id)->update(['sync_state' => SyncState::Pending->value]);
        Order::query()->whereKey($orders['cancelled']->id)->update(['sync_state' => SyncState::Failed->value, 'external_1c_id' => 'O-1']);

        $po = ['failed' => PurchaseOrder::factory()->approved()->create(), 'pending' => PurchaseOrder::factory()->approved()->create(), 'closed' => PurchaseOrder::factory()->closed()->create()];
        PurchaseOrder::query()->whereKey($po['failed']->id)->update(['sync_state' => SyncState::Failed->value]);
        PurchaseOrder::query()->whereKey($po['pending']->id)->update(['sync_state' => SyncState::Pending->value]);
        PurchaseOrder::query()->whereKey($po['closed']->id)->update(['sync_state' => SyncState::Failed->value, 'external_1c_id' => 'PO-1']);

        $receipt = GoodsReceipt::factory()->posted()->create();
        GoodsReceipt::query()->whereKey($receipt->id)->update(['sync_state' => SyncState::Synced->value, 'external_1c_id' => 'GR-1']);
        $expense = GoodsReceiptExpense::factory()->create(['goods_receipt_id' => $receipt->id]);
        GoodsReceiptExpense::query()->whereKey($expense->id)->update(['sync_state' => SyncState::Failed->value, 'cancelled_at' => null]);

        $ticket = ServiceTicket::factory()->closed()->create();
        ServiceTicket::query()->whereKey($ticket->id)->update(['sync_state' => SyncState::Pending->value]);

        $expect = [
            [OneCSyncType::Orders, 'crm.orders', 'problem', [$orders['failed']], [$orders['pending'], $orders['cancelled']]],
            [OneCSyncType::Orders, 'crm.orders', 'waiting', [$orders['pending']], [$orders['failed'], $orders['cancelled']]],
            [OneCSyncType::PurchaseOrders, 'crm.purchase-orders', 'problem', [$po['failed']], [$po['pending'], $po['closed']]],
            [OneCSyncType::PurchaseOrders, 'crm.purchase-orders', 'waiting', [$po['pending']], [$po['failed']]],
            [OneCSyncType::GoodsReceipts, 'crm.goods-receipts', 'problem', [$receipt], []],
            [OneCSyncType::ServiceParts, 'crm.service-tickets', 'waiting', [$ticket], []],
        ];

        foreach ($expect as [$type, $route, $sync, $shown, $hidden]) {
            $counts = ExchangeHealth::documentCounts($type);
            $this->assertSame(count($shown), $counts[$sync === 'problem' ? 'stuck' : 'waiting'], "{$type->value} {$sync} count");

            $page = $this->actingAs($this->admin)->get(route($route, ['sync' => $sync]))->assertOk();
            foreach ($shown as $document) {
                $page->assertSee($document->number);
            }
            foreach ($hidden as $document) {
                $page->assertDontSee($document->number);
            }
        }

        $this->assertSame(['problem' => ['status' => Index::ONE_C_PROBLEM_FILTER]], (fn () => $this->syncAliases())->call(new Index));
    }

    public function test_a_sync_link_opens_the_lists_own_chip_pressed(): void
    {
        $this->connect('purchase_orders', 'goods_receipts');

        $this->actingAs($this->admin)->get(route('crm.purchase-orders', ['sync' => 'problem']))->assertOk()
            ->assertSee('data-chip="sync_failed"', false)
            ->assertSeeInOrder(['data-chip="sync_failed"'], false);
        Livewire::actingAs($this->admin)->withQueryParams(['sync' => 'waiting'])->test(\App\Livewire\Crm\Purchasing\GoodsReceipts\Index::class)
            ->assertSet('filter', 'sync_waiting')->assertSet('sync', '');
        Livewire::actingAs($this->admin)->withQueryParams(['sync' => 'waiting'])->test(\App\Livewire\Crm\Service\Tickets\Index::class)
            ->assertSet('filter', 'all')->assertSet('sync', 'waiting');
    }

    public function test_a_receipt_uses_the_worst_state_everywhere(): void
    {
        $this->connect('goods_receipts');
        $receipt = GoodsReceipt::factory()->posted()->create();
        GoodsReceipt::query()->whereKey($receipt->id)->update(['sync_state' => SyncState::Synced->value, 'external_1c_id' => 'GR-1']);
        $expense = GoodsReceiptExpense::factory()->create(['goods_receipt_id' => $receipt->id]);
        GoodsReceiptExpense::query()->whereKey($expense->id)->update(['sync_state' => SyncState::Failed->value, 'cancelled_at' => null]);

        $this->assertSame('problem', DocumentSyncStatus::for($receipt->fresh()->load('expenses'))['state']);
        $this->assertTrue(DocumentSyncStatus::filter(GoodsReceipt::query(), 'problem')->whereKey($receipt->id)->exists());
        $this->assertFalse(DocumentSyncStatus::filter(GoodsReceipt::query(), 'waiting')->whereKey($receipt->id)->exists());
        $this->assertSame(1, ExchangeHealth::documentCounts(OneCSyncType::GoodsReceipts)['stuck']);
        $this->assertSame(1, (new \App\Livewire\Crm\Purchasing\GoodsReceipts\Index)->filterCounts()['sync_failed']);
    }

    public function test_a_cancelled_document_with_a_failed_push_is_by_hand_only(): void
    {
        $this->connect('orders', 'purchase_orders');
        $order = Order::factory()->create(['status' => OrderStatus::Cancelled]);
        Order::query()->whereKey($order->id)->update(['external_1c_id' => 'O-1', 'sync_state' => SyncState::Failed->value]);
        $po = PurchaseOrder::factory()->create(['status' => PurchaseOrderStatus::Cancelled]);
        PurchaseOrder::query()->whereKey($po->id)->update(['sync_state' => SyncState::Failed->value]);

        $this->assertSame('manual', DocumentSyncStatus::for($order->fresh())['state']);
        $this->assertNull(DocumentSyncStatus::for($po->fresh()), 'cancelled before 1C had it: nothing to do in 1C');
        $this->assertSame(0, ExchangeHealth::documentCounts(OneCSyncType::Orders)['stuck']);
        $this->assertSame(0, Order::query()->oneCProblem()->count());
        $this->assertArrayNotHasKey('stuck:orders', app(ExchangeHealth::class)->problems());
        $this->assertArrayNotHasKey('stuck:purchase_orders', app(ExchangeHealth::class)->problems());
    }

    // 6. N+1 on cancelled receipts.

    public function test_cancelled_receipts_keep_the_list_query_count_flat(): void
    {
        $this->connect('goods_receipts');
        $operator = User::factory()->create()->assignRole('admin');
        $make = function (int $count): void {
            foreach (range(1, $count) as $i) {
                $receipt = GoodsReceipt::factory()->cancelled()->create();
                GoodsReceiptExpense::factory()->create(['goods_receipt_id' => $receipt->id]);
            }
        };
        $count = function () use ($operator): int {
            Cache::put('one_c:health_badge', ['count' => 0, 'bad' => false, 'warn' => false], 60);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($operator)->get(route('crm.goods-receipts'))->assertOk();

            return count(DB::getQueryLog());
        };

        $make(2);
        $count();
        $few = $count();
        $make(8);
        $this->assertSame($few, $count());
    }

    // 7. / 8.

    public function test_the_badge_has_real_screen_reader_text_in_every_language(): void
    {
        foreach (['uz', 'ru', 'en'] as $locale) {
            app()->setLocale($locale);
            $text = trans_choice('crm.nav.badge.sync-1c', 2, ['count' => 2]);
            $this->assertStringNotContainsString('crm.nav.badge', $text, $locale);
            $this->assertStringContainsString('2', $text);
        }
    }

    public function test_the_dev_runner_listens_to_both_queues(): void
    {
        $commands = collect(DevCommands::commands())->map(fn (array $command): string => (string) ($command['command'] ?? ''));

        $this->assertTrue($commands->contains(fn (string $line): bool => str_contains($line, 'queue:listen database_long --queue=long')), $commands->implode(' | '));
        $this->assertTrue($commands->contains(fn (string $line): bool => str_contains($line, 'queue:listen --queue=default')));
    }

    // Lower list.

    public function test_a_running_job_is_not_waiting_and_a_long_reserved_one_is_stuck_running(): void
    {
        DB::table('jobs')->insert(['queue' => 'long', 'payload' => '{}', 'attempts' => 1, 'reserved_at' => now()->subMinutes(15)->timestamp, 'available_at' => now()->subMinutes(15)->timestamp, 'created_at' => now()->subMinutes(15)->timestamp]);
        $queue = ExchangeHealth::queue();
        $this->assertSame(0, $queue['waiting']);
        $this->assertNull($queue['oldest_minutes']);
        $this->assertSame(1, $queue['running']);
        $this->assertFalse($queue['problem'], '15 minutes is within the long retry_after (1000 s)');

        DB::table('jobs')->update(['reserved_at' => now()->subSeconds(1001)->timestamp]);
        $this->assertSame(1, ExchangeHealth::queue()['stuck_running']);
        $this->assertTrue(ExchangeHealth::queue()['problem']);

        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => now()->subMinutes(15)->timestamp, 'created_at' => now()->subMinutes(15)->timestamp]);
        $this->assertSame(1, ExchangeHealth::queue()['waiting']);
        $this->assertGreaterThanOrEqual(15, ExchangeHealth::queue()['oldest_minutes']);
    }

    public function test_a_type_with_work_that_never_ran_turns_late(): void
    {
        $this->connect();
        config(['one_c.endpoints.products.method' => 'GET', 'one_c.endpoints.products.path' => 'crm/item']);

        $this->assertSame('ok', app(ExchangeHealth::class)->type(OneCSyncType::Products)['status'], 'just connected');

        $this->travel(61)->minutes();
        $this->assertSame('late', app(ExchangeHealth::class)->type(OneCSyncType::Products)['status'], 'never ran after twice its interval');
    }

    public function test_beats_without_scheduled_commands_name_the_likely_cause(): void
    {
        $this->connect();
        Cache::put(CronHeartbeat::RUNNING_SINCE, now()->subMinutes(30)->toIso8601String());
        Cache::put(CronHeartbeat::LAST_RAN, now()->toIso8601String());

        $this->assertTrue(CronHeartbeat::commandsStale());
        $this->assertArrayHasKey('cron:commands', app(ExchangeHealth::class)->problems());
        $this->actingAs($this->admin)->get(route('crm.sync-1c'))->assertSee('data-commands-stale', false)->assertSee('proc_open');

        $this->artisan('one-c:monitor')->assertSuccessful();
        $this->assertFalse(CronHeartbeat::commandsStale(), 'the monitor command ran as a scheduled command');
    }

    public function test_admins_discard_failed_jobs_others_cannot(): void
    {
        DB::table('failed_jobs')->insert(['uuid' => 'u-9', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()]);

        $finance = User::factory()->create()->assignRole('finance');
        $finance->givePermissionTo('integrations.view');
        Livewire::actingAs($finance)->test(OneCSync::class)->call('discardFailedJobs')->assertForbidden();
        $this->assertSame(1, DB::table('failed_jobs')->count());

        $this->actingAs($this->admin)->get(route('crm.sync-1c'))->assertSee('data-discard-failed', false);
        Livewire::actingAs($this->admin)->test(OneCSync::class)->call('discardFailedJobs');
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_phones_get_the_1c_filters_in_the_dropdown_and_cells_stay_compact(): void
    {
        $this->connect('offers', 'orders', 'deliveries', 'supplier_invoices', 'goods_receipts');

        $this->actingAs($this->admin)->get(route('crm.offers'))->assertSee('value="sync:problem"', false)->assertSee('value="sync:waiting"', false);
        $this->actingAs($this->admin)->get(route('crm.orders'))->assertSee('value="sync:waiting"', false);
        $this->actingAs($this->admin)->get(route('crm.deliveries'))->assertSee('value="y:waiting"', false);
        $this->actingAs($this->admin)->get(route('crm.supplier-invoices'))->assertSee('value="sync:problem"', false);

        $receipt = GoodsReceipt::factory()->posted()->create();
        GoodsReceipt::query()->whereKey($receipt->id)->update(['sync_state' => SyncState::Synced->value, 'external_1c_id' => 'GR-1']);
        GoodsReceiptExpense::factory()->create(['goods_receipt_id' => $receipt->id]);
        $this->actingAs($this->admin)->get(route('crm.goods-receipts'))
            ->assertSee('data-sync-detail', false)
            ->assertSee('max-w-full rounded-md whitespace-normal', false);
    }
}
