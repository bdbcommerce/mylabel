<?php

namespace Tests\Feature;

use App\Enums\IntegrationLogStatus;
use App\Enums\OneCSyncType;
use App\Enums\SyncState;
use App\Enums\SyncTrigger;
use App\Jobs\RunOneCSync;
use App\Models\Company;
use App\Models\IntegrationLog;
use App\Models\Order;
use App\Models\Product;
use App\Models\StockBalance;
use App\Models\SyncCursor;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OneC\SyncRunner;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OneCSyncRunTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'one_c.base_url' => 'https://1c.test/hs/crm',
            'one_c.token' => 'secret',
            'one_c.auth_style' => 'bearer',
            'one_c.retries' => 1,
            'one_c.retry_sleep_ms' => 0,
        ]);
    }

    private function configureStock(): void
    {
        config([
            'one_c.endpoints.stock.method' => 'GET',
            'one_c.endpoints.stock.path' => '/stock',
            'one_c.endpoints.stock.since_param' => 'since',
            'one_c.endpoints.stock.records_path' => 'items',
            'one_c.endpoints.stock.fields' => ['product_external_id' => 'tovar', 'warehouse_external_id' => 'sklad', 'quantity' => 'qoldiq'],
        ]);
    }

    private function runSync(OneCSyncType $type): IntegrationLog
    {
        return app(SyncRunner::class)->run($type, SyncTrigger::Schedule);
    }

    public function test_a_run_writes_data_logs_counts_and_keeps_the_cursor_before_a_failed_record(): void
    {
        $this->configureStock();
        $product = Product::factory()->create(['external_1c_id' => 'P-1']);
        $other = Product::factory()->create(['external_1c_id' => 'P-2']);
        $warehouse = Warehouse::factory()->create(['external_1c_id' => 'W-1']);
        StockBalance::create(['product_id' => $other->id, 'warehouse_id' => $warehouse->id, 'on_hand' => 1]);
        SyncCursor::create(['system' => '1c', 'entity' => 'stock', 'cursor' => '2026-10-19T08:00:00']);

        Http::fake(['1c.test/*' => Http::response(['items' => [
            ['tovar' => 'P-1', 'sklad' => 'W-1', 'qoldiq' => 12],
            ['tovar' => 'P-2', 'sklad' => 'W-1', 'qoldiq' => 5],
            ['tovar' => 'P-404', 'sklad' => 'W-1', 'qoldiq' => 3],
        ]])]);

        $log = $this->runSync(OneCSyncType::Stock);

        $this->assertSame(IntegrationLogStatus::Success, $log->status);
        $this->assertSame([1, 1, 1], [$log->records_created, $log->records_updated, $log->records_failed]);
        $this->assertStringContainsString('P-404', (string) $log->error);
        $this->assertSame('sync.stock', $log->operation);
        $this->assertNotNull($log->finished_at);
        $this->assertSame('12.000', StockBalance::where('product_id', $product->id)->value('on_hand'));
        $this->assertSame('5.000', StockBalance::where('product_id', $other->id)->value('on_hand'));

        // S11 finding 3: a run with a failed record (P-404) keeps a start-time cursor, so that record is fetched again.
        $cursor = SyncCursor::where('entity', 'stock')->first();
        $this->assertSame('2026-10-19T08:00:00', $cursor->cursor);
        $this->assertNull($cursor->last_error);

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer secret')
            && $request->url() === 'https://1c.test/hs/crm/stock?since=2026-10-19T08%3A00%3A00');
    }

    public function test_a_failing_run_logs_the_error_and_keeps_the_cursor(): void
    {
        $this->configureStock();
        SyncCursor::create(['system' => '1c', 'entity' => 'stock', 'cursor' => '2026-10-19T08:00:00', 'last_synced_at' => now()->subHour()]);

        Http::fake(['1c.test/*' => Http::response(['message' => 'Baza band'], 503)]);

        $log = $this->runSync(OneCSyncType::Stock);

        $this->assertSame(IntegrationLogStatus::Failed, $log->status);
        $this->assertSame(503, $log->http_status);
        $this->assertStringContainsString('Baza band', (string) $log->error);
        $this->assertSame(0, StockBalance::count());

        $cursor = SyncCursor::where('entity', 'stock')->first();
        $this->assertSame('2026-10-19T08:00:00', $cursor->cursor);
        $this->assertSame($log->error, $cursor->last_error);
        Http::assertSentCount(2);
    }

    public function test_a_type_that_is_not_configured_fails_without_calling_1c(): void
    {
        Http::fake();

        // S16: products are configured now (crm/item); prices still wait for their endpoint.
        $log = $this->runSync(OneCSyncType::Prices);

        $this->assertSame(IntegrationLogStatus::Failed, $log->status);
        $this->assertSame(__('crm.sync.errors.not_configured'), $log->error);
        $this->assertNull(SyncCursor::where('entity', 'prices')->value('cursor'));
        Http::assertNothingSent();
    }

    public function test_the_product_sync_writes_only_1c_owned_columns_restores_and_creates_with_a_slug(): void
    {
        // The original same-name mapping (before S16's crm/item fields) at the root of the reply.
        config(['one_c.endpoints.products.method' => 'GET', 'one_c.endpoints.products.path' => '/products', 'one_c.endpoints.products.records_path' => null,
            'one_c.endpoints.products.count_path' => null, 'one_c.endpoints.products.crm_flag' => false,
            'one_c.endpoints.products.fields' => array_fill_keys([...Product::ONE_C_OWNED_COLUMNS, 'deleted'], null)]);
        $existing = Product::factory()->create([
            'external_1c_id' => 'P-1', 'sku' => 'TN-1', 'name' => 'Old name', 'seo_title' => 'Kept SEO', 'slug' => 'kept-slug', 'status' => 'active',
            'saas_pricing' => ['resources' => []], 'saas_from_price' => 123000,
        ]);
        $existing->delete();

        Http::fake(['1c.test/*' => Http::response([
            ['external_1c_id' => 'P-1', 'sku' => 'TN-1', 'name' => 'New name', 'base_price' => 150000, 'seo_title' => 'From 1C', 'status' => 'archived',
                'saas_pricing' => null, 'saas_from_price' => 1],
            ['external_1c_id' => 'P-2', 'sku' => 'TN-2', 'name' => 'HP LaserJet Toner'],
        ])]);

        $log = $this->runSync(OneCSyncType::Products);

        $this->assertSame([1, 1, 0], [$log->records_created, $log->records_updated, $log->records_failed]);
        $existing = $existing->fresh();
        $this->assertFalse($existing->trashed());
        $this->assertSame('New name', $existing->name);
        $this->assertSame('150000.00', $existing->base_price);
        $this->assertSame('Kept SEO', $existing->seo_title);
        $this->assertSame('kept-slug', $existing->slug);
        $this->assertSame('active', $existing->status->value);
        $this->assertSame(['resources' => []], $existing->saas_pricing);
        $this->assertSame(123000, $existing->saas_from_price);

        $new = Product::where('sku', 'TN-2')->first();
        $this->assertSame('hp-laserjet-toner', $new->slug);
        $this->assertSame('draft', $new->status->value);
        $this->assertSame('1c', $new->source_system);
    }

    public function test_orders_are_pushed_once_accepted_and_failures_are_marked(): void
    {
        config([
            'one_c.endpoints.orders.method' => 'POST',
            'one_c.endpoints.orders.path' => '/orders',
            'one_c.endpoints.orders.response_id_path' => 'guid',
            'one_c.idempotency_header' => 'Idempotency-Key',
        ]);
        $company = Company::factory()->create(['external_1c_id' => 'K-1']);
        $good = Order::factory()->accepted()->create(['company_id' => $company->id]);
        $rejected = Order::factory()->accepted()->create();
        $draft = Order::factory()->create();

        Http::fake(function (Request $request) use ($good) {
            return $request['number'] === $good->number
                ? Http::response(['guid' => 'ORD-GUID-1', 'number' => 'ЗК-000981'])
                : Http::response(['message' => 'Kontragent topilmadi'], 422);
        });

        $log = $this->runSync(OneCSyncType::Orders);

        $this->assertSame(IntegrationLogStatus::Success, $log->status);
        $this->assertSame([1, 0, 1], [$log->records_created, $log->records_updated, $log->records_failed]);
        $this->assertSame('ORD-GUID-1', $good->fresh()->external_1c_id);
        $this->assertSame(SyncState::Synced, $good->fresh()->sync_state);
        $this->assertSame(SyncState::Failed, $rejected->fresh()->sync_state);
        $this->assertNull($draft->fresh()->sync_state);

        Http::assertSent(fn (Request $request): bool => $request['company_external_id'] === 'K-1'
            && $request->hasHeader('Idempotency-Key', "order:{$good->id}:accepted"));
        Http::assertSentCount(2);
    }

    public function test_a_company_is_created_in_1c_by_its_stir(): void
    {
        config([
            'one_c.endpoints.company_create.method' => 'POST',
            'one_c.endpoints.company_create.path' => '/kontragent',
            'one_c.endpoints.company_create.fields' => ['inn' => 'tax_id', 'naimenovanie' => 'legal_name'],
            'one_c.endpoints.company_create.response_id_path' => 'data.guid',
        ]);
        $company = Company::factory()->create(['tax_id' => '301234567', 'legal_name' => 'OOO Test', 'external_1c_id' => null]);
        $admin = User::factory()->create();

        Http::fake(['1c.test/*' => Http::response(['data' => ['guid' => 'K-77']])]);

        $log = app(SyncRunner::class)->run(OneCSyncType::CompanyCreate, SyncTrigger::Event, $admin, (string) $company->id);

        $this->assertSame('K-77', $company->fresh()->external_1c_id);
        $this->assertSame(1, $log->records_created);
        $this->assertSame((string) $company->id, $log->entity_id);
        $this->assertSame($admin->id, $log->triggered_by);
        Http::assertSent(fn (Request $request): bool => $request->data() === ['inn' => '301234567', 'naimenovanie' => 'OOO Test']);
    }

    public function test_scheduled_runs_only_fire_for_configured_types(): void
    {
        $events = collect(app(Schedule::class)->events())->keyBy('description');

        $this->assertSame('*/15 * * * *', $events['1c-sync:stock']->expression);
        $this->assertFalse($events['1c-sync:stock']->filtersPass($this->app));
        $this->assertArrayNotHasKey('1c-sync:company_create', $events->all());

        $this->configureStock();

        $this->assertTrue($events['1c-sync:stock']->filtersPass($this->app));
        $this->assertFalse($events['1c-sync:prices']->filtersPass($this->app));
        $this->assertTrue($events['1c-sync:products']->filtersPass($this->app), 'S16: products are configured (crm/item) once the connection is set.');
    }

    public function test_the_job_runs_the_sync_once_per_type(): void
    {
        $this->configureStock();
        Http::fake(['1c.test/*' => Http::response(['items' => []])]);

        RunOneCSync::dispatch(OneCSyncType::Stock, SyncTrigger::Manual);

        $this->assertSame(1, IntegrationLog::where('operation', 'sync.stock')->where('status', 'success')->count());
        $this->assertSame('stock', (new RunOneCSync(OneCSyncType::Stock))->uniqueId());
        $this->assertSame('company_create:5', (new RunOneCSync(OneCSyncType::CompanyCreate, SyncTrigger::Event, null, '5'))->uniqueId());
    }
}
