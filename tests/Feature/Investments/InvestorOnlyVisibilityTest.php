<?php

namespace Tests\Feature\Investments;

use App\Livewire\Crm\Clients\Index;
use App\Livewire\Crm\Leads\Show as LeadShow;
use App\Models\Company;
use App\Models\Lead;
use App\Models\User;
use App\Services\Search\CrmSearch;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S12b (user, 2026-11-18): an investor-only company (no client / supplier / transport / other flag) is hidden from
 * users without investments.view: lists, chip counts, pickers, top-bar search, and its card answers 404. A company
 * that is also a client stays visible as a client (only its investor flag is hidden).
 */
class InvestorOnlyVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $finance;

    private User $salesManager;

    private User $operator;

    private Company $investorOnly;

    private Company $clientInvestor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create()->assignRole('admin');
        $this->finance = User::factory()->create()->assignRole('finance');
        $this->salesManager = User::factory()->create()->assignRole('sales-manager');
        $this->operator = User::factory()->create()->assignRole('operator');
        $this->investorOnly = Company::factory()->investorOnly()->create(['legal_name' => 'Qaxxorov Investor Shaxsiy']);
        $this->clientInvestor = Company::factory()->investor()->create(['legal_name' => 'Qaxxorov Savdo MChJ', 'manager_id' => null]);
    }

    private function listed(User $user): array
    {
        return Livewire::actingAs($user)->test(Index::class, ['mode' => 'customers'])->instance()->companies()->pluck('id')->all();
    }

    public function test_the_customers_list_and_its_counts_hide_investor_only_companies(): void
    {
        foreach ([$this->salesManager, $this->operator] as $user) {
            $this->assertNotContains($this->investorOnly->id, $this->listed($user));
            $this->assertContains($this->clientInvestor->id, $this->listed($user));
            $this->assertSame(1, Livewire::actingAs($user)->test(Index::class, ['mode' => 'customers'])->instance()->counts['total']);
        }

        foreach ([$this->admin, $this->finance] as $user) {
            $this->assertContains($this->investorOnly->id, $this->listed($user));
            $this->assertSame(2, Livewire::actingAs($user)->test(Index::class, ['mode' => 'customers'])->instance()->counts['total']);
        }
    }

    public function test_the_card_is_404_without_investments_view(): void
    {
        $this->actingAs($this->salesManager)->get(route('crm.clients.show', $this->investorOnly))->assertNotFound();
        $this->actingAs($this->operator)->get(route('crm.clients.show', $this->investorOnly))->assertNotFound();
        $this->actingAs($this->finance)->get(route('crm.clients.show', $this->investorOnly))->assertOk();
        $this->actingAs($this->admin)->get(route('crm.clients.show', $this->investorOnly))->assertOk();
        $this->actingAs($this->salesManager)->get(route('crm.clients.show', $this->clientInvestor))->assertOk();
        $this->assertTrue(Gate::forUser($this->operator)->denies('update', $this->investorOnly));
    }

    public function test_take_refuses_an_investor_only_company(): void
    {
        try {
            Livewire::actingAs($this->salesManager)->test(Index::class, ['mode' => 'customers'])->call('take', $this->investorOnly->id);
            $this->fail('Take must not find it.');
        } catch (ModelNotFoundException) {
            $this->assertNull($this->investorOnly->fresh()->manager_id);
        }
    }

    public function test_top_bar_search_hides_investor_only_companies(): void
    {
        $titles = fn (User $user): array => collect(app(CrmSearch::class)->search($user, 'Qaxxorov'))
            ->firstWhere('key', 'companies')['rows'] ?? [];

        $this->assertSame(['Qaxxorov Savdo MChJ'], array_column($titles($this->salesManager), 'title'));
        $this->assertCount(2, $titles($this->admin));
    }

    public function test_the_lead_company_picker_hides_investor_only_companies(): void
    {
        $lead = Lead::factory()->create(['manager_id' => $this->salesManager->id]);

        $picker = Livewire::actingAs($this->salesManager)->test(LeadShow::class, ['lead' => $lead])->set('companySearch', 'Qaxxorov');
        $this->assertSame([$this->clientInvestor->id], $picker->instance()->companyResults()->pluck('id')->all());

        $this->expectException(ModelNotFoundException::class);
        $picker->set('linkCompanyId', $this->investorOnly->id)->call('linkCompany');
    }

    public function test_offer_order_and_supplier_pickers_never_offer_an_investor_only_company(): void
    {
        $this->assertFalse(Company::query()->activeClient()->whereKey($this->investorOnly->id)->exists());
        $this->assertFalse(Company::query()->where('is_supplier', true)->whereKey($this->investorOnly->id)->exists());
        $this->assertFalse(Company::query()->where(fn ($query) => $query->where('is_transport', true)->orWhere('is_other', true)->orWhere('is_supplier', true))->whereKey($this->investorOnly->id)->exists());
    }
}
