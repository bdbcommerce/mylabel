<?php

namespace Tests\Feature\Crm;

use App\Enums\DocumentHistoryEvent;
use App\Enums\OneCSyncType;
use App\Enums\RegistrationStatus;
use App\Jobs\RunOneCSync;
use App\Livewire\Crm\Clients\Create;
use App\Models\Company;
use App\Models\CompanyRegistration;
use App\Models\PriceType;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S8 New company: STIR required (9 or 14 digits), duplicates refused (approved / archived / pending registration),
 * admin branch override with a logged reason, foreign suppliers, purchase managers create suppliers only, a
 * sales-manager creator becomes the manager and gives the Client price type only, queued for 1C create-by-STIR.
 */
class CompanyCreateTest extends TestCase
{
    use RefreshDatabase;

    private PriceType $client;

    private PriceType $dealer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->client = PriceType::factory()->create(['code' => 'client', 'name' => 'Mijoz']);
        $this->dealer = PriceType::factory()->create(['code' => 'dealer', 'name' => 'Diler']);
    }

    private function staff(string $role): User
    {
        return User::factory()->create()->assignRole($role);
    }

    public function test_who_opens_new_company(): void
    {
        foreach (['admin' => 200, 'sales-manager' => 200, 'operator' => 200, 'purchase-manager' => 200, 'finance' => 403, 'technical-service' => 403, 'delivery' => 403] as $role => $status) {
            $this->actingAs($this->staff($role))->get(route('crm.clients.create'))->assertStatus($status);
        }
    }

    public function test_a_sales_manager_creates_a_client_as_its_manager_with_the_client_price_type(): void
    {
        $manager = $this->staff('sales-manager');

        Livewire::actingAs($manager)->test(Create::class)
            ->set('taxId', '305 111 222')
            ->set('legalName', 'Baraka Market MChJ')
            ->set('contact.phone', '90 123 45 67')
            ->set('contact.name', 'Akmal Karimov')
            ->call('createCompany')
            ->assertHasNoErrors();

        $company = Company::where('tax_id', '305111222')->sole();
        $this->assertSame($manager->id, $company->manager_id);
        $this->assertSame($this->client->id, $company->price_type_id);
        $this->assertSame(RegistrationStatus::Approved, $company->registration_status);
        $this->assertTrue($company->is_client);
        $this->assertSame('998901234567', $company->defaultContact->phone);
        $this->assertTrue($company->defaultContact->hasRole('customer'));
        $this->assertSame(1, $company->statusHistory()->whereNull('event')->count(), 'created');

        // Dealer prices are admin-only (decision 2), even when posted directly.
        Livewire::actingAs($manager)->test(Create::class)
            ->set('taxId', '305111333')->set('legalName', 'Dealer Try')->set('priceTypeId', (string) $this->dealer->id)
            ->call('createCompany')
            ->assertHasErrors('priceTypeId');
        $this->assertFalse(Company::where('tax_id', '305111333')->exists());
    }

    public function test_the_stir_is_required_and_shaped(): void
    {
        Livewire::actingAs($this->staff('admin'))->test(Create::class)
            ->set('legalName', 'X')->call('createCompany')->assertHasErrors('taxId')
            ->set('taxId', '12345')->call('createCompany')->assertHasErrors('taxId')
            ->set('taxId', '12345678901234')->call('createCompany')->assertHasNoErrors();
    }

    public function test_duplicates_are_refused_with_a_link_and_an_admin_may_create_a_branch(): void
    {
        $existing = Company::factory()->create(['tax_id' => '305111222', 'legal_name' => 'Baraka Market']);

        Livewire::actingAs($this->staff('operator'))->test(Create::class)
            ->set('taxId', '305111222')->set('legalName', 'Again')
            ->assertSee('data-duplicate="approved"', false)
            ->assertSee(route('crm.clients.show', $existing), false)
            ->assertDontSee('data-action="create-branch"', false)
            ->call('createCompany', 'Chilonzor filiali')
            ->assertHasErrors('taxId');
        $this->assertSame(1, Company::where('tax_id', '305111222')->count());

        Livewire::actingAs($this->staff('admin'))->test(Create::class)
            ->set('taxId', '305111222')->set('legalName', 'Baraka Market Chilonzor')
            ->assertSee('data-action="create-branch"', false)
            ->call('createCompany', 'Chilonzor filiali')
            ->assertHasNoErrors();

        $branch = Company::where('tax_id', '305111222')->whereKeyNot($existing->id)->sole();
        $event = $branch->statusHistory()->where('event', DocumentHistoryEvent::CreatedAsBranch)->sole();
        $this->assertSame('Chilonzor filiali', $event->comment);
        $this->assertSame('branch', $event->meta['reason']);
    }

    public function test_archived_and_pending_duplicates_are_refused_too(): void
    {
        $archived = Company::factory()->create(['tax_id' => '305000001']);
        $archived->delete();
        $pending = Company::factory()->pendingRegistration()->create(['tax_id' => '305000002']);
        CompanyRegistration::factory()->create(['company_id' => $pending->id, 'tax_id' => '305000002', 'status' => RegistrationStatus::Pending]);
        $admin = $this->staff('admin');

        Livewire::actingAs($admin)->test(Create::class)->set('taxId', '305000001')->set('legalName', 'X')
            ->assertSee('data-duplicate="archived"', false)->assertSee('data-action="restore-duplicate"', false)
            ->call('createCompany', 'branch')->assertHasErrors('taxId');

        Livewire::actingAs($admin)->test(Create::class)->set('taxId', '305000002')->set('legalName', 'X')
            ->assertSee('data-duplicate="pending"', false)
            ->call('createCompany')->assertHasErrors('taxId');

        Livewire::actingAs($admin)->test(Create::class)->set('taxId', '305000001')->call('restoreDuplicate');
        $this->assertFalse($archived->fresh()->trashed());
    }

    public function test_purchase_managers_create_suppliers_only_and_foreign_ones_without_a_stir(): void
    {
        $purchaser = $this->staff('purchase-manager');

        Livewire::actingAs($purchaser)->test(Create::class)
            ->assertSet('asSupplier', true)
            ->assertSet('types.supplier', true)
            ->set('types.buyer', true)->set('taxId', '305999111')->set('legalName', 'Not a buyer')
            ->call('createCompany')->assertHasErrors('types');

        Livewire::actingAs($purchaser)->test(Create::class)
            ->set('isForeign', true)->set('country', 'ae')->set('foreignRegistrationNo', 'JAFZA-77')->set('legalName', 'Gulf Barcode FZE')
            ->call('createCompany')->assertHasNoErrors();

        $foreign = Company::where('foreign_registration_no', 'JAFZA-77')->sole();
        $this->assertTrue($foreign->is_foreign);
        $this->assertSame('AE', $foreign->country);
        $this->assertNull($foreign->tax_id);
        $this->assertTrue($foreign->is_supplier);
        $this->assertFalse($foreign->is_client);
        $this->assertNull($foreign->manager_id);

        Livewire::actingAs($purchaser)->test(Create::class)
            ->set('isForeign', true)->set('country', 'AE')->set('foreignRegistrationNo', 'JAFZA-77')->set('legalName', 'Again')
            ->call('createCompany')->assertHasErrors('foreignRegistrationNo');
    }

    public function test_a_new_company_is_queued_for_1c_create_by_stir_when_configured(): void
    {
        Queue::fake();
        config(['one_c.base_url' => 'https://1c.test/hs/crm', 'one_c.token' => 'secret', 'one_c.endpoints.company_create.method' => 'POST', 'one_c.endpoints.company_create.path' => '/kontragent']);

        Livewire::actingAs($this->staff('admin'))->test(Create::class)->set('taxId', '305123123')->set('legalName', 'To 1C')->call('createCompany');

        $company = Company::where('tax_id', '305123123')->sole();
        Queue::assertPushed(RunOneCSync::class, fn (RunOneCSync $job): bool => $job->uniqueId() === OneCSyncType::CompanyCreate->value.':'.$company->id);
        $this->actingAs($this->staff('admin'))->get(route('crm.clients.show', $company))->assertSee('data-flag="waiting-1c"', false);
    }
}
