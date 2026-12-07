<?php

namespace Tests\Feature;

use App\Enums\OfferSource;
use App\Enums\OneCSyncType;
use App\Enums\SyncState;
use App\Enums\SyncTrigger;
use App\Jobs\PushOfferToOneC;
use App\Livewire\Crm\Clients\Index as ClientsIndex;
use App\Models\Company;
use App\Models\InvestmentAgreement;
use App\Models\IntegrationLog;
use App\Models\Offer;
use App\Models\User;
use App\Services\OneC\ExchangeHealth;
use App\Services\OneC\SyncRunner;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * QA probes (S16 method 2, companies from 1C, 2026-12-07): investor-only companies turned buyers, no participant
 * changes, the Customers list chips / Take, release only for the linked company, 500 records, fresh-install health.
 * Http::fake only.
 */
class OneCCompaniesImportQaTest extends TestCase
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

    private static function company(string $id, array $overrides = []): array
    {
        return array_merge(['id' => $id, 'code' => 1, 'name' => 'Firma '.$id, 'fullName' => 'Firma '.$id.' MChJ', 'one_time' => false, 'stir' => '', 'mob' => '', 'address' => ''], $overrides);
    }

    private function reply(array $records): void
    {
        $this->body = json_encode(['count' => count($records), 'data' => $records], JSON_UNESCAPED_UNICODE);
    }

    private function sync(): IntegrationLog
    {
        return app(SyncRunner::class)->run(OneCSyncType::Companies, SyncTrigger::Manual);
    }

    public function test_an_investor_only_company_sent_by_1c_stays_investor_only_and_hidden_from_others(): void
    {
        $investor = Company::factory()->investorOnly()->create(['legal_name' => 'Qaxxorov Shaxsiy', 'external_1c_id' => 'inv-1']);
        $agreement = InvestmentAgreement::factory()->create(['company_id' => $investor->id]);
        $sales = User::factory()->create()->assignRole('sales-manager');
        $finance = User::factory()->create()->assignRole('finance');
        $this->reply([self::company('inv-1', ['name' => 'Qaxxorov Shaxsiy', 'fullName' => 'Qaxxorov Shaxsiy'])]);

        $this->sync();

        $fresh = $investor->fresh();
        $this->assertFalse((bool) $fresh->is_client);
        $this->assertTrue((bool) $fresh->is_investor);
        $this->actingAs($sales)->get(route('crm.clients.show', $investor))->assertNotFound();
        $this->actingAs($sales)->get(route('crm.customers', ['q' => 'Qaxxorov']))->assertOk()->assertDontSee('Qaxxorov Shaxsiy');
        $this->actingAs($finance)->get(route('crm.clients.show', [$investor, 'tab' => 'investor']))->assertOk()->assertSee((string) $agreement->number);
    }

    public function test_the_type_rule_for_every_existing_type(): void
    {
        $cases = [
            'untyped' => [['is_client' => false, 'is_supplier' => false, 'is_transport' => false, 'is_other' => false], true],
            'supplier' => [['is_client' => false, 'is_supplier' => true], false],
            'transport' => [['is_client' => false, 'is_supplier' => false, 'is_transport' => true], false],
            'other' => [['is_client' => false, 'is_supplier' => false, 'is_other' => true], false],
            'supplier+transport' => [['is_client' => false, 'is_supplier' => true, 'is_transport' => true], false],
            'client+supplier' => [['is_client' => true, 'is_supplier' => true], true],
        ];
        $records = [];

        foreach ($cases as $name => [$flags, $client]) {
            $company = Company::factory()->create(['external_1c_id' => "t-{$name}", ...$flags]);
            $records[] = self::company("t-{$name}");
            $cases[$name][2] = $company;
        }

        $this->reply([...$records, self::company('t-new')]);
        $this->sync();

        foreach ($cases as $name => [$flags, $client, $company]) {
            $fresh = $company->fresh();
            $this->assertSame($client, (bool) $fresh->is_client, $name);

            foreach (['is_supplier', 'is_transport', 'is_other'] as $flag) {
                $this->assertSame((bool) ($flags[$flag] ?? false), (bool) $fresh->{$flag}, "{$name} {$flag} kept");
            }
        }

        $this->assertTrue((bool) Company::where('external_1c_id', 't-new')->value('is_client'), 'a created company is a buyer');
    }

    /**
     * @return array<string, Company>
     */
    private function conflicts(): array
    {
        $supplierA = Company::factory()->create(['legal_name' => 'Ikki Taminotchi A', 'tax_id' => '305900001', 'is_client' => false, 'is_supplier' => true, 'external_1c_id' => null]);
        $supplierB = Company::factory()->create(['legal_name' => 'Ikki Taminotchi B', 'tax_id' => '305900001', 'is_client' => false, 'is_supplier' => true, 'external_1c_id' => null]);
        $pending = Company::factory()->create(['legal_name' => 'Kutilayotgan Mijoz', 'tax_id' => '305900002', 'registration_status' => \App\Enums\RegistrationStatus::Pending, 'manager_id' => null, 'external_1c_id' => null]);
        $archived = Company::factory()->create(['legal_name' => 'Arxivdagi Mijoz', 'tax_id' => '305900003', 'external_1c_id' => 'other-1', 'manager_id' => null]);
        $archived->delete();
        $investorA = Company::factory()->investorOnly()->create(['legal_name' => 'Yashirin Investor A', 'tax_id' => '30590000412345', 'external_1c_id' => null]);
        $investorB = Company::factory()->investorOnly()->create(['legal_name' => 'Yashirin Investor B', 'tax_id' => '30590000412345', 'external_1c_id' => null]);
        $pendingSupplier = Company::factory()->create(['legal_name' => 'Kutilayotgan Taminotchi', 'tax_id' => '305900005', 'is_client' => false, 'is_supplier' => true, 'registration_status' => \App\Enums\RegistrationStatus::Pending, 'manager_id' => null, 'external_1c_id' => null]);
        $this->reply([
            self::company('ps-1', ['stir' => '305900005']),
            self::company('d-1', ['stir' => '305900001']),
            self::company('p-1', ['stir' => '305900002']),
            self::company('a-1', ['stir' => '305900003']),
            self::company('i-1', ['stir' => '30590000412345']),
        ]);

        return compact('pendingSupplier', 'supplierA', 'supplierB', 'pending', 'archived', 'investorA', 'investorB');
    }

    public function test_the_conflict_filter_respects_each_viewers_lists(): void
    {
        $this->conflicts();
        Company::factory()->create(['legal_name' => 'Begona Mijoz', 'external_1c_id' => null]);
        $this->sync();
        $names = ['Ikki Taminotchi A', 'Ikki Taminotchi B', 'Kutilayotgan Mijoz', 'Arxivdagi Mijoz', 'Yashirin Investor A', 'Yashirin Investor B', 'Begona Mijoz', 'Kutilayotgan Taminotchi'];
        $buyers = ['Kutilayotgan Mijoz', 'Arxivdagi Mijoz'];
        $suppliers = ['Ikki Taminotchi A', 'Ikki Taminotchi B', 'Kutilayotgan Taminotchi'];
        $investors = ['Yashirin Investor A', 'Yashirin Investor B'];
        $expected = [
            'sales-manager' => ['crm.customers', $buyers],
            'operator' => ['crm.customers', $buyers],
            'technical-service' => ['crm.customers', $buyers],
            'finance' => ['crm.customers', [...$buyers, ...$investors]],
            'admin' => ['crm.customers', [...$buyers, ...$investors]],
            'purchase-manager' => ['crm.suppliers', $suppliers],
        ];

        foreach ($expected as $role => [$route, $visible]) {
            $user = User::factory()->create()->assignRole($role);
            $html = $this->actingAs($user)->get(route($route, ['one_c_conflict' => 1]))->assertOk()->getContent();
            $seen = array_values(array_filter($names, fn (string $name): bool => str_contains($html, $name)));
            sort($seen);
            sort($visible);
            $this->assertSame($visible, $seen, "{$role} on {$route}");
            $this->assertStringNotContainsString('wire:click="take(', $html, "{$role}: no Take on conflict rows");
        }

        foreach (['finance', 'admin'] as $role) {
            $user = User::factory()->create()->assignRole($role);
            $html = $this->actingAs($user)->get(route('crm.suppliers', ['one_c_conflict' => 1]))->assertOk()->getContent();
            $seen = array_values(array_filter($names, fn (string $name): bool => str_contains($html, $name)));
            sort($seen);
            $this->assertSame($suppliers, $seen, "{$role} on suppliers");
            $this->assertStringNotContainsString('wire:click="take(', $html);
        }

        // The pending supplier: read-only with its badge on the filter, not on the plain Suppliers list.
        $purchase = User::factory()->create()->assignRole('purchase-manager');
        $this->actingAs($purchase)->get(route('crm.suppliers', ['one_c_conflict' => 1]))->assertOk()->assertSee(__('companies.flags.pending'));
        $this->actingAs($purchase)->get(route('crm.suppliers'))->assertOk()->assertDontSee('Kutilayotgan Taminotchi');
    }

    public function test_a_refused_chat_is_dropped_and_a_failing_one_retried_once_it_recovers(): void
    {
        config(['services.telegram.bot_token' => 'qa-token']);
        $recovering = false;
        Http::fake(['api.telegram.org/*' => function ($request) use (&$recovering) {
            return match ((int) ($request->data()['chat_id'] ?? 0)) {
                8001 => Http::response(['ok' => false, 'description' => 'Forbidden: bot was blocked by the user'], 403),
                8002 => $recovering ? Http::response(['ok' => true, 'result' => []]) : Http::response(['ok' => false], 502),
                default => Http::response(['ok' => true, 'result' => []]),
            };
        }]);
        $blocked = User::factory()->create()->assignRole('admin');
        $flaky = User::factory()->create()->assignRole('finance');
        $blocked->forceFill(['telegram_chat_id' => 8001])->save();
        $flaky->forceFill(['telegram_chat_id' => 8002])->save();
        $this->conflicts();

        $this->sync();
        $this->artisan('one-c:monitor')->assertSuccessful();
        $recovering = true;
        $this->artisan('one-c:monitor')->assertSuccessful();
        $this->artisan('one-c:monitor')->assertSuccessful();

        $calls = fn (int $chat): int => Http::recorded()->filter(fn (array $pair): bool => str_contains($pair[0]->url(), 'sendMessage') && (int) ($pair[0]->data()['chat_id'] ?? 0) === $chat)->count();
        $this->assertSame(1, $calls(8001), 'a blocked chat is tried once');
        $this->assertSame(3, $calls(8002), 'failed on the run and the first monitor pass, delivered on the next, then never again');
    }

    public function test_the_notice_goes_to_finance_and_admins_only_without_names_and_survives_a_restart(): void
    {
        config(['services.telegram.bot_token' => 'qa-token']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        $admin = User::factory()->create(['locale' => 'en'])->assignRole('admin');
        $finance = User::factory()->create(['locale' => 'ru'])->assignRole('finance');
        $financeNoTelegram = User::factory()->create()->assignRole('finance');
        $sales = User::factory()->create()->assignRole('sales-manager');
        foreach ([[$admin, 7001], [$finance, 7002], [$sales, 7003]] as [$user, $chat]) {
            $user->forceFill(['telegram_chat_id' => $chat])->save();
        }
        $companies = $this->conflicts();

        $this->sync();
        $this->app->forgetInstance(\App\Services\OneC\CompanyConflicts::class);
        \Illuminate\Support\Facades\Cache::flush();
        $this->sync();
        $this->artisan('one-c:monitor')->assertSuccessful();

        $sent = Http::recorded()->filter(fn (array $pair): bool => str_contains($pair[0]->url(), 'api.telegram.org'))->map(fn (array $pair): array => [(int) ($pair[0]->data()['chat_id'] ?? 0), (string) ($pair[0]->data()['text'] ?? '')])->values();
        $this->assertSame([7001, 7002], $sent->pluck(0)->sort()->values()->all(), 'one message each to the admin and the finance user with Telegram, nothing on the second run');

        foreach ($sent as [$chat, $text]) {
            fwrite(STDERR, "\n[QA] notice to {$chat}: ".str_replace("\n", ' / ', $text));

            foreach ($companies as $company) {
                $this->assertStringNotContainsString($company->legal_name, $text);
                $this->assertStringNotContainsString((string) $company->tax_id, $text);
            }
        }

        fwrite(STDERR, "\n");
    }

    public function test_no_contacts_users_or_roles_change(): void
    {
        $users = User::count();
        $roles = DB::table('model_has_roles')->count();
        $this->reply([self::company('n-1', ['stir' => '305700001', 'mob' => '901112233']), self::company('n-2')]);

        $this->sync();

        $this->assertSame($users, User::count());
        $this->assertSame($roles, DB::table('model_has_roles')->count());
        $this->assertSame(0, DB::table('company_user')->count());
    }

    public function test_imported_buyers_sit_under_unassigned_and_a_sales_manager_can_take_one(): void
    {
        $sales = User::factory()->create()->assignRole('sales-manager');
        $this->reply([self::company('t-1', ['name' => 'Olinadigan Firma'])]);
        $this->sync();
        $company = Company::where('external_1c_id', 't-1')->sole();

        Livewire::withQueryParams(['f' => 'unassigned'])->actingAs($sales)->test(ClientsIndex::class, ['mode' => 'customers'])
            ->assertSee('Olinadigan Firma')
            ->call('take', $company->id);

        $this->assertSame($sales->id, $company->fresh()->manager_id);

        // A second import never touches the manager.
        $this->sync();
        $this->assertSame($sales->id, $company->fresh()->manager_id);
    }

    public function test_only_the_linked_companys_website_offers_are_released(): void
    {
        $linked = Company::factory()->create(['tax_id' => '305800001', 'external_1c_id' => null]);
        $other = Company::factory()->create(['tax_id' => '305800002', 'external_1c_id' => null]);
        $mine = Offer::factory()->create(['company_id' => $linked->id, 'source' => OfferSource::Website]);
        $theirs = Offer::factory()->create(['company_id' => $other->id, 'source' => OfferSource::Website]);
        Offer::query()->whereKey([$mine->id, $theirs->id])->update(['sync_state' => SyncState::Pending->value, 'sync_next_attempt_at' => now()->addDay()]);
        Queue::fake();
        config(['one_c.endpoints.offers.method' => 'POST', 'one_c.endpoints.offers.path' => '/offers']);
        $this->reply([self::company('l-1', ['stir' => '305800001'])]);

        $this->sync();

        Queue::assertPushed(PushOfferToOneC::class, fn ($job) => $job->offerId === $mine->id);
        Queue::assertNotPushed(PushOfferToOneC::class, fn ($job) => $job->offerId === $theirs->id);
        $this->assertTrue($theirs->fresh()->sync_next_attempt_at->gt(now()));
    }

    public function test_five_hundred_records_twice(): void
    {
        $records = collect(range(1, 500))->map(fn (int $i): array => self::company("b-{$i}", ['stir' => (string) (306000000 + $i), 'mob' => '93'.str_pad((string) $i, 7, '0', STR_PAD_LEFT), 'address' => "Manzil {$i}", 'one_time' => $i % 2 === 0]))->all();
        $this->reply($records);

        DB::enableQueryLog();
        $started = microtime(true);
        $first = $this->sync();
        $firstQueries = count(DB::getQueryLog());
        $firstSeconds = round(microtime(true) - $started, 1);
        DB::flushQueryLog();
        $started = microtime(true);
        $second = $this->sync();
        $secondQueries = count(DB::getQueryLog());
        $secondSeconds = round(microtime(true) - $started, 1);

        fwrite(STDERR, "\n[QA] 500 companies: first run {$first->records_created} created, {$firstQueries} queries, {$firstSeconds} s; second run {$second->records_created}+{$second->records_updated} written, {$secondQueries} queries, {$secondSeconds} s\n");
        $this->assertSame(500, $first->records_created);
        $this->assertSame(0, $second->records_created + $second->records_updated);
        $this->assertLessThan(500 * 6, $firstQueries);
        $this->assertLessThan(500 * 2 + 20, $secondQueries);
    }

    public function test_health_of_the_companies_type_on_a_fresh_install(): void
    {
        $row = app(ExchangeHealth::class)->type(OneCSyncType::Companies);
        fwrite(STDERR, "\n[QA] companies type before any run: configured=".($row['configured'] ? 'yes' : 'no').' status='.$row['status']."\n");
        $this->travel(2)->hours();
        $row = app(ExchangeHealth::class)->type(OneCSyncType::Companies);
        fwrite(STDERR, '[QA] companies type 2 h later, never run: status='.$row['status']."\n");
        $this->assertTrue($row['configured']);
    }
}
