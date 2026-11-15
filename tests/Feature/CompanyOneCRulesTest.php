<?php

namespace Tests\Feature;

use App\Enums\DocumentHistoryEvent;
use App\Enums\OneCSyncType;
use App\Enums\RegistrationStatus;
use App\Enums\SyncTrigger;
use App\Models\Company;
use App\Models\CompanyRegistration;
use App\Models\PriceType;
use App\Models\User;
use App\Services\OneC\SyncRunner;
use App\Services\Pricing\DefaultPriceType;
use App\Services\Registrations\RegistrationReview;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * S8 decisions 1, 2 and 9: the 1C company import switches client/supplier flags on only, fills the price type only
 * when empty, never restores a CRM-archived company (and logs it); only an admin approves a registration with a
 * price type other than Client.
 */
class CompanyOneCRulesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm',
            'one_c.token' => 'secret',
            'one_c.endpoints.companies.method' => 'GET',
            'one_c.endpoints.companies.path' => '/companies',
            'one_c.endpoints.companies.records_path' => 'items',
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $records
     */
    private function import(array $records): void
    {
        Http::fake(['1c.test/*' => Http::response(['items' => $records])]);
        app(SyncRunner::class)->run(OneCSyncType::Companies, SyncTrigger::Manual, User::factory()->create());
    }

    public function test_flags_only_switch_on_and_the_price_type_is_filled_only_when_empty(): void
    {
        $crmType = PriceType::factory()->create(['external_1c_id' => 'PT-CRM']);
        $oneCType = PriceType::factory()->create(['external_1c_id' => 'PT-1C']);
        $kept = Company::factory()->create(['external_1c_id' => 'K-1', 'is_client' => true, 'is_supplier' => false, 'price_type_id' => $crmType->id]);
        $empty = Company::factory()->create(['external_1c_id' => 'K-2', 'price_type_id' => null]);

        $this->import([
            ['external_1c_id' => 'K-1', 'legal_name' => 'A', 'is_client' => false, 'is_supplier' => true, 'price_type_external_id' => 'PT-1C'],
            ['external_1c_id' => 'K-2', 'legal_name' => 'B', 'price_type_external_id' => 'PT-1C'],
        ]);

        $kept->refresh();
        $this->assertTrue($kept->is_client, '1C never switches a flag off');
        $this->assertTrue($kept->is_supplier, '1C may switch a flag on');
        $this->assertSame($crmType->id, $kept->price_type_id, 'CRM-owned once set');
        $this->assertSame($oneCType->id, $empty->fresh()->price_type_id);
        $this->assertSame('is_supplier', $kept->statusHistory()->where('event', DocumentHistoryEvent::FieldChanged)->sole()->meta['field']);
    }

    public function test_an_archived_company_stays_archived_and_the_history_says_so(): void
    {
        $archived = Company::factory()->create(['external_1c_id' => 'K-9', 'legal_name' => 'Old']);
        $archived->delete();

        $this->import([['external_1c_id' => 'K-9', 'legal_name' => 'New name']]);

        $company = Company::withTrashed()->find($archived->id);
        $this->assertTrue($company->trashed());
        $this->assertSame('New name', $company->legal_name);
        $this->assertSame(DocumentHistoryEvent::KeptArchivedFromOneC, $company->statusHistory()->sole()->event);
    }

    public function test_only_an_admin_approves_with_dealer_prices(): void
    {
        $client = PriceType::factory()->create(['code' => 'client']);
        $dealer = PriceType::factory()->create(['code' => 'dealer']);
        $company = Company::factory()->pendingRegistration()->create(['tax_id' => '305000777']);
        $registration = CompanyRegistration::factory()->create(['company_id' => $company->id, 'tax_id' => '305000777', 'status' => RegistrationStatus::Pending]);
        $manager = User::factory()->create()->assignRole('sales-manager');

        try {
            app(RegistrationReview::class)->approve($registration, $manager, priceTypeId: $dealer->id, stirChecked: true);
            $this->fail('dealer prices are admin-only');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('priceTypeId', $exception->errors());
        }

        $this->actingAs($manager);
        $this->assertSame([$client->id], DefaultPriceType::assignableBy($manager)->pluck('id')->all());

        app(RegistrationReview::class)->approve($registration, User::factory()->create()->assignRole('admin'), priceTypeId: $dealer->id, stirChecked: true);
        $this->assertSame($dealer->id, $company->fresh()->price_type_id);
    }
}
