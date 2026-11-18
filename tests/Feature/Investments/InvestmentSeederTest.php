<?php

namespace Tests\Feature\Investments;

use App\Enums\InvestmentAgreementStatus;
use App\Models\Company;
use App\Models\InvestmentAgreement;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payments\CreditPosition;
use Database\Seeders\DevStaffSeeder;
use Database\Seeders\InvestmentSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SampleDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * S12b Part A demo data on top of the sample data: two investors (one also a client), one active agreement with
 * tagged POs and a linked contribution, one draft renewal.
 */
class InvestmentSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_seeds_the_investment_demo_through_the_real_services(): void
    {
        $this->seed([RolePermissionSeeder::class, DevStaffSeeder::class]);
        User::factory()->create()->assignRole('admin');
        $this->seed(SampleDataSeeder::class);
        $client = Company::where('tax_id', '315123456')->sole();
        $creditBefore = CreditPosition::credit($client->id);

        $this->seed(InvestmentSeeder::class);

        $this->assertSame(2, Company::where('is_investor', true)->count());
        $this->assertTrue($client->fresh()->is_client && $client->fresh()->is_investor);
        $this->assertFalse(Company::where('tax_id', '31204857610023')->sole()->is_client);

        $active = InvestmentAgreement::where('status', InvestmentAgreementStatus::Active)->sole();
        $this->assertSame($client->id, $active->company_id);
        $this->assertSame(2, $active->purchaseOrders()->count());
        $this->assertSame(1, $active->contributions()->active()->count());
        $this->assertEquals(250_000_000, (float) $active->contributions()->sum('amount'));
        $this->assertNotNull(Payment::where('investment_agreement_id', $active->id)->sole());
        $this->assertSame($creditBefore, CreditPosition::credit($client->id), 'The contribution is never client credit.');

        $renewal = InvestmentAgreement::where('status', InvestmentAgreementStatus::Draft)->sole();
        $this->assertSame($active->id, $renewal->renewed_from_id);
        $this->assertSame('2027-03-01', $renewal->starts_on->toDateString());

        // Running it again changes nothing.
        $this->seed(InvestmentSeeder::class);
        $this->assertSame(2, InvestmentAgreement::count());
    }
}
