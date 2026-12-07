<?php

namespace Tests\Feature;

use App\Enums\AddressType;
use App\Enums\ContractType;
use App\Enums\DocumentHistoryEvent;
use App\Enums\OfferSource;
use App\Enums\OneCSyncType;
use App\Enums\RegistrationStatus;
use App\Enums\SyncState;
use App\Enums\SyncTrigger;
use App\Jobs\PushOfferToOneC;
use App\Models\Company;
use App\Models\IntegrationLog;
use App\Models\Offer;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\OneC\CompanyConflicts;
use App\Services\OneC\SyncRunner;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * S16 method 2 (user 2026-12-06): companies from GET crm/company in the demo base's real shape — { count, data[] }
 * with a BOM; id, code, name (stars kept), fullName, one_time, stir (empty, 9 or 14 digits), mob, address. Every
 * imported company is a buyer; STIR links an existing company; conflicts are skipped with warnings. Http::fake only.
 */
class OneCCompaniesImportTest extends TestCase
{
    use RefreshDatabase;

    private string $body = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        config(['one_c.base_url' => 'https://1c.test/demo/hs', 'one_c.token' => 'crm:S3cret-Pass', 'one_c.auth_style' => 'basic', 'one_c.retries' => 0, 'one_c.retry_sleep_ms' => 0]);
        Http::fake(['1c.test/*' => fn () => Http::response($this->body, 200, ['Content-Type' => 'application/json'])]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function company(string $id, array $overrides = []): array
    {
        return array_merge(['id' => $id, 'code' => 1047, 'name' => '***Furqat Pos ', 'fullName' => 'Furqat Pos ', 'one_time' => false, 'stir' => '', 'mob' => '', 'address' => ''], $overrides);
    }

    /**
     * @param  list<array<string, mixed>>  $records
     */
    private function reply(array $records): void
    {
        $this->body = "\xEF\xBB\xBF".json_encode(['count' => count($records), 'data' => $records], JSON_UNESCAPED_UNICODE);
    }

    private function sync(): IntegrationLog
    {
        return app(SyncRunner::class)->run(OneCSyncType::Companies, SyncTrigger::Manual);
    }

    public function test_the_real_reply_creates_buyers_with_names_as_sent_and_the_contract_type(): void
    {
        $this->reply([
            self::company('c-1'),
            self::company('c-2', ['name' => ' Toshkent Savdo ', 'fullName' => '"TOSHKENT SAVDO" MChJ', 'one_time' => true, 'stir' => '305123456', 'mob' => '+998 90 123-45-67', 'address' => 'Toshkent sh., Chilonzor 5']),
            self::company('c-3', ['name' => 'Aliyev Akmal', 'fullName' => 'Aliyev Akmal Rustamovich', 'stir' => '31204857610023', 'mob' => '901234567']),
        ]);

        $log = $this->sync();

        $this->assertSame(3, $log->records_created);
        $pos = Company::where('external_1c_id', 'c-1')->sole();
        $this->assertSame('***Furqat Pos', $pos->short_name, 'stars kept, outer spaces trimmed');
        $this->assertSame('Furqat Pos', $pos->legal_name);
        $this->assertNull($pos->tax_id);
        $this->assertTrue($pos->is_client);
        $this->assertFalse((bool) $pos->is_supplier);
        $this->assertSame(RegistrationStatus::Approved, $pos->registration_status);
        $this->assertNull($pos->manager_id);
        $this->assertNull($pos->price_type_id);
        $this->assertSame(ContractType::Annual, $pos->contract_type);
        $this->assertSame(0, $pos->contacts()->count());

        $savdo = Company::where('external_1c_id', 'c-2')->sole();
        $this->assertSame(ContractType::PerOrder, $savdo->contract_type);
        $this->assertSame('305123456', $savdo->tax_id);
        $this->assertSame('998901234567', $savdo->phone);
        $this->assertSame('Toshkent sh., Chilonzor 5', $savdo->addresses()->where('type', AddressType::Legal->value)->sole()->address);

        $person = Company::where('external_1c_id', 'c-3')->sole();
        $this->assertSame('31204857610023', $person->tax_id, '14-digit PINFL');
        $this->assertSame('998901234567', $person->phone);
    }

    public function test_a_stir_match_links_the_existing_company_and_keeps_crm_owned_values(): void
    {
        $manager = User::factory()->create()->assignRole('sales-manager');
        $existing = Company::factory()->create(['tax_id' => '305000111', 'external_1c_id' => null, 'manager_id' => $manager->id, 'contract_type' => ContractType::Annual, 'phone' => null, 'credit_limit' => 5_000_000, 'is_client' => false, 'is_supplier' => true]);
        $this->reply([self::company('c-9', ['stir' => '305000111', 'one_time' => true, 'mob' => '712004545', 'name' => 'Kanc', 'fullName' => 'Kanc MChJ'])]);

        $log = $this->sync();

        $existing->refresh();
        $this->assertSame('c-9', $existing->external_1c_id);
        $this->assertSame(1, Company::count(), 'linked, not duplicated');
        $this->assertSame(1, $log->response['counts']['linked']);
        $this->assertSame($manager->id, $existing->manager_id);
        $this->assertSame(ContractType::Annual, $existing->contract_type, 'a contract type staff set is kept');
        $this->assertEquals(5_000_000, $existing->credit_limit);
        $this->assertFalse($existing->is_client, 'a supplier-only company keeps its types (user 2026-12-07)');
        $this->assertTrue($existing->is_supplier, 'never switched off');
        $this->assertSame('998712004545', $existing->phone);
        $this->assertTrue($existing->statusHistory()->where('event', DocumentHistoryEvent::LinkedToOneC)->exists());
    }

    public function test_conflicts_are_skipped_with_warnings_and_nothing_is_approved_silently(): void
    {
        Company::factory()->count(2)->create(['tax_id' => '305777777', 'external_1c_id' => null]);
        $pending = Company::factory()->pendingRegistration()->create(['tax_id' => '305888888', 'external_1c_id' => null]);
        Company::factory()->create(['tax_id' => '305999999', 'external_1c_id' => 'other-1c']);

        $this->reply([
            self::company('d-1', ['stir' => '305777777']),
            self::company('d-2', ['stir' => '305888888']),
            self::company('d-3', ['stir' => '305999999']),
            self::company('d-4', ['stir' => '12345', 'mob' => '+7 495 123-45-67']),
        ]);

        $log = $this->sync();

        $this->assertSame(3, $log->response['counts']['skipped_conflict']);
        $this->assertSame(1, $log->records_created, 'd-4 is created, without the malformed STIR');
        $this->assertNull(Company::where('external_1c_id', 'd-4')->sole()->tax_id);
        $this->assertSame('+7 495 123-45-67', Company::where('external_1c_id', 'd-4')->sole()->phone);
        $this->assertSame(RegistrationStatus::Pending, $pending->fresh()->registration_status);
        $this->assertNull($pending->fresh()->external_1c_id);

        $codes = collect($log->response['warnings'])->pluck('code')->all();
        $this->assertEqualsCanonicalizing(['companies.duplicate_stir', 'companies.not_approved', 'companies.stir_linked_elsewhere', 'companies.bad_stir', 'companies.bad_phone'], $codes);
    }

    public function test_archived_stays_archived_and_a_missing_company_is_left_alone(): void
    {
        $archived = Company::factory()->create(['external_1c_id' => 'a-1', 'legal_name' => 'Old']);
        $archived->delete();
        $absent = Company::factory()->create(['external_1c_id' => 'gone-1']);
        $this->reply([self::company('a-1', ['fullName' => 'New name'])]);

        $this->sync();

        $this->assertTrue(Company::withTrashed()->find($archived->id)->trashed());
        $this->assertSame('New name', Company::withTrashed()->find($archived->id)->legal_name);
        $this->assertFalse($absent->fresh()->trashed());
        $this->assertSame('gone-1', $absent->fresh()->external_1c_id);
    }

    public function test_a_company_with_any_type_keeps_it_and_only_an_untyped_one_becomes_a_buyer(): void
    {
        $investor = Company::factory()->create(['external_1c_id' => 'i-1', 'is_client' => false, 'is_supplier' => false]);
        $investor->forceFill(['is_investor' => true])->save();
        $carrier = Company::factory()->create(['external_1c_id' => 'i-2', 'is_client' => false, 'is_supplier' => false, 'is_transport' => true]);
        $untyped = Company::factory()->create(['external_1c_id' => 'i-3', 'is_client' => false, 'is_supplier' => false]);
        $this->reply([self::company('i-1'), self::company('i-2'), self::company('i-3')]);

        $log = $this->sync();

        $this->assertFalse($investor->fresh()->is_client, 'investor-only stays investor-only');
        $this->assertTrue($investor->fresh()->is_investor);
        $this->assertFalse($carrier->fresh()->is_client);
        $this->assertTrue($carrier->fresh()->is_transport);
        $this->assertTrue($untyped->fresh()->is_client, 'a company with no type at all becomes a buyer');
        $this->assertNull($log->response['warnings'] ?? null);
    }

    public function test_conflicts_feed_the_customers_filter_and_one_telegram_notice_per_change(): void
    {
        config(['services.telegram.bot_token' => 'test-token']);
        // The Telegram button is sent for https links only.
        URL::forceRootUrl('https://crm.test');
        URL::forceScheme('https');
        $finance = User::factory()->create(['locale' => 'ru'])->assignRole('finance');
        $finance->forceFill(['telegram_chat_id' => 7001])->save();
        $admin = User::factory()->create(['locale' => 'en'])->assignRole('admin');
        $admin->forceFill(['telegram_chat_id' => 7002])->save();
        $sales = User::factory()->create()->assignRole('sales-manager');
        $sales->forceFill(['telegram_chat_id' => 7003])->save();
        $failing = true;
        $telegram = [];
        Http::fake([
            'api.telegram.org/*' => function ($request) use (&$failing, &$telegram) {
                $refused = $request['chat_id'] == 7002 && $failing;
                $telegram[] = [...$request->data(), 'delivered' => ! $refused];

                return $refused ? Http::response(['ok' => false], 502) : Http::response(['ok' => true]);
            },
            '1c.test/*' => fn () => Http::response($this->body, 200, ['Content-Type' => 'application/json']),
        ]);
        $twins = Company::factory()->count(2)->create(['tax_id' => '305777777', 'external_1c_id' => null, 'legal_name' => 'Egizak MChJ']);
        $pending = Company::factory()->pendingRegistration()->create(['tax_id' => '305888888', 'external_1c_id' => null]);
        $other = Company::factory()->create(['legal_name' => 'Boshqa Mijoz']);
        $this->reply([self::company('d-1', ['stir' => '305777777']), self::company('d-2', ['stir' => '305888888'])]);

        $this->sync();
        $this->sync();

        // A by-reference closure: an arrow function would copy $telegram once.
        $delivered = function (int $chat) use (&$telegram): int {
            return collect($telegram)->filter(fn (array $data): bool => (int) $data['chat_id'] === $chat && $data['delivered'])->count();
        };
        $this->assertSame(1, $delivered(7001), 'one message per change, not per run');
        $this->assertSame(0, $delivered(7003), 'finance and admins only');
        $text = (string) collect($telegram)->firstWhere('chat_id', 7001)['text'];
        $this->assertStringContainsString('ИНН', $text, 'in the recipient\'s language');
        $this->assertStringNotContainsString('305777777', $text);
        $this->assertStringNotContainsString('Egizak', $text);
        $this->assertStringContainsString('one_c_conflict=1', json_encode(collect($telegram)->firstWhere('chat_id', 7001)['reply_markup'] ?? ''));

        $this->assertSame(0, $delivered(7002), 'the admin\'s chat refused');

        $failing = false;
        $this->artisan('one-c:monitor')->assertSuccessful();
        $this->artisan('one-c:monitor')->assertSuccessful();
        $this->assertSame(1, $delivered(7002), 'the refused chat gets it on the retry, once');
        $this->assertSame(1, $delivered(7001), 'never twice');

        $page = $this->actingAs($finance)->get(route('crm.customers', ['one_c_conflict' => 1]))->assertOk()->assertSee('data-one-c-conflict', false);
        foreach ($twins as $twin) {
            $page->assertSee($twin->displayName());
        }
        $page->assertSee($pending->displayName())->assertDontSee($other->displayName());
    }

    public function test_the_conflict_filter_shows_each_viewer_only_what_their_list_may_show(): void
    {
        Company::factory()->create(['legal_name' => 'Ikki Taminotchi A', 'tax_id' => '305900001', 'is_client' => false, 'is_supplier' => true, 'external_1c_id' => null]);
        Company::factory()->create(['legal_name' => 'Ikki Taminotchi B', 'tax_id' => '305900001', 'is_client' => false, 'is_supplier' => true, 'external_1c_id' => null]);
        Company::factory()->pendingRegistration()->create(['legal_name' => 'Kutilayotgan Mijoz', 'tax_id' => '305900002', 'external_1c_id' => null]);
        Company::factory()->create(['legal_name' => 'Arxivdagi Mijoz', 'tax_id' => '305900003', 'external_1c_id' => 'other-1'])->delete();
        Company::factory()->investorOnly()->create(['legal_name' => 'Yashirin Investor A', 'tax_id' => '30590000412345', 'external_1c_id' => null]);
        Company::factory()->investorOnly()->create(['legal_name' => 'Yashirin Investor B', 'tax_id' => '30590000412345', 'external_1c_id' => null]);
        Company::factory()->create(['legal_name' => 'Ikkala Tomon', 'tax_id' => '305900005', 'is_client' => true, 'is_supplier' => true, 'external_1c_id' => 'other-2']);
        Company::factory()->create(['legal_name' => 'Oddiy Mijoz']);
        $this->reply([
            self::company('d-1', ['stir' => '305900001']), self::company('p-1', ['stir' => '305900002']), self::company('a-1', ['stir' => '305900003']),
            self::company('i-1', ['stir' => '30590000412345']), self::company('b-1', ['stir' => '305900005']),
        ]);
        $this->sync();

        $all = ['Ikki Taminotchi A', 'Ikki Taminotchi B', 'Kutilayotgan Mijoz', 'Arxivdagi Mijoz', 'Yashirin Investor A', 'Yashirin Investor B', 'Ikkala Tomon', 'Oddiy Mijoz'];
        $customers = ['Kutilayotgan Mijoz', 'Arxivdagi Mijoz', 'Ikkala Tomon'];
        $investors = ['Yashirin Investor A', 'Yashirin Investor B'];
        $suppliers = ['Ikki Taminotchi A', 'Ikki Taminotchi B', 'Ikkala Tomon'];
        $expected = [
            ['sales-manager', 'crm.customers', $customers],
            ['operator', 'crm.customers', $customers],
            ['technical-service', 'crm.customers', $customers],
            ['finance', 'crm.customers', [...$customers, ...$investors]],
            ['admin', 'crm.customers', [...$customers, ...$investors]],
            ['purchase-manager', 'crm.suppliers', $suppliers],
            ['finance', 'crm.suppliers', $suppliers],
            ['admin', 'crm.suppliers', $suppliers],
        ];

        foreach ($expected as [$role, $route, $names]) {
            $html = $this->actingAs(User::factory()->create()->assignRole($role))->get(route($route, ['one_c_conflict' => 1]))->assertOk()->assertSee('data-chip="one_c_conflict"', false)->getContent();
            $seen = array_values(array_filter($all, fn (string $name): bool => str_contains($html, $name)));
            $this->assertEqualsCanonicalizing($names, $seen, "{$role} on {$route}");
        }

        // Customers-only roles never reach the suppliers list.
        $this->actingAs(User::factory()->create()->assignRole('sales-manager'))->get(route('crm.suppliers', ['one_c_conflict' => 1]))->assertForbidden();
    }

    public function test_the_notice_links_each_list_that_has_conflicts(): void
    {
        config(['services.telegram.bot_token' => 'test-token']);
        URL::forceRootUrl('https://crm.test');
        URL::forceScheme('https');
        $finance = User::factory()->create()->assignRole('finance');
        $finance->forceFill(['telegram_chat_id' => 8001])->save();
        $markups = [];
        Http::fake([
            'api.telegram.org/*' => function ($request) use (&$markups) {
                $markups[] = json_encode($request->data()['reply_markup'] ?? null);

                return Http::response(['ok' => true]);
            },
            '1c.test/*' => fn () => Http::response($this->body, 200, ['Content-Type' => 'application/json']),
        ]);
        Company::factory()->count(2)->create(['tax_id' => '305600001', 'is_client' => false, 'is_supplier' => true, 'external_1c_id' => null]);
        $this->reply([self::company('s-1', ['stir' => '305600001'])]);
        $this->sync();

        $this->assertStringContainsString('suppliers?one_c_conflict=1', str_replace('\/', '/', $markups[0]));
        $this->assertStringNotContainsString('customers?one_c_conflict=1', str_replace('\/', '/', $markups[0]), 'only the list that shows them');

        Company::factory()->count(2)->create(['tax_id' => '305600002', 'external_1c_id' => null]);
        $this->reply([self::company('s-1', ['stir' => '305600001']), self::company('c-1', ['stir' => '305600002'])]);
        $this->sync();

        $this->assertStringContainsString('customers?one_c_conflict=1', str_replace('\/', '/', $markups[1]));
        $this->assertStringContainsString('suppliers?one_c_conflict=1', str_replace('\/', '/', $markups[1]));
    }

    public function test_a_pending_supplier_in_conflict_shows_read_only_on_the_suppliers_list_only_inside_the_filter(): void
    {
        config(['services.telegram.bot_token' => 'test-token']);
        URL::forceRootUrl('https://crm.test');
        URL::forceScheme('https');
        $finance = User::factory()->create()->assignRole('finance');
        $finance->forceFill(['telegram_chat_id' => 8101])->save();
        $markups = [];
        Http::fake([
            'api.telegram.org/*' => function ($request) use (&$markups) {
                $markups[] = str_replace('\/', '/', (string) json_encode($request->data()['reply_markup'] ?? null));

                return Http::response(['ok' => true]);
            },
            '1c.test/*' => fn () => Http::response($this->body, 200, ['Content-Type' => 'application/json']),
        ]);
        Company::factory()->pendingRegistration()->create(['legal_name' => 'Kutilayotgan Taminotchi', 'tax_id' => '305800001', 'is_client' => false, 'is_supplier' => true, 'external_1c_id' => null]);
        $this->reply([self::company('ps-1', ['stir' => '305800001'])]);
        $this->sync();

        $this->assertStringContainsString('suppliers?one_c_conflict=1', $markups[0]);
        foreach (['finance', 'purchase-manager', 'admin'] as $role) {
            $viewer = User::factory()->create()->assignRole($role);
            $this->actingAs($viewer)->get(route('crm.suppliers', ['one_c_conflict' => 1]))->assertOk()
                ->assertSee('Kutilayotgan Taminotchi')->assertSee('data-flag="pending"', false)->assertDontSee('data-action="take"', false);
            $this->actingAs($viewer)->get(route('crm.suppliers'))->assertOk()->assertDontSee('Kutilayotgan Taminotchi');
        }
        $this->actingAs($finance)->get(route('crm.customers', ['one_c_conflict' => 1]))->assertDontSee('Kutilayotgan Taminotchi');
    }

    public function test_a_chat_that_blocked_the_bot_is_told_once_and_never_retried(): void
    {
        config(['services.telegram.bot_token' => 'test-token']);
        $finance = User::factory()->create()->assignRole('finance');
        $finance->forceFill(['telegram_chat_id' => 8201])->save();
        $attempts = 0;
        Http::fake([
            'api.telegram.org/*' => function () use (&$attempts) {
                $attempts++;

                return Http::response(['ok' => false, 'description' => 'Forbidden: bot was blocked by the user'], 403);
            },
            '1c.test/*' => fn () => Http::response($this->body, 200, ['Content-Type' => 'application/json']),
        ]);
        Company::factory()->count(2)->create(['tax_id' => '305800002', 'external_1c_id' => null]);
        $this->reply([self::company('bl-1', ['stir' => '305800002'])]);

        $this->sync();
        $this->artisan('one-c:monitor')->assertSuccessful();
        $this->artisan('one-c:monitor')->assertSuccessful();

        $this->assertSame(1, $attempts);
        $this->assertSame([], Setting::query()->where('key', CompanyConflicts::STATE)->value('value')['owed']);
    }

    public function test_products_main_suppliers_link_and_waiting_website_offers_are_released(): void
    {
        Queue::fake();
        config(['one_c.endpoints.offers.method' => 'POST', 'one_c.endpoints.offers.path' => '/offers']);
        $product = Product::factory()->create(['main_supplier_external_id' => 's-1', 'main_supplier_id' => null]);
        $client = Company::factory()->create(['tax_id' => '305444444', 'external_1c_id' => null]);
        $offer = Offer::factory()->create(['company_id' => $client->id, 'source' => OfferSource::Website]);
        Offer::query()->whereKey($offer->id)->update(['sync_state' => SyncState::Pending->value, 'sync_next_attempt_at' => now()->addDay()]);
        $this->reply([self::company('s-1', ['name' => 'Supplier']), self::company('w-1', ['stir' => '305444444'])]);

        $this->sync();

        $this->assertSame(Company::where('external_1c_id', 's-1')->value('id'), $product->fresh()->main_supplier_id);
        $this->assertTrue($offer->fresh()->sync_next_attempt_at->lte(now()));
        Queue::assertPushed(PushOfferToOneC::class, fn ($job) => $job->offerId === $offer->id);
    }

    public function test_a_second_run_changes_nothing_and_the_query_count_stays_bounded(): void
    {
        $records = collect(range(1, 40))->map(fn (int $i): array => self::company("q-{$i}", ['name' => "Mijoz {$i}", 'fullName' => "Mijoz {$i} MChJ", 'stir' => (string) (305100000 + $i), 'mob' => '90'.str_pad((string) $i, 7, '0', STR_PAD_LEFT), 'address' => "Manzil {$i}"]))->all();
        $this->reply($records);

        DB::enableQueryLog();
        $this->sync();
        $first = count(DB::getQueryLog());
        DB::flushQueryLog();

        $second = $this->sync();
        $again = count(DB::getQueryLog());

        $this->assertSame(40, Company::count());
        $this->assertSame(0, $second->records_created + $second->records_updated);
        $this->assertLessThan(40 * 6, $first, 'a handful of statements per new company, no lookup per record');
        $this->assertLessThan(40 * 2, $again, 'an unchanged company costs no write');
    }

    public function test_the_probe_reads_the_companies_reply_and_saves_nothing(): void
    {
        $this->reply([self::company('pr-1'), self::company('pr-2', ['stir' => '305123456'])]);

        $this->artisan('one-c:probe companies --limit=2')->assertSuccessful();

        $this->assertSame(0, Company::count());
    }

    public function test_the_sync_page_shows_linked_and_skipped(): void
    {
        $admin = User::factory()->create()->assignRole('admin');
        Company::factory()->create(['tax_id' => '305222333', 'external_1c_id' => null]);
        $this->reply([self::company('p-1', ['stir' => '305222333'])]);
        $this->sync();

        $this->actingAs($admin)->get(route('crm.sync-1c'))
            ->assertOk()
            ->assertSee('data-sync-company-counts', false)
            ->assertSee(__('crm.sync.companies.counts', ['linked' => 1, 'skipped' => 0]));
    }
}
