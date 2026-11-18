<?php

namespace Tests\Feature\Investments;

use App\Enums\GoodsReceiptStatus;
use App\Enums\InvestmentAgreementStatus;
use App\Enums\InvestmentCarryStatus;
use App\Enums\InvestmentPayoutStatus;
use App\Enums\InvestmentSettlementStatus;
use App\Enums\PaymentReviewFlag;
use App\Enums\PurchaseOrderStatus;
use App\Livewire\Crm\Clients\Show as CompanyCard;
use App\Livewire\Crm\Investments\CarryItems;
use App\Livewire\Crm\Investments\Index;
use App\Livewire\Crm\Investments\Payouts;
use App\Livewire\Crm\Investments\Settlement;
use App\Livewire\Crm\Investments\Show;
use App\Livewire\Crm\Payments\Show as PaymentShow;
use App\Livewire\Crm\Purchasing\PurchaseOrders\Show as PurchaseOrderShow;
use App\Models\Company;
use App\Models\CompanyBankAccount;
use App\Models\GoodsReceipt;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentCarryItem;
use App\Models\InvestmentPayout;
use App\Models\InvestmentSettlement;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\Investments\InvestmentWriteoffs;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S12b Part C screens (spec §1–§3.8): who sees what (404 for everyone without investments.view, no leaks), and the
 * commands through Livewire for each screen.
 */
class InvestmentScreensTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $secondAdmin;

    private User $finance;

    private Company $investor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create(['name' => 'Rustam Admin'])->assignRole('admin');
        $this->secondAdmin = User::factory()->create(['name' => 'Malika Admin'])->assignRole('admin');
        $this->finance = User::factory()->create(['name' => 'Feruza Finance'])->assignRole('finance');
        $this->investor = Company::factory()->investor()->create(['legal_name' => 'Baraka Capital MChJ']);
    }

    private function staff(string $role): User
    {
        return User::factory()->create()->assignRole($role);
    }

    /**
     * @return list<User>
     */
    private function outsiders(): array
    {
        return [$this->staff('sales-manager'), $this->staff('operator'), $this->staff('purchase-manager')];
    }

    public function test_the_sidebar_item_and_every_route_exist_only_for_admin_and_finance(): void
    {
        $agreement = InvestmentAgreement::factory()->active()->create(['company_id' => $this->investor->id]);
        $settlement = InvestmentSettlement::factory()->create();
        $routes = [route('crm.investments'), route('crm.investments.carry-items'), route('crm.investments.payouts'), route('crm.investments.show', $agreement),
            route('crm.investments.settlements.show', ['agreement' => $settlement->investment_agreement_id, 'settlement' => $settlement->id])];

        foreach ([$this->admin, $this->finance] as $user) {
            $this->actingAs($user)->get(route('crm.dashboard'))->assertSee(route('crm.investments'), false);

            foreach ($routes as $url) {
                $this->actingAs($user)->get($url)->assertOk();
            }
        }

        foreach ($this->outsiders() as $user) {
            $this->actingAs($user)->get(route('crm.dashboard'))->assertDontSee(route('crm.investments'), false);

            foreach ($routes as $url) {
                $this->actingAs($user)->get($url)->assertNotFound();
            }
        }
    }

    public function test_the_list_filters_and_creates_a_draft(): void
    {
        $waiting = InvestmentAgreement::factory()->submitted()->create(['company_id' => $this->investor->id]);
        $active = InvestmentAgreement::factory()->active()->create(['company_id' => $this->investor->id]);

        Livewire::actingAs($this->admin)->test(Index::class)
            ->assertSee([$waiting->number, $active->number, __('investments_ui.states.waiting')])
            ->call('filterByStatus', 'waiting')->assertSee($waiting->number)->assertDontSee($active->number)
            ->call('toggleQueue', 'awaiting')->assertSee($waiting->number)->assertDontSee($active->number);

        Livewire::actingAs($this->finance)->test(Index::class)
            ->set('newInvestor', (string) $this->investor->id)
            ->call('createAgreement')
            ->assertRedirect();

        $this->assertSame(1, InvestmentAgreement::where('company_id', $this->investor->id)->where('status', InvestmentAgreementStatus::Draft)->whereNull('submitted_at')->count());
    }

    public function test_the_agreement_page_edits_submits_and_an_other_admin_activates(): void
    {
        $agreement = InvestmentAgreement::factory()->create(['company_id' => $this->investor->id, 'created_by' => $this->finance->id, 'paper_number' => null]);

        Livewire::actingAs($this->finance)->test(Show::class, ['agreement' => $agreement])
            ->assertSee([$agreement->number, __('investments_ui.actions.submit')])
            ->set('form.paper_number', '2026/BC-01')
            ->call('saveDraft')->assertHasNoErrors()
            ->call('submit')->assertSee(__('investments_ui.flash.submitted'))
            ->assertDontSee('data-action="activate"', false);

        $this->assertNotNull($agreement->fresh()->submitted_at);

        Livewire::actingAs($this->admin)->test(Show::class, ['agreement' => $agreement->fresh()])
            ->call('activate')->assertSee(__('investments_ui.flash.activated'));

        $this->assertSame(InvestmentAgreementStatus::Active, $agreement->fresh()->status);
    }

    public function test_the_agreement_page_refuses_with_the_reason_in_the_dialog(): void
    {
        $agreement = InvestmentAgreement::factory()->active()->create(['company_id' => $this->investor->id]);

        Livewire::actingAs($this->admin)->test(Show::class, ['agreement' => $agreement])
            ->call('endEarly', '')->assertReturned(__('investments.errors.reason_required'))
            ->call('endEarly', 'Investor chiqmoqda')->assertReturned(null);

        $this->assertSame(InvestmentAgreementStatus::Ended, $agreement->fresh()->status);

        Livewire::actingAs($this->finance)->test(Show::class, ['agreement' => $agreement->fresh()])
            ->call('startSettlement')->assertRedirect();
        $this->assertSame(1, $agreement->settlements()->count());
    }

    public function test_the_settlement_page_confirm_send_back_approve(): void
    {
        $settlement = InvestmentSettlement::factory()->create(['investor_share' => 0]);
        $agreement = $settlement->agreement;
        $params = ['agreement' => $agreement, 'settlement' => $settlement];

        Livewire::actingAs($this->finance)->test(Settlement::class, $params)
            ->assertSee(__('investments_ui.settlement.estimate'))
            ->set('finalProfit', '1 000 000')->call('confirm')->assertReturned(null);
        $this->assertSame(InvestmentSettlementStatus::Confirmed, $settlement->fresh()->status);

        Livewire::actingAs($this->admin)->test(Settlement::class, $params)
            ->call('sendBack', 'Soliqni tekshiring')->assertReturned(null);
        $this->assertSame(InvestmentSettlementStatus::Draft, $settlement->fresh()->status);

        Livewire::actingAs($this->admin)->test(Settlement::class, $params)->call('confirm')->assertReturned(null);
        Livewire::actingAs($this->admin)->test(Settlement::class, $params)
            ->call('approve')->assertReturned(__('investments.settlements.errors.own_confirmation'));
        Livewire::actingAs($this->secondAdmin)->test(Settlement::class, $params)->call('approve')->assertReturned(null);

        $this->assertSame(InvestmentSettlementStatus::Approved, $settlement->fresh()->status);
        // No pool and nothing owed: settled, and at once closed.
        $this->assertSame(InvestmentAgreementStatus::Closed, $agreement->fresh()->status);

        // A settlement of another agreement under this URL is a 404.
        $other = InvestmentAgreement::factory()->ended()->create();
        $this->actingAs($this->admin)->get(route('crm.investments.settlements.show', ['agreement' => $other->id, 'settlement' => $settlement->id]))->assertNotFound();
    }

    public function test_carry_items_propose_and_approve_write_off(): void
    {
        $agreement = InvestmentAgreement::factory()->status(InvestmentAgreementStatus::RunOff)->create(['company_id' => $this->investor->id, 'run_off_next_settlement_on' => today()->addMonth()]);
        $item = InvestmentCarryItem::factory()->create(['from_agreement_id' => $agreement->id, 'chain_root_id' => $agreement->id, 'received_at' => now()->subMonths(14)]);

        Livewire::actingAs($this->finance)->test(CarryItems::class)
            ->assertSee([$item->product->name, __('investments_ui.carry.aged')])
            ->call('filterBy', 'aged')->assertSee($item->product->name)
            ->call('propose', $item->id, 'dead_stock', '')->assertReturned(null);

        $writeoff = $item->writeoffs()->sole();
        Livewire::actingAs($this->finance)->test(CarryItems::class)->call('approveWriteoff', $writeoff->id)->assertForbidden();
        Livewire::actingAs($this->admin)->test(CarryItems::class)->call('approveWriteoff', $writeoff->id)->assertReturned(null);

        $this->assertSame(InvestmentCarryStatus::WrittenOff, $item->fresh()->status);
    }

    public function test_payouts_quick_view_approve_and_link(): void
    {
        $agreement = InvestmentAgreement::factory()->status(InvestmentAgreementStatus::Settled)->create(['company_id' => $this->investor->id]);
        $account = CompanyBankAccount::factory()->create(['company_id' => $this->investor->id]);
        $payout = InvestmentPayout::factory()->create(['investment_agreement_id' => $agreement->id, 'company_id' => $this->investor->id, 'created_by' => $this->finance->id,
            'company_bank_account_id' => $account->id, 'bank_account_snapshot' => ['holder' => 'Baraka Capital MChJ', 'bank_name' => 'Kapitalbank', 'account_number' => '20208000900100200300']]);
        $outgoing = Payment::factory()->confirmed()->outgoing()->create(['company_id' => $this->investor->id, 'amount' => 12_000_000]);

        Livewire::actingAs($this->admin)->test(Payouts::class)
            ->assertSee($payout->number)
            ->call('open', $payout->id)->assertSee(['Baraka Capital MChJ', __('investments_ui.payout.approve')])
            ->call('approve')->assertReturned(null);

        Livewire::actingAs($this->finance)->test(Payouts::class, ['payoutId' => $payout->id])
            ->set('payoutId', $payout->id)
            ->call('linkPayment', $outgoing->id)->assertReturned(null);

        $this->assertSame(InvestmentPayoutStatus::Paid, $payout->fresh()->status);
        $this->assertSame($agreement->id, $outgoing->fresh()->investment_agreement_id);
    }

    public function test_the_company_card_shows_the_investor_only_to_investment_viewers(): void
    {
        $manager = $this->staff('sales-manager');
        $client = Company::factory()->investor()->create(['manager_id' => $manager->id]);

        Livewire::actingAs($this->finance)->test(CompanyCard::class, ['company' => $client])->assertSee('data-investor-badge', false)->assertSee('data-investor-card', false);
        Livewire::actingAs($this->finance)->test(CompanyCard::class, ['company' => $client])->call('setTab', 'investor')->assertSee('data-investor-tab', false);

        Livewire::actingAs($manager)->test(CompanyCard::class, ['company' => $client])
            ->assertDontSee('data-investor-badge', false)->assertDontSee('data-investor-card', false)
            ->call('setTab', 'investor')->assertDontSee('data-investor-tab', false);

        Livewire::actingAs($manager)->test(CompanyCard::class, ['company' => $client])->call('setInvestor', false)->assertForbidden();
        Livewire::actingAs($this->finance)->test(CompanyCard::class, ['company' => $client])->call('setInvestor', false)->assertReturned(null);
        $this->assertFalse($client->fresh()->is_investor);
    }

    public function test_the_po_page_section_is_for_admin_and_finance_only(): void
    {
        $agreement = InvestmentAgreement::factory()->active()->create(['company_id' => $this->investor->id]);
        $purchaseOrder = PurchaseOrder::factory()->create(['status' => PurchaseOrderStatus::Sent, 'company_id' => Company::factory()->supplier()]);

        Livewire::actingAs($this->finance)->test(PurchaseOrderShow::class, ['purchaseOrder' => $purchaseOrder])
            ->assertSee('data-po-investment', false)
            ->call('tagToAgreement', $agreement->id)->assertReturned(null);
        $this->assertSame($agreement->id, $purchaseOrder->fresh()->investment_agreement_id);

        foreach ([$this->staff('purchase-manager'), $this->staff('sales-manager')] as $user) {
            Livewire::actingAs($user)->test(PurchaseOrderShow::class, ['purchaseOrder' => $purchaseOrder->fresh()])
                ->assertDontSee('data-po-investment', false)->assertDontSee($agreement->number);
        }

        GoodsReceipt::factory()->create(['purchase_order_id' => $purchaseOrder->id, 'company_id' => $purchaseOrder->company_id, 'status' => GoodsReceiptStatus::Posted, 'approved_at' => now()]);
        Livewire::actingAs($this->admin)->test(PurchaseOrderShow::class, ['purchaseOrder' => $purchaseOrder->fresh()])
            ->assertSee('data-po-locked', false)->assertDontSee('data-action="untag-po"', false);
    }

    public function test_the_payment_page_links_a_held_payment_or_releases_it(): void
    {
        $agreement = InvestmentAgreement::factory()->active()->create(['company_id' => $this->investor->id]);
        $held = Payment::factory()->confirmed()->create(['company_id' => $this->investor->id, 'amount' => 5_000_000, 'unallocated_amount' => 5_000_000,
            'review_flag' => PaymentReviewFlag::InvestorPayment, 'auto_matched_at' => now()]);

        Livewire::actingAs($this->finance)->test(PaymentShow::class, ['payment' => $held])
            ->assertSee(['data-investor-payment', __('investments_ui.payment.link'), __('investments_ui.payment.not_investor')], false)
            ->call('linkContribution', $agreement->id)->assertReturned(null)
            ->assertSee('data-investment-linked', false)->assertSee(__('investments_ui.payment.unlink'));
        $this->assertSame($agreement->id, $held->fresh()->investment_agreement_id);

        Livewire::actingAs($this->finance)->test(PaymentShow::class, ['payment' => $held->fresh()])
            ->call('unlinkContribution', 'Xato bogʻlandi')->assertReturned(null);
        $this->assertNull($held->fresh()->investment_agreement_id);

        $second = Payment::factory()->confirmed()->create(['company_id' => $this->investor->id, 'amount' => 1_000_000, 'unallocated_amount' => 1_000_000,
            'review_flag' => PaymentReviewFlag::InvestorPayment, 'auto_matched_at' => now()]);
        Livewire::actingAs($this->finance)->test(PaymentShow::class, ['payment' => $second])->call('markReviewed')->assertReturned(null);
        $this->assertNull($second->fresh()->review_flag);
    }

    // Fix round (design review 2026-11-18)

    public function test_a_refused_button_without_a_dialog_shows_an_alert(): void
    {
        $agreement = InvestmentAgreement::factory()->create(['company_id' => $this->investor->id, 'created_by' => $this->finance->id]);

        // An end date before the start: refused by the server, shown as role=alert (not only in a dialog).
        Livewire::actingAs($this->finance)->test(Show::class, ['agreement' => $agreement])
            ->set('form.ends_on', '2020-01-01')->call('saveDraft')
            ->assertSee('data-action-error', false)->assertDontSee('data-notice', false);
    }

    public function test_the_settlement_page_has_the_sticky_command_bar_per_role(): void
    {
        $settlement = InvestmentSettlement::factory()->create();
        $params = ['agreement' => $settlement->agreement, 'settlement' => $settlement];

        Livewire::actingAs($this->finance)->test(Settlement::class, $params)
            ->assertSee(['data-sticky-bar', 'data-bar-action="confirm"'], false)->assertDontSee('data-bar-action="approve"', false);
        Livewire::actingAs($this->finance)->test(Settlement::class, $params)->set('finalProfit', '-5 000')->call('confirm');
        Livewire::actingAs($this->admin)->test(Settlement::class, $params)
            ->assertSee(['data-bar-action="approve"', 'data-bar-action="send-back"'], false)->assertDontSee('data-bar-action="confirm"', false);
        $this->actingAs($this->finance)->get(route('crm.investments.settlements.show', $params))->assertSee(__('payments.negative'));
    }

    public function test_payout_status_reads_the_same_everywhere_and_rows_are_links(): void
    {
        $agreement = InvestmentAgreement::factory()->status(InvestmentAgreementStatus::Settled)->create(['company_id' => $this->investor->id]);
        $payout = InvestmentPayout::factory()->create(['investment_agreement_id' => $agreement->id, 'company_id' => $this->investor->id]);

        $this->assertSame('warn', InvestmentPayoutStatus::Requested->tone());
        $label = InvestmentPayoutStatus::Requested->label();
        $this->assertSame(__('investments_ui.payout.statuses.requested'), $label);

        $this->actingAs($this->admin)->get(route('crm.investments.payouts'))->assertSee(route('crm.investments.payouts', ['payout' => $payout->id]), false)->assertSee($label);
        $this->actingAs($this->admin)->get(route('crm.investments.show', $agreement))->assertSee($label);
        $this->actingAs($this->admin)->get(route('crm.investments.payouts', ['payout' => $payout->id]))->assertSee(['data-quick-view', 'x-trap.inert.noscroll'], false);
    }

    public function test_write_off_documents_are_uploaded_per_proposal(): void
    {
        Storage::fake('local');
        $agreement = InvestmentAgreement::factory()->status(InvestmentAgreementStatus::RunOff)->create(['company_id' => $this->investor->id]);
        $first = InvestmentCarryItem::factory()->create(['from_agreement_id' => $agreement->id, 'chain_root_id' => $agreement->id]);
        $second = InvestmentCarryItem::factory()->create(['from_agreement_id' => $agreement->id, 'chain_root_id' => $agreement->id]);
        $writeoffs = app(InvestmentWriteoffs::class);
        $a = $writeoffs->propose($first, $this->finance, 'dead_stock');
        $b = $writeoffs->propose($second, $this->finance, 'damaged');

        Livewire::actingAs($this->finance)->test(CarryItems::class)
            ->set("documents.{$a->id}", UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'))
            ->call('saveDocument', $b->id)->assertReturned(null)
            ->call('saveDocument', $a->id)->assertReturned(null);

        $this->assertSame(1, $a->attachments()->count());
        $this->assertSame(0, $b->attachments()->count(), 'A file chosen for one proposal never lands on another.');
    }

    public function test_the_sidebar_badge_reads_its_parts(): void
    {
        InvestmentAgreement::factory()->submitted()->create(['company_id' => $this->investor->id]);

        $this->actingAs($this->admin)->get(route('crm.dashboard'))
            ->assertSee('data-nav-badge="investments"', false)
            ->assertSee(trans_choice('crm.nav.badge.investments', 1, ['count' => 1]))
            ->assertSee(__('investments_ui.subnav.parts', ['agreements' => 1, 'carry' => 0, 'payouts' => 0]));
    }
}
