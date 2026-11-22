<?php

namespace Tests\Feature\EDocuments;

use App\Livewire\Crm\Integrations\OneCSync;
use App\Models\EDocument;
use App\Models\IntegrationLog;
use App\Models\SyncCursor;
use App\Models\User;
use App\Services\EDocuments\Drivers\ConfiguredEDocumentDriver;
use App\Services\EDocuments\EDocumentDrivers;
use App\Services\EDocuments\EDocumentSync;
use App\Services\Settings\CompanyDetails;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * QA additions for the S13b config-driven driver: the probe never calls the API with a broken mapping and writes
 * nothing, a query-style token never reaches a log on HTTP or connection failures, an operator key without a config
 * entry is reported on the sync page, and a date_format mismatch does not invent a date.
 */
class EDocumentProbeQaTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'qa-secret-777';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        CompanyDetails::save(['legal_name' => 'MYLABEL', 'tax_id' => '305123456']);
    }

    /**
     * @return array<string, mixed>
     */
    private function entry(array $overrides = []): array
    {
        return array_replace_recursive([
            'label' => 'Qa', 'base_url' => 'https://qa.test', 'token' => self::TOKEN, 'timeout' => 5, 'timezone' => 'Asia/Tashkent',
            'auth' => ['style' => 'query', 'name' => 'key'],
            'types' => ['faktura'],
            'list' => ['path' => '/docs', 'since_param' => 'from', 'pagination' => 'none', 'items' => 'rows'],
            'find' => ['path' => '/docs/{id}', 'item' => ''],
            'fields' => ['id' => ['id'], 'type' => ['t'], 'number' => ['n'], 'status' => ['s'], 'date' => ['d']],
            'type_map' => ['f' => 'faktura'],
            'status_map' => ['1' => 'waiting'],
        ], $overrides);
    }

    public function test_the_probe_with_an_incomplete_mapping_sends_nothing_and_writes_nothing(): void
    {
        config(['e_documents.drivers.qa' => $this->entry(['list' => ['path' => '']])]);
        Http::fake();

        $this->artisan('e-documents:probe', ['operator' => 'qa'])
            ->expectsOutputToContain('list.path')
            ->doesntExpectOutputToContain(self::TOKEN)
            ->assertFailed();

        Http::assertNothingSent();
        $this->assertSame(0, EDocument::count() + IntegrationLog::count());
    }

    public function test_the_probe_makes_one_get_masks_the_token_and_saves_nothing(): void
    {
        config(['e_documents.drivers.qa' => $this->entry()]);
        Http::fake(['qa.test/*' => Http::response(['rows' => [['id' => 'Q1', 't' => 'f', 'n' => '12', 's' => '1']]])]);

        $this->artisan('e-documents:probe', ['operator' => 'qa', '--days' => 3])
            ->doesntExpectOutputToContain(self::TOKEN)
            ->expectsOutputToContain('Q1')
            ->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET');
        $this->assertSame(0, EDocument::count() + IntegrationLog::count());
    }

    public function test_a_query_token_never_reaches_the_log_on_http_or_connection_failure(): void
    {
        config(['e_documents.operators' => ['qa'], 'e_documents.drivers.qa' => $this->entry()]);
        $this->app->forgetInstance(EDocumentDrivers::class);

        Http::fake(['qa.test/*' => Http::response('Bad key '.self::TOKEN, 500)]);
        app(EDocumentSync::class)->run();

        Http::fake(fn (Request $request) => throw new ConnectionException('cURL error for '.$request->url()));
        app(EDocumentSync::class)->run();

        $this->assertSame(2, IntegrationLog::count());
        $this->assertStringNotContainsString(self::TOKEN, IntegrationLog::query()->get()->toJson());
        $this->assertStringNotContainsString(self::TOKEN, (string) SyncCursor::query()->get()->toJson());
    }

    public function test_an_operator_key_without_an_entry_is_reported_on_the_sync_page(): void
    {
        $this->seed(RolePermissionSeeder::class);
        config(['e_documents.operators' => ['ghost']]);
        $this->app->forgetInstance(EDocumentDrivers::class);

        $this->assertFalse(app(EDocumentDrivers::class)->isConfigured());
        Livewire::actingAs(User::factory()->create()->assignRole('admin'))->test(OneCSync::class)
            ->assertOk()
            ->assertSee('ghost');
    }

    public function test_a_date_that_does_not_fit_date_format_is_not_invented(): void
    {
        $driver = new ConfiguredEDocumentDriver('qa', $this->entry(['date_format' => 'd.m.Y']));
        $mapped = $driver->map(['id' => 'Q1', 't' => 'f', 'n' => '12', 's' => '1', 'd' => '2026-11-20']);

        $this->assertIsNotString($mapped);
        $this->assertTrue($mapped->documentDate === null || $mapped->documentDate->toDateString() === '2026-11-20');
    }
}
