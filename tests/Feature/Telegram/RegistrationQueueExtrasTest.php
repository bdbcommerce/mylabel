<?php

namespace Tests\Feature\Telegram;

use App\Enums\CompanyType;
use App\Enums\ContactStatus;
use App\Enums\RegistrationStatus;
use App\Livewire\Crm\Registrations\Index;
use App\Models\Company;
use App\Models\CompanyRegistration;
use App\Models\CompanyUser;
use App\Models\PriceType;
use App\Models\User;
use App\Services\Registrations\StirCheck;
use App\Services\Stir\StirLookup;
use App\Services\Stir\StirLookupResult;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Registrations queue extras (telegram-intake mockup screen 3) and the price type at approval (user, 2026-10-23).
 */
class RegistrationQueueExtrasTest extends TestCase
{
    use RefreshDatabase;

    private PriceType $clientType;

    private PriceType $dealerType;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        Queue::fake();
        $this->dealerType = PriceType::factory()->create(['code' => 'dealer', 'name' => 'Diler', 'is_default' => false]);
        $this->clientType = PriceType::factory()->create(['code' => 'client', 'name' => 'Mijoz', 'is_default' => false]);
    }

    private function staff(string $role = 'admin'): User
    {
        return tap(User::factory()->create())->assignRole($role);
    }

    private function pendingRegistration(array $attributes = []): CompanyRegistration
    {
        $registration = CompanyRegistration::factory()->create($attributes);
        CompanyUser::create(['company_id' => $registration->company_id, 'user_id' => $registration->user_id, 'status' => ContactStatus::Pending]);

        return $registration;
    }

    private function joinRegistration(Company $company, array $types): CompanyRegistration
    {
        return $this->pendingRegistration(['company_id' => $company->id, 'joined_existing_company' => true, 'company_types' => $types]);
    }

    private function fakeStirLookup(?StirLookupResult $result, bool $fails = false): void
    {
        $this->app->instance(StirLookup::class, new class($result, $fails) implements StirLookup
        {
            public function __construct(private ?StirLookupResult $result, private bool $fails) {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function find(string $stir): ?StirLookupResult
            {
                if ($this->fails) {
                    throw new RuntimeException('registry down');
                }

                return $this->result;
            }
        });
    }

    public function test_pending_is_a_queue_oldest_first_and_other_chips_are_newest_first(): void
    {
        $older = $this->pendingRegistration(['full_name' => 'Avval Yozgan', 'created_at' => now()->subDays(2)]);
        $newer = $this->pendingRegistration(['full_name' => 'Keyin Yozgan', 'created_at' => now()->subHour()]);

        $this->actingAs($this->staff())->get(route('crm.registrations'))->assertSeeInOrder([$older->full_name, $newer->full_name]);
        $this->actingAs($this->staff())->get(route('crm.registrations', ['status' => '']))->assertSeeInOrder([$newer->full_name, $older->full_name]);
    }

    public function test_the_list_shows_the_case_and_the_stir_badge(): void
    {
        $existing = Company::factory()->create(['legal_name' => 'Chilonzor Klinikasi MChJ']);
        $this->joinRegistration($existing, [CompanyType::Buyer->value])->update(['stir_lookup' => null]);
        $this->pendingRegistration(['stir_lookup' => ['status' => StirCheck::FOUND, 'legal_name' => 'Alfa Print MChJ']]);

        $this->actingAs($this->staff())->get(route('crm.registrations'))
            ->assertSee(__('crm.registrations.case.join', ['company' => 'Chilonzor Klinikasi MChJ']))
            ->assertSee(__('crm.registrations.case.new'))
            ->assertSee('data-stir-status="found"', false)
            ->assertSee('data-stir-status="not_checked"', false);
    }

    public function test_the_quick_view_opens_from_the_url_and_closes(): void
    {
        $registration = $this->pendingRegistration();

        Livewire::actingAs($this->staff('sales-manager'))->withQueryParams(['registration' => (string) $registration->id])->test(Index::class)
            ->assertSee(['data-quick-view', 'data-action="approve-registration"'], false)
            ->call('closeRegistration')
            ->assertDontSee('data-quick-view', false)
            ->call('openRegistration', $registration->id)
            ->assertSee('data-quick-view', false);
    }

    public function test_check_stir_again_says_clearly_when_the_lookup_is_not_configured(): void
    {
        $registration = $this->pendingRegistration(['stir_lookup' => null]);

        Livewire::actingAs($this->staff())->test(Index::class)
            ->call('openRegistration', $registration->id)
            ->assertSee(__('crm.registrations.stir_check.hint.not_checked'))
            ->call('recheckStir', $registration->id)
            ->assertSet('notice', __('crm.registrations.stir_check.notice.not_configured'))
            ->assertSee(__('crm.registrations.stir_check.hint.not_configured'));

        $this->assertSame(StirCheck::NOT_CONFIGURED, $registration->refresh()->stir_lookup['status']);
    }

    public function test_check_stir_again_records_a_registry_match_a_miss_and_an_outage(): void
    {
        $registration = $this->pendingRegistration();
        $component = Livewire::actingAs($this->staff())->test(Index::class)->call('openRegistration', $registration->id);

        $this->fakeStirLookup(null, fails: true);
        $component->call('recheckStir', $registration->id)->assertSee('data-stir-status="failed"', false);

        $this->fakeStirLookup(null);
        $component->call('recheckStir', $registration->id)->assertSee('data-stir-status="not_found"', false);

        $this->fakeStirLookup(new StirLookupResult($registration->tax_id, 'Registry Nomi MChJ'));
        $component->call('recheckStir', $registration->id)
            ->assertSee('data-stir-status="found"', false)
            ->assertSee('Registry Nomi MChJ')
            ->assertDontSee('data-action="recheck-stir"', false);
    }

    public function test_approving_a_new_buyer_company_gives_it_the_client_price_type_by_default(): void
    {
        $registration = $this->pendingRegistration();

        Livewire::actingAs($this->staff())->test(Index::class)
            ->call('openRegistration', $registration->id)
            ->assertSee(__('crm.registrations.price_type'))
            ->call('approve', $registration->id)
            ->assertReturned(null);

        $this->assertSame($this->clientType->id, $registration->company->refresh()->price_type_id);
    }

    public function test_the_approver_may_choose_another_price_type_for_a_new_buyer(): void
    {
        $registration = $this->pendingRegistration();

        Livewire::actingAs($this->staff())->test(Index::class)->call('approve', $registration->id, null, $this->dealerType->id)->assertReturned(null);

        $this->assertSame($this->dealerType->id, $registration->company->refresh()->price_type_id);
    }

    public function test_an_unknown_price_type_is_refused(): void
    {
        $registration = $this->pendingRegistration();

        Livewire::actingAs($this->staff())->test(Index::class)
            ->call('approve', $registration->id, null, 999999)
            ->assertReturned(__('crm.registrations.errors.price_type'));

        $this->assertSame(RegistrationStatus::Pending, $registration->refresh()->status);
    }

    public function test_a_join_keeps_the_companys_price_type_and_adds_only_ticked_requested_types(): void
    {
        $company = Company::factory()->create(['price_type_id' => $this->dealerType->id, 'is_client' => true, 'is_supplier' => false, 'is_transport' => false]);
        $registration = $this->joinRegistration($company, [CompanyType::Buyer->value, CompanyType::Supplier->value, CompanyType::Transport->value]);

        Livewire::actingAs($this->staff())->test(Index::class)
            ->call('openRegistration', $registration->id)
            ->assertSee(__('crm.registrations.also_add_type', ['type' => CompanyType::Supplier->label()]))
            ->assertSee(__('crm.registrations.also_add_type', ['type' => CompanyType::Transport->label()]))
            ->assertDontSee(__('crm.registrations.also_add_type', ['type' => CompanyType::Buyer->label()]))
            ->assertDontSee(__('crm.registrations.price_type'))
            ->call('approve', $registration->id, null, $this->clientType->id, ['supplier', 'other'])
            ->assertReturned(null);

        $company->refresh();
        $this->assertSame($this->dealerType->id, $company->price_type_id);
        $this->assertTrue($company->is_supplier);
        $this->assertFalse($company->is_transport, 'Unticked: not added.');
        $this->assertFalse($company->is_other, 'Not requested: ignored.');
        $this->assertTrue($registration->user->refresh()->hasRole('supplier'));
    }

    public function test_a_join_approved_without_ticks_changes_no_types(): void
    {
        $company = Company::factory()->create(['is_client' => true, 'is_supplier' => false]);
        $registration = $this->joinRegistration($company, [CompanyType::Supplier->value]);

        Livewire::actingAs($this->staff())->test(Index::class)->call('approve', $registration->id)->assertReturned(null);

        $this->assertFalse($company->refresh()->is_supplier);
        $this->assertFalse($registration->user->refresh()->hasRole('supplier'));
    }

    public function test_a_decided_registration_is_read_only_in_the_quick_view(): void
    {
        $reviewer = $this->staff('sales-manager');
        $registration = CompanyRegistration::factory()->rejected()->create(['reviewed_by' => $reviewer->id, 'rejection_reason' => 'STIR mos emas']);

        Livewire::actingAs($this->staff())->test(Index::class)
            ->call('openRegistration', $registration->id)
            ->assertSee('data-decided', false)
            ->assertSee('STIR mos emas')
            ->assertSee($reviewer->name)
            ->assertDontSee('data-action="approve-registration"', false);
    }
}
