<?php

namespace Tests\Feature;

use App\Enums\IntegrationLogStatus;
use App\Enums\OneCSyncType;
use App\Enums\ProductStatus;
use App\Enums\SyncTrigger;
use App\Models\Category;
use App\Models\Company;
use App\Models\IntegrationLog;
use App\Models\Product;
use App\Models\User;
use App\Services\OneC\SyncRunner;
use App\Services\Pricing\PriceResolver;
use App\Services\Products\ProductEditor;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * S16 method 1 (user 2026-11-16 / 2026-12-06): products from GET crm/item in the demo base's real shape — a
 * { count, data[] } reply that may start with a BOM, numeric codes, empty barcodes, the crm flag, the five new 1C
 * columns, the main supplier, units mapped to the CRM's codes, items missing from the full list archived and
 * restored, and the safety stop. Never calls the real 1C (Http::fake).
 */
class OneCProductsImportTest extends TestCase
{
    use RefreshDatabase;

    private const SUPPLIER = '6905fd3a-2b4d-11ed-80de-9b79bf351491';

    /**
     * The reply the fake 1C sends now (Http::fake stubs stack, so one closure reads the current body).
     */
    private string $body = '';

    protected function setUp(): void
    {
        parent::setUp();
        config(['one_c.base_url' => 'https://1c.test/demo/hs', 'one_c.token' => 'crmuser:S3cret-Pass', 'one_c.auth_style' => 'basic', 'one_c.retries' => 0, 'one_c.retry_sleep_ms' => 0]);
        Http::fake(['1c.test/*' => fn () => Http::response($this->body, 200, ['Content-Type' => 'application/json'])]);
    }

    /**
     * One item as the demo base sends it.
     *
     * @return array<string, mixed>
     */
    private static function item(string $id, int $code, array $overrides = []): array
    {
        return array_merge([
            'id' => $id, 'code' => $code, 'name' => "TR 80x60 b/v {$code}", 'mxik' => '04811001013000000', 'barcode' => '', 'crm' => 1, 'unit' => 'шт',
            'company_id' => self::SUPPLIER, 'category_id' => 6, 'package_code' => '1477266', 'acc_code' => '00-00000021',
            'acc_name' => 'Термо бумага "THERMAL Paper KT 48 F20" размер 80мм*60метров б/в', 'short_name' => 'Чековая лента 80ммх60метров б/в', 'description' => 'from 1C',
        ], $overrides);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function reply(array $items, ?int $count = null): void
    {
        $this->body = "\xEF\xBB\xBF".json_encode(['count' => $count ?? count($items), 'data' => $items], JSON_UNESCAPED_UNICODE);
    }

    private function sync(): IntegrationLog
    {
        return app(SyncRunner::class)->run(OneCSyncType::Products, SyncTrigger::Manual);
    }

    public function test_the_real_reply_shape_creates_products_with_the_new_columns_and_basic_auth(): void
    {
        $supplier = Company::factory()->supplier()->create(['external_1c_id' => self::SUPPLIER]);
        $priced = Product::factory()->create(['external_1c_id' => 'old-1', 'sku' => '200', 'base_price' => 150_000, 'vat_rate' => 12, 'weight' => 1.5, 'status' => ProductStatus::Active]);
        $this->reply([
            self::item('e1d23647-3fd7-11e9-8058-0021cc43e266', 113),
            self::item('old-1', 200, ['name' => 'Renamed in 1C', 'unit' => 'рул.', 'barcode' => '4780000000017']),
            self::item('not-for-crm', 300, ['crm' => 0]),
            self::item('odd-unit', 400, ['unit' => 'бут', 'company_id' => 'unknown-company', 'acc_code' => '']),
        ]);

        $log = $this->sync();

        $this->assertSame(IntegrationLogStatus::Success, $log->status, (string) $log->error);
        $this->assertSame([2, 1, 0], [$log->records_created, $log->records_updated, $log->records_failed]);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://1c.test/demo/hs/crm/item' && $request->hasHeader('Authorization', 'Basic '.base64_encode('crmuser:S3cret-Pass')));

        $new = Product::where('external_1c_id', 'e1d23647-3fd7-11e9-8058-0021cc43e266')->sole();
        $this->assertSame('113', $new->sku);
        $this->assertSame('04811001013000000', $new->class_code, 'Leading zeros kept.');
        $this->assertSame(['1477266', '00-00000021', 'Чековая лента 80ммх60метров б/в'], [$new->package_code, $new->acc_code, $new->short_name]);
        $this->assertStringStartsWith('Термо бумага', $new->acc_name);
        $this->assertNull($new->barcode, 'An empty barcode is null.');
        $this->assertSame('pcs', $new->unit);
        $this->assertSame(self::SUPPLIER, $new->main_supplier_external_id);
        $this->assertTrue($new->mainSupplier->is($supplier));
        $this->assertFalse($supplier->fresh()->is_client && ! $supplier->is_client, 'Company flags untouched.');
        $this->assertNull($new->category_id, '1C category_id is ignored.');
        $this->assertNull($new->description, '1C description is ignored.');
        $this->assertSame(ProductStatus::Draft, $new->status);
        $this->assertSame(['0.00', '12.00'], [$new->base_price, $new->vat_rate], 'Defaults: no price until a price arrives.');

        $priced->refresh();
        $this->assertSame(['Renamed in 1C', 'roll', '4780000000017'], [$priced->name, $priced->unit, $priced->barcode]);
        $this->assertSame(['150000.00', '12.00', '1.500'], [$priced->base_price, $priced->vat_rate, $priced->weight], 'Fields 1C did not send are untouched.');

        $this->assertFalse(Product::where('external_1c_id', 'not-for-crm')->exists());
        $odd = Product::where('external_1c_id', 'odd-unit')->sole();
        $this->assertSame('бут', $odd->unit, 'An unknown unit is stored as sent.');
        $this->assertNull($odd->acc_code);
        $this->assertNull($odd->main_supplier_id);
        $this->assertSame('unknown-company', $odd->main_supplier_external_id);
        $this->assertSame(['skipped_flag' => 1], $log->response['counts']);
        $this->assertSame([['code' => 'products.unknown_unit', 'params' => ['unit' => 'бут', 'count' => 1]]], $log->response['warnings']);
    }

    public function test_the_main_supplier_is_linked_later_by_the_companies_import_and_never_creates_a_company(): void
    {
        $this->reply([self::item('p-1', 1)]);
        $this->sync();
        $product = Product::sole();
        $this->assertNull($product->main_supplier_id);
        $this->assertSame(0, Company::count());

        $company = Company::factory()->supplier()->create(['external_1c_id' => self::SUPPLIER]);
        config(['one_c.endpoints.companies.method' => 'GET', 'one_c.endpoints.companies.path' => 'crm/company', 'one_c.endpoints.companies.records_path' => 'data']);
        $this->body = (string) json_encode(['count' => 0, 'data' => []]);
        app(SyncRunner::class)->run(OneCSyncType::Companies, SyncTrigger::Manual);

        $this->assertTrue($product->fresh()->mainSupplier->is($company));
        $this->assertSame(1, Company::count());
    }

    public function test_missing_items_are_archived_and_restored_staff_archived_and_hand_made_products_are_untouched(): void
    {
        // 25 products: 2 missing = 8 %, under the 10 % safety stop.
        $items = collect(range(1, 25))->map(fn (int $code): array => self::item("p-{$code}", $code))->all();
        $this->reply($items);
        $this->sync();
        Product::where('external_1c_id', 'p-1')->update(['status' => ProductStatus::Active->value]);
        $staffArchived = Product::where('external_1c_id', 'p-2')->sole();
        $staffArchived->update(['status' => ProductStatus::Archived]);
        $handMade = Product::factory()->create(['external_1c_id' => null, 'sku' => 'HAND-1', 'status' => ProductStatus::Active]);

        // p-1 drops out of the list, p-3 turns its crm flag off, p-2 (staff archived) is missing too.
        $this->reply(collect($items)->reject(fn (array $item): bool => in_array($item['id'], ['p-1', 'p-2'], true))
            ->map(fn (array $item): array => $item['id'] === 'p-3' ? ['crm' => 0] + $item : $item)->values()->all());
        $log = $this->sync();

        $missing = Product::where('external_1c_id', 'p-1')->sole();
        $this->assertSame(ProductStatus::Archived, $missing->status);
        $this->assertSame('active', $missing->status_before_missing);
        $this->assertNotNull($missing->missing_since);
        $this->assertSame(ProductStatus::Archived, Product::where('external_1c_id', 'p-3')->sole()->status, 'crm flag off archives it.');
        $this->assertNull($staffArchived->fresh()->missing_since, 'Staff-archived: not the sync\'s.');
        $this->assertSame(ProductStatus::Active, $handMade->fresh()->status);
        $this->assertSame(2, $log->response['counts']['archived']);

        $this->reply($items);
        $log = $this->sync();
        $this->assertSame(ProductStatus::Active, $missing->fresh()->status, 'Back with its previous status.');
        $this->assertNull($missing->fresh()->missing_since);
        $this->assertSame(ProductStatus::Draft, Product::where('external_1c_id', 'p-3')->sole()->status);
        $this->assertSame(ProductStatus::Archived, $staffArchived->fresh()->status, 'The sync never restores a staff archive.');
        $this->assertSame(2, $log->response['counts']['restored']);
    }

    public function test_the_safety_stop_and_an_incomplete_reply_archive_nothing_but_keep_importing(): void
    {
        $items = collect(range(1, 20))->map(fn (int $code): array => self::item("p-{$code}", $code))->all();
        $this->reply($items);
        $this->sync();

        // 3 of 20 missing = 15 % > 10 %: nothing archived, a warning, the new one still created.
        $this->reply([...array_slice($items, 3), self::item('p-new', 99)]);
        $log = $this->sync();
        $this->assertSame(0, Product::where('status', ProductStatus::Archived->value)->count());
        $this->assertTrue(Product::where('external_1c_id', 'p-new')->exists());
        $this->assertSame([['code' => 'products.safety_stop', 'params' => ['count' => 3, 'total' => 21, 'pct' => 10]]], $log->response['warnings']);

        // count ≠ records: nothing archived either.
        $this->reply(array_slice($items, 1), count: 25);
        $log = $this->sync();
        $this->assertSame(0, Product::where('status', ProductStatus::Archived->value)->count());
        $this->assertSame([['code' => 'products.incomplete', 'params' => ['count' => 25, 'records' => 19]]], $log->response['warnings']);

        // An empty list: nothing archived.
        $this->reply([]);
        $log = $this->sync();
        $this->assertSame(0, Product::where('status', ProductStatus::Archived->value)->count());
        $this->assertSame([['code' => 'products.incomplete', 'params' => ['count' => 0, 'records' => 0]]], $log->response['warnings']);
    }

    public function test_one_bad_record_fails_alone_and_is_not_archived(): void
    {
        $items = collect(range(1, 12))->map(fn (int $code): array => self::item("p-{$code}", $code))->all();
        $this->reply($items);
        $this->sync();

        $items[0]['code'] = null;
        $this->reply($items);
        $log = $this->sync();

        $this->assertSame(1, $log->records_failed);
        $this->assertStringContainsString('p-1', (string) $log->error);
        $this->assertSame(0, Product::where('status', ProductStatus::Archived->value)->count(), 'In the reply: never archived.');
        $this->assertSame(12, Product::count());
    }

    public function test_the_editor_refuses_the_new_1c_columns(): void
    {
        $product = Product::factory()->create(['external_1c_id' => 'p-1', 'class_code' => '0481']);

        foreach (['class_code', 'package_code', 'acc_code', 'acc_name', 'short_name', 'main_supplier_external_id', 'main_supplier_id'] as $column) {
            $this->assertContains($column, Product::ONE_C_OWNED_COLUMNS);
        }

        $this->expectException(InvalidArgumentException::class);
        $method = new \ReflectionMethod(ProductEditor::class, 'refuseOneCChanges');
        $product->class_code = '999';
        $method->invoke(app(ProductEditor::class), $product);
    }

    public function test_the_product_page_shows_the_1c_columns_and_the_supplier_by_policy(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $supplier = Company::factory()->supplier()->create(['external_1c_id' => self::SUPPLIER, 'legal_name' => 'Termo Paper MChJ', 'short_name' => 'Termo Paper']);
        $product = Product::factory()->create([
            'external_1c_id' => 'p-1', 'class_code' => '04811001013000000', 'acc_name' => 'Термо бумага', 'short_name' => 'Чековая лента',
            'main_supplier_external_id' => self::SUPPLIER, 'main_supplier_id' => $supplier->id, 'category_id' => Category::factory(),
        ]);

        $admin = User::factory()->create()->assignRole('admin');
        $this->actingAs($admin)->get(route('crm.products.show', $product))->assertOk()
            ->assertSee('04811001013000000')->assertSee('Чековая лента')->assertSee('data-main-supplier-link', false)->assertSee($supplier->displayName());

        // A sales manager has no suppliers.view: the name as text, no link.
        $sales = User::factory()->create()->assignRole('sales-manager');
        $this->actingAs($sales)->get(route('crm.products.show', $product))->assertOk()
            ->assertDontSee('data-main-supplier-link', false)->assertSee('data-main-supplier-text', false);

        // An investor-only company stays hidden from a user without investments.view.
        $supplier->forceFill(['is_supplier' => false, 'is_client' => false, 'is_transport' => false, 'is_other' => false, 'is_investor' => true])->save();
        $this->assertTrue($supplier->fresh()->isInvestorOnly());
        $this->actingAs($sales)->get(route('crm.products.show', $product))->assertOk()->assertDontSee($supplier->displayName());

        $product->update(['main_supplier_id' => null]);
        $this->actingAs($admin)->get(route('crm.products.show', $product))->assertSee(__('products.one_c.supplier_unmatched'));
    }

    /**
     * Point 4 finding: a product 1C sends without a price gets base_price 0 (VAT 12): the shop shows "Price on request";
     * the CRM's price resolver would quote it at 0 (source base) if staff put it on an offer.
     */
    public function test_a_new_product_without_a_price_is_price_on_request_in_the_shop_and_zero_in_the_crm(): void
    {
        $this->reply([self::item('p-1', 1)]);
        $this->sync();
        $product = Product::sole();
        $product->forceFill(['status' => ProductStatus::Active, 'category_id' => Category::factory()->create(['is_active' => true])->id])->save();

        $this->get(route('shop.product', $product))->assertOk()->assertSee(__('shop.price.on_request'));

        $resolved = app(PriceResolver::class)->resolve(Company::factory()->client()->create(['price_type_id' => null]), $product, 1);
        $this->assertSame(0.0, (float) $resolved->unitPrice);
        $this->assertSame('base', $resolved->source->value);
    }

    /**
     * QA lows: a record with no crm field is not for the CRM; a status staff set while the product was "missing" is kept.
     */
    public function test_no_crm_field_is_skipped_and_a_status_staff_changed_while_missing_is_kept(): void
    {
        $items = collect(range(1, 25))->map(fn (int $code): array => self::item("p-{$code}", $code))->all();
        $this->reply([...$items, array_diff_key(self::item('no-flag', 99), ['crm' => true])]);
        $log = $this->sync();
        $this->assertFalse(Product::where('external_1c_id', 'no-flag')->exists());
        $this->assertSame(1, $log->response['counts']['skipped_flag']);

        Product::where('external_1c_id', 'p-1')->update(['status' => ProductStatus::Active->value]);
        $this->reply(array_slice($items, 1));
        $this->sync();
        $product = Product::where('external_1c_id', 'p-1')->sole();
        $this->assertSame(ProductStatus::Archived, $product->status);

        // Staff put it back to draft while it was missing: 1C sending it again keeps draft, only the markers go.
        $product->update(['status' => ProductStatus::Draft]);
        $this->reply($items);
        $log = $this->sync();
        $product->refresh();
        $this->assertSame(ProductStatus::Draft, $product->status);
        $this->assertNull($product->missing_since);
        $this->assertNull($product->status_before_missing);
        $this->assertArrayNotHasKey('restored', (array) ($log->response['counts'] ?? []));
    }

    public function test_the_sync_page_shows_the_products_counts_and_warnings(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $this->reply([self::item('p-1', 1, ['unit' => 'бут']), self::item('p-2', 2, ['crm' => 0])]);
        $this->sync();

        $this->actingAs(User::factory()->create()->assignRole('admin'))->get(route('crm.sync-1c'))->assertOk()
            ->assertSee('data-sync-product-counts', false)
            ->assertSee(__('crm.sync.result.warnings'))->assertDontSee(__('crm.sync.result.partial'))
            ->assertSee(__('crm.sync.products.counts', ['archived' => 0, 'restored' => 0, 'skipped_flag' => 1]))
            ->assertSee(__('crm.sync.products.unknown_unit', ['unit' => 'бут', 'count' => 1]))
            ->assertDontSee('S3cret-Pass');
    }

    public function test_the_probe_shows_the_mapping_saves_nothing_and_prints_no_secret(): void
    {
        $this->reply([self::item('p-1', 113), self::item('p-2', 114, ['crm' => 0, 'unit' => 'бут'])]);

        $this->artisan('one-c:probe', ['type' => 'products', '--limit' => 1])
            ->expectsOutputToContain('GET https://1c.test/demo/hs/crm/item')
            ->expectsOutputToContain('Records received: 2, reply count: 2 (matches)')
            ->expectsOutputToContain('Skipped by the crm flag (crm ≠ 1): 1')
            ->expectsOutputToContain('Unknown units: бут (1)')
            ->expectsOutputToContain('category_id')
            ->doesntExpectOutputToContain('S3cret-Pass')
            ->doesntExpectOutputToContain('crmuser')
            ->assertSuccessful();

        $this->assertSame(0, Product::count());
        $this->assertSame(0, IntegrationLog::count());
    }
}
