<?php

namespace Tests\Feature\Investments;

use App\Enums\InvestmentAgreementStatus;
use App\Enums\InvestmentCarryStatus;
use App\Enums\InvestmentPayoutStatus;
use App\Enums\InvestmentSettlementStatus;
use App\Models\Company;
use App\Models\GoodsReceipt;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentCarryItem;
use App\Models\InvestmentCarryWriteoff;
use App\Models\InvestmentPayout;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\Payments\CreditPosition;
use Database\Seeders\DevStaffSeeder;
use Database\Seeders\InvestmentSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SampleDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * S12b demo data on top of the sample data (Part A + Part B): two investors (one also a client); an active agreement
 * with tagged POs, a linked contribution and a draft renewal; a settled period with carry-over into its active renewal
 * and two payouts (one paid, one approved); a run-off agreement with a write-off proposal.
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
        $individual = Company::where('tax_id', '31204857610023')->sole();
        $this->assertFalse($individual->is_client);
        $this->assertSame($creditBefore, CreditPosition::credit($client->id), 'Contributions are never client credit.');

        // Part A: the client's active chain.
        $active = InvestmentAgreement::where('company_id', $client->id)->where('status', InvestmentAgreementStatus::Active)->sole();
        $this->assertSame(2, $active->purchaseOrders()->count());
        $this->assertEquals(250_000_000, (float) $active->contributions()->active()->sum('amount'));
        $this->assertSame($active->id, InvestmentAgreement::where('status', InvestmentAgreementStatus::Draft)->sole()->renewed_from_id);

        // Part B: the settled period with carry-over into its active renewal, two payouts.
        $k1 = InvestmentAgreement::where('company_id', $individual->id)->where('status', InvestmentAgreementStatus::Settled)->sole();
        $k2 = InvestmentAgreement::where('renewed_from_id', $k1->id)->sole();
        $this->assertSame(InvestmentAgreementStatus::Active, $k2->status);
        $this->assertSame(InvestmentSettlementStatus::Approved, $k1->settlements()->sole()->status);
        $this->assertGreaterThan(0, InvestmentCarryItem::where('to_agreement_id', $k2->id)->where('status', InvestmentCarryStatus::Open)->count());
        $this->assertSame([InvestmentPayoutStatus::Approved, InvestmentPayoutStatus::Paid],
            InvestmentPayout::where('investment_agreement_id', $k1->id)->get()->pluck('status')->sortBy(fn ($status) => $status->value)->values()->all());
        $this->assertNotNull(Payment::where('investment_agreement_id', $k1->id)->where('direction', 'outgoing')->sole());

        // The run-off agreement with a write-off proposal.
        $runOff = InvestmentAgreement::where('status', InvestmentAgreementStatus::RunOff)->sole();
        $this->assertSame($client->id, $runOff->company_id);
        $this->assertNotNull($runOff->run_off_next_settlement_on);
        $this->assertSame(1, InvestmentCarryWriteoff::whereNull('approved_at')->whereNull('rejected_at')->count());

        // G10: every tag predates the first approval of a receipt of its PO.
        foreach (PurchaseOrder::whereNotNull('investment_agreement_id')->get() as $purchaseOrder) {
            $firstApproval = GoodsReceipt::where('purchase_order_id', $purchaseOrder->id)->whereNotNull('approved_at')->min('approved_at');

            if ($firstApproval !== null) {
                $this->assertTrue($purchaseOrder->investment_tagged_at->lt(now()->parse($firstApproval)), "{$purchaseOrder->number} tagged after its receipt was approved.");
            }
        }

        // Running it again changes nothing.
        $this->seed(InvestmentSeeder::class);
        $this->assertSame(5, InvestmentAgreement::count());
    }
}
