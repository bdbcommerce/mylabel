<?php

namespace Tests\Feature;

use App\Enums\IntegrationLogStatus;
use App\Enums\OneCSyncType;
use App\Enums\ProductBadge;
use App\Enums\ProductStatus;
use App\Enums\SyncTrigger;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Company;
use App\Models\IntegrationLog;
use App\Models\Product;
use App\Models\StockReservation;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\OrderWorkflow;
use App\Services\OneC\SyncRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Orders\OrderFixtures;
use Tests\TestCase;
use Throwable;

/**
 * QA probes for S16 method 1 (products from 1C, GET crm/item): secrets never leave the client, the archive / restore
 * rule through real run sequences, 1C-owned vs CRM-owned columns, and what each role sees of the main supplier.
 * Never calls the real 1C: Http::fake, or a closed local port for connection errors.
 */
class OneCProductsImportQaTest extends TestCase
{
    use OrderFixtures, RefreshDatabase;

    private string $body = '';

    private int $status = 200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        config(['one_c.base_url' => 'https://1c.test/demo/hs', 'one_c.token' => 'crmuser:S3cret-Pass', 'one_c.auth_style' => 'basic', 'one_c.retries' => 0, 'one_c.retry_sleep_ms' => 0]);
    }

    private function fake(): void
    {
        Http::fake(['1c.test/*' => fn () => Http::response($this->body, $this->status, ['Content-Type' => 'application/json'])]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function item(string $id, int|string $code, array $overrides = []): array
    {
        return array_merge(['id' => $id, 'code' => $code, 'name' => "Mahsulot {$code}", 'mxik' => '04811001013000000', 'barcode' => '', 'crm' => 1, 'unit' => 'шт',
            'company_id' => '', 'category_id' => 6, 'package_code' => '1', 'acc_code' => 'A', 'acc_name' => 'N', 'short_name' => 'S', 'description' => 'from 1C'], $overrides);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function sync(array $items, ?int $count = null): IntegrationLog
    {
        $this->body = "\xEF\xBB\xBF".json_encode(['count' => $count ?? count($items), 'data' => $items], JSON_UNESCAPED_UNICODE);

        return app(SyncRunner::class)->run(OneCSyncType::Products, SyncTrigger::Manual);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function items(int $n): array
    {
        return array_map(fn (int $i): array => self::item("id-{$i}", 1000 + $i), range(1, $n));
    }

    public function test_no_secret_reaches_the_log_the_run_row_the_probe_or_the_sync_page(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.' '.json_encode($event->context);
        });

        $cases = [
            'bearer, closed port' => ['http://127.0.0.1:1/demo/hs', 'Tok3n-S3cret-Value', 'bearer', ['Tok3n-S3cret-Value']],
            'basic, closed port' => ['http://127.0.0.1:1/demo/hs', 'crmuser:S3cret-Pass', 'basic', ['S3cret-Pass', 'crmuser']],
            'query, closed port' => ['http://127.0.0.1:1/demo/hs', 'Tok3n-S3cret-Query', 'query', ['Tok3n-S3cret-Query']],
            'credentials in the base url' => ['http://urluser:UrlS3cret@127.0.0.1:1/demo/hs', 'crmuser:S3cret-Pass', 'basic', ['UrlS3cret', 'urluser', 'S3cret-Pass']],
        ];

        foreach ($cases as $label => [$url, $token, $style, $secrets]) {
            config(['one_c.base_url' => $url, 'one_c.token' => $token, 'one_c.auth_style' => $style]);
            $seen = '';

            try {
                $log = app(SyncRunner::class)->run(OneCSyncType::Products, SyncTrigger::Manual);
                $this->assertSame(IntegrationLogStatus::Failed, $log->status, $label);
                $seen .= json_encode($log->fresh()->getAttributes(), JSON_UNESCAPED_UNICODE);
            } catch (Throwable $exception) {
                $seen .= $exception->getMessage();
            }

            Artisan::call('one-c:probe', ['type' => 'products']);
            $seen .= Artisan::output();
            $seen .= $this->actingAs($this->admin)->get(route('crm.sync-1c'))->getContent();
            $seen .= json_encode(IntegrationLog::query()->get()->map->getAttributes(), JSON_UNESCAPED_UNICODE);
            $seen .= implode("\n", $logged);

            foreach ($secrets as $secret) {
                $this->assertStringNotContainsString($secret, $seen, "{$label}: \"{$secret}\" leaked.");
            }
        }

        // A 401 and a 500 from the service: the same, and nothing is archived by a failed run.
        Product::factory()->count(5)->create(['external_1c_id' => fn () => 'x-'.fake()->unique()->numerify('####'), 'status' => ProductStatus::Active]);
        config(['one_c.base_url' => 'https://1c.test/demo/hs', 'one_c.token' => 'crmuser:S3cret-Pass', 'one_c.auth_style' => 'basic']);
        $this->fake();

        foreach ([401, 500] as $status) {
            $this->status = $status;
            $this->body = json_encode(['message' => 'Access denied']);
            $log = app(SyncRunner::class)->run(OneCSyncType::Products, SyncTrigger::Manual);
            $this->assertSame(IntegrationLogStatus::Failed, $log->status);
            $this->assertStringNotContainsString('S3cret-Pass', json_encode($log->fresh()->getAttributes()));
            $this->assertSame(0, Product::query()->whereNotNull('missing_since')->count(), "HTTP {$status} archives nothing.");
        }
    }

    public function test_archive_and_restore_through_a_run_sequence_with_the_boundaries(): void
    {
        $this->fake();
        $all = self::items(30);
        $this->assertSame(30, $this->sync($all)->records_created);
        Product::query()->whereIn('external_1c_id', ['id-1', 'id-2'])->update(['status' => ProductStatus::Active->value]);
        Product::query()->where('external_1c_id', 'id-30')->update(['status' => ProductStatus::Archived->value]);
        $handMade = Product::factory()->create(['external_1c_id' => null, 'status' => ProductStatus::Active]);
        $deleted = Product::query()->where('external_1c_id', 'id-29')->sole();
        $deleted->delete();

        // 4 of the 29 live 1C products missing (13,8 %) → the safety stop: nothing archived, a warning.
        $log = $this->sync(array_slice($all, 4, 24));
        $this->assertSame(0, Product::query()->whereNotNull('missing_since')->count());
        $this->assertNotEmpty($log->response['warnings'] ?? []);

        // 3 of 30 missing = exactly 10 % → archived (id-1 active, id-2 active, id-3 draft). id-29 stays soft-deleted,
        // id-30 stays staff-archived, the hand-made product is untouched.
        $without = array_values(array_filter($all, fn (array $item): bool => ! in_array($item['id'], ['id-1', 'id-2', 'id-3', 'id-29', 'id-30'], true)));
        $deleted->restore();
        $this->sync([...$without, self::item('id-29', 1029), self::item('id-30', 1030)]);
        $missing = Product::query()->whereNotNull('missing_since')->orderBy('id')->get();
        $this->assertSame(['id-1', 'id-2', 'id-3'], $missing->pluck('external_1c_id')->all());
        $this->assertSame(['active', 'active', 'draft'], $missing->pluck('status_before_missing')->all());
        $this->assertSame([ProductStatus::Archived], $missing->pluck('status')->unique()->all());
        $this->assertSame(ProductStatus::Active, $handMade->fresh()->status);
        $this->assertNull(Product::query()->where('external_1c_id', 'id-30')->sole()->missing_since);

        // A second run of the same short list changes nothing.
        $log = $this->sync([...$without, self::item('id-29', 1029), self::item('id-30', 1030)]);
        $this->assertSame([0, 0], [$log->records_created, $log->records_updated]);
        $this->assertSame(3, Product::query()->whereNotNull('missing_since')->count());

        // Back in the list: each gets its own status back; the staff-archived one stays archived.
        $this->sync($all);
        $this->assertSame(0, Product::query()->whereNotNull('missing_since')->count());
        $this->assertSame(['active', 'active', 'draft'], Product::query()->whereIn('external_1c_id', ['id-1', 'id-2', 'id-3'])->orderBy('id')->get()->map(fn (Product $p): string => $p->status->value)->all());
        $this->assertSame(ProductStatus::Archived, Product::query()->where('external_1c_id', 'id-30')->sole()->status);

        // The crm flag turned off, then on again.
        $off = $all;
        $off[0]['crm'] = 0;
        $this->sync($off);
        $first = Product::query()->where('external_1c_id', 'id-1')->sole();
        $this->assertSame([ProductStatus::Archived, 'active'], [$first->status, $first->status_before_missing]);
        $this->sync($all);
        $this->assertSame(ProductStatus::Active, $first->fresh()->status);

        // A count that does not match, and an empty list: nothing archived.
        $this->sync(array_slice($all, 0, 29), 30);
        $this->assertSame(0, Product::query()->whereNotNull('missing_since')->count());
        $this->sync([]);
        $this->assertSame(0, Product::query()->whereNotNull('missing_since')->count());
    }

    public function test_an_archived_product_on_documents_and_in_the_shop(): void
    {
        $this->fake();
        $category = Category::factory()->create();
        $this->printer->forceFill(['external_1c_id' => 'printer-1', 'status' => ProductStatus::Active, 'category_id' => $category->id])->save();
        $others = self::items(20);
        $with = [...$others, self::item('printer-1', $this->printer->sku, ['name' => $this->printer->name])];
        $this->sync($with);
        $this->assertSame(ProductStatus::Active, $this->printer->fresh()->status);
        $this->get(route('shop.product', $this->printer->fresh()))->assertOk();

        $order = app(OrderWorkflow::class)->accept($this->newOrder($this->annualClient, [[$this->printer, 2]]), $this->operator);
        $draftOrder = $this->newOrder($this->annualClient, [[$this->printer, 1]]);
        $offer = app(OfferWorkflow::class)->create($this->salesManager, [
            'company_id' => $this->annualClient->id, 'contact_user_id' => $this->contact->id, 'valid_until' => now()->addDays(14)->toDateString(),
            'language' => 'uz', 'offer_template_id' => null, 'price_type_id' => $this->priceType->id, 'notes' => null,
        ], [['product_id' => $this->printer->id, 'qty' => 1]]);
        $reservations = StockReservation::query()->get()->map->getAttributes()->all();
        $this->assertNotSame([], $reservations);

        // 1 of 21 missing (4,8 %): archived by the sync.
        $this->sync($others);
        $printer = $this->printer->fresh();
        $this->assertSame([ProductStatus::Archived, 'active'], [$printer->status, $printer->status_before_missing]);
        $this->assertSame('archived', Product::unavailableReason($printer));
        $this->assertSame($reservations, StockReservation::query()->get()->map->getAttributes()->all(), 'Reservations untouched.');
        $this->get(route('shop.product', $printer))->assertNotFound();
        $this->get(route('shop.search', ['q' => $printer->name]))->assertOk()->assertDontSee(route('shop.product', $printer), false);

        foreach ([route('crm.orders.show', $order), route('crm.orders.edit', $draftOrder), route('crm.offers.edit', $offer), route('crm.products.show', $printer)] as $url) {
            $this->actingAs($this->admin)->followingRedirects()->get($url)->assertOk();
        }

        // Back in the list: active and in the shop again.
        $this->sync($with);
        $this->assertSame(ProductStatus::Active, $this->printer->fresh()->status);
        $this->get(route('shop.product', $this->printer->fresh()))->assertOk();
    }

    public function test_a_second_import_never_overwrites_crm_owned_columns_or_absent_1c_fields(): void
    {
        $this->fake();
        $category = Category::factory()->create();
        $brand = Brand::factory()->create();
        $this->sync([self::item('own-1', 5001)]);
        $product = Product::query()->where('external_1c_id', 'own-1')->sole();
        $product->forceFill([
            'category_id' => $category->id, 'brand_id' => $brand->id, 'status' => ProductStatus::Active, 'description' => '<p>CRM matni</p>',
            'seo_title' => 'CRM sarlavha', 'seo_description' => 'CRM tavsif', 'badge' => ProductBadge::Hit, 'slug' => 'crm-slug', 'warranty_months' => 24,
            'translations' => ['ru' => ['seo_title' => 'CRM заголовок']], 'base_price' => 990_000, 'vat_rate' => 0, 'weight' => 2.5,
        ])->save();
        $before = collect($product->fresh()->getAttributes())->except(['name', 'short_name', 'unit', 'synced_at', 'updated_at'])->all();

        $log = $this->sync([self::item('own-1', 5001, ['name' => 'Yangi nom 1C', 'short_name' => 'Qisqa', 'unit' => 'рул', 'category_id' => 99, 'description' => 'changed in 1C'])]);
        $this->assertSame(1, $log->records_updated);
        $after = $product->fresh();
        $this->assertSame(['Yangi nom 1C', 'Qisqa', 'roll'], [$after->name, $after->short_name, $after->unit]);
        $this->assertSame($before, collect($after->getAttributes())->except(['name', 'short_name', 'unit', 'synced_at', 'updated_at'])->all());
    }

    public function test_what_each_role_sees_of_the_main_supplier_on_the_product_page(): void
    {
        $product = Product::factory()->create(['external_1c_id' => 'sup-p', 'main_supplier_external_id' => 'c-1']);
        $show = function (Company $company) use ($product): array {
            $product->forceFill(['main_supplier_id' => $company->id])->save();
            $seen = [];

            foreach (['admin' => $this->admin, 'operator' => $this->operator, 'sales' => $this->salesManager] as $role => $user) {
                $html = $this->actingAs($user)->get(route('crm.products.show', $product))->assertOk()->getContent();
                $seen[$role] = match (true) {
                    str_contains($html, 'data-main-supplier-link') => 'link',
                    str_contains($html, 'data-main-supplier-text') => 'name',
                    str_contains($html, $company->displayName()) => 'LEAK',
                    default => 'nothing',
                };
            }

            return $seen;
        };

        $this->assertSame(['admin' => 'link', 'operator' => 'name', 'sales' => 'name'], $show(Company::factory()->supplier()->create(['legal_name' => 'Faqat Taʼminotchi QA MChJ'])));
        $this->assertSame(['admin' => 'link', 'operator' => 'nothing', 'sales' => 'nothing'], $show(Company::factory()->investorOnly()->create(['legal_name' => 'Yashirin Investor QA'])));
        $this->assertSame('link', $show(Company::factory()->client()->blocked()->create(['legal_name' => 'Bloklangan QA MChJ']))['admin']);
    }

    /**
     * Fix round after the first QA pass: (a) a record with no crm key is not for the CRM; (b) a status staff changed
     * while the product was missing is kept on restore; (c) a run with warnings and nothing failed reads "with warnings".
     */
    public function test_retest_no_crm_key_staff_status_kept_on_restore_and_the_warning_badge(): void
    {
        $this->fake();
        $all = self::items(20);
        $this->sync($all);
        Product::query()->where('external_1c_id', 'id-1')->update(['status' => ProductStatus::Active->value]);

        // (a) no crm key: a new record is never created, an existing product is archived like a missing one.
        $noKey = $all;
        unset($noKey[0]['crm']);
        $fresh = self::item('id-new', 7777);
        unset($fresh['crm']);
        $log = $this->sync([...$noKey, $fresh]);
        $this->assertFalse(Product::withTrashed()->where('external_1c_id', 'id-new')->exists());
        $first = Product::query()->where('external_1c_id', 'id-1')->sole();
        $this->assertSame([ProductStatus::Archived, 'active'], [$first->status, $first->status_before_missing]);
        $this->assertSame(0, $log->records_created);

        // (b) staff set it to draft while it was missing; back in the list it stays draft, the markers are cleared.
        $first->forceFill(['status' => ProductStatus::Draft])->save();
        $this->sync($all);
        $first->refresh();
        $this->assertSame([ProductStatus::Draft, null, null], [$first->status, $first->missing_since, $first->status_before_missing]);

        // Untouched by staff: the old status still comes back.
        $second = Product::query()->where('external_1c_id', 'id-2')->sole();
        $second->forceFill(['status' => ProductStatus::Active])->save();
        $this->sync(array_values(array_filter($all, fn (array $item): bool => $item['id'] !== 'id-2')));
        $this->assertSame(ProductStatus::Archived, $second->fresh()->status);
        $this->sync($all);
        $this->assertSame(ProductStatus::Active, $second->fresh()->status);

        // (c) a warning and nothing failed: "with warnings", not "with errors"; a clean run stays OK.
        $odd = $all;
        $odd[3]['unit'] = 'бут';
        $log = $this->sync($odd);
        $this->assertSame(0, $log->records_failed);
        $this->assertNotEmpty($log->response['warnings'] ?? []);
        $page = $this->actingAs($this->admin)->get(route('crm.sync-1c'))->assertOk();
        $page->assertSee(__('crm.sync.result.warnings'))->assertDontSee(__('crm.sync.result.partial'));
    }
}
