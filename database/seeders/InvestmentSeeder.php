<?php

namespace Database\Seeders;

use App\Enums\DocumentHistoryEvent;
use App\Enums\InvestmentCarryKind;
use App\Enums\InvestmentPayoutType;
use App\Enums\InvestmentPrincipalTerms;
use App\Enums\PaymentReviewFlag;
use App\Enums\PaymentStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\StatusChangeSource;
use App\Enums\SyncState;
use App\Models\Company;
use App\Models\CompanyBankAccount;
use App\Models\GoodsReceipt;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentCarryItem;
use App\Models\InvestmentSettlement;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\Companies\CompanyHistory;
use App\Services\Companies\CompanyManager;
use App\Services\Documents\StatusRecorder;
use App\Services\Investments\InvestmentAccounts;
use App\Services\Investments\InvestmentAgreementWorkflow;
use App\Services\Investments\InvestmentContributions;
use App\Services\Investments\InvestmentPayoutWorkflow;
use App\Services\Investments\InvestmentPool;
use App\Services\Investments\InvestmentSettlementWorkflow;
use App\Services\Investments\InvestmentWriteoffs;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * S12b demo data (local, after SampleDataSeeder), through the real services:
 *  - Karimov A. R. (investor only, PINFL): IA chain K1 → K2. K1 (the local printers and ribbons PO) ended on
 *    10 Nov; its period settlement is approved, the unsold goods carried into the active renewal K2; one principal
 *    payout paid by a 1C outgoing payment, one approved and waiting for 1C.
 *  - Uzbek Textile Group (client + investor): U0 (the Dubai import) ended on 12 Nov without a renewal, settled into
 *    run-off with a dead-stock write-off proposal waiting for the admin; and the separate active chain U1 (label
 *    stock + scanner POs, receipts not approved yet) with a contribution held as "Investor payment?" and linked by
 *    finance, plus a draft renewal.
 * POs whose receipts are already approved are tagged as they were before that approval (G10: tagged_at before the
 * first receipt approval, while the agreement was active); the seeder refuses to write a later tag.
 */
class InvestmentSeeder extends Seeder
{
    private User $admin;

    private User $finance;

    public function run(): void
    {
        $admin = User::role('admin')->orderBy('id')->first();
        $finance = User::where('email', 'finance@example.com')->first();
        $client = Company::where('tax_id', '315123456')->first();
        $local = PurchaseOrder::whereHas('company', fn ($query) => $query->where('short_name', 'Texno Distribyutsiya'))->where('status', PurchaseOrderStatus::Received)->first();
        $import = PurchaseOrder::whereHas('company', fn ($query) => $query->where('short_name', 'Gulf Barcode Supplies'))->where('status', PurchaseOrderStatus::PartiallyReceived)->first();
        $labelStock = PurchaseOrder::whereHas('company', fn ($query) => $query->where('short_name', 'Etiketka Xomashyo Ulgurji'))->where('status', PurchaseOrderStatus::Sent)->first();
        $scanners = PurchaseOrder::whereHas('company', fn ($query) => $query->where('short_name', 'Skaner Texnika Import'))->where('status', PurchaseOrderStatus::Sent)->first();

        if (InvestmentAgreement::query()->exists() || $admin === null || $finance === null || $client === null
            || in_array(null, [$local, $import, $labelStock, $scanners], true)) {
            $this->command?->warn('InvestmentSeeder skipped: agreements exist or the sample data is missing.');

            return;
        }

        $this->admin = $admin;
        $this->finance = $finance;

        DB::transaction(function () use ($client, $local, $import, $labelStock, $scanners): void {
            $companies = app(CompanyManager::class);
            $individual = Company::create([
                'legal_name' => 'Karimov Akmal Rustamovich', 'short_name' => 'Karimov A. R.', 'tax_id' => '31204857610023',
                'is_client' => false, 'is_supplier' => false, 'phone' => '998901234567', 'notes' => 'Xususiy investor, import loyihalari uchun.',
            ]);
            app(CompanyHistory::class)->created($individual, $this->finance);
            $companies->setInvestor($individual, $this->finance, true);
            $companies->setInvestor($client, $this->finance, true);
            $account = CompanyBankAccount::create(['company_id' => $individual->id, 'bank_name' => 'Kapitalbank ATB', 'mfo' => '01088',
                'account_number' => '20206000400123456001', 'currency' => 'UZS', 'is_default' => true]);

            $this->karimovChain($individual, $local, $account);
            $this->uzbekTextileRunOff($client, $import);
            $this->uzbekTextileActive($client, $labelStock, $scanners);
        });
    }

    /**
     * K1 ended 10 Nov → approved period settlement → carry-over into K2 (active); two principal payouts.
     */
    private function karimovChain(Company $investor, PurchaseOrder $pool, CompanyBankAccount $account): void
    {
        $workflow = app(InvestmentAgreementWorkflow::class);
        $k1 = $this->activeAgreement($investor, '2025-11-10', '2026-11-10', '2025-11-06', '2025/KAR-01', ['principal_terms' => InvestmentPrincipalTerms::ReturnAtEnd->value]);
        $this->contribution($k1, 400_000_000, now()->setDate(2025, 11, 12)->setTime(10, 30), "Investitsiya shartnomasi {$k1->number} boʻyicha hissa");
        $this->tagBeforeApproval($k1, $pool);
        $this->endPeriod($k1);

        $k2 = $workflow->renew($k1->fresh(), $this->finance);
        $workflow->update($k2, $this->finance, ['ends_on' => '2027-11-10', 'signed_on' => '2026-11-08', 'paper_number' => '2026/KAR-02']);
        $workflow->submit($k2->fresh(), $this->finance);
        $workflow->activate($k2->fresh(), $this->admin);

        $settlement = $this->approvedSettlement($k1->fresh());
        $cap = InvestmentAccounts::principalCap($k1->fresh());
        $payouts = app(InvestmentPayoutWorkflow::class);

        $first = $payouts->request($k1->fresh(), $this->finance, ['type' => InvestmentPayoutType::PrincipalReturn->value, 'amount' => (string) (int) round($cap / 2), 'company_bank_account_id' => $account->id]);
        $payouts->approve($first, $this->admin);
        $outgoing = $this->payment($investor, (float) $first->net_amount, now()->subDays(2), "Investitsiya qaytarilishi {$first->number}", outgoing: true);
        $payouts->linkPayment($first->fresh(), $outgoing, $this->finance);

        $type = (float) $settlement->investor_share > 0 ? InvestmentPayoutType::ProfitShare : InvestmentPayoutType::PrincipalReturn;
        $amount = $type === InvestmentPayoutType::ProfitShare ? InvestmentAccounts::profitCap($k1->fresh()) : InvestmentAccounts::principalCap($k1->fresh());
        $second = $payouts->request($k1->fresh(), $this->finance, ['type' => $type->value, 'amount' => (string) (int) $amount, 'company_bank_account_id' => $account->id]);
        $payouts->approve($second, $this->admin);
    }

    /**
     * U0 ended 12 Nov, no renewal → run-off; finance proposes writing off the slow-moving rolls.
     */
    private function uzbekTextileRunOff(Company $investor, PurchaseOrder $pool): void
    {
        $u0 = $this->activeAgreement($investor, '2025-11-13', '2026-11-12', '2025-11-11', '2025/UTG-00');
        $this->contribution($u0, 60_000_000, now()->setDate(2025, 11, 14)->setTime(15, 0), "Hissa {$u0->number}");
        $this->tagBeforeApproval($u0, $pool);
        $this->endPeriod($u0);
        $this->approvedSettlement($u0->fresh());

        $rolls = InvestmentCarryItem::query()->where('from_agreement_id', $u0->id)->where('kind', InvestmentCarryKind::Unsold)
            ->whereHas('product', fn ($query) => $query->where('sku', 'ML-TE-5840-700'))->first()
            ?? InvestmentCarryItem::query()->where('from_agreement_id', $u0->id)->first();

        if ($rolls !== null) {
            app(InvestmentWriteoffs::class)->propose($rolls, $this->finance, 'dead_stock', 'Bu oʻlchamdagi termo-etiketka sotilmayapti');
        }
    }

    /**
     * U1 (separate chain, active): two POs tagged now, a contribution held by the import guard and linked, a draft renewal.
     */
    private function uzbekTextileActive(Company $investor, PurchaseOrder $labelStock, PurchaseOrder $scanners): void
    {
        $workflow = app(InvestmentAgreementWorkflow::class);
        $u1 = $workflow->create($investor->fresh(), $this->finance, [
            'starts_on' => '2026-03-01', 'ends_on' => '2027-02-28', 'signed_on' => '2026-02-26', 'paper_number' => '2026/UTG-01',
            'committed_amount' => '500 000 000', 'principal_terms' => InvestmentPrincipalTerms::RollOver->value,
            'contact_user_id' => $investor->default_contact_user_id, 'internal_note' => 'Etiketka xomashyosi va skanerlar uchun.',
        ]);
        $workflow->submit($u1, $this->finance);
        $workflow->activate($u1->fresh(), $this->admin);
        $this->backdate($u1, now()->setDate(2026, 2, 26)->setTime(11, 0));

        app(InvestmentPool::class)->tag($u1->fresh(), $labelStock, $this->finance);
        app(InvestmentPool::class)->tag($u1->fresh(), $scanners, $this->finance);

        $payment = $this->payment($investor, 250_000_000, now()->subDays(20)->setTime(11, 15), "Investitsiya shartnomasi {$u1->number} boʻyicha hissa. QQSsiz.", flagged: true);
        app(InvestmentContributions::class)->link($u1->fresh(), $payment, $this->finance);

        $workflow->renew($u1->fresh(), $this->finance);
    }

    /**
     * An agreement activated by the admin (drafted and submitted by finance) with its history dated at $signedOn.
     *
     * @param  array<string, mixed>  $extra
     */
    private function activeAgreement(Company $investor, string $startsOn, string $endsOn, string $signedOn, string $paper, array $extra = []): InvestmentAgreement
    {
        $workflow = app(InvestmentAgreementWorkflow::class);
        // Activation refuses an ended period, so the real end date is written once the agreement is active.
        $agreement = $workflow->create($investor->fresh(), $this->finance, [
            'starts_on' => $startsOn, 'ends_on' => today()->addYear()->toDateString(), 'signed_on' => $signedOn, 'paper_number' => $paper,
            'committed_amount' => '400 000 000', ...$extra,
        ]);
        $workflow->submit($agreement, $this->finance);
        $workflow->activate($agreement->fresh(), $this->admin);
        $agreement->forceFill(['ends_on' => $endsOn])->save();
        $this->backdate($agreement, now()->parse($signedOn)->setTime(10, 0));

        return $agreement->fresh();
    }

    /**
     * The tag as it was written before the first receipt of the PO was approved (G10).
     */
    private function tagBeforeApproval(InvestmentAgreement $agreement, PurchaseOrder $purchaseOrder): void
    {
        $firstApproval = GoodsReceipt::query()->where('purchase_order_id', $purchaseOrder->id)->whereNotNull('approved_at')->min('approved_at');
        $at = $firstApproval === null ? now() : now()->parse($firstApproval)->subDay();
        $at = $at->max($purchaseOrder->approved_at ?? $purchaseOrder->created_at)->max($agreement->activated_at);

        if ($firstApproval !== null && ! $at->lt(now()->parse($firstApproval))) {
            throw new RuntimeException("InvestmentSeeder: {$purchaseOrder->number} can't be tagged before its receipt was approved.");
        }

        InvestmentPool::writeTag($purchaseOrder, $agreement, $this->finance);
        PurchaseOrder::query()->whereKey($purchaseOrder->id)->toBase()->update(['investment_tagged_at' => $at]);
        $row = app(StatusRecorder::class)->event($agreement, $agreement->status, DocumentHistoryEvent::PurchaseOrderTagged, $this->finance, null, null, ['purchase_order' => $purchaseOrder->number]);
        $row->forceFill(['created_at' => $at])->save();
    }

    private function endPeriod(InvestmentAgreement $agreement): void
    {
        app(InvestmentAgreementWorkflow::class)->endIfDue($agreement);
        $endedAt = $agreement->ends_on->copy()->addDay()->setTime(0, 20);
        $agreement->fresh()->forceFill(['ended_at' => $endedAt])->save();
        $agreement->statusHistory()->where('to_status', 'ended')->update(['created_at' => $endedAt]);
    }

    /**
     * Finance computes and confirms (final after-tax = 85% of a positive CRM margin), the admin approves.
     */
    private function approvedSettlement(InvestmentAgreement $agreement): InvestmentSettlement
    {
        $settlements = app(InvestmentSettlementWorkflow::class);
        $settlement = $settlements->start($agreement, $this->finance);
        $margin = (float) $settlement->gross_margin;
        $settlements->saveInputs($settlement, $this->finance, [
            'profit_tax' => (string) (int) max(0, round($margin * 0.15)), 'final_profit' => (string) (int) ($margin > 0 ? round($margin * 0.85) : $margin),
            'finance_note' => '1C “Foyda va zararlar” hisoboti boʻyicha.',
        ]);

        return $settlements->approve($settlements->confirm($settlement->fresh(), $this->finance), $this->admin);
    }

    private function contribution(InvestmentAgreement $agreement, float $amount, CarbonInterface $paidAt, string $purpose): void
    {
        $payment = $this->payment($agreement->company, $amount, $paidAt, $purpose, flagged: true);
        app(InvestmentContributions::class)->link($agreement->fresh(), $payment, $this->finance);
    }

    /**
     * A 1C payment as the import would have stored it (incoming ones held as "Investor payment?" when $flagged).
     */
    private function payment(Company $company, float $amount, CarbonInterface $paidAt, string $purpose, bool $flagged = false, bool $outgoing = false): Payment
    {
        $payment = Payment::factory()->create([
            'status' => PaymentStatus::Confirmed, 'company_id' => $company->id, 'manager_id' => $company->manager_id,
            'direction' => $outgoing ? 'outgoing' : 'incoming', 'amount' => $amount, 'unallocated_amount' => $outgoing ? 0 : $amount,
            'paid_at' => $paidAt, 'document_date' => $paidAt->toDateString(), 'purpose' => $purpose,
            'review_flag' => $flagged ? PaymentReviewFlag::InvestorPayment : null, 'auto_matched_at' => $outgoing ? null : $paidAt,
            'sync_state' => SyncState::Synced, 'external_1c_id' => (string) Str::uuid(), 'external_1c_number' => 'ПП-'.fake()->unique()->numerify('00####'),
        ]);
        app(StatusRecorder::class)->record($payment, null, PaymentStatus::Confirmed, null, null, StatusChangeSource::OneC)
            ->forceFill(['created_at' => $paidAt])->save();

        return $payment;
    }

    /**
     * Date the agreement's create / submit / activate as signed (one day apart, ending at $activatedAt).
     */
    private function backdate(InvestmentAgreement $agreement, CarbonInterface $activatedAt): void
    {
        $agreement->forceFill(['created_at' => $activatedAt->copy()->subDays(2), 'submitted_at' => $activatedAt->copy()->subDay(), 'activated_at' => $activatedAt])->save();
        $rows = $agreement->statusHistory()->orderBy('id')->get();

        foreach ($rows as $index => $row) {
            $row->forceFill(['created_at' => $activatedAt->copy()->subDays(max(0, 2 - $index))])->save();
        }
    }
}
