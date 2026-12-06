<?php

namespace Tests\Feature\Crm;

use App\Enums\GoodsReceiptStatus;
use App\Enums\IntegrationDirection;
use App\Enums\IntegrationLogStatus;
use App\Enums\OneCSyncType;
use App\Enums\OrderStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\ServiceTicketStatus;
use App\Enums\SyncState;
use App\Jobs\RunOneCSync;
use App\Livewire\Crm\Integrations\OneCSync;
use App\Livewire\Crm\Purchasing\PurchaseOrders\Index as PurchaseOrdersIndex;
use App\Livewire\Crm\Service\Tickets\Index as ServiceTicketsIndex;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptExpense;
use App\Models\IntegrationLog;
use App\Models\Order;
use App\Models\PurchaseOrder;
use App\Models\SalesContract;
use App\Models\ServiceTicket;
use App\Models\User;
use App\Services\OneC\DocumentSyncStatus;
use App\Services\OneC\ExchangeAlerts;
use App\Services\OneC\ExchangeHealth;
use App\Services\OneC\SyncResult;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * QA regression probes (S16 cron only + 1C monitoring + list status; first round 2026-12-06, retest 2026-12-07):
 * a row's badge, the list filters and the health counts agree; credentials never stored or shown; alerts reach each
 * admin once; the queue rule (running is not waiting, stuck running after retry_after); flat query counts; admin-only
 * commands refused on the server.
 */
class OneCHealthAndListStatusQaTest extends TestCase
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
        config(['one_c.base_url' => null, 'one_c.token' => null, 'one_c.retries' => 0, 'services.telegram.bot_token' => 'test-token']);
    }

    private function connect(string ...$types): void
    {
        config(['one_c.base_url' => 'https://1c.test/hs/crm', 'one_c.token' => 'qalogin:s3cr3t-pass']);

        foreach ($types as $type) {
            config(["one_c.endpoints.{$type}.method" => 'POST', "one_c.endpoints.{$type}.path" => "/{$type}"]);
        }
    }

    public function test_a_receipt_with_a_failed_expense_is_a_problem_in_the_badge_the_filter_and_the_count(): void
    {
        $this->connect('goods_receipts', 'goods_receipt_expenses');
        $receipt = GoodsReceipt::factory()->create(['status' => GoodsReceiptStatus::Posted]);
        GoodsReceipt::query()->whereKey($receipt->id)->update(['sync_state' => SyncState::Synced->value, 'external_1c_id' => 'GR-1']);
        $expense = GoodsReceiptExpense::factory()->create(['goods_receipt_id' => $receipt->id]);
        GoodsReceiptExpense::query()->whereKey($expense->id)->update(['sync_state' => SyncState::Failed->value, 'cancelled_at' => null]);

        $this->assertSame('problem', DocumentSyncStatus::for($receipt->fresh()->load('expenses'))['state']);
        $this->assertTrue(DocumentSyncStatus::filter(GoodsReceipt::query(), 'problem')->whereKey($receipt->id)->exists());
        $this->assertFalse(DocumentSyncStatus::filter(GoodsReceipt::query(), 'waiting')->whereKey($receipt->id)->exists());
        $this->assertSame(1, ExchangeHealth::documentCounts(OneCSyncType::GoodsReceipts)['stuck']);
    }

    public function test_a_cancelled_order_whose_last_push_failed_is_by_hand_only_and_never_alerts(): void
    {
        $this->connect('orders');
        $order = Order::factory()->create(['status' => OrderStatus::Cancelled]);
        Order::query()->whereKey($order->id)->update(['external_1c_id' => 'O-1', 'sync_state' => SyncState::Failed->value]);

        $this->assertSame('manual', DocumentSyncStatus::for($order->fresh())['state']);
        $this->assertFalse(DocumentSyncStatus::filter(Order::query(), 'problem')->whereKey($order->id)->exists());
        $this->assertSame(0, ExchangeHealth::documentCounts(OneCSyncType::Orders)['stuck']);
        $this->assertArrayNotHasKey('stuck:orders', app(ExchangeHealth::class)->problems());
    }

    public function test_a_problem_link_on_a_list_with_its_own_1c_chip_presses_that_chip(): void
    {
        $this->connect('purchase_orders');
        $failed = PurchaseOrder::factory()->create(['status' => PurchaseOrderStatus::Approved]);
        $synced = PurchaseOrder::factory()->create(['status' => PurchaseOrderStatus::Approved]);
        PurchaseOrder::query()->whereKey($failed->id)->update(['sync_state' => SyncState::Failed->value]);
        PurchaseOrder::query()->whereKey($synced->id)->update(['sync_state' => SyncState::Synced->value, 'external_1c_id' => 'P-9']);

        Livewire::withQueryParams(['sync' => 'problem'])->actingAs($this->admin)->test(PurchaseOrdersIndex::class)
            ->assertSet('filter', 'sync_failed')
            ->assertSet('sync', '')
            ->assertSee($failed->number)
            ->assertDontSee($synced->number);
    }

    public function test_sales_manager_sees_only_own_orders_through_the_waiting_filter(): void
    {
        $this->connect('orders');
        $manager = User::factory()->create()->assignRole('sales-manager');
        $own = Order::factory()->create(['status' => OrderStatus::Accepted, 'manager_id' => $manager->id, 'created_by' => $manager->id]);
        $other = Order::factory()->create(['status' => OrderStatus::Accepted, 'manager_id' => $this->admin->id, 'created_by' => $this->admin->id]);
        Order::query()->whereKey([$own->id, $other->id])->update(['sync_state' => SyncState::Pending->value]);

        $this->actingAs($manager)->get(route('crm.orders', ['sync' => 'waiting']))->assertOk()
            ->assertSee($own->number)->assertDontSee($other->number);
        $this->actingAs($manager)->get(route('crm.sync-1c'))->assertForbidden();
    }

    public function test_a_telegram_error_for_one_admin_never_resends_to_the_admins_already_told(): void
    {
        $second = User::factory()->create(['locale' => 'ru'])->assignRole('admin');
        $second->forceFill(['telegram_chat_id' => 5555])->save();
        $secondFails = true;
        Http::fake(function (Request $request) use (&$secondFails) {
            if (str_contains($request->url(), 'api.telegram.org') && (int) ($request->data()['chat_id'] ?? 0) === 5555 && $secondFails) {
                return Http::response(['ok' => false], 502);
            }

            return Http::response(['ok' => true]);
        });
        $this->connect();

        foreach ([3, 2, 1] as $minutes) {
            IntegrationLog::factory()->create(['direction' => IntegrationDirection::Inbound, 'operation' => OneCSyncType::Products->operation(),
                'status' => IntegrationLogStatus::Failed, 'started_at' => now()->subMinutes($minutes), 'finished_at' => now()->subMinutes($minutes)]);
        }

        app(ExchangeAlerts::class)->run();
        app(ExchangeAlerts::class)->run();
        $secondFails = false;
        app(ExchangeAlerts::class)->run();
        app(ExchangeAlerts::class)->run();

        $delivered = fn (int $chat): int => Http::recorded()->filter(fn (array $pair): bool => (int) ($pair[0]->data()['chat_id'] ?? 0) === $chat && $pair[1]->successful())->count();
        $this->assertSame(1, $delivered(4242), 'admin #1 told once');
        $this->assertSame(1, $delivered(5555), 'admin #2 told once, after Telegram recovered');
    }

    public function test_credentials_are_never_stored_or_shown(): void
    {
        $this->connect();
        config(['one_c.auth_style' => 'basic']);
        $basic = base64_encode('qalogin:s3cr3t-pass');
        $mode = '500';
        Http::fake(function () use (&$mode, $basic) {
            return match ($mode) {
                '500' => Http::response("Unauthorized: token qalogin:s3cr3t-pass rejected; header Authorization: Basic {$basic}", 500),
                '401' => Http::response('{"error":"bad credentials","got":"Basic '.$basic.'","db":"postgres://onec:dbpass77@10.0.0.5/base"}', 401),
                default => throw new ConnectionException('cURL error 7: Failed to connect for https://qauser:qapass99@1c.test/hs/crm/crm/item'),
            };
        });
        $stored = [];

        foreach (['500', '401', 'conn'] as $mode) {
            if ($mode === 'conn') {
                config(['one_c.base_url' => 'https://qauser:qapass99@1c.test/hs/crm']);
            }

            RunOneCSync::dispatchSync(OneCSyncType::Products);
            $row = IntegrationLog::query()->latest('id')->first();
            $stored[] = $row->error.json_encode($row->request).json_encode($row->response);
        }

        $page = $this->actingAs($this->admin)->get(route('crm.sync-1c'))->assertOk()->getContent();

        foreach (['s3cr3t-pass', $basic, 'qapass99', 'dbpass77'] as $secret) {
            $this->assertStringNotContainsString($secret, implode(' ', $stored), "stored: {$secret}");
            $this->assertStringNotContainsString($secret, $page, "page: {$secret}");
        }

        $this->assertStringContainsString('***', $page);
    }

    public function test_a_running_job_is_not_waiting_and_a_reservation_past_retry_after_is_stuck_running(): void
    {
        $insert = fn (string $queue, ?int $reservedMinutesAgo, int $createdMinutesAgo) => DB::table('jobs')->insert([
            'queue' => $queue, 'payload' => '{}', 'attempts' => $reservedMinutesAgo === null ? 0 : 1,
            'reserved_at' => $reservedMinutesAgo === null ? null : now()->subMinutes($reservedMinutesAgo)->timestamp,
            'available_at' => now()->subMinutes($createdMinutesAgo)->timestamp, 'created_at' => now()->subMinutes($createdMinutesAgo)->timestamp,
        ]);

        // A long job running for 14 minutes (under database_long.retry_after 1000 s), queued 20 minutes ago: not waiting, not a problem.
        $insert('long', 14, 20);
        $queue = ExchangeHealth::queue();
        $this->assertSame([0, null, 1, 0, false], [$queue['waiting'], $queue['oldest_minutes'], $queue['running'], $queue['stuck_running'], $queue['problem']]);

        // Unreserved: 14 minutes is fine, 15 is a problem.
        $insert('default', null, 14);
        $this->assertFalse(ExchangeHealth::queue()['problem']);
        DB::table('jobs')->whereNull('reserved_at')->delete();
        $insert('default', null, 15);
        $this->assertTrue(ExchangeHealth::queue()['problem']);
        DB::table('jobs')->delete();

        // Reserved past its connection's retry_after: long 1000 s, short 150 s.
        $insert('long', 17, 18);
        $this->assertSame(1, ExchangeHealth::queue()['stuck_running']);
        DB::table('jobs')->delete();
        $insert('default', 2, 3);
        $this->assertSame(0, ExchangeHealth::queue()['stuck_running']);
        DB::table('jobs')->delete();
        $insert('default', 3, 4);
        $this->assertSame(1, ExchangeHealth::queue()['stuck_running']);
        $this->assertTrue(ExchangeHealth::queue()['problem']);
    }

    public function test_old_plain_text_warnings_still_render(): void
    {
        $this->assertSame('Old warning text', SyncResult::render('Old warning text'));
    }

    public function test_the_receipts_list_query_count_stays_flat_for_cancelled_rows(): void
    {
        $this->connect('goods_receipts');
        $counts = [];
        $this->actingAs($this->admin)->get(route('crm.goods-receipts'))->assertOk();

        foreach ([2, 15] as $rows) {
            GoodsReceipt::query()->delete();
            GoodsReceipt::factory()->count($rows)->create(['status' => GoodsReceiptStatus::Cancelled]);
            GoodsReceipt::query()->update(['external_1c_id' => null, 'sync_state' => null]);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->admin)->get(route('crm.goods-receipts'))->assertOk()->assertSee(GoodsReceipt::query()->latest('id')->value('number'));
            $counts[$rows] = count(DB::getQueryLog());
            DB::disableQueryLog();
        }

        $this->assertSame($counts[2], $counts[15], 'no query per cancelled receipt');
    }

    public function test_a_non_admin_who_can_open_the_page_can_neither_toggle_alerts_nor_retry_or_discard_failed_jobs(): void
    {
        $finance = User::factory()->create()->assignRole('finance');
        $finance->givePermissionTo('integrations.view');
        DB::table('failed_jobs')->insert(['uuid' => 'qa-1', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()]);

        Livewire::actingAs($finance)->test(OneCSync::class)->assertOk()
            ->assertDontSeeHtml('data-retry-failed')->assertDontSeeHtml('data-alerts-toggle')->assertDontSeeHtml('data-discard-failed');

        foreach ([['toggleAlerts'], ['retryFailedJobs'], ['discardFailedJobs']] as [$action]) {
            Livewire::actingAs($finance)->test(OneCSync::class)->call($action)->assertForbidden();
        }

        $this->assertTrue(ExchangeAlerts::enabled());
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertSame(['admin'], Permission::findByName('integrations.view')->roles->pluck('name')->all(), 'only admin holds integrations.view');

        Livewire::actingAs($this->admin)->test(OneCSync::class)->call('discardFailedJobs')->assertOk();
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_the_scrubber_masks_every_credential_form_but_keeps_paths_with_a_short_login_readable(): void
    {
        $scrub = fn (string $token, string $text): string => (string) (function () use ($token, $text) {
            config(['one_c.token' => $token]);

            return \App\Services\System\SecretScrubber::text($text);
        })();

        // A short login that is also a path segment.
        $this->assertSame('GET https://1c.test/hs/crm/crm/item failed', $scrub('crm:Pa55word', 'GET https://1c.test/hs/crm/crm/item failed'));
        $this->assertSame('https://***@1c.test/hs/crm/item', $scrub('crm:Pa55word', 'https://crm:Pa55word@1c.test/hs/crm/item'));
        $this->assertStringNotContainsString('Pa55word', $scrub('crm:Pa55word', 'login crm, password Pa55word rejected'));
        $this->assertStringNotContainsString(base64_encode('crm:Pa55word'), $scrub('crm:Pa55word', 'header was Basic '.base64_encode('crm:Pa55word')));
        $this->assertStringNotContainsString(base64_encode('crm:Pa55word'), $scrub('crm:Pa55word', '{"auth":"'.base64_encode('crm:Pa55word').'"}'));
        $this->assertStringNotContainsString('Pa55word', $scrub('crm:Pa55word', 'Authorization: crm:Pa55word'));
        $this->assertStringNotContainsString(base64_encode('Pa55word'), $scrub('crm:Pa55word', 'pw='.base64_encode('Pa55word')));

        // A login that is a common word in paths ("item").
        $this->assertSame('GET /hs/crm/crm/item?item=5', $scrub('item:Secret99', 'GET /hs/crm/crm/item?item=5'));
        $this->assertStringNotContainsString('Secret99', $scrub('item:Secret99', 'bad item:Secret99'));

        // A 3-character password: masked in every credential context, not on its own.
        foreach (['crm:abc rejected', 'https://crm:abc@1c.test/x', 'Basic '.base64_encode('crm:abc'), 'Authorization: crm:abc'] as $text) {
            $this->assertStringNotContainsString('abc', $scrub('crm:abc', $text), $text);
        }

        fwrite(STDERR, "\n[QA] 3-char password alone: ".$scrub('crm:abc', 'password abc is wrong')."\n");

        // A single bearer token, and its base64.
        $this->assertStringNotContainsString('tok-123456', $scrub('tok-123456', 'echo tok-123456 and Bearer tok-123456'));
        $this->assertStringNotContainsString(base64_encode('tok-123456'), $scrub('tok-123456', 'x '.base64_encode('tok-123456')));
    }

    public function test_the_discard_summary_shows_only_class_short_names(): void
    {
        $rows = [
            ['displayName' => 'App\\Jobs\\PushOfferToOneC', 'data' => ['command' => 'O:23:"App\\Jobs\\PushOfferToOneC":1:{s:7:"offerId";s:26:"01SECRETOFFERID00000000000";}']],
            ['displayName' => 'App\\Jobs\\PushOfferToOneC', 'data' => []],
            ['displayName' => 'Closure (D:\\srv\\app\\routes\\console.php:12)', 'data' => []],
            ['data' => ['command' => 'x']],
        ];

        foreach ($rows as $index => $payload) {
            DB::table('failed_jobs')->insert(['uuid' => "qa-s-{$index}", 'connection' => 'database', 'queue' => 'default', 'payload' => json_encode($payload), 'exception' => 'Customer Ali Valiyev, phone +998901234567', 'failed_at' => now()]);
        }

        $summary = OneCSync::failedJobSummary();
        fwrite(STDERR, "\n[QA] discard summary: {$summary}\n");
        $this->assertStringContainsString('PushOfferToOneC × 2', $summary);
        $this->assertStringNotContainsString('SECRETOFFERID', $summary);
        $this->assertStringNotContainsString('Valiyev', $summary);
        $this->assertStringNotContainsString('998901234567', $summary);
    }

    public function test_health_links_show_the_counted_rows_and_contracts_are_not_linked(): void
    {
        $this->connect('service_parts', 'sales_contracts');
        $ticket = ServiceTicket::factory()->create();
        ServiceTicket::query()->whereKey($ticket->id)->update(['status' => ServiceTicketStatus::Closed->value, 'sync_state' => SyncState::Pending->value]);
        $ticket->refresh();

        $this->assertSame(1, ExchangeHealth::documentCounts(OneCSyncType::ServiceParts)['waiting']);
        Livewire::withQueryParams(['sync' => 'waiting'])->actingAs($this->admin)->test(ServiceTicketsIndex::class)
            ->assertSee($ticket->number);

        $contract = SalesContract::factory()->create();
        SalesContract::query()->whereKey($contract->id)->update(['sync_state' => SyncState::Pending->value]);
        $this->assertSame(1, ExchangeHealth::documentCounts(OneCSyncType::SalesContracts)['waiting']);
        $this->assertNull(ExchangeHealth::documentTypes()[OneCSyncType::SalesContracts->value][1] ?? null, 'contracts are counted, not linked to another list');
    }
}
