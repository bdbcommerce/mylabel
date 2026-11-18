<?php

namespace Tests\Feature\Investments;

use App\Enums\AttachmentKind;
use App\Enums\DocumentHistoryEvent;
use App\Enums\GoodsReceiptStatus;
use App\Enums\InvestmentAgreementStatus;
use App\Enums\InvestmentPrincipalTerms;
use App\Enums\StatusChangeSource;
use App\Models\Company;
use App\Models\GoodsReceipt;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentCarryItem;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Investments\InvestmentAgreementWorkflow;
use App\Services\Investments\InvestmentContributions;
use App\Services\Investments\InvestmentPool;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * S12b Part A: the investment agreement document (review §2.1 draft → active → ended, cancel, renew; G5, G7, G8, G23).
 */
class InvestmentAgreementWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $secondAdmin;

    private User $finance;

    private User $salesManager;

    private User $purchaseManager;

    private Company $investor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create(['name' => 'Rustam Admin'])->assignRole('admin');
        $this->secondAdmin = User::factory()->create(['name' => 'Malika Admin'])->assignRole('admin');
        $this->finance = User::factory()->create(['name' => 'Feruza Finance'])->assignRole('finance');
        $this->salesManager = User::factory()->create()->assignRole('sales-manager');
        $this->purchaseManager = User::factory()->create()->assignRole('purchase-manager');
        $this->investor = Company::factory()->investorOnly()->create(['legal_name' => 'Karimov Akmal Rustamovich']);
    }

    private function workflow(): InvestmentAgreementWorkflow
    {
        return app(InvestmentAgreementWorkflow::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function draft(array $overrides = [], ?User $actor = null): InvestmentAgreement
    {
        return $this->workflow()->create($this->investor, $actor ?? $this->finance, [
            'starts_on' => today()->subMonth()->toDateString(),
            'ends_on' => today()->addMonths(11)->toDateString(),
            'signed_on' => today()->subMonth()->subDays(2)->toDateString(),
            'paper_number' => '2026/KAR-01',
            'committed_amount' => '300 000 000',
            ...$overrides,
        ]);
    }

    private function active(?User $creator = null): InvestmentAgreement
    {
        $agreement = $this->draft([], $creator);
        $this->workflow()->submit($agreement, $creator ?? $this->finance);

        return $this->workflow()->activate($agreement->fresh(), $this->admin);
    }

    // Draft

    public function test_finance_creates_a_numbered_draft_with_the_defaults(): void
    {
        $agreement = $this->draft();

        $this->assertMatchesRegularExpression('/^IA-'.now()->year.'-\d{6}$/', $agreement->number);
        $this->assertSame(InvestmentAgreementStatus::Draft, $agreement->status);
        $this->assertEquals(50, (float) $agreement->profit_share_pct);
        $this->assertSame('after_tax', $agreement->profit_basis);
        $this->assertSame(InvestmentPrincipalTerms::ReturnAtEnd, $agreement->principal_terms);
        $this->assertEquals(300_000_000, (float) $agreement->committed_amount);
        $this->assertSame('UZS', $agreement->currency);
        $this->assertNull($agreement->statusHistory()->sole()->from_status);
    }

    public function test_only_an_approved_active_investor_gets_a_new_agreement(): void
    {
        $client = Company::factory()->create();
        $blocked = Company::factory()->investorOnly()->blocked()->create();
        $pending = Company::factory()->investorOnly()->pendingRegistration()->create();

        foreach ([$client, $blocked, $pending] as $company) {
            try {
                $this->workflow()->create($company, $this->finance);
                $this->fail("{$company->legal_name} must be refused.");
            } catch (TransitionNotAllowed) {
                $this->assertSame(0, InvestmentAgreement::where('company_id', $company->id)->count());
            }
        }
    }

    public function test_draft_fields_are_validated(): void
    {
        $agreement = $this->draft();

        try {
            $this->workflow()->update($agreement, $this->finance, [
                'profit_share_pct' => '150', 'committed_amount' => '12,5', 'starts_on' => '2026-05-01', 'ends_on' => '2026-04-30',
                'signed_on' => today()->addDay()->toDateString(), 'principal_terms' => 'keep', 'language' => 'de',
            ]);
            $this->fail('Invalid fields must be refused.');
        } catch (ValidationException $exception) {
            $this->assertEqualsCanonicalizing(
                ['profit_share_pct', 'committed_amount', 'ends_on', 'signed_on', 'principal_terms', 'language'],
                array_keys($exception->errors()),
            );
        }

        $this->workflow()->update($agreement, $this->finance, ['profit_share_pct' => '45,5', 'principal_terms' => 'roll_over']);
        $this->assertEquals(45.5, (float) $agreement->fresh()->profit_share_pct);
        $this->assertSame(InvestmentPrincipalTerms::RollOver, $agreement->fresh()->principal_terms);
    }

    public function test_submit_needs_dates_share_signed_date_and_paper_number(): void
    {
        $agreement = $this->workflow()->create($this->investor, $this->finance);

        try {
            $this->workflow()->submit($agreement, $this->finance);
            $this->fail('An incomplete draft must not be submitted.');
        } catch (ValidationException $exception) {
            $this->assertEqualsCanonicalizing(['starts_on', 'ends_on', 'signed_on', 'paper_number'], array_keys($exception->errors()));
        }

        $this->assertNull($agreement->fresh()->submitted_at);
    }

    public function test_a_waiting_draft_is_locked_until_returned_or_withdrawn(): void
    {
        $agreement = $this->draft();
        $this->workflow()->submit($agreement, $this->finance);

        $this->assertTrue(Gate::forUser($this->finance)->denies('update', $agreement->fresh()));

        $this->workflow()->returnToDraft($agreement->fresh(), $this->admin, 'Imzolangan sana notoʻgʻri');
        $this->assertNull($agreement->fresh()->submitted_at);
        $this->assertSame('Imzolangan sana notoʻgʻri', $agreement->statusHistory()->where('event', DocumentHistoryEvent::Returned)->sole()->comment);

        $this->workflow()->submit($agreement->fresh(), $this->finance);
        $this->workflow()->withdraw($agreement->fresh(), $this->finance);
        $this->assertNull($agreement->fresh()->submitted_at);
        $this->assertTrue($agreement->statusHistory()->where('event', DocumentHistoryEvent::Withdrawn)->exists());
    }

    public function test_only_a_never_submitted_draft_is_deleted(): void
    {
        $fresh = $this->draft();
        $this->workflow()->delete($fresh, $this->finance);
        $this->assertModelMissing($fresh);
        $this->assertSame(0, $fresh->statusHistory()->count());

        $withdrawn = $this->draft();
        $this->workflow()->submit($withdrawn, $this->finance);
        $this->workflow()->withdraw($withdrawn->fresh(), $this->finance);

        $this->expectException(AuthorizationException::class);
        $this->workflow()->delete($withdrawn->fresh(), $this->finance);
    }

    // Activate

    public function test_an_admin_activates_a_waiting_draft_finance_cannot(): void
    {
        $agreement = $this->draft();
        $this->workflow()->submit($agreement, $this->finance);

        $this->assertTrue(Gate::forUser($this->finance)->denies('activate', $agreement->fresh()));

        $active = $this->workflow()->activate($agreement->fresh(), $this->admin);

        $this->assertSame(InvestmentAgreementStatus::Active, $active->status);
        $this->assertSame($this->admin->id, $active->activated_by);
        $this->assertFalse($active->self_activated);
        $row = $active->statusHistory()->where('to_status', 'active')->sole();
        $this->assertSame('draft', $row->from_status);
        $this->assertNull($row->event);
    }

    public function test_an_admin_never_activates_their_own_agreement_unless_sole_admin(): void
    {
        $agreement = $this->draft([], $this->admin);
        $this->workflow()->submit($agreement, $this->admin);

        try {
            $this->workflow()->activate($agreement->fresh(), $this->admin);
            $this->fail('Own agreement must be refused.');
        } catch (TransitionNotAllowed $exception) {
            $this->assertSame(__('investments.errors.own_agreement'), $exception->getMessage());
        }

        // A submitter counts as "own" too.
        $other = $this->draft();
        $this->workflow()->submit($other, $this->secondAdmin);
        $this->assertTrue(Gate::forUser($this->secondAdmin)->denies('activate', $other->fresh()));

        $this->secondAdmin->removeRole('admin');
        $active = $this->workflow()->activate($agreement->fresh(), $this->admin);

        $this->assertTrue($active->self_activated);
        $this->assertSame(DocumentHistoryEvent::SelfActivated, $active->statusHistory()->where('to_status', 'active')->sole()->event);
    }

    public function test_a_period_that_has_already_ended_cannot_be_activated(): void
    {
        $agreement = $this->draft(['starts_on' => today()->subYear()->toDateString(), 'ends_on' => today()->subDay()->toDateString(), 'signed_on' => today()->subYear()->toDateString()]);
        $this->workflow()->submit($agreement, $this->finance);

        $this->expectException(TransitionNotAllowed::class);
        $this->workflow()->activate($agreement->fresh(), $this->admin);
    }

    // Amend, end, cancel

    public function test_the_admin_amends_the_end_date_with_a_reason(): void
    {
        $agreement = $this->active();
        $new = today()->addMonths(14)->toDateString();

        $this->workflow()->amendEndDate($agreement, $this->admin, $new, 'Investor bilan qoʻshimcha kelishuv');

        $this->assertSame($new, $agreement->fresh()->ends_on->toDateString());
        $event = $agreement->statusHistory()->where('event', DocumentHistoryEvent::EndDateChanged)->sole();
        $this->assertSame($new, $event->meta['new']);

        $this->expectException(ValidationException::class);
        $this->workflow()->amendEndDate($agreement->fresh(), $this->admin, today()->subDay()->toDateString(), 'Xato');
    }

    public function test_end_early_cuts_the_period_to_today(): void
    {
        $agreement = $this->active();

        $ended = $this->workflow()->endEarly($agreement, $this->admin, 'Investor erta chiqmoqchi');

        $this->assertSame(InvestmentAgreementStatus::Ended, $ended->status);
        $this->assertSame(today()->toDateString(), $ended->ends_on->toDateString());
        $this->assertSame(DocumentHistoryEvent::EndedEarly, $ended->statusHistory()->where('to_status', 'ended')->sole()->event);
        $this->assertTrue(Gate::forUser($this->finance)->denies('endEarly', $agreement));
    }

    public function test_the_daily_job_ends_agreements_whose_period_has_passed(): void
    {
        $agreement = $this->active();
        $agreement->forceFill(['ends_on' => today()->subDay()])->save();
        $current = $this->active();

        $this->artisan('investments:end-agreements')->expectsOutputToContain('Ended 1 investment agreement(s).')->assertSuccessful();

        $this->assertSame(InvestmentAgreementStatus::Ended, $agreement->fresh()->status);
        $this->assertSame(InvestmentAgreementStatus::Active, $current->fresh()->status);
        $row = $agreement->statusHistory()->where('to_status', 'ended')->sole();
        $this->assertSame(StatusChangeSource::System, $row->source);
        $this->assertNull($row->user_id);
    }

    public function test_cancel_is_refused_once_money_goods_or_a_tagged_receipt_exist(): void
    {
        $withMoney = $this->active();
        $payment = Payment::factory()->confirmed()->create(['company_id' => $this->investor->id, 'amount' => 5_000_000, 'unallocated_amount' => 5_000_000, 'auto_matched_at' => now()]);
        app(InvestmentContributions::class)->link($withMoney, $payment, $this->finance);

        $withGoods = $this->active();
        InvestmentCarryItem::factory()->create(['to_agreement_id' => $withGoods->id]);

        $withReceipt = $this->active();
        $purchaseOrder = PurchaseOrder::factory()->create();
        app(InvestmentPool::class)->tag($withReceipt, $purchaseOrder, $this->finance);
        GoodsReceipt::factory()->create(['purchase_order_id' => $purchaseOrder->id, 'company_id' => $purchaseOrder->company_id, 'status' => GoodsReceiptStatus::Draft]);

        foreach (['cancel_has_contributions' => $withMoney, 'cancel_has_carry_in' => $withGoods] as $reason => $agreement) {
            try {
                $this->workflow()->cancel($agreement->fresh(), $this->admin, 'Bekor');
                $this->fail("{$reason} must refuse the cancel.");
            } catch (TransitionNotAllowed $exception) {
                $this->assertSame(__("investments.errors.{$reason}"), $exception->getMessage());
            }
        }

        $this->expectException(TransitionNotAllowed::class);
        $this->workflow()->cancel($withReceipt->fresh(), $this->admin, 'Bekor');
    }

    public function test_cancel_removes_tags_of_pos_without_receipts(): void
    {
        $agreement = $this->active();
        $purchaseOrder = PurchaseOrder::factory()->create();
        app(InvestmentPool::class)->tag($agreement, $purchaseOrder, $this->finance);

        $cancelled = $this->workflow()->cancel($agreement->fresh(), $this->admin, 'Investor shartnomani imzolamadi');

        $this->assertSame(InvestmentAgreementStatus::Cancelled, $cancelled->status);
        $this->assertNull($purchaseOrder->fresh()->investment_agreement_id);
        $this->assertSame('Investor shartnomani imzolamadi', $cancelled->cancel_reason);
        $this->assertTrue(Gate::forUser($this->finance)->denies('cancel', $this->draft()));
    }

    // Renew

    public function test_renew_makes_a_draft_from_the_day_after_in_the_same_chain(): void
    {
        $agreement = $this->active();
        $agreement->forceFill(['principal_terms' => InvestmentPrincipalTerms::RollOver, 'profit_share_pct' => 40])->save();

        $renewal = $this->workflow()->renew($agreement->fresh(), $this->finance);

        $this->assertSame(InvestmentAgreementStatus::Draft, $renewal->status);
        $this->assertSame($agreement->ends_on->copy()->addDay()->toDateString(), $renewal->starts_on->toDateString());
        $this->assertNull($renewal->ends_on);
        $this->assertNull($renewal->paper_number);
        $this->assertSame($agreement->id, $renewal->renewed_from_id);
        $this->assertSame($agreement->id, $renewal->chain_root_id);
        $this->assertEquals(40, (float) $renewal->profit_share_pct);
        $this->assertSame(InvestmentPrincipalTerms::RollOver, $renewal->principal_terms);
        $this->assertTrue($agreement->statusHistory()->where('event', DocumentHistoryEvent::Renewed)->exists());

        // The renewal of the renewal keeps the chain root.
        $renewal->forceFill(['status' => InvestmentAgreementStatus::Active, 'ends_on' => $renewal->starts_on->copy()->addYear()])->save();
        $third = $this->workflow()->renew($renewal->fresh(), $this->finance);
        $this->assertSame($agreement->id, $third->chain_root_id);

        // One renewal each.
        $this->expectException(TransitionNotAllowed::class);
        $this->workflow()->renew($agreement->fresh(), $this->finance);
    }

    public function test_a_deleted_or_cancelled_renewal_frees_the_source_for_another_one(): void
    {
        $agreement = $this->active();

        $this->workflow()->delete($this->workflow()->renew($agreement, $this->finance), $this->finance);
        $second = $this->workflow()->renew($agreement->fresh(), $this->finance);
        $this->workflow()->cancel($second, $this->admin, 'Shartlar oʻzgardi');

        $this->assertNull($second->fresh()->renewed_from_id);
        $this->assertSame($agreement->id, $this->workflow()->renew($agreement->fresh(), $this->finance)->renewed_from_id);
    }

    public function test_drafts_and_closed_chains_are_not_renewed(): void
    {
        $this->assertTrue(Gate::forUser($this->finance)->denies('renew', $this->draft()));
        $closed = InvestmentAgreement::factory()->status(InvestmentAgreementStatus::Closed)->create(['company_id' => $this->investor->id]);
        $this->assertTrue(Gate::forUser($this->finance)->denies('renew', $closed));
    }

    // Scan

    public function test_the_scan_is_stored_on_the_private_disk_and_replaced(): void
    {
        Storage::fake('local');
        $agreement = $this->draft();

        $first = $this->workflow()->uploadScan($agreement, $this->finance, UploadedFile::fake()->create('shartnoma.pdf', 200, 'application/pdf'));
        $second = $this->workflow()->uploadScan($agreement, $this->finance, UploadedFile::fake()->image('scan.jpg'));

        Storage::disk('local')->assertMissing($first->path);
        Storage::disk('local')->assertExists($second->path);
        $this->assertStringStartsWith("investment-agreements/{$agreement->id}/", $second->path);
        $this->assertSame(AttachmentKind::SignedAgreement, $agreement->attachments()->sole()->kind);

        try {
            $this->workflow()->uploadScan($agreement, $this->finance, UploadedFile::fake()->create('notes.txt', 1, 'text/plain'));
            $this->fail('Only pdf / jpg / png.');
        } catch (TransitionNotAllowed) {
            $this->assertSame(1, $agreement->attachments()->count());
        }

        $this->workflow()->removeScan($agreement, $this->finance);
        Storage::disk('local')->assertMissing($second->path);
        $this->assertSame(0, $agreement->attachments()->count());
    }

    // Permissions

    public function test_users_without_investments_view_get_404_everywhere(): void
    {
        $agreement = $this->active();

        foreach ([$this->salesManager, $this->purchaseManager] as $user) {
            foreach (['view', 'update', 'activate', 'cancel', 'renew', 'tagPurchaseOrders', 'manageContributions'] as $ability) {
                $response = Gate::forUser($user)->inspect($ability, $agreement);
                $this->assertTrue($response->denied());
                $this->assertSame(404, $response->status(), "{$ability} for {$user->getRoleNames()->first()}");
            }

            try {
                $this->workflow()->create($this->investor, $user);
                $this->fail('Creating must be refused.');
            } catch (AuthorizationException $exception) {
                $this->assertSame(404, $exception->status());
            }
        }

        // Finance sees it; an admin-only action is a plain 403, not a 404.
        $this->assertTrue(Gate::forUser($this->finance)->allows('view', $agreement));
        $cancel = Gate::forUser($this->finance)->inspect('cancel', $agreement);
        $this->assertTrue($cancel->denied());
        $this->assertNotSame(404, $cancel->status());
    }
}
