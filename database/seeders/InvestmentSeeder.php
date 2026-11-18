<?php

namespace Database\Seeders;

use App\Enums\DocumentHistoryEvent;
use App\Enums\InvestmentPrincipalTerms;
use App\Enums\PaymentReviewFlag;
use App\Enums\PaymentStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\StatusChangeSource;
use App\Enums\SyncState;
use App\Models\Company;
use App\Models\InvestmentAgreement;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\Companies\CompanyHistory;
use App\Services\Companies\CompanyManager;
use App\Services\Documents\StatusRecorder;
use App\Services\Investments\InvestmentAgreementWorkflow;
use App\Services\Investments\InvestmentContributions;
use App\Services\Investments\InvestmentPool;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * S12b Part A demo data (local, after SampleDataSeeder), through the real services so history and guards match:
 *  - an individual investor (investor only, 14-digit PINFL) and Uzbek Textile Group, a client that is also an
 *    investor;
 *  - Uzbek Textile's agreement: drafted and submitted by finance, activated by the admin, with two tagged POs (the
 *    Dubai import, tagged before its receipt was approved, and the label-stock PO whose receipt waits for approval)
 *    and one contribution: a 1C payment held as "Investor payment?" and linked by finance (never client credit);
 *  - its renewal as a draft from the day after it ends.
 * Skipped when agreements already exist or the sample companies are missing.
 */
class InvestmentSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::role('admin')->orderBy('id')->first();
        $finance = User::where('email', 'finance@example.com')->first();
        $client = Company::where('tax_id', '315123456')->first();
        $import = PurchaseOrder::whereHas('company', fn ($query) => $query->where('short_name', 'Gulf Barcode Supplies'))
            ->where('status', PurchaseOrderStatus::PartiallyReceived)->first();
        $labelStock = PurchaseOrder::whereHas('company', fn ($query) => $query->where('short_name', 'Etiketka Xomashyo Ulgurji'))
            ->where('status', PurchaseOrderStatus::Sent)->first();

        if (InvestmentAgreement::query()->exists() || $admin === null || $finance === null || $client === null || $import === null || $labelStock === null) {
            $this->command?->warn('InvestmentSeeder skipped: agreements exist or the sample data is missing.');

            return;
        }

        DB::transaction(function () use ($admin, $finance, $client, $import, $labelStock): void {
            $companies = app(CompanyManager::class);
            $workflow = app(InvestmentAgreementWorkflow::class);

            // An individual investor: a company row with the PINFL as STIR (G1), nothing else.
            $individual = Company::create([
                'legal_name' => 'Karimov Akmal Rustamovich',
                'short_name' => 'Karimov A. R.',
                'tax_id' => '31204857610023',
                'is_client' => false,
                'is_supplier' => false,
                'phone' => '998901234567',
                'notes' => 'Xususiy investor, import loyihalari uchun.',
            ]);
            app(CompanyHistory::class)->created($individual, $finance);
            $companies->setInvestor($individual, $finance, true);
            $companies->setInvestor($client, $finance, true);

            $agreement = $workflow->create($client->fresh(), $finance, [
                'starts_on' => '2026-03-01',
                'ends_on' => '2027-02-28',
                'signed_on' => '2026-02-26',
                'paper_number' => '2026/UTG-01',
                'committed_amount' => '500 000 000',
                'profit_share_pct' => '50',
                'principal_terms' => InvestmentPrincipalTerms::RollOver->value,
                'contact_user_id' => $client->default_contact_user_id,
                'internal_note' => 'Dubay importi va etiketka xomashyosi uchun.',
            ]);
            $workflow->submit($agreement, $finance);
            $workflow->activate($agreement->fresh(), $admin);

            // The Dubai import was tagged before its receipt was approved (historic: today the tag is locked).
            InvestmentPool::writeTag($import, $agreement, $finance);
            app(StatusRecorder::class)->event($agreement, $agreement->fresh()->status, DocumentHistoryEvent::PurchaseOrderTagged, $finance, null, null, ['purchase_order' => $import->number]);
            app(InvestmentPool::class)->tag($agreement->fresh(), $labelStock, $finance);

            // The investor's transfer as 1C sent it: held back by the import guard, then linked by finance.
            $payment = Payment::factory()->create([
                'status' => PaymentStatus::Confirmed,
                'company_id' => $client->id,
                'manager_id' => $client->manager_id,
                'amount' => 250_000_000,
                'unallocated_amount' => 250_000_000,
                'paid_at' => now()->subDays(20)->setTime(11, 15),
                'document_date' => now()->subDays(20)->toDateString(),
                'purpose' => "Investitsiya shartnomasi {$agreement->number} boʻyicha hissa. QQSsiz.",
                'review_flag' => PaymentReviewFlag::InvestorPayment,
                'auto_matched_at' => now()->subDays(20),
                'sync_state' => SyncState::Synced,
                'external_1c_id' => (string) Str::uuid(),
                'external_1c_number' => 'ПП-'.fake()->numerify('000###'),
            ]);
            app(StatusRecorder::class)->record($payment, null, PaymentStatus::Confirmed, null, null, StatusChangeSource::OneC);
            app(InvestmentContributions::class)->link($agreement->fresh(), $payment, $finance);

            $workflow->renew($agreement->fresh(), $finance);
        });
    }
}
