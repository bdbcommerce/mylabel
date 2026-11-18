<?php

namespace Tests\Feature\Investments;

use App\Enums\CompanyType;
use App\Enums\DocumentHistoryEvent;
use App\Enums\InvestmentAgreementStatus;
use App\Livewire\Crm\Clients\Show;
use App\Models\Company;
use App\Models\InvestmentAgreement;
use App\Models\User;
use App\Services\Companies\CompanyManager;
use App\Services\Documents\TransitionNotAllowed;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S12b G1, G2, G4: the investor flag on a company: set only with investments.manage, logged, hidden from users
 * without investments.view; open agreements keep the company from being archived and the flag from being cleared.
 */
class InvestorFlagTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $finance;

    private User $salesManager;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create()->assignRole('admin');
        $this->finance = User::factory()->create()->assignRole('finance');
        $this->salesManager = User::factory()->create()->assignRole('sales-manager');
        $this->company = Company::factory()->managedBy($this->salesManager)->create();
    }

    private function companies(): CompanyManager
    {
        return app(CompanyManager::class);
    }

    public function test_finance_sets_the_flag_and_it_is_logged(): void
    {
        $this->companies()->setInvestor($this->company, $this->finance, true);

        $this->assertTrue($this->company->fresh()->is_investor);
        $this->assertTrue($this->company->fresh()->is_client, 'A client may also be an investor.');
        $row = $this->company->statusHistory()->where('event', DocumentHistoryEvent::FieldChanged)->where('meta->field', 'is_investor')->sole();
        // assertEquals: MySQL reorders JSON object keys.
        $this->assertEquals(['field' => 'is_investor', 'old' => '0', 'new' => '1'], $row->meta);
        $this->assertSame($this->finance->id, $row->user_id);
        $this->assertNotContains(CompanyType::Investor, $this->company->fresh()->types());
    }

    public function test_users_without_investments_manage_cannot_set_it(): void
    {
        $this->expectException(AuthorizationException::class);
        $this->companies()->setInvestor($this->company, $this->salesManager, true);
    }

    public function test_the_history_row_is_hidden_from_users_without_investments_view(): void
    {
        $this->companies()->setInvestor($this->company, $this->finance, true);

        $flagRows = fn (User $user) => Livewire::actingAs($user)->test(Show::class, ['company' => $this->company])->instance()->history()
            ->filter(fn ($row): bool => ($row->meta['field'] ?? null) === 'is_investor');

        $this->assertCount(0, $flagRows($this->salesManager));
        $this->assertCount(1, $flagRows($this->admin));
        // The other rows stay visible (creation-type rows without meta included).
        $this->company->statusHistory()->create(['to_status' => 'active', 'source' => 'user']);
        $this->assertCount(1, Livewire::actingAs($this->salesManager)->test(Show::class, ['company' => $this->company])->instance()->history());
    }

    public function test_the_types_card_keeps_the_flag_and_allows_an_investor_only_company(): void
    {
        $investor = Company::factory()->investorOnly()->create();
        $this->companies()->setInvestor($this->company, $this->finance, true);

        $this->companies()->saveTypes($this->company, $this->admin, ['buyer' => true, 'supplier' => true]);
        $this->assertTrue($this->company->fresh()->is_investor, 'Saving the general types never clears the investor flag.');

        $this->companies()->saveTypes($investor, $this->admin, []);
        $this->assertTrue($investor->fresh()->is_investor);
    }

    public function test_an_open_agreement_blocks_archive_and_clearing_the_flag(): void
    {
        $this->companies()->setInvestor($this->company, $this->finance, true);
        $agreement = InvestmentAgreement::factory()->active()->create(['company_id' => $this->company->id]);

        $this->assertSame(1, $this->companies()->openDocuments($this->company->fresh())['investments']);

        try {
            $this->companies()->archive($this->company->fresh(), $this->admin, 'Yopildi');
            $this->fail('Archive must be refused.');
        } catch (TransitionNotAllowed) {
            $this->assertFalse($this->company->fresh()->trashed());
        }

        try {
            $this->companies()->setInvestor($this->company->fresh(), $this->finance, false);
            $this->fail('Clearing the flag must be refused.');
        } catch (TransitionNotAllowed $exception) {
            $this->assertSame(__('investments.errors.flag_has_agreements'), $exception->getMessage());
        }

        $agreement->forceFill(['status' => InvestmentAgreementStatus::Closed])->save();
        $this->assertSame(0, $this->companies()->openDocuments($this->company->fresh())['investments']);
        $this->companies()->setInvestor($this->company->fresh(), $this->finance, false);
        $this->assertFalse($this->company->fresh()->is_investor);
    }
}
