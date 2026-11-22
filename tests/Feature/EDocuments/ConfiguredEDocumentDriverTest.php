<?php

namespace Tests\Feature\EDocuments;

use App\Enums\EDocumentStatus;
use App\Enums\EDocumentSubtype;
use App\Enums\EDocumentType;
use App\Enums\IntegrationLogStatus;
use App\Livewire\Crm\Integrations\OneCSync;
use App\Models\EDocument;
use App\Models\IntegrationLog;
use App\Models\User;
use App\Services\EDocuments\Drivers\ConfiguredEDocumentDriver;
use App\Services\EDocuments\EDocumentData;
use App\Services\EDocuments\EDocumentDrivers;
use App\Services\EDocuments\EDocumentException;
use App\Services\EDocuments\EDocumentSync;
use App\Services\Settings\CompanyDetails;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S13b "universal controller" (user 2026-11-22): one config-driven driver for every operator. Two differently shaped
 * fake APIs (page vs cursor pagination, other field paths, status codes and auth), mapping validation shown on the
 * sync page instead of a crash, the probe command, and the token never reaching a log or the console.
 */
class ConfiguredEDocumentDriverTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'secret-token-123';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        CompanyDetails::save(['legal_name' => '"MYLABEL TRADE" MChJ', 'tax_id' => '305123456']);
    }

    /**
     * API A: header auth, page pagination, flat fields, numeric statuses, "d.m.Y H:i" times.
     *
     * @return array<string, mixed>
     */
    private function pageApi(array $overrides = []): array
    {
        return array_replace_recursive([
            'label' => 'Alpha', 'base_url' => 'https://alpha.test', 'token' => self::TOKEN, 'timeout' => 5, 'timezone' => 'Asia/Tashkent',
            'auth' => ['style' => 'header', 'name' => 'X-Key'],
            'types' => ['faktura', 'act', 'ttn'],
            'list' => ['path' => '/docs', 'query' => ['box' => 'out'], 'since_param' => 'from', 'since_format' => 'Y-m-d H:i:s', 'pagination' => 'page', 'page_param' => 'p', 'limit_param' => 'size', 'limit' => 2, 'items' => 'rows', 'next' => 'next'],
            'find' => ['path' => '/docs/{id}', 'item' => 'row'],
            'fields' => [
                'id' => ['uid'], 'type' => ['kind'], 'number' => ['no'], 'date' => ['dt'], 'seller_tax_id' => ['seller'], 'buyer_tax_id' => ['buyer'],
                'total' => ['sum'], 'status' => ['st'], 'action_at' => ['st_time'], 'updated_at' => ['changed'], 'subtype' => ['sub'], 'rejection_reason' => ['why'],
            ],
            'date_format' => 'd.m.Y H:i',
            'type_map' => ['1' => 'faktura', '2' => 'act', '3' => 'ttn'],
            'subtype_map' => ['c' => 'corrected'],
            'status_map' => ['0' => 'draft', '1' => 'waiting', '3' => 'signed', '4' => 'rejected', '9' => 'cancelled'],
        ], $overrides);
    }

    /**
     * API B: bearer auth, cursor pagination, nested fields, word statuses, ISO times, the documents array at the root.
     *
     * @return array<string, mixed>
     */
    private function cursorApi(): array
    {
        return [
            'label' => 'Beta', 'base_url' => 'https://beta.test/api', 'token' => self::TOKEN, 'timeout' => 5, 'timezone' => 'UTC',
            'auth' => ['style' => 'bearer'],
            'types' => ['faktura', 'act'],
            'list' => ['path' => '/v2/outgoing', 'since_param' => 'changedSince', 'pagination' => 'cursor', 'cursor_param' => 'after', 'items' => 'result.items', 'next' => 'result.nextCursor'],
            'find' => ['path' => '/v2/outgoing/{id}', 'item' => ''],
            'fields' => [
                'id' => ['meta.id'], 'roaming_id' => ['meta.roaming'], 'type' => ['doc.type'], 'number' => ['doc.number'], 'date' => ['doc.date'],
                'buyer_tax_id' => ['parties.buyer.tin'], 'buyer_name' => ['parties.buyer.name'], 'total' => ['amounts.total'], 'status' => ['state.code'],
                'action_at' => ['state.at'], 'sent_at' => ['meta.sentAt'], 'updated_at' => ['meta.updatedAt'], 'corrects' => ['doc.replaces'],
            ],
            'type_map' => ['invoice' => 'faktura', 'act' => 'act', 'waybill' => 'ttn'],
            'status_map' => ['sent' => 'waiting', 'accepted' => 'signed', 'declined' => 'rejected', 'revoked' => 'cancelled'],
        ];
    }

    public function test_a_page_paginated_api_with_header_auth_maps_its_own_fields_and_codes(): void
    {
        Http::fake([
            'alpha.test/docs/D-1' => Http::response(['row' => ['uid' => 'D-1', 'kind' => '1', 'no' => '00042', 'st' => '4', 'st_time' => '21.11.2026 10:15', 'why' => 'Xato summa', 'buyer' => '307654321']]),
            'alpha.test/docs?*' => Http::sequence()
                ->push(['rows' => [
                    ['uid' => 'D-1', 'kind' => '1', 'no' => '00042', 'dt' => '20.11.2026 00:00', 'seller' => '305123456', 'buyer' => '307 654 321', 'sum' => '1000.50', 'st' => '3', 'st_time' => '21.11.2026 09:15', 'changed' => '21.11.2026 09:15', 'sub' => 'c'],
                    ['uid' => 'D-2', 'kind' => '1', 'no' => '43', 'st' => '0'],
                ], 'next' => 2])
                ->push(['rows' => [
                    ['uid' => 'D-3', 'kind' => '7', 'no' => 'contract', 'st' => '1'],
                    ['uid' => 'D-4', 'kind' => '3', 'no' => '44', 'st' => '77', 'seller' => '305123456'],
                    ['uid' => 'D-5', 'kind' => '2', 'no' => '45', 'st' => '1', 'seller' => '399999999'],
                ], 'next' => null]),
        ]);

        $driver = new ConfiguredEDocumentDriver('alpha', $this->pageApi());
        $this->assertSame([], $driver->mappingProblems());

        $page = $driver->changedSince(null, CarbonImmutable::parse('2026-11-01 00:00', 'Asia/Tashkent'));

        $this->assertSame(['D-1', 'D-4'], array_map(fn (EDocumentData $document): string => $document->operatorDocumentId, $page->documents), 'Draft, other type and other seller are skipped.');
        [$signed, $unknown] = $page->documents;
        $this->assertSame(EDocumentType::Faktura, $signed->type);
        $this->assertSame(EDocumentSubtype::Corrected, $signed->subtype);
        $this->assertSame(EDocumentStatus::Signed, $signed->status);
        $this->assertSame('307654321', $signed->buyerTaxId);
        $this->assertSame(1000.5, $signed->total);
        $this->assertSame('2026-11-21 09:15', $signed->actionAt?->format('Y-m-d H:i'));
        $this->assertSame(EDocumentType::Ttn, $unknown->type);
        $this->assertFalse($unknown->statusKnown);
        $this->assertSame(EDocumentStatus::Waiting, $unknown->status);
        $this->assertSame('77', $unknown->rawStatus);
        $this->assertSame('2026-11-21T09:15:00+05:00', $page->nextCursor);

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('X-Key', self::TOKEN)
            && str_contains($request->url(), 'box=out') && str_contains($request->url(), 'from=2026-11-01') && str_contains($request->url(), 'size=2') && str_contains($request->url(), 'p=2'));

        $found = $driver->find('D-1');
        $this->assertSame(EDocumentStatus::Rejected, $found?->status);
        $this->assertSame('Xato summa', $found?->rejectionReason);
    }

    public function test_a_cursor_paginated_api_with_bearer_auth_and_nested_fields(): void
    {
        Http::fake([
            'beta.test/api/v2/outgoing/X1' => Http::response([], 404),
            'beta.test/api/v2/outgoing?*' => Http::sequence()
                ->push(['result' => ['items' => [
                    ['meta' => ['id' => 'X1', 'roaming' => 'R-1', 'sentAt' => '2026-11-20T05:00:00Z', 'updatedAt' => '2026-11-21T04:00:00Z'], 'doc' => ['type' => 'invoice', 'number' => 'INV/7', 'date' => '2026-11-20'], 'parties' => ['buyer' => ['tin' => '307654321', 'name' => 'Samarqand Agro']], 'amounts' => ['total' => 5000], 'state' => ['code' => 'accepted', 'at' => '2026-11-21']],
                ], 'nextCursor' => 'abc']])
                ->push(['result' => ['items' => [
                    ['meta' => ['id' => 'X2'], 'doc' => ['type' => 'waybill', 'number' => 'TTN-1'], 'state' => ['code' => 'sent']],
                    ['meta' => ['id' => 'X3'], 'doc' => ['type' => 'act', 'number' => 'A-1', 'replaces' => 'R-1'], 'state' => ['code' => 'declined']],
                ], 'nextCursor' => null]]),
        ]);

        $driver = new ConfiguredEDocumentDriver('beta', $this->cursorApi());
        $page = $driver->changedSince(null, CarbonImmutable::parse('2026-11-01'));

        $this->assertSame(['X1', 'X3'], array_map(fn (EDocumentData $document): string => $document->operatorDocumentId, $page->documents), 'Beta has no e-TTN.');
        [$invoice, $act] = $page->documents;
        $this->assertSame('R-1', $invoice->roamingId);
        $this->assertSame(EDocumentStatus::Signed, $invoice->status);
        $this->assertTrue($invoice->actionDateOnly);
        $this->assertSame('2026-11-20 10:00', $invoice->sentAt?->format('Y-m-d H:i'), 'UTC converted to Tashkent.');
        $this->assertSame(EDocumentStatus::Rejected, $act->status);
        $this->assertSame('R-1', $act->correctsRef);

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer '.self::TOKEN) && str_contains($request->url(), 'after=abc'));
        $this->assertNull($driver->find('X1'), '404 = the operator no longer has it.');
    }

    public function test_query_auth_puts_the_token_in_the_query_and_the_probe_masks_it(): void
    {
        config(['e_documents.drivers.gamma' => $this->pageApi(['label' => 'Gamma', 'auth' => ['style' => 'query', 'name' => 'api_key'], 'list' => ['pagination' => 'none']])]);
        Http::fake(['alpha.test/*' => Http::response(['rows' => [['uid' => 'G-1', 'kind' => '1', 'no' => '1', 'st' => '1']]])]);

        $this->artisan('e-documents:probe', ['operator' => 'gamma'])
            ->expectsOutputToContain('api_key=%2A%2A%2A')
            ->doesntExpectOutputToContain(self::TOKEN)
            ->expectsOutputToContain('G-1')
            ->assertSuccessful();

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'api_key='.self::TOKEN));
    }

    public function test_the_probe_reads_one_document_and_shows_why_others_are_skipped(): void
    {
        config(['e_documents.drivers.alpha' => $this->pageApi()]);
        Http::fake(['alpha.test/docs/D-2' => Http::response(['row' => ['uid' => 'D-2', 'kind' => '1', 'no' => '9', 'st' => '0']])]);

        $this->artisan('e-documents:probe', ['operator' => 'alpha', '--id' => 'D-2'])
            ->expectsOutputToContain('/docs/D-2')
            ->expectsOutputToContain(__('e_documents.probe.skip_draft'))
            ->assertSuccessful();

        $this->artisan('e-documents:probe', ['operator' => 'nobody'])->assertFailed();
        $this->assertSame(0, EDocument::count(), 'The probe saves nothing.');
    }

    public function test_an_incomplete_mapping_is_reported_not_crashed_on(): void
    {
        $broken = $this->pageApi(['auth' => ['style' => 'cookie'], 'list' => ['path' => null, 'pagination' => 'cursor'], 'find' => ['path' => '/docs'], 'status_map' => ['5' => 'archived']]);
        unset($broken['fields']['number']);
        $driver = new ConfiguredEDocumentDriver('alpha', $broken);

        $problems = implode("\n", $driver->mappingProblems());
        foreach (['list.path', 'fields.number', 'auth.style', 'list.cursor_param', '{id}', 'status_map.5'] as $expected) {
            $this->assertStringContainsString($expected, $problems);
        }

        $this->expectException(EDocumentException::class);
        $driver->changedSince(null, CarbonImmutable::now());
    }

    public function test_the_sync_logs_and_the_sync_page_shows_mapping_incomplete(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $broken = $this->pageApi(['list' => ['path' => '']]);
        config(['e_documents.operators' => ['alpha'], 'e_documents.drivers.alpha' => $broken]);
        $this->app->forgetInstance(EDocumentDrivers::class);
        Http::fake();

        $log = app(EDocumentSync::class)->run();

        $this->assertSame(IntegrationLogStatus::Failed, $log->status);
        $this->assertStringContainsString('list.path', (string) $log->error);
        Http::assertNothingSent();
        $this->assertStringNotContainsString(self::TOKEN, IntegrationLog::query()->get()->toJson());

        Livewire::actingAs(User::factory()->create()->assignRole('admin'))->test(OneCSync::class)
            ->assertSee('data-e-mapping-problem="alpha"', false)
            ->assertSee(__('e_documents.mapping.incomplete', ['operator' => 'Alpha', 'problems' => __('e_documents.mapping.missing', ['path' => 'list.path'])]));
    }

    public function test_a_fourth_operator_is_only_config_and_its_documents_import_end_to_end(): void
    {
        config(['e_documents.operators' => ['beta'], 'e_documents.drivers.beta' => $this->cursorApi()]);
        $this->app->forgetInstance(EDocumentDrivers::class);
        Http::fake(['beta.test/*' => Http::response(['result' => ['items' => [
            ['meta' => ['id' => 'X9', 'updatedAt' => '2026-11-21T04:00:00Z'], 'doc' => ['type' => 'invoice', 'number' => '9', 'date' => '2026-11-20'], 'parties' => ['buyer' => ['tin' => '307654321']], 'state' => ['code' => 'sent']],
        ], 'nextCursor' => null]])]);

        $log = app(EDocumentSync::class)->run();

        $this->assertSame(IntegrationLogStatus::Success, $log->status);
        $document = EDocument::sole();
        $this->assertSame('beta', $document->operator);
        $this->assertSame(['beta' => 'X9'], $document->operator_refs);
        $this->assertSame('Beta', EDocumentDrivers::label('beta'));
    }

    public function test_the_shipped_guess_entries_are_complete(): void
    {
        foreach (['didox', 'hippo', 'soliq'] as $key) {
            $this->assertSame([], (new ConfiguredEDocumentDriver($key))->mappingProblems(), $key);
        }

        $this->assertNotContains('ttn', config('e_documents.drivers.soliq.types'));
    }
}
